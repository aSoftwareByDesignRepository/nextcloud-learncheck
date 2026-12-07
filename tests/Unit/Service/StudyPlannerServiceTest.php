<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\CardstateMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\Studyplan;
use OCA\LearnCheck\Db\StudyplanMapper;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\LeitnerScheduler;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\StudyPlannerService;
use OCA\LearnCheck\Service\UserClock;
use OCP\IConfig;
use Test\TestCase;

final class StudyPlannerServiceTest extends TestCase
{
	private const COURSE = 7;

	private StudyplanMapper $plans;
	private PoolMapper $pools;
	private QuestionMapper $questions;
	private ModuleService $moduleService;
	private CardstateMapper $cardstates;
	private CardStateService $cards;
	private StudyPlannerService $s;
	/** @var list<int> */
	private array $examPoolIds = [];
	/** @var list<Cardstate> */
	private array $states = [];
	/** @var array<string,mixed> */
	private array $readiness = ['score' => 40, 'band' => 'insufficient_data'];

	protected function setUp(): void
	{
		$this->plans = $this->createMock(StudyplanMapper::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->questions = $this->createMock(QuestionMapper::class);
		$this->moduleService = $this->createMock(ModuleService::class);
		$this->moduleService->method('examPoolIds')->willReturnCallback(fn (): array => $this->examPoolIds);
		$this->cardstates = $this->createMock(CardstateMapper::class);
		$this->cardstates->method('findForUser')->willReturnCallback(fn (): array => $this->states);
		$this->cards = $this->createMock(CardStateService::class);
		$this->cards->method('readiness')->willReturnCallback(fn (): array => $this->readiness);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('UTC');
		$this->s = new StudyPlannerService(
			$this->plans,
			$this->pools,
			$this->questions,
			$this->moduleService,
			$this->cardstates,
			$this->cards,
			new UserClock($config),
		);
	}

	private function question(int $id, int $active = 1): Question
	{
		$q = new Question();
		$q->setId($id);
		$q->setPoolId(1);
		$q->setActive($active);
		return $q;
	}

	private function state(int $qid, int $box): Cardstate
	{
		$state = new Cardstate();
		$state->setQuestionId($qid);
		$state->setBox($box);
		return $state;
	}

	/** @param list<Question> $questions */
	private function seedPool(array $questions): void
	{
		$pool = new Pool();
		$pool->setId(1);
		$this->pools->method('findByCourse')->with(self::COURSE)->willReturn([$pool]);
		$this->questions->method('findByPool')->with(1)->willReturn($questions);
	}

	private function plan(string $uid, string $targetDate): Studyplan
	{
		$plan = new Studyplan();
		$plan->setUserId($uid);
		$plan->setCourseId(self::COURSE);
		$plan->setTargetDate($targetDate);
		$plan->setActive(1);
		return $plan;
	}

	private function datePlus(string $modify): string
	{
		return (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify($modify)->format('Y-m-d');
	}

	public function testProjectionIsNullForMissingOrInactivePlan(): void
	{
		$this->assertNull($this->s->projection(null, 'u1'));
		$plan = $this->plan('u1', $this->datePlus('+10 days'));
		$plan->setActive(0);
		$this->assertNull($this->s->projection($plan, 'u1'));
	}

	public function testTargetDateTodayUsesOneDayDenominator(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 7)));
		$plan = $this->plan('u1', $this->datePlus('+0 days'));
		$this->assertSame(7, $this->s->applyComputedTarget($plan));
	}

	public function testComputedTargetIsUnmasteredCeilPerRemainingDay(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 21)));
		$plan = $this->plan('u1', $this->datePlus('+10 days'));
		$this->assertSame(3, $this->s->applyComputedTarget($plan));
		$this->assertSame(3, $plan->getDailyTarget());
	}

	public function testComputedTargetIgnoresInactiveAndExamPoolQuestions(): void
	{
		$this->seedPool([$this->question(1), $this->question(2, 0)]);
		$this->examPoolIds = [1];
		$plan = $this->plan('u1', $this->datePlus('+5 days'));
		$this->assertSame(0, $this->s->applyComputedTarget($plan));
	}

	public function testBoxFiveQuestionsAreMastered(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 10)));
		$this->states = array_map(
			fn (int $id) => $this->state($id, LeitnerScheduler::MAX_BOX),
			range(1, 5)
		);
		$plan = $this->plan('u1', $this->datePlus('+5 days'));
		$this->assertSame(1, $this->s->applyComputedTarget($plan));
	}

	public function testRecomputePersistsOnlyWhenTargetDrifted(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 10)));
		$plan = $this->plan('u1', $this->datePlus('+10 days'));
		$plan->setDailyTarget(2);
		$this->plans->expects($this->once())->method('update')->with($this->identicalTo($plan))->willReturnArgument(0);
		$this->assertSame(1, $this->s->recomputePlan($plan)->getDailyTarget());
	}

	public function testProjectionOnTrackWithNoDueBacklog(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 10)));
		$this->cards->method('dueQueue')->willReturn([]);
		$out = $this->s->projection($this->plan('u1', $this->datePlus('+30 days')), 'u1');
		$this->assertSame(1, $out['daily_target']);
		$this->assertSame(10, $out['unmastered_questions']);
		$this->assertSame(10, $out['total_questions']);
		$this->assertSame(0, $out['remaining_due']);
		$this->assertSame('on_track', $out['band']);
		$this->assertTrue($out['on_track']);
		$this->assertFalse($out['plan_complete_early']);
	}

	public function testProjectionAtRiskInsideFinalWeekWithMostlyUnmasteredCourse(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 10)));
		$this->states = array_map(
			fn (int $id) => $this->state($id, LeitnerScheduler::MAX_BOX),
			range(1, 4)
		);
		$this->cards->method('dueQueue')->willReturn([]);
		$out = $this->s->projection($this->plan('u1', $this->datePlus('+5 days')), 'u1');
		$this->assertSame('at_risk', $out['band']);
		$this->assertFalse($out['on_track']);
	}

	public function testProjectionBehindWhenMissedWorkExceedsOneAndHalfDailyTargets(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 10)));
		$this->cards->method('dueQueue')->willReturn([
			$this->state(1, 1),
			$this->state(2, 1),
			$this->state(3, 1),
		]);
		$out = $this->s->projection($this->plan('u1', $this->datePlus('+30 days')), 'u1');
		$this->assertSame(1, $out['daily_target']);
		$this->assertSame(3, $out['remaining_due']);
		$this->assertSame(3, $out['target_missed']);
		$this->assertSame('behind', $out['band']);
		$this->assertFalse($out['on_track']);
	}

	public function testProjectionReadyWhenCourseMastered(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 3)));
		$this->states = array_map(
			fn (int $id) => $this->state($id, LeitnerScheduler::MAX_BOX),
			range(1, 3)
		);
		$this->cards->method('dueQueue')->willReturn([]);
		$this->readiness = ['score' => 100, 'band' => 'ready'];
		$out = $this->s->projection($this->plan('u1', $this->datePlus('+30 days')), 'u1');
		$this->assertSame(0, $out['daily_target']);
		$this->assertSame('ready', $out['band']);
		$this->assertTrue($out['on_track']);
		$this->assertTrue($out['plan_complete_early']);
		$this->assertSame(100, $out['readiness']['score']);
	}

	public function testProjectionWithoutUidKeepsDurableTargetAndNullVolatileFields(): void
	{
		$plan = $this->plan('u1', $this->datePlus('+30 days'));
		$plan->setDailyTarget(8);
		$this->cards->expects($this->never())->method('dueQueue');
		$out = $this->s->projection($plan, null);
		$this->assertSame(8, $out['daily_target']);
		$this->assertNull($out['band']);
		$this->assertNull($out['readiness']);
	}

	public function testRecomputeAllActiveBatchesAndReportsUpdates(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 10)));
		$plan = $this->plan('u1', $this->datePlus('+10 days'));
		$plan->setId(7);
		$plan->setDailyTarget(2);
		$this->plans->expects($this->once())->method('findActive')->with(25, 0)->willReturn([$plan]);
		$this->plans->method('update')->willReturnArgument(0);
		$this->assertSame(['seen' => 1, 'updated' => 1], $this->s->recomputeAllActive(25));
	}

	public function testRecomputeAllActiveContinuesPastFullBatch(): void
	{
		$this->seedPool(array_map(fn (int $id) => $this->question($id), range(1, 10)));
		$first = $this->plan('u1', $this->datePlus('+10 days'));
		$first->setId(1);
		$first->setDailyTarget(2);
		$second = $this->plan('u1', $this->datePlus('+10 days'));
		$second->setId(2);
		$second->setDailyTarget(2);
		$this->plans->expects($this->exactly(3))->method('findActive')
			->withConsecutive([1, 0], [1, 1], [1, 2])
			->willReturnOnConsecutiveCalls([$first], [$second], []);
		$this->plans->method('update')->willReturnArgument(0);
		$this->assertSame(['seen' => 2, 'updated' => 2], $this->s->recomputeAllActive(1));
	}
}
