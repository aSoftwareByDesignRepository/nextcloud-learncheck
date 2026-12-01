<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Aijob;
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
use OCP\DB\IResult;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException as FileNotFoundException;
use OCP\IDBConnection;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;
use Test\TestCase;

/**
 * AI job lifecycle: submit (NN-06 digest-only persistence), status sync,
 * provider probe, caps, aggregate-summary floor, KB source, input
 * summarization. Complements AiAssistServiceTest (gates + parsers).
 */
final class AiAssistServiceLifecycleTest extends TestCase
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

	/** Configure the non-capacity gate so lifecycle tests reach submit(). */
	private function allowAiSubmission(bool $incrementSucceeds = true): void
	{
		$this->access->method('hasAiRole')->willReturn(true);
		$this->settings->method('isAiMasterEnabled')->willReturn(true);
		$this->settings->method('isAiFeatureEnabled')->willReturn(true);
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->settings->method('getAiUserDailyCap')->willReturn(50);
		$this->settings->method('getAiInstanceDailyBudget')->willReturn(500);
		$this->usage->method('used')->willReturn(0);
		if ($incrementSucceeds) {
			$this->usage->method('incrementIfBelow')->willReturn(true);
		}
	}

	private function jobFixture(string $status = 'queued', ?string $taskId = '7'): Aijob
	{
		$job = new Aijob();
		$job->setId(5);
		$job->setRequesterUid('author1');
		$job->setKind('draft');
		$job->setStatus($status);
		$job->setProviderTaskId($taskId);
		return $job;
	}

	private function draftInput(array $over = []): array
	{
		return array_merge([
			'source_kind' => 'text',
			'source_text' => 'A long enough source text about Scrum.',
			'file_path' => '',
			'kb_article_id' => 0,
			'type' => 'single',
			'count' => 3,
		], $over);
	}

	// ── providerAvailable (fail-closed probe) ────────────────────

	public function testProviderAvailableTrueWhenTextToTextPresent(): void
	{
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => ['x']]);
		$this->assertTrue($this->s->providerAvailable('u'));
	}

	public function testProviderAvailableFalseWhenMissing(): void
	{
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([]);
		$this->assertFalse($this->s->providerAvailable('u'));
	}

	public function testProviderAvailableFalseOnManagerThrow(): void
	{
		$this->taskManager->method('getAvailableTaskTypes')->willThrowException(new \RuntimeException());
		$this->assertFalse($this->s->providerAvailable('u'));
	}

	// ── user daily cap ───────────────────────────────────────────

	public function testGateRejectsAtUserDailyCap(): void
	{
		$this->access->method('hasAiRole')->willReturn(true);
		$this->settings->method('isAiMasterEnabled')->willReturn(true);
		$this->settings->method('isAiFeatureEnabled')->willReturn(true);
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->settings->method('getAiUserDailyCap')->willReturn(2);
		$this->usage->method('used')->willReturn(2);
		$this->expectException(AiForbiddenException::class);
		$this->s->gate('author', 'draft');
	}

	public function testGatePassesWhenUnderUserCap(): void
	{
		$this->access->method('hasAiRole')->willReturn(true);
		$this->settings->method('isAiMasterEnabled')->willReturn(true);
		$this->settings->method('isAiFeatureEnabled')->willReturn(true);
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->settings->method('getAiUserDailyCap')->willReturn(5);
		$this->usage->method('used')->willReturn(0);
		$this->settings->method('getAiInstanceDailyBudget')->willReturn(100);
		$this->s->gate('author', 'draft'); // no exception = pass
		$this->addToAssertionCount(1);
	}

	// ── submit: NN-06 digest-only persistence ────────────────────

	public function testSubmitQueuesJobWithDigestNotPrompt(): void
	{
		$this->allowAiSubmission();
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->taskManager->expects($this->once())
			->method('scheduleTask')
			->willReturnCallback(static function (Task $t): void {
				$t->setId(42);
			});
		$this->jobs->expects($this->once())->method('update')->willReturnArgument(0);

		$job = $this->s->submit('author1', 'draft', $this->draftInput());

		$this->assertSame('queued', $job->getStatus());
		$this->assertSame('42', $job->getProviderTaskId());
		// sha256 hex of the built prompt — the PROMPT itself must never persist
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $job->getInputHash());
		$summary = json_decode((string)$job->getInputJson(), true);
		$this->assertIsArray($summary);
		$this->assertArrayNotHasKey('source_text', $summary); // NN-06: raw source never persisted
		$this->assertStringNotContainsString('Scrum', (string)$job->getInputJson());
		$this->assertSame('text', $summary['source_kind']);
		$this->assertSame('single', $summary['type']);
		$this->assertSame(3, $summary['count']);
		$this->assertNull($summary['kb_article_id']); // not a KB draft
		$this->assertNotNull($job->getCreatedAt());
	}

	public function testSubmitSelfGatesEvenWhenControllerDidNot(): void
	{
		$this->access->method('hasAiRole')->willReturn(false);
		$this->jobs->expects($this->never())->method('insert');
		$this->taskManager->expects($this->never())->method('scheduleTask');
		$this->usage->expects($this->never())->method('incrementIfBelow');
		$this->expectException(AiForbiddenException::class);
		$this->s->submit('learner', 'draft', $this->draftInput());
	}

	public function testSubmitReAllowlistsRawInputBeforePromptAndPersistence(): void
	{
		$this->allowAiSubmission();
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$captured = null;
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$job = $this->s->submit('author1', 'draft', $this->draftInput([
			'user_id' => 'victim-user',
			'uid' => 'victim-user',
			'email' => 'victim@example.org',
			'learner_name' => 'Victim Person',
		]));
		foreach (['victim-user', 'victim@example.org', 'Victim Person'] as $pii) {
			$this->assertStringNotContainsString($pii, (string)$captured);
			$this->assertStringNotContainsString($pii, (string)$job->getInputJson());
		}
	}

	public function testSubmitRollsBackBothCountersAndSkipsJobWhenInstanceBudgetIsFull(): void
	{
		$this->allowAiSubmission(false);
		$increments = [];
		$this->usage->method('incrementIfBelow')->willReturnCallback(static function (string $scope) use (&$increments): bool {
			$increments[] = $scope;
			return count($increments) === 1; // user succeeds, instance is full
		});
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->never())->method('commit');
		$this->db->method('inTransaction')->willReturn(true);
		$this->db->expects($this->once())->method('rollBack');
		$this->jobs->expects($this->never())->method('insert');
		$this->taskManager->expects($this->never())->method('scheduleTask');

		try {
			$this->s->submit('author1', 'draft', $this->draftInput());
			$this->fail('expected ai_instance_budget refusal');
		} catch (AiForbiddenException $e) {
			$this->assertSame('ai_instance_budget', $e->getMessage());
		}
		$this->assertSame([AiUsageMapper::SCOPE_USER, AiUsageMapper::SCOPE_INSTANCE], $increments);
	}

	public function testSubmitCommitsReservationBeforeSchedulingProvider(): void
	{
		$this->allowAiSubmission();
		$events = [];
		$this->db->method('beginTransaction')->willReturnCallback(static function () use (&$events): void {
			$events[] = 'begin';
		});
		$this->jobs->method('insert')->willReturnCallback(static function (Aijob $job) use (&$events): Aijob {
			$events[] = 'insert';
			return $job;
		});
		$this->db->method('commit')->willReturnCallback(static function () use (&$events): void {
			$events[] = 'commit';
		});
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function () use (&$events): void {
			$events[] = 'schedule';
		});
		$this->s->submit('author1', 'draft', $this->draftInput());
		$this->assertSame(['begin', 'insert', 'commit', 'schedule'], $events);
	}

	public function testSubmitDraftPromptCarriesSourceAndContract(): void
	{
		$this->allowAiSubmission();
		$captured = null;
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = $t;
		});
		$this->s->submit('author1', 'draft', $this->draftInput(['count' => 4, 'type' => 'multi']));
		$this->assertInstanceOf(Task::class, $captured);
		$prompt = (string)($captured->getInput()['input'] ?? '');
		// every clause of the generation contract must reach the provider —
		// a dropped concat operand silently corrupts the output contract
		$this->assertStringContainsString('4 multi', $prompt);
		$this->assertStringContainsString('"type": "multi"', $prompt);
		$this->assertStringContainsString('JSON array', $prompt);
		$this->assertStringContainsString('"stem"', $prompt);
		$this->assertStringContainsString('"options"', $prompt);
		$this->assertStringContainsString('"correct"', $prompt);
		$this->assertStringContainsString('"explanation"', $prompt);
		$this->assertStringContainsString('2-6 options', $prompt);
		$this->assertStringContainsString('A long enough source text about Scrum.', $prompt);
		$this->assertSame('learncheck', $captured->getAppId());
		$this->assertSame('author1', $captured->getUserId());
		$this->assertSame(TextToText::ID, $captured->getTaskTypeId());
	}

	public function testDraftCountClampedToBounds(): void
	{
		$this->allowAiSubmission();
		$prompts = [];
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$prompts): void {
			$prompts[] = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'draft', $this->draftInput(['count' => 0]));
		$this->s->submit('author1', 'draft', $this->draftInput(['count' => 99]));
		$this->assertStringContainsString('Generate 1 ', $prompts[0]);
		$this->assertStringContainsString('Generate 10 ', $prompts[1]);
	}

	public function testDraftTypeAllowlistFallsBackToSingle(): void
	{
		$this->allowAiSubmission();
		$captured = null;
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'draft', $this->draftInput(['type' => 'ordering']));
		$this->assertStringContainsString('single quiz questions', $captured);
	}

	public function testDraftPromptUsesTrueFalseSchemaNotOptions(): void
	{
		$this->allowAiSubmission();
		$captured = null;
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'draft', $this->draftInput(['type' => 'truefalse']));
		$this->assertStringContainsString('"type": "truefalse"', $captured);
		$this->assertStringContainsString('"correct": true|false', $captured);
		$this->assertStringNotContainsString('2-6 options', $captured);
	}

	public function testDraftPromptUsesFreeTextAcceptedSchemaNotOptions(): void
	{
		$this->allowAiSubmission();
		$captured = null;
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'draft', $this->draftInput(['type' => 'freetext']));
		$this->assertStringContainsString('"type": "freetext"', $captured);
		$this->assertStringContainsString('"accepted": ["..."]', $captured);
		$this->assertStringNotContainsString('2-6 options', $captured);
	}

	public function testSubmitKbDraftSummarizesArticleId(): void
	{
		$this->allowAiSubmission();
		$this->appManager->method('isEnabledForUser')->with('ticketcheck')->willReturn(true);
		$this->stubKbQuery(['title' => 'KB title', 'content' => 'KB body']);
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$job = $this->s->submit('author1', 'draft', $this->draftInput([
			'source_kind' => 'tck_kb', 'kb_article_id' => 9,
		]));
		$summary = json_decode((string)$job->getInputJson(), true);
		$this->assertSame(9, $summary['kb_article_id']);
	}

	public function testSubmitImprovePromptCarriesStemAndOptions(): void
	{
		$this->allowAiSubmission();
		$captured = null;
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'improve', [
			'stem' => 'What is a sprint?',
			'options' => [
				['text' => 'A timebox', 'correct' => true],
				['text' => 'A meeting', 'correct' => false],
				['not_text' => 'ignored'],
			],
			'explanation' => 'x',
		]);
		$this->assertStringContainsString('What is a sprint?', $captured);
		$this->assertStringContainsString('- A timebox [correct]', $captured);
		$this->assertStringContainsString('- A meeting', $captured);
		$this->assertStringNotContainsString('ignored', $captured); // malformed options dropped
		$this->assertStringContainsString('accessibility', $captured);
		$this->assertStringContainsString('"notes"', $captured);
	}

	public function testSubmitReviewAssistPromptCarriesStemAndAnswer(): void
	{
		$this->allowAiSubmission();
		$captured = null;
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'review_assist', [
			'stem' => 'Explain gravity',
			'submitted_text' => 'things fall down',
		]);
		$this->assertStringContainsString('Explain gravity', $captured);
		$this->assertStringContainsString('things fall down', $captured);
		$this->assertStringContainsString('"verdict"', $captured);
		$this->assertStringContainsString('"rationale"', $captured);
		$this->assertStringContainsString('correct', $captured);
		$this->assertStringContainsString('partial', $captured);
	}

	public function testSubmitImproveSummarizesStemLengthOnly(): void
	{
		$this->allowAiSubmission();
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$job = $this->s->submit('author1', 'improve', [
			'stem' => 'What is a sprint?',
			'options' => [['text' => 'A', 'correct' => true]],
			'explanation' => 'e',
		]);
		$summary = json_decode((string)$job->getInputJson(), true);
		$this->assertSame(['stem_len' => mb_strlen('What is a sprint?')], $summary);
	}

	public function testSubmitReviewAssistNeverPersistsLearnerAnswer(): void
	{
		$this->allowAiSubmission();
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$job = $this->s->submit('author1', 'review_assist', [
			'stem' => 'Explain gravity',
			'submitted_text' => 'the secret learner answer',
		]);
		$this->assertStringNotContainsString('secret learner answer', (string)$job->getInputJson());
	}

	public function testSubmitScheduleFailureMarksFailedAfterBudgetedInsert(): void
	{
		$this->allowAiSubmission();
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')
			->willThrowException(new \RuntimeException('provider down'));
		$this->jobs->expects($this->once())->method('update')->willReturnArgument(0);

		$job = $this->s->submit('author1', 'draft', $this->draftInput());
		$this->assertSame('failed', $job->getStatus());
		$this->assertStringContainsString('provider down', (string)$job->getError());
		$this->assertNotNull($job->getCompletedAt());
	}

	public function testSubmitImproveRejectsEmptyStem(): void
	{
		$this->allowAiSubmission();
		$this->expectException(ValidationException::class);
		$this->s->submit('author1', 'improve', ['stem' => '  ', 'options' => [], 'explanation' => '']);
	}

	public function testSubmitReviewAssistRequiresBothFields(): void
	{
		$this->allowAiSubmission();
		try {
			$this->s->submit('author1', 'review_assist', ['stem' => '', 'submitted_text' => 'x']);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(['stem' => 'required'], $e->getFields());
		}
		try {
			$this->s->submit('author1', 'review_assist', ['stem' => 'Q', 'submitted_text' => ' ']);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(['submitted_text' => 'required'], $e->getFields());
		}
	}

	public function testSubmitUnknownKind404sBeforeInsert(): void
	{
		$this->allowAiSubmission();
		$this->jobs->expects($this->never())->method('insert');
		$this->expectException(NotFoundException::class);
		$this->s->submit('author1', 'bogus_kind', []);
	}

	// ── summary aggregate floor (§12.5.2 re-identification guard) ──

	public function testSummaryBelowLearnerFloorRefused(): void
	{
		$this->allowAiSubmission();
		$this->stubSummaryQueries(['satisfied' => 4, 'open_count' => 2, 'learners' => 9], []);
		try {
			$this->s->submit('author1', 'summary', ['course_id' => 5]);
			$this->fail('expected AiForbiddenException');
		} catch (AiForbiddenException $e) {
			$this->assertSame('ai_summary_floor', $e->getMessage());
		}
	}

	public function testSummaryPromptAggregatesNeverNames(): void
	{
		$this->allowAiSubmission();
		$this->stubSummaryQueries(
			['satisfied' => 8, 'open_count' => 4, 'learners' => 12],
			['completions' => 6, 'avg_score' => '81.44']
		);
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$job = $this->s->submit('author1', 'summary', ['course_id' => 5]);
		$this->assertSame('queued', $job->getStatus());
		$this->assertSame('summary', $job->getKind());
	}

	public function testSummaryRejectsNonPositiveCourseId(): void
	{
		$this->allowAiSubmission();
		$this->expectException(ValidationException::class);
		$this->s->submit('author1', 'summary', ['course_id' => 0]);
	}

	public function testSummaryPromptCarriesAggregatesNotRows(): void
	{
		$this->allowAiSubmission();
		$this->stubSummaryQueries(
			['satisfied' => 8, 'open_count' => 4, 'learners' => 12],
			['completions' => 6, 'avg_score' => '81.44']
		);
		$captured = null;
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'summary', ['course_id' => 5]);
		$this->assertStringContainsString('assigned_learners=12', $captured);
		$this->assertStringContainsString('satisfied=8', $captured);
		$this->assertStringContainsString('open_obligations=4', $captured);
		$this->assertStringContainsString('completions=6', $captured);
		$this->assertStringContainsString('avg_score=81.4', $captured); // rounded to 1dp
		$this->assertStringContainsString('no names', $captured);
	}

	public function testSummaryNullAggregatesCoerceToZero(): void
	{
		$this->allowAiSubmission();
		$this->stubSummaryQueries([], []);
		$captured = null;
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		try {
			$this->s->submit('author1', 'summary', ['course_id' => 5]);
			$this->fail('n<10 floor must refuse');
		} catch (AiForbiddenException) {
			// learners=0 < 10 → correctly refused; prompt must never be built
		}
		$this->assertNull($captured);
	}

	public function testSummaryLearnersExactlyAtFloorAllowed(): void
	{
		$this->allowAiSubmission();
		$this->stubSummaryQueries(
			['satisfied' => 1, 'open_count' => 9, 'learners' => 10],
			['completions' => 0, 'avg_score' => null]
		);
		$captured = null;
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'summary', ['course_id' => 5]);
		$this->assertStringContainsString('assigned_learners=10', $captured);
		$this->assertStringContainsString('avg_score=0', $captured); // null avg → 0
	}

	// ── KB source guard (published-only + sibling gate) ──────────

	public function testKbSourceRejectsUnpublishedRow(): void
	{
		$this->appManager->method('isEnabledForUser')->with('ticketcheck')->willReturn(true);
		$this->stubKbQuery(false); // nothing returned
		$this->expectException(ValidationException::class);
		$ref = new \ReflectionMethod($this->s, 'resolveKbSource');
		$ref->invoke($this->s, 'u', 3);
	}

	public function testKbSourceRejectsInvalidId(): void
	{
		$this->appManager->method('isEnabledForUser')->with('ticketcheck')->willReturn(true);
		$this->expectException(ValidationException::class);
		$ref = new \ReflectionMethod($this->s, 'resolveKbSource');
		$ref->invoke($this->s, 'u', 0);
	}

	// ── status() lifecycle edges ─────────────────────────────────

	public function testStatusForeignJobIsUniform404(): void
	{
		$job = $this->jobFixture();
		$job->setRequesterUid('someone_else');
		$this->jobs->method('findById')->willReturn($job);
		$this->expectException(NotFoundException::class);
		$this->s->status('author1', 5);
	}

	public function testStatusMissingJobIs404(): void
	{
		$this->jobs->method('findById')->willReturn(null);
		$this->expectException(NotFoundException::class);
		$this->s->status('author1', 5);
	}

	public function testStatusDoneReturnsDecodedResult(): void
	{
		$job = $this->jobFixture('done');
		$job->setResultJson(json_encode(['drafts' => [['stem' => 'Q']]]));
		$this->jobs->method('findById')->willReturn($job);
		$view = $this->s->status('author1', 5);
		$this->assertSame('done', $view['status']);
		$this->assertSame('Q', $view['result']['drafts'][0]['stem']);
		$this->assertNull($view['error']);
	}

	public function testStatusFailedSurfacesError(): void
	{
		$job = $this->jobFixture('failed');
		$job->setError('boom');
		$this->jobs->method('findById')->willReturn($job);
		$view = $this->s->status('author1', 5);
		$this->assertSame('failed', $view['status']);
		$this->assertSame('boom', $view['error']);
	}

	public function testStatusWithoutTaskIdFailsJob(): void
	{
		$job = $this->jobFixture('queued', null);
		$this->jobs->method('findById')->willReturn($job);
		$this->jobs->expects($this->once())->method('update')->willReturnArgument(0);
		$view = $this->s->status('author1', 5);
		$this->assertSame('failed', $view['status']);
		$this->assertSame('no provider task', $view['error']);
	}

	public function testStatusCancelledFailsJob(): void
	{
		$job = $this->jobFixture('queued');
		$this->jobs->method('findById')->willReturn($job);
		$task = new Task(TextToText::ID, ['input' => 'x'], 'learncheck', 'author1');
		$task->setStatus(Task::STATUS_CANCELLED);
		$this->taskManager->method('getTask')->willReturn($task);
		$view = $this->s->status('author1', 5);
		$this->assertSame('failed', $view['status']);
		$this->assertStringContainsString('cancelled', (string)$view['error']);
	}

	public function testStatusSuccessfulParsesResultIntoDone(): void
	{
		$job = $this->jobFixture('queued');
		$this->jobs->method('findById')->willReturn($job);
		$payload = json_encode([[
			'stem' => 'Q?', 'options' => [['text' => 'A', 'correct' => true], ['text' => 'B', 'correct' => false]],
		]]);
		$task = new Task(TextToText::ID, ['input' => 'x'], 'learncheck', 'author1');
		$task->setStatus(Task::STATUS_SUCCESSFUL);
		$task->setOutput(['output' => $payload]);
		$this->taskManager->method('getTask')->willReturn($task);
		$this->jobs->expects($this->once())->method('update')->willReturnArgument(0);
		$view = $this->s->status('author1', 5);
		$this->assertSame('done', $view['status']);
		$this->assertSame('Q?', $view['result']['drafts'][0]['stem']);
		$this->assertNotNull($job->getCompletedAt());
	}

	public function testStatusScheduledTaskStaysQueued(): void
	{
		$job = $this->jobFixture('queued');
		$this->jobs->method('findById')->willReturn($job);
		$task = new Task(TextToText::ID, ['input' => 'x'], 'learncheck', 'author1');
		$task->setStatus(Task::STATUS_SCHEDULED);
		$this->taskManager->method('getTask')->willReturn($task);
		$this->jobs->expects($this->never())->method('update');
		$view = $this->s->status('author1', 5);
		$this->assertSame('queued', $view['status']);
	}

	// ── helpers ──────────────────────────────────────────────────

	private function stubSummaryQueries(array $oblRow, array $compRow): void
	{
		$r1 = $this->createMock(IResult::class);
		$r1->method('fetch')->willReturn($oblRow);
		$r2 = $this->createMock(IResult::class);
		$r2->method('fetch')->willReturn($compRow);
		$this->db->method('executeQuery')->willReturnOnConsecutiveCalls($r1, $r2);
	}

	private function stubKbQuery(array|false $row): void
	{
		$expr = $this->createMock(\OCP\DB\QueryBuilder\IExpressionBuilder::class);
		$expr->method('eq')->willReturn('expr');
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn($row);
		$qb = $this->createMock(\OCP\DB\QueryBuilder\IQueryBuilder::class);
		foreach (['select', 'from', 'where', 'andWhere', 'setMaxResults'] as $m) {
			$qb->method($m)->willReturnSelf();
		}
		$qb->method('expr')->willReturn($expr);
		$qb->method('createNamedParameter')->willReturn('?');
		$qb->method('executeQuery')->willReturn($result);
		$this->db->method('getQueryBuilder')->willReturn($qb);
	}

	// ── mutant killers: file source, cap edges, SQL, lengths ─────

	public function testGateReadsUserThenInstanceCounterBuckets(): void
	{
		$this->access->method('hasAiRole')->willReturn(true);
		$this->settings->method('isAiMasterEnabled')->willReturn(true);
		$this->settings->method('isAiFeatureEnabled')->willReturn(true);
		$this->taskManager->method('getAvailableTaskTypes')->willReturn([TextToText::ID => []]);
		$this->settings->method('getAiUserDailyCap')->willReturn(2);
		$this->settings->method('getAiInstanceDailyBudget')->willReturn(100);
		$seen = [];
		$this->usage->method('used')->willReturnCallback(static function (string $scope, string $owner, string $day) use (&$seen): int {
			$seen[] = [$scope, $owner, $day];
			return 0;
		});
		$this->s->gate('author', 'draft');
		$this->assertCount(2, $seen);
		$this->assertSame(AiUsageMapper::SCOPE_USER, $seen[0][0]);
		$this->assertSame('author', $seen[0][1]);
		$this->assertSame(AiUsageMapper::SCOPE_INSTANCE, $seen[1][0]);
		$this->assertSame(AiUsageMapper::INSTANCE_OWNER, $seen[1][1]);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $seen[0][2]);
		$this->assertSame($seen[0][2], $seen[1][2]);
	}

	public function testSubmitFileSourceRejectsOversized(): void
	{
		$this->allowAiSubmission();
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(200001);
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->with('/big.txt')->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with('author1')->willReturn($folder);
		try {
			$this->s->submit('author1', 'draft', $this->draftInput(['source_kind' => 'file', 'file_path' => '/big.txt']));
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('file too large (max 200KB)', $e->getFields()['file_path']);
		}
	}

	public function testSubmitFileSourceRejectsMissing(): void
	{
		$this->allowAiSubmission();
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->willThrowException(new FileNotFoundException());
		$this->rootFolder->method('getUserFolder')->willReturn($folder);
		try {
			$this->s->submit('author1', 'draft', $this->draftInput(['source_kind' => 'file', 'file_path' => '/gone.txt']));
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('not found', $e->getFields()['file_path']);
		}
	}

	public function testSubmitFileSourceRejectsDirectory(): void
	{
		$this->allowAiSubmission();
		$node = $this->createMock(Folder::class); // resolves, but is no File
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->willReturn($node);
		$this->rootFolder->method('getUserFolder')->willReturn($folder);
		try {
			$this->s->submit('author1', 'draft', $this->draftInput(['source_kind' => 'file', 'file_path' => '/dir']));
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('not a file', $e->getFields()['file_path']);
		}
	}

	public function testSubmitFileSourceRejectsEmptyAndUnreadable(): void
	{
		$this->allowAiSubmission();
		$folder = $this->createMock(Folder::class);
		$this->rootFolder->method('getUserFolder')->willReturn($folder);
		foreach ([false, '', '   '] as $content) {
			$file = $this->createMock(File::class);
			$file->method('getSize')->willReturn(10);
			$file->method('getContent')->willReturn($content);
			$folder->method('get')->willReturn($file);
			try {
				$this->s->submit('author1', 'draft', $this->draftInput(['source_kind' => 'file', 'file_path' => '/e.txt']));
				$this->fail('expected ValidationException for content ' . var_export($content, true));
			} catch (ValidationException $e) {
				$this->assertSame('file is empty', $e->getFields()['file_path']);
			}
		}
	}

	public function testSubmitFileSourceHappyPathFeedsPrompt(): void
	{
		$this->allowAiSubmission();
		$file = $this->createMock(File::class);
		$file->method('getSize')->willReturn(64);
		$file->method('getContent')->willReturn('FILE-SOURCE-SENTINEL text.');
		$folder = $this->createMock(Folder::class);
		$folder->method('get')->with('/ok.txt')->willReturn($file);
		$this->rootFolder->method('getUserFolder')->with('author1')->willReturn($folder);
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$captured = null;
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'draft', $this->draftInput(['source_kind' => 'file', 'file_path' => '/ok.txt']));
		$this->assertStringContainsString('FILE-SOURCE-SENTINEL', $captured);
	}

	public function testSourceTextTruncatedAtMultibyteBoundary(): void
	{
		$this->allowAiSubmission();
		// 60000 multibyte chars: mb_substr→50000 chars; byte substr→25000 chars
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$captured = null;
		$this->taskManager->method('scheduleTask')->willReturnCallback(static function (Task $t) use (&$captured): void {
			$captured = (string)$t->getInput()['input'];
		});
		$this->s->submit('author1', 'draft', $this->draftInput(['source_text' => str_repeat("\u{00e4}", 60000)]));
		$this->assertStringContainsString(str_repeat("\u{00e4}", 50000), $captured);
		$this->assertStringNotContainsString(str_repeat("\u{00e4}", 50001), $captured);
	}

	public function testKbSourceJoinsTitleAndContent(): void
	{
		$this->appManager->method('isEnabledForUser')->with('ticketcheck')->willReturn(true);
		$this->stubKbQuery(['title' => 'KB title', 'content' => 'KB body']);
		$ref = new \ReflectionMethod($this->s, 'resolveKbSource');
		$this->assertSame("KB title\n\nKB body", $ref->invoke($this->s, 'u', 3));
	}

	public function testKbSourceEmptyArticleRefused(): void
	{
		$this->appManager->method('isEnabledForUser')->with('ticketcheck')->willReturn(true);
		$this->stubKbQuery(['title' => '', 'content' => '']);
		try {
			(new \ReflectionMethod($this->s, 'resolveKbSource'))->invoke($this->s, 'u', 3);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('article is empty', $e->getFields()['kb_article_id']);
		}
	}

	public function testReviewAssistSummaryUsesMultibyteLengths(): void
	{
		$this->allowAiSubmission();
		// mb_strlen not strlen: 'äää'=3 chars/6 bytes, 'ö'=1 char/2 bytes
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$job = $this->s->submit('author1', 'review_assist', [
			'stem' => "\u{00e4}\u{00e4}\u{00e4}", 'submitted_text' => "\u{00f6}",
		]);
		$summary = json_decode((string)$job->getInputJson(), true);
		$this->assertSame(3, $summary['stem_len']);
		$this->assertSame(1, $summary['answer_len']);
	}

	public function testSummarySqlCarriesAggregateColumns(): void
	{
		$this->allowAiSubmission();
		// capture the two SQL strings — concat mutants silently drop
		// columns/tables from the compliance aggregate
		$sqls = [];
		$r1 = $this->createMock(IResult::class);
		$r1->method('fetch')->willReturn(['satisfied' => 8, 'open_count' => 4, 'learners' => 12]);
		$r2 = $this->createMock(IResult::class);
		$r2->method('fetch')->willReturn(['completions' => 6, 'avg_score' => '50.0']);
		$this->db->method('executeQuery')->willReturnCallback(static function (string $sql) use (&$sqls, $r1, $r2) {
			$sqls[] = $sql;
			return count($sqls) === 1 ? $r1 : $r2;
		});
		$this->jobs->method('insert')->willReturnArgument(0);
		$this->jobs->method('update')->willReturnArgument(0);
		$this->s->submit('author1', 'summary', ['course_id' => 5]);
		$this->assertCount(2, $sqls);
		foreach (['SUM', 'satisfied', 'open_count', 'learners', 'lrc_obligation', 'JOIN', 'lrc_assignment', 'course_id'] as $needle) {
			$this->assertStringContainsString($needle, $sqls[0]);
		}
		// Lifecycle statuses are done/open/in_progress/overdue/expired_renewal;
		// there is no persisted 'satisfied' status. Removed rows are historical
		// membership artifacts and must neither feed the aggregate nor inflate
		// the n≥10 privacy denominator.
		$this->assertStringContainsString("o.status = 'done'", $sqls[0]);
		$this->assertStringContainsString("o.status IN ('open', 'in_progress', 'overdue', 'expired_renewal')", $sqls[0]);
		$this->assertStringContainsString("o.status != 'removed'", $sqls[0]);
		$this->assertStringNotContainsString("o.status = 'satisfied'", $sqls[0]);
		foreach (['COUNT', 'completions', 'AVG', 'avg_score', 'lrc_completion', 'course_id'] as $needle) {
			$this->assertStringContainsString($needle, $sqls[1]);
		}
	}
}
