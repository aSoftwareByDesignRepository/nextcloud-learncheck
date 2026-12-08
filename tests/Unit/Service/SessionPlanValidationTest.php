<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\Objective;
use OCA\LearnCheck\Db\ObjectivePrereqMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\MasteryProjectionService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\SessionPlanService;
use OCA\LearnCheck\Service\UserClock;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * §9.4 boundary vectors for session-plan parameters (VAL-9..VAL-13):
 * size/mode enums, cross-course and exam-pool scoped filters, and
 * non-positive optional ids — all rejected before any planning read.
 */
final class SessionPlanValidationTest extends TestCase
{
	private CourseService $courses;
	private ModuleService $moduleService;
	private PoolMapper $pools;
	private IDBConnection $db;
	private SessionPlanService $service;

	protected function setUp(): void
	{
		$this->courses = $this->createMock(CourseService::class);
		$this->moduleService = $this->createMock(ModuleService::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		$mastery = $this->createMock(MasteryProjectionService::class);
		$mastery->method('courseStructure')->willReturn($this->emptyCourseStructure());
		$mastery->method('project')->willReturn(['output' => ['objectives' => []]]);
		$this->service = new SessionPlanService(
			$this->courses,
			$this->moduleService,
			$this->pools,
			$this->createMock(ObjectivePrereqMapper::class),
			$mastery,
			$this->createMock(UserClock::class),
			$this->db,
		);
		$course = new Course();
		$course->setId(7);
		$this->courses->method('requireVisible')->willReturn($course);
		$this->moduleService->method('examPoolIds')->willReturn([21]);
	}

	/** @param list<Objective> $objectives */
	private function emptyCourseStructure(array $objectives = []): array
	{
		return [
			'objectives' => $objectives,
			'objectiveIds' => array_map(static fn (Objective $o): int => (int)$o->getId(), $objectives),
			'activeQuestions' => [],
			'questionWeights' => [],
			'lessonLinks' => [],
			'mappedQuestionIds' => [],
		];
	}

		private function assertRejected(callable $fn, string $field): void
	{
		try {
			$fn();
			self::fail('expected validation failure');
		} catch (ValidationException $e) {
			self::assertArrayHasKey($field, $e->getFields());
		}
	}

	/** @return iterable<string,array{0:int}> */
	public static function badSizes(): iterable
	{
		yield 'zero' => [0];
		yield 'negative' => [-3];
		yield 'above 100' => [101];
	}

	/**
	 * @dataProvider badSizes
	 */
	public function testSessionSizeOutOfRangeRejected(int $size): void
	{
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(
			fn () => $this->service->planForUser('u1', 7, $size),
			'size'
		);
	}

	public function testSessionModeEnumRejected(): void
	{
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(
			fn () => $this->service->planForUser('u1', 7, 10, 'speedrun'),
			'mode'
		);
	}

	/** @return iterable<string,array{0:callable,1:string}> */
	public static function badScopedIds(): iterable
	{
		yield 'module_id zero' => [fn (SessionPlanService $s) => $s->planForUser('u1', 7, 10, 'normal', 0), 'module_id'];
		yield 'module_id negative' => [fn (SessionPlanService $s) => $s->planForUser('u1', 7, 10, 'normal', -2), 'module_id'];
		yield 'pool_id zero' => [fn (SessionPlanService $s) => $s->planForUser('u1', 7, 10, 'normal', null, 0), 'pool_id'];
		yield 'objective_id negative' => [fn (SessionPlanService $s) => $s->planForUser('u1', 7, 10, 'normal', null, null, -4), 'objective_id'];
	}

	/**
	 * @dataProvider badScopedIds
	 */
	public function testNonPositiveScopedIdsRejected(callable $call, string $field): void
	{
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(fn () => $call($this->service), $field);
	}

	private function module(int $id, int $courseId, string $kind, ?int $poolId): Module
	{
		$m = new Module();
		$m->setId($id);
		$m->setCourseId($courseId);
		$m->setKind($kind);
		$m->setRefPoolId($poolId);
		return $m;
	}

	public function testModuleFromAnotherCourseRejected(): void
	{
		$this->moduleService->method('requireModule')->willReturn($this->module(50, 99, 'quiz', 20));
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(
			fn () => $this->service->planForUser('u1', 7, 10, 'normal', 50),
			'module_id'
		);
	}

	public function testNonQuizModuleRejected(): void
	{
		$this->moduleService->method('requireModule')->willReturn($this->module(50, 7, 'lesson', null));
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(
			fn () => $this->service->planForUser('u1', 7, 10, 'normal', 50),
			'module_id'
		);
	}

	public function testExamBackedModuleRejected(): void
	{
		$this->moduleService->method('requireModule')->willReturn($this->module(50, 7, 'quiz', 21));
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(
			fn () => $this->service->planForUser('u1', 7, 10, 'normal', 50),
			'module_id'
		);
	}

	public function testPoolFromAnotherCourseRejected(): void
	{
		$pool = new Pool();
		$pool->setId(20);
		$pool->setCourseId(99);
		$this->pools->method('findById')->willReturn($pool);
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(
			fn () => $this->service->planForUser('u1', 7, 10, 'normal', null, 20),
			'pool_id'
		);
	}

	public function testExamPoolRejectedAsPracticeScope(): void
	{
		$pool = new Pool();
		$pool->setId(21);
		$pool->setCourseId(7);
		$this->pools->method('findById')->willReturn($pool);
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(
			fn () => $this->service->planForUser('u1', 7, 10, 'normal', null, 21),
			'pool_id'
		);
	}

	public function testMissingPoolRejected(): void
	{
		$this->pools->method('findById')->willReturn(null);
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(
			fn () => $this->service->planForUser('u1', 7, 10, 'normal', null, 20),
			'pool_id'
		);
	}

	public function testObjectiveFromAnotherCourseRejected(): void
	{
		// objective_id not present in this course's objective set → reject.
		$other = new Objective();
		$other->setId(42);
		$other->setCourseId(99);
		$mastery = $this->createMock(MasteryProjectionService::class);
		$mastery->method('courseStructure')->willReturn($this->emptyCourseStructure([$other]));
		$this->db->expects($this->never())->method('executeQuery');
		$this->assertRejected(
			fn () => (new SessionPlanService(
				$this->courses,
				$this->moduleService,
				$this->pools,
				$this->createMock(ObjectivePrereqMapper::class),
				$mastery,
				$this->createMock(UserClock::class),
				$this->db,
			))->planForUser('u1', 7, 10, 'normal', null, null, 43),
			'objective_id'
		);
	}

	public function testIncludePrereqsBooleanIsAccepted(): void
	{
		// include_prereqs=false is the default; true only widens the objective
		// filter — both must reach the planner without a validation failure.
		$result = $this->createMock(\OCP\DB\IResult::class);
		$result->method('fetchAll')->willReturn([]);
		$this->db->method('executeQuery')->willReturn($result);
		$mastery = $this->createMock(MasteryProjectionService::class);
		$mastery->method('courseStructure')->willReturn($this->emptyCourseStructure());
		$mastery->method('project')->willReturn(['output' => ['objectives' => []]]);
		$this->service = new SessionPlanService(
			$this->courses,
			$this->moduleService,
			$this->pools,
			$this->createMock(ObjectivePrereqMapper::class),
			$mastery,
			$this->createMock(UserClock::class),
			$this->db,
		);
		foreach ([false, true] as $flag) {
			$plan = $this->service->planForUser('u1', 7, 10, 'normal', null, null, null, $flag);
			self::assertSame([], $plan['items']);
			self::assertTrue($plan['partial']);
		}
	}
}
