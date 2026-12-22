<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\CardstateMapper;
use OCA\LearnCheck\Db\Cardtransition;
use OCA\LearnCheck\Db\CardtransitionMapper;
use OCA\LearnCheck\Db\Pref;
use OCA\LearnCheck\Db\PrefMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Event\CardStateChangedEvent;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\FsrsLiteScheduler;
use OCA\LearnCheck\Service\LeitnerScheduler;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\UserClock;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use Test\TestCase;

final class CardStateServiceTest extends TestCase
{
	private CardstateMapper $states;
	private QuestionMapper $questions;
	private PoolMapper $pools;
	private ModuleService $moduleService;
	private AttemptMapper $attempts;
	private IEventDispatcher $events;
	private CardStateService $service;

	protected function setUp(): void
	{
		$this->states = $this->createMock(CardstateMapper::class);
		$this->questions = $this->createMock(QuestionMapper::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->moduleService = $this->createMock(ModuleService::class);
		$this->moduleService->method('examPoolIds')->willReturn([]);
		$this->attempts = $this->createMock(AttemptMapper::class);
		$this->events = $this->createMock(IEventDispatcher::class);
		$clock = $this->createMock(UserClock::class);
		$clock->method('timezoneFor')->willReturn(new \DateTimeZone('UTC'));
		$this->service = new CardStateService(
			$this->states,
			$this->questions,
			$this->pools,
			$this->moduleService,
			new LeitnerScheduler(),
			$clock,
			$this->events,
			$this->createMock(\Psr\Log\LoggerInterface::class),
			null,
			null,
			$this->attempts,
		);
	}

	public function testExistingCardIsReadForUpdateBeforeScheduling(): void
	{
		$state = new Cardstate();
		$state->setUserId('u1');
		$state->setQuestionId(42);
		$state->setBox(4);
		$state->setLapses(0);
		// Third argument = row lock: two writers of one card must serialize
		// instead of both scheduling from the same stale box.
		$this->states->expects($this->once())
			->method('findForUserQuestion')
			->with('u1', 42, true)
			->willReturn($state);
		$this->states->method('save')->willReturnArgument(0);

		$result = $this->service->applyResult('u1', 42, true);
		$this->assertSame(5, $result->getBox());
	}

	public function testOlderOfflineEventDoesNotRewindNewerCardState(): void
	{
		$state = new Cardstate();
		$state->setUserId('u1');
		$state->setQuestionId(42);
		$state->setBox(4);
		$state->setLapses(0);
		$state->setLastEventAt(new \DateTime('2026-01-10 12:00:00'));
		$this->states->method('findForUserQuestion')->willReturn($state);
		$this->states->expects($this->never())->method('save');

		$result = $this->service->applyResult('u1', 42, false, new \DateTimeImmutable('2026-01-09 12:00:00'));
		$this->assertSame(4, $result->getBox());
		$this->assertSame(0, $result->getLapses());
		$this->assertSame('2026-01-10 12:00:00', $result->getLastEventAt()->format('Y-m-d H:i:s'));
	}

	public function testNewerOfflineEventSchedulesRelativeToEventTime(): void
	{
		$this->states->method('findForUserQuestion')->willReturn(null);
		$saved = null;
		$this->states->expects($this->once())
			->method('save')
			->willReturnCallback(function (Cardstate $state) use (&$saved) {
				$saved = $state;
				return $state;
			});

		$dispatched = null;
		$this->events->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (object $event) use (&$dispatched) {
				$dispatched = $event;
			});
		$this->service->applyResult('u1', 42, true, new \DateTimeImmutable('2026-01-01 15:00:00'));
		$this->assertSame(1, $saved->getBox());
		$this->assertInstanceOf(CardStateChangedEvent::class, $dispatched);
		$this->assertSame(0, $dispatched->getPreviousBox());
		$this->assertSame(1, $dispatched->getNewBox());
		$this->assertSame('2026-01-02 00:00:00', $saved->getDueAt()->format('Y-m-d H:i:s'));
		$this->assertSame('2026-01-01 15:00:00', $saved->getLastEventAt()->format('Y-m-d H:i:s'));
	}

	public function testApplySelfGradeCloseUsesDistinctSchedulerOutcomeWithStrictBinaryFact(): void
	{
		$this->states->method('findForUserQuestion')->willReturn(null);
		$saved = null;
		$this->states->expects($this->once())
			->method('save')
			->willReturnCallback(function (Cardstate $state) use (&$saved) {
				$saved = $state;
				return $state;
			});

		$this->service->applySelfGrade('u1', 42, 'close', new \DateTimeImmutable('2026-01-01 15:00:00'));

		$this->assertSame(2, $saved->getBox(), 'close maps to the distinct Leitner box-2 outcome');
		$this->assertSame(1, $saved->getLapses(), 'close remains incorrect in the strict binary correctness fact');
		$this->assertSame('2026-01-04 00:00:00', $saved->getDueAt()->format('Y-m-d H:i:s'));
	}

	public function testApplySelfGradeRejectsUnknownGradeBeforePersistence(): void
	{
		$this->states->expects($this->never())->method('save');
		$this->expectException(\InvalidArgumentException::class);
		$this->service->applySelfGrade('u1', 42, 'almost', new \DateTimeImmutable('2026-01-01 15:00:00'));
	}

	public function testExistingCardEventCarriesPreMutationBox(): void
	{
		$state = new Cardstate();
		$state->setUserId('u1');
		$state->setQuestionId(42);
		$state->setBox(4);
		$state->setLapses(0);
		$this->states->method('findForUserQuestion')->willReturn($state);
		$this->states->method('save')->willReturnArgument(0);
		$dispatched = null;
		$this->events->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (object $event) use (&$dispatched) {
				$dispatched = $event;
			});

		$this->service->applyResult('u1', 42, true, new \DateTimeImmutable('2026-01-01 15:00:00'));

		$this->assertInstanceOf(CardStateChangedEvent::class, $dispatched);
		$this->assertSame(4, $dispatched->getPreviousBox());
		$this->assertSame(5, $dispatched->getNewBox());
	}

	public function testEngineSwitchIsRecordedPerTransitionWithoutRewritingHistory(): void
	{
		$stored = null;
		$this->states->method('findForUserQuestion')->willReturnCallback(static function () use (&$stored): ?Cardstate {
			return $stored;
		});
		$this->states->method('save')->willReturnCallback(static function (Cardstate $state) use (&$stored): Cardstate {
			if ($state->getId() === null) {
				$state->setId(77);
			}
			$stored = $state;
			return $state;
		});

		$leitner = new Pref();
		$leitner->setValue('leitner');
		$fsrs = new Pref();
		$fsrs->setValue('fsrs');
		$prefs = $this->createMock(PrefMapper::class);
		$prefs->method('findForUserKey')->willReturnOnConsecutiveCalls($leitner, $fsrs);

		$logged = [];
		$transitions = $this->createMock(CardtransitionMapper::class);
		$transitions->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(static function (Cardtransition $row) use (&$logged): Cardtransition {
				$logged[] = $row;
				return $row;
			});
		$db = $this->createMock(IDBConnection::class);
		$inTx = false;
		$db->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
			return $inTx;
		});
		$db->expects($this->exactly(2))->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): void {
			$inTx = true;
		});
		$db->expects($this->exactly(2))->method('commit')->willReturnCallback(static function () use (&$inTx): void {
			$inTx = false;
		});

		$clock = $this->createMock(UserClock::class);
		$clock->method('timezoneFor')->willReturn(new \DateTimeZone('UTC'));
		$service = new CardStateService(
			$this->states,
			$this->questions,
			$this->pools,
			$this->moduleService,
			new LeitnerScheduler(),
			$clock,
			$this->events,
			$this->createMock(\Psr\Log\LoggerInterface::class),
			new FsrsLiteScheduler(),
			$prefs,
			$this->attempts,
			$db,
			$transitions,
		);

		$service->applyResult('u1', 42, true, new \DateTimeImmutable('2026-01-01 15:00:00'));
		$service->applyResult('u1', 42, true, new \DateTimeImmutable('2026-01-10 15:00:00'));

		$this->assertCount(2, $logged);
		$this->assertSame(['leitner', 'fsrs'], array_map(static fn (Cardtransition $row): string => $row->getEngine(), $logged));
		$this->assertSame([1, 1], array_map(static fn (Cardtransition $row): int => (int)$row->getCorrect(), $logged));
		$this->assertSame('2026-01-01 15:00:00', $logged[0]->getOccurredAt()->format('Y-m-d H:i:s'));
		$this->assertSame('2026-01-10 15:00:00', $logged[1]->getOccurredAt()->format('Y-m-d H:i:s'));
		$this->assertSame('fsrs', $stored->getEngine(), 'current projection follows the learner preference while old rows keep their engine');
	}

	public function testTransitionInsertAndCardProjectionAreAtomic(): void
	{
		$this->states->method('findForUserQuestion')->willReturn(null);
		$this->states->method('save')->willReturnArgument(0);
		$transitions = $this->createMock(CardtransitionMapper::class);
		$transitions->expects($this->once())
			->method('insert')
			->willThrowException(new \RuntimeException('transition write failed'));
		$db = $this->createMock(IDBConnection::class);
		$inTx = false;
		$db->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
			return $inTx;
		});
		$db->expects($this->once())->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): void {
			$inTx = true;
		});
		$db->expects($this->never())->method('commit');
		$db->expects($this->once())->method('rollBack')->willReturnCallback(static function () use (&$inTx): void {
			$inTx = false;
		});

		$clock = $this->createMock(UserClock::class);
		$clock->method('timezoneFor')->willReturn(new \DateTimeZone('UTC'));
		$service = new CardStateService(
			$this->states,
			$this->questions,
			$this->pools,
			$this->moduleService,
			new LeitnerScheduler(),
			$clock,
			$this->events,
			$this->createMock(\Psr\Log\LoggerInterface::class),
			null,
			null,
			$this->attempts,
			$db,
			$transitions,
		);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('transition write failed');
		$service->applyResult('u1', 42, true, new \DateTimeImmutable('2026-01-01 15:00:00'));
	}

	public function testDueQueueCutoffStopsBeforeTomorrowLocalMidnight(): void
	{
		// Regression: findDue() compares with `lte`. If the service passes
		// tomorrow 00:00:00, a card correctly scheduled for tomorrow is due
		// immediately again and spaced repetition collapses.
		$captured = null;
		$this->states->expects($this->once())
			->method('findDue')
			->willReturnCallback(function (string $uid, string $boundary, ?int $courseId, int $limit) use (&$captured) {
				$captured = [$uid, $boundary, $courseId, $limit];
				return [];
			});

		$this->service->dueQueue('u1', 9, 20);

		$expectedDate = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
		$this->assertSame(['u1', $expectedDate . ' 23:59:59', 9, 20], $captured);
	}

	/** @param array<int,int> $boxesByQuestion active question id → card box */
	private function seedReadinessCourse(int $questionCount, array $boxesByQuestion): void
	{
		$pool = new Pool();
		$pool->setId(1);
		$questions = [];
		$states = [];
		for ($id = 1; $id <= $questionCount; $id++) {
			$q = new Question();
			$q->setId($id);
			$q->setPoolId(1);
			$q->setActive(1);
			$questions[] = $q;
			if (array_key_exists($id, $boxesByQuestion)) {
				$s = new Cardstate();
				$s->setUserId('u1');
				$s->setQuestionId($id);
				$s->setBox($boxesByQuestion[$id]);
				$states[] = $s;
			}
		}
		$this->pools->method('findByCourse')->with(7)->willReturn([$pool]);
		$this->questions->method('findByPool')->with(1)->willReturn($questions);
		$this->states->method('findForUser')->with('u1')->willReturn($states);
	}

	private function examAttempt(?float $score, string $kind = 'exam'): Attempt
	{
		$a = new Attempt();
		$a->setQuizKind($kind);
		$a->setScore($score);
		return $a;
	}

	public function testReadinessUsesContractWeightsAndMeanOfNewestThreeExams(): void
	{
		// All 50 cards seen: 25 in box 3 and 25 in box 2 → mastery .5,
		// coverage 1.0. Newest three exams (100+60+80)/3 = .8; the older
		// zero must be outside the window. Contract score:
		// 0.5*.5 + 0.4*.8 + 0.1*1 = .67 → 67%.
		$boxes = array_fill_keys(range(1, 25), 3) + array_fill_keys(range(26, 50), 2);
		$this->seedReadinessCourse(50, $boxes);
		$this->attempts->method('findForUserCourse')->with('u1', 7)->willReturn([
			$this->examAttempt(100.0),
			$this->examAttempt(60.0),
			$this->examAttempt(80.0),
			$this->examAttempt(0.0),
		]);

		$r = $this->service->readiness('u1', 7);

		$this->assertSame(67, $r['score']);
		$this->assertSame('building', $r['band']);
		$this->assertSame(50, $r['seen']);
		$this->assertSame(50, $r['total']);
		$this->assertSame(0.5, $r['components']['mastery']);
		$this->assertSame(1.0, $r['components']['coverage']);
		$this->assertSame(0.8, $r['components']['exam']);
	}

	public function testReadinessStaysHiddenBelowFiftySeenCards(): void
	{
		// 49/50 is one below the evidence floor. Returning a number here
		// violates US-090 AC-2 even if mastery and exam evidence look strong.
		$this->seedReadinessCourse(50, array_fill_keys(range(1, 49), 5));
		$this->attempts->method('findForUserCourse')->willReturn([$this->examAttempt(100.0)]);

		$r = $this->service->readiness('u1', 7);

		$this->assertNull($r['score']);
		$this->assertSame('insufficient_data', $r['state']);
		$this->assertSame(49, $r['seen']);
	}

	public function testReadinessStaysHiddenWithoutExamEvidence(): void
	{
		$this->seedReadinessCourse(50, array_fill_keys(range(1, 50), 5));
		$this->attempts->method('findForUserCourse')->willReturn([
			$this->examAttempt(100.0, 'practice'), // wrong kind — never exam evidence
			$this->examAttempt(null), // unfinished/unscored exam — no score component
		]);

		$r = $this->service->readiness('u1', 7);

		$this->assertNull($r['score']);
		$this->assertSame('insufficient_data', $r['band']);
		$this->assertNull($r['components']['exam']);
	}

	public function testReadinessExcludesExamPoolsFromCardMasteryAndCoverage(): void
	{
		$practicePool = new Pool();
		$practicePool->setId(1);
		$examPool = new Pool();
		$examPool->setId(2);
		$practiceQuestions = [];
		$states = [];
		for ($id = 1; $id <= 50; $id++) {
			$q = new Question();
			$q->setId($id);
			$q->setPoolId(1);
			$q->setActive(1);
			$practiceQuestions[] = $q;
			$s = new Cardstate();
			$s->setUserId('u1');
			$s->setQuestionId($id);
			$s->setBox(5);
			$states[] = $s;
		}
		$examQuestion = new Question();
		$examQuestion->setId(99);
		$examQuestion->setPoolId(2);
		$examQuestion->setActive(1);
		$this->pools->method('findByCourse')->with(7)->willReturn([$practicePool, $examPool]);
		$this->questions->method('findByPool')->willReturnCallback(static fn(int $poolId): array => $poolId === 1 ? $practiceQuestions : [$examQuestion]);
		$this->states->method('findForUser')->with('u1')->willReturn($states);
		$this->moduleService = $this->createMock(ModuleService::class);
		$this->moduleService->method('examPoolIds')->with(7)->willReturn([2]);
		$clock = $this->createMock(UserClock::class);
		$clock->method('timezoneFor')->willReturn(new \DateTimeZone('UTC'));
		$service = new CardStateService($this->states, $this->questions, $this->pools, $this->moduleService, new LeitnerScheduler(), $clock, $this->events, $this->createMock(\Psr\Log\LoggerInterface::class), null, null, $this->attempts);
		$this->attempts->method('findForUserCourse')->willReturn([$this->examAttempt(100.0)]);

		$r = $service->readiness('u1', 7);

		$this->assertSame(50, $r['total']);
		$this->assertSame(50, $r['seen']);
		$this->assertSame(1.0, $r['components']['coverage']);
		$this->assertSame(100, $r['score']);
	}

	public function testReadinessDoesNotFailOpenWhenAttemptMapperIsAbsent(): void
	{
		$this->seedReadinessCourse(50, array_fill_keys(range(1, 50), 5));
		$clock = $this->createMock(UserClock::class);
		$clock->method('timezoneFor')->willReturn(new \DateTimeZone('UTC'));
		$service = new CardStateService(
			$this->states,
			$this->questions,
			$this->pools,
			$this->moduleService,
			new LeitnerScheduler(),
			$clock,
			$this->events,
			$this->createMock(\Psr\Log\LoggerInterface::class),
		);

		$r = $service->readiness('u1', 7);

		$this->assertNull($r['score']);
		$this->assertSame('insufficient_data', $r['state']);
	}
}
