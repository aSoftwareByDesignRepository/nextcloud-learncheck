<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\AijobMapper;
use OCA\LearnCheck\Db\AiUsageMapper;
use OCA\LearnCheck\Exception\AiForbiddenException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AiAssistService;
use OCA\LearnCheck\Service\LicenseService;
use OCA\LearnCheck\Service\ScoringService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\TaskTypes\TextToText;
use Test\TestCase;

/**
 * NN-11/12/13 contract tests for the AI assist surface.
 */
final class AiAssistServiceTest extends TestCase
{
	private SettingsService $settings;
	private LicenseService $license;
	private AccessControlService $access;
	private AijobMapper $jobs;
	private AiUsageMapper $usage;
	private ITaskProcessingManager $taskManager;
	private IRootFolder $rootFolder;
	private IAppManager $appManager;
	private IDBConnection $db;
	private AiAssistService $s;

	protected function setUp(): void
	{
		$this->settings = $this->createMock(SettingsService::class);
		$this->license = $this->createMock(LicenseService::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->jobs = $this->createMock(AijobMapper::class);
		$this->usage = $this->createMock(AiUsageMapper::class);
		$this->taskManager = $this->createMock(ITaskProcessingManager::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->s = new AiAssistService(
			$this->settings, $this->license, $this->access, $this->jobs, $this->usage,
			new ScoringService(), $this->taskManager, $this->rootFolder,
			$this->appManager, $this->db
		);
	}

	// ── gate (NN-11) ─────────────────────────────────────────────

	public function testGateRejectsLearnerRole(): void
	{
		$this->access->method('hasAiRole')->willReturn(false);
		$this->expectException(AiForbiddenException::class);
		$this->s->gate('learner', 'draft');
	}

	public function testGateRejectsUnknownKind(): void
	{
		$this->expectException(NotFoundException::class);
		$this->s->gate('author', 'not_a_kind');
	}

	public function testGateRejectsDisabledMaster(): void
	{
		$this->access->method('hasAiRole')->willReturn(true);
		$this->settings->method('isAiMasterEnabled')->willReturn(false);
		$this->expectException(AiForbiddenException::class);
		$this->s->gate('author', 'draft');
	}

	public function testGateRejectsDisabledFeature(): void
	{
		$this->access->method('hasAiRole')->willReturn(true);
		$this->settings->method('isAiMasterEnabled')->willReturn(true);
		$this->settings->method('isAiFeatureEnabled')->willReturn(false);
		$this->expectException(AiForbiddenException::class);
		$this->s->gate('author', 'draft');
	}

	public function testGateRejectsWithoutProvider(): void
	{
		$this->access->method('hasAiRole')->willReturn(true);
		$this->settings->method('isAiMasterEnabled')->willReturn(true);
		$this->settings->method('isAiFeatureEnabled')->willReturn(true);
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([]);
		$this->expectException(AiForbiddenException::class);
		$this->s->gate('author', 'draft');
	}

	public function testGateRejectsAtInstanceBudget(): void
	{
		$this->access->method('hasAiRole')->willReturn(true);
		$this->settings->method('isAiMasterEnabled')->willReturn(true);
		$this->settings->method('isAiFeatureEnabled')->willReturn(true);
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->settings->method('getAiUserDailyCap')->willReturn(50);
		$this->usage->method('used')->willReturnOnConsecutiveCalls(0, 500);
		$this->settings->method('getAiInstanceDailyBudget')->willReturn(500);
		$this->expectException(AiForbiddenException::class);
		$this->s->gate('author', 'draft');
	}

	// ── buildInput allowlist (NN-12) ─────────────────────────────

	public function testDraftInputDropsLearnerPiiFields(): void
	{
		$in = $this->s->buildInput('draft', [
			'source_kind' => 'text',
			'source_text' => 'Scrum guide excerpt',
			'user_id' => 'victim',
			'uid' => 'victim',
			'email' => 'v@example.org',
			'learner_name' => 'Victim',
		]);
		$this->assertSame('text', $in['source_kind']);
		$this->assertSame('Scrum guide excerpt', $in['source_text']);
		foreach (['user_id', 'uid', 'email', 'learner_name'] as $pii) {
			$this->assertArrayNotHasKey($pii, $in);
		}
	}

	public function testReviewAssistInputHasNoUserIdSlot(): void
	{
		$in = $this->s->buildInput('review_assist', [
			'stem' => 'Q?',
			'submitted_text' => 'my answer',
			'user_id' => 'should-not-survive',
			'attempt_id' => 42,
		]);
		$this->assertSame(['stem', 'submitted_text'], array_keys($in));
	}

	public function testSummaryInputOnlyCarriesCourseId(): void
	{
		$in = $this->s->buildInput('summary', ['course_id' => 7, 'uids' => ['a', 'b']]);
		$this->assertSame(['course_id' => 7], $in);
	}

	public function testUnknownKindInputThrows404(): void
	{
		$this->expectException(NotFoundException::class);
		$this->s->buildInput('bogus', []);
	}

	// ── prompt validation ────────────────────────────────────────

	public function testDraftTextSourceRequired(): void
	{
		$this->expectException(ValidationException::class);
		$ref = new \ReflectionMethod($this->s, 'resolveDraftSource');
		$ref->invoke($this->s, 'u', ['source_kind' => 'text', 'source_text' => '  ']);
	}

	public function testDraftRejectsUnknownSourceKind(): void
	{
		$this->expectException(ValidationException::class);
		$ref = new \ReflectionMethod($this->s, 'resolveDraftSource');
		$ref->invoke($this->s, 'u', ['source_kind' => 'sql_table', 'source_text' => 'x']);
	}

	public function testTckKbSourceRequiresSibling(): void
	{
		$this->appManager->method('isEnabledForUser')->with('ticketcheck')->willReturn(false);
		$this->expectException(ValidationException::class);
		$ref = new \ReflectionMethod($this->s, 'resolveDraftSource');
		$ref->invoke($this->s, 'u', ['source_kind' => 'tck_kb', 'kb_article_id' => 1]);
	}

	// ── structured output parsing (§12.5.3) ─────────────────────

	public function testParseDraftsValidatesViaScoring(): void
	{
		$raw = json_encode([[
			'stem' => 'Capital of France?',
			'type' => 'single',
			'options' => [
				['text' => 'Paris', 'correct' => true],
				['text' => 'Lyon', 'correct' => false],
			],
			'explanation' => 'Geography',
		]]);
		$ref = new \ReflectionMethod($this->s, 'parseResult');
		$out = $ref->invoke($this->s, 'draft', $raw);
		$this->assertNotNull($out);
		$this->assertCount(1, $out['drafts']);
		$this->assertSame('Capital of France?', $out['drafts'][0]['stem']);
		$this->assertSame(1, $out['drafts'][0]['ai_sourced']);
	}

	public function testParseDraftsDropsInvalidCandidates(): void
	{
		// one valid, one with zero correct options → invalid dropped
		$raw = json_encode([
			['stem' => 'Q1', 'options' => [['text' => 'A', 'correct' => true], ['text' => 'B', 'correct' => false]]],
			['stem' => 'Q2', 'options' => [['text' => 'A', 'correct' => false], ['text' => 'B', 'correct' => false]]],
		]);
		$ref = new \ReflectionMethod($this->s, 'parseResult');
		$out = $ref->invoke($this->s, 'draft', $raw);
		$this->assertNotNull($out);
		$this->assertCount(1, $out['drafts']);
		$this->assertSame('Q1', $out['drafts'][0]['stem']);
	}

	public function testParseDraftsUnparseableReturnsNull(): void
	{
		$ref = new \ReflectionMethod($this->s, 'parseResult');
		$this->assertNull($ref->invoke($this->s, 'draft', 'no json here at all'));
		$this->assertNull($ref->invoke($this->s, 'draft', '[{"stem":"Q","options":[]}]')); // all invalid → failed
	}

	public function testParseDraftsExtractsJsonFromProse(): void
	{
		$raw = "Here are your questions:\n" . json_encode([[
			'stem' => 'S?', 'options' => [['text' => 'A', 'correct' => true], ['text' => 'B', 'correct' => false]],
		]]) . "\nDone.";
		$ref = new \ReflectionMethod($this->s, 'parseResult');
		$out = $ref->invoke($this->s, 'draft', $raw);
		$this->assertNotNull($out);
		$this->assertCount(1, $out['drafts']);
	}

	public function testParseDraftsAcceptsTrueFalsePayloadIncludingFalse(): void
	{
		// `false` is a valid correct answer; isset()/empty() style parsing
		// would silently drop the draft or invert its meaning.
		$raw = json_encode([[
			'stem' => 'Water is dry.', 'type' => 'truefalse', 'correct' => false,
		]]);
		$out = (new \ReflectionMethod($this->s, 'parseResult'))->invoke($this->s, 'draft', $raw);
		$this->assertNotNull($out);
		$this->assertSame('truefalse', $out['drafts'][0]['type']);
		$this->assertSame(['correct' => false], $out['drafts'][0]['payload']);
	}

	public function testParseDraftsRejectsNonBooleanTrueFalseCorrectValue(): void
	{
		$raw = json_encode([[
			'stem' => 'Water is dry.', 'type' => 'truefalse', 'correct' => 'false',
		]]);
		$out = (new \ReflectionMethod($this->s, 'parseResult'))->invoke($this->s, 'draft', $raw);
		$this->assertNull($out);
	}

	public function testParseDraftsAcceptsFreeTextAcceptedAnswers(): void
	{
		$raw = json_encode([[
			'stem' => 'Capital of France?', 'type' => 'freetext', 'accepted' => ['Paris', ' Paris ', ''],
		]]);
		$out = (new \ReflectionMethod($this->s, 'parseResult'))->invoke($this->s, 'draft', $raw);
		$this->assertNotNull($out);
		$this->assertSame('freetext', $out['drafts'][0]['type']);
		$this->assertSame(['accepted' => ['Paris']], $out['drafts'][0]['payload']);
	}

	public function testParseVerdictRejectsUnknownVerdict(): void
	{
		$ref = new \ReflectionMethod($this->s, 'parseResult');
		$this->assertNull($ref->invoke($this->s, 'review_assist', '{"verdict":"maybe"}'));
		$this->assertNotNull($ref->invoke($this->s, 'review_assist', '{"verdict":"partial","rationale":"ok"}'));
	}

	public function testParseImproveRequiresStem(): void
	{
		$ref = new \ReflectionMethod($this->s, 'parseResult');
		$this->assertNull($ref->invoke($this->s, 'improve', '{"options":[]}'));
		$out = $ref->invoke($this->s, 'improve', '{"stem":"Better?","options":[{"text":"A","correct":true}]}');
		$this->assertSame('Better?', $out['stem']);
	}

	// ── job lifecycle (§10.3b) ───────────────────────────────────

	private function jobFixture(string $status, ?string $providerTaskId = '77'): \OCA\LearnCheck\Db\Aijob
	{
		$job = new \OCA\LearnCheck\Db\Aijob();
		$job->setId(5);
		$job->setRequesterUid('author1');
		$job->setKind('summary');
		$job->setStatus($status);
		$job->setProviderTaskId($providerTaskId);
		return $job;
	}

	public function testStatusRejectsForeignJob(): void
	{
		$job = $this->jobFixture('queued');
		$job->setRequesterUid('other-user');
		$this->jobs->method('findById')->willReturn($job);
		$this->expectException(NotFoundException::class);
		$this->s->status('author1', 5);
	}

	public function testStatusRejectsMissingJob(): void
	{
		$this->jobs->method('findById')->willReturn(null);
		$this->expectException(NotFoundException::class);
		$this->s->status('author1', 5);
	}

	public function testStatusTerminalJobReturnsStoredResult(): void
	{
		$job = $this->jobFixture('done');
		$job->setResultJson('{"summary":"All good."}');
		$this->jobs->method('findById')->willReturn($job);
		$this->taskManager->expects($this->never())->method('getTask');
		$view = $this->s->status('author1', 5);
		$this->assertSame('done', $view['status']);
		$this->assertSame('All good.', $view['result']['summary']);
	}

	public function testStatusSyncsProviderSuccessToDone(): void
	{
		$job = $this->jobFixture('queued');
		$this->jobs->method('findById')->willReturn($job);
		$task = $this->createMock(\OCP\TaskProcessing\Task::class);
		$task->method('getStatus')->willReturn(\OCP\TaskProcessing\Task::STATUS_SUCCESSFUL);
		$task->method('getOutput')->willReturn(['output' => 'Compliance looks healthy.']);
		$this->taskManager->method('getTask')->with(77)->willReturn($task);
		$this->jobs->expects($this->once())->method('update');
		$view = $this->s->status('author1', 5);
		$this->assertSame('done', $view['status']);
		$this->assertSame('Compliance looks healthy.', $view['result']['summary']);
	}

	public function testStatusMarksProviderFailureAsFailed(): void
	{
		$job = $this->jobFixture('queued');
		$this->jobs->method('findById')->willReturn($job);
		$task = $this->createMock(\OCP\TaskProcessing\Task::class);
		$task->method('getStatus')->willReturn(\OCP\TaskProcessing\Task::STATUS_FAILED);
		$this->taskManager->method('getTask')->willReturn($task);
		$view = $this->s->status('author1', 5);
		$this->assertSame('failed', $view['status']);
		$this->assertNotNull($view['error']);
	}

	public function testStatusMarksUnparseableOutputAsFailed(): void
	{
		$job = $this->jobFixture('queued');
		$job->setKind('draft');
		$this->jobs->method('findById')->willReturn($job);
		$task = $this->createMock(\OCP\TaskProcessing\Task::class);
		$task->method('getStatus')->willReturn(\OCP\TaskProcessing\Task::STATUS_SUCCESSFUL);
		$task->method('getOutput')->willReturn(['output' => 'no json']);
		$this->taskManager->method('getTask')->willReturn($task);
		$view = $this->s->status('author1', 5);
		$this->assertSame('failed', $view['status']);
	}

	public function testStatusRunningSyncsRunning(): void
	{
		$job = $this->jobFixture('queued');
		$this->jobs->method('findById')->willReturn($job);
		$task = $this->createMock(\OCP\TaskProcessing\Task::class);
		$task->method('getStatus')->willReturn(\OCP\TaskProcessing\Task::STATUS_RUNNING);
		$this->taskManager->method('getTask')->willReturn($task);
		$view = $this->s->status('author1', 5);
		$this->assertSame('running', $view['status']);
	}

	public function testStatusVanishedTaskFailsJob(): void
	{
		$job = $this->jobFixture('queued');
		$this->jobs->method('findById')->willReturn($job);
		$this->taskManager->method('getTask')->willThrowException(new \RuntimeException('gone'));
		$view = $this->s->status('author1', 5);
		$this->assertSame('failed', $view['status']);
	}
}
