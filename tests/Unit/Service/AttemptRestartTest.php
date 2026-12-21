<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\AttemptEventMapper;
use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\AttemptProjection;
use OCA\LearnCheck\Db\AttemptProjectionMapper;
use OCA\LearnCheck\Db\Attsnap;
use OCA\LearnCheck\Db\AttsnapMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\ReviewMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ScoringService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * FM-03 (test-v2 slice): explicit restart abandons the open attempt inside
 * the new-attempt transaction; exams refuse; the rolling cap applies; and a
 * finished attempt is dead to respond() regardless of which guard fires.
 */
final class AttemptRestartTest extends TestCase
{
	private AttemptMapper $attempts;
	private AttemptProjectionMapper $projections;
	private AttemptEventMapper $events;
	private AttsnapMapper $snaps;
	private ResponseMapper $responses;
	private QuestionMapper $questions;
	private PoolMapper $pools;
	private ModuleMapper $modules;
	private ModuleService $moduleService;
	private IDBConnection $db;
	private AttemptService $s;

	protected function setUp(): void
	{
		$this->attempts = $this->createMock(AttemptMapper::class);
		$this->projections = $this->createMock(AttemptProjectionMapper::class);
		$this->events = $this->createMock(AttemptEventMapper::class);
		$this->snaps = $this->createMock(AttsnapMapper::class);
		$this->responses = $this->createMock(ResponseMapper::class);
		$reviews = $this->createMock(ReviewMapper::class);
		$this->questions = $this->createMock(QuestionMapper::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->modules = $this->createMock(ModuleMapper::class);
		$this->moduleService = $this->createMock(ModuleService::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->s = new AttemptService(
			$this->attempts,
			$this->projections,
			$this->events,
			$this->snaps,
			$this->responses,
			$reviews,
			$this->questions,
			$this->pools,
			$this->modules,
			new ScoringService(),
			$this->createMock(CourseService::class),
			$this->moduleService,
			$this->createMock(CardStateService::class),
			$this->db,
		);
	}

	private function quizModule(): Module
	{
		$module = new Module();
		$module->setId(21);
		$module->setCourseId(7);
		$module->setKind('quiz');
		$module->setRefPoolId(10);
		$module->setPayloadJson('{}');
		return $module;
	}

	private function openAttempt(): Attempt
	{
		$a = new Attempt();
		$a->setId(7);
		$a->setUserId('u1');
		$a->setState('in_progress');
		$a->setQuizKind('practice');
		$a->setSeed('42');
		return $a;
	}

	private function stubStartableQuiz(Module $module): void
	{
		$this->moduleService->method('requireModule')->willReturn($module);
		$this->moduleService->method('isUnlocked')->willReturn(true);
		$this->moduleService->method('examPoolIds')->willReturn([]);
		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$this->pools->method('findById')->willReturn($pool);
		$q = new Question();
		$q->setId(11);
		$q->setPoolId(10);
		$q->setActive(1);
		$q->setType('truefalse');
		$q->setStem('S');
		$q->setPayload('{"correct":true}');
		$this->questions->method('findByPool')->willReturn([$q]);
		$this->attempts->method('insert')->willReturnArgument(0);
		$this->snaps->method('insert')->willReturnArgument(0);
		$this->projections->method('insert')->willReturnArgument(0);
	}

	public function testStartWithoutRestartReturnsTheOpenAttemptAndNeverInserts(): void
	{
		// NN-01: a second start (no restart) must reuse the open attempt,
		// never abandon or sample a new one.
		$module = $this->quizModule();
		$this->moduleService->method('requireModule')->willReturn($module);
		$this->moduleService->method('isUnlocked')->willReturn(true);
		$this->attempts->method('findByRequestId')->willReturn(null);
		$open = $this->openAttempt();
		$this->attempts->method('findInProgress')->with('u1', 21)->willReturn($open);
		$this->attempts->expects($this->never())->method('insert');
		$this->projections->expects($this->never())->method('insert');
		$this->events->expects($this->never())->method('insert');

		$this->assertSame($open, $this->s->start('u1', 21, 'req-nn01'));
	}

	public function testRestartOnExamIs409AndNeverAbandons(): void
	{
		$module = new Module();
		$module->setId(21);
		$module->setKind('exam');
		$module->setCourseId(7);
		$module->setRefPoolId(10);
		$module->setPayloadJson('{}');
		$this->moduleService->method('requireModule')->willReturn($module);
		$this->moduleService->method('isUnlocked')->willReturn(true);
		$this->attempts->method('findInProgress')->willReturn($this->openAttempt());
		$this->projections->expects($this->never())->method('abandonIfOpen');
		$this->db->expects($this->never())->method('beginTransaction');

		try {
			$this->s->start('u1', 21, 'req-restart', true);
			$this->fail('exam restart must refuse');
		} catch (DomainException $e) {
			$this->assertSame('restart_not_allowed', $e->getErrorCode());
			$this->assertSame(409, $e->getHttpStatus());
		}
	}

	public function testRestartAbandonsOpenAttemptAndAppendsEvent(): void
	{
		$this->stubStartableQuiz($this->quizModule());
		$this->attempts->method('findInProgress')->willReturn($this->openAttempt());
		$this->events->method('countKindForUserModuleSince')->willReturn(0);
		$this->projections->expects($this->once())->method('abandonIfOpen')->with(7, $this->anything())->willReturn(1);
		$this->events->expects($this->once())->method('insert')
			->with($this->callback(fn ($e) => $e->getKind() === 'abandoned' && $e->getAttemptId() === 7));

		$new = $this->s->start('u1', 21, 'req-restart-1', true);
		$this->assertSame('in_progress', $new->getState());
	}

	public function testFourthRestartIn24hHitsLimitBeforeAbandon(): void
	{
		$this->moduleService->method('requireModule')->willReturn($this->quizModule());
		$this->moduleService->method('isUnlocked')->willReturn(true);
		$this->attempts->method('findInProgress')->willReturn($this->openAttempt());
		$this->events->method('countKindForUserModuleSince')->willReturn(3);
		$this->projections->expects($this->never())->method('abandonIfOpen');

		try {
			$this->s->start('u1', 21, 'req-restart-4', true);
			$this->fail('4th restart must hit the rolling cap');
		} catch (DomainException $e) {
			$this->assertSame('restart_limit', $e->getErrorCode());
			$this->assertSame(429, $e->getHttpStatus());
		}
	}

	public function testRestartWithoutOpenAttemptJustStarts(): void
	{
		$this->stubStartableQuiz($this->quizModule());
		$this->attempts->method('findInProgress')->willReturn(null);
		$this->events->expects($this->never())->method('countKindForUserModuleSince');
		$this->projections->expects($this->never())->method('abandonIfOpen');

		$this->assertSame('in_progress', $this->s->start('u1', 21, 'req-normal', true)->getState());
	}

	public function testRestartCasLoserSkipsEventButStillStarts(): void
	{
		$this->stubStartableQuiz($this->quizModule());
		$this->attempts->method('findInProgress')->willReturn($this->openAttempt());
		$this->events->method('countKindForUserModuleSince')->willReturn(0);
		$this->projections->method('abandonIfOpen')->willReturn(0);
		$this->events->expects($this->never())->method('insert');

		$this->assertSame('in_progress', $this->s->start('u1', 21, 'req-restart-1', true)->getState());
	}

	public function testRespondOnAbandonedAttemptIsClosed(): void
	{
		$a = $this->openAttempt();
		$a->setState('abandoned');
		$a->setSubmittedAt(new \DateTime());
		$this->attempts->method('findById')->willReturn($a);

		try {
			$this->s->respond('u1', 7, 11, true);
			$this->fail('abandoned attempt must be dead');
		} catch (DomainException $e) {
			$this->assertSame('attempt_closed', $e->getErrorCode());
		}
	}

	/**
	 * NN-08: every non-in_progress state is dead for respond(), not only
	 * abandoned.
	 *
	 * @dataProvider closedAttemptStates
	 */
	public function testRespondOnClosedAttemptIsClosed(string $state): void
	{
		$a = $this->openAttempt();
		$a->setState($state);
		$a->setSubmittedAt(new \DateTime());
		$this->attempts->method('findById')->willReturn($a);

		try {
			$this->s->respond('u1', 7, 11, true);
			$this->fail($state . ' attempt must be dead');
		} catch (DomainException $e) {
			$this->assertSame('attempt_closed', $e->getErrorCode());
			$this->assertSame(409, $e->getHttpStatus());
		}
	}

	/** @return array<string,array{string}> */
	public static function closedAttemptStates(): array
	{
		return ['expired' => ['expired'], 'submitted' => ['submitted']];
	}

	public function testSnapshotsCarryAnsweredFlags(): void
	{
		$a = $this->openAttempt();
		$mk = function (int $qid): Attsnap {
			$s = new Attsnap();
			$s->setAttemptId(7);
			$s->setQuestionId($qid);
			$s->setPosition($qid);
			$s->setSnapshotJson(json_encode(['type' => 'single', 'stem' => 'S', 'payload' => ['options' => []]]));
			return $s;
		};
		$this->snaps->method('findByAttempt')->willReturn([$mk(11), $mk(12)]);
		$resp = new Response();
		$resp->setQuestionId(11);
		$this->responses->method('findByAttempt')->willReturn([$resp]);

		$out = $this->s->snapshots($a);
		$this->assertTrue($out[0]['answered']);
		$this->assertFalse($out[1]['answered']);
	}
}
