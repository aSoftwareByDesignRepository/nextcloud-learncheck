<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\Objective;
use OCA\LearnCheck\Db\ObjectiveLinkMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Db\ObjectivePrereq;
use OCA\LearnCheck\Db\ObjectivePrereqMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use Test\TestCase;

final class ObjectiveServiceTest extends TestCase
{
	private ObjectiveMapper $objectives;
	private ObjectiveLinkMapper $links;
	private ObjectivePrereqMapper $prereqs;
	private CourseService $courses;
	private PoolMapper $pools;
	private IDBConnection $db;
	private ILockingProvider $locking;
	private ObjectiveService $service;

	protected function setUp(): void
	{
		$this->objectives = $this->createMock(ObjectiveMapper::class);
		$this->links = $this->createMock(ObjectiveLinkMapper::class);
		$this->prereqs = $this->createMock(ObjectivePrereqMapper::class);
		$this->courses = $this->createMock(CourseService::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->locking = $this->createMock(ILockingProvider::class);
		$this->service = new ObjectiveService(
			$this->objectives,
			$this->links,
			$this->prereqs,
			$this->courses,
			$this->createMock(QuestionMapper::class),
			$this->pools,
			$this->createMock(ModuleMapper::class),
			$this->db,
			$this->locking,
		);
	}

	private function objective(int $id = 9, int $courseId = 7): Objective
	{
		$o = new Objective();
		$o->setId($id);
		$o->setCourseId($courseId);
		$o->setTitle('Objective');
		$o->setLearnerStatement('I can do it.');
		$o->setRevision(4);
		return $o;
	}

	public function testCreateRejectsDuplicateTitleWithStableMachineCode(): void
	{
		$this->objectives->method('findByTitle')->willReturn($this->objective());
		$this->objectives->expects($this->never())->method('insert');
		try {
			$this->service->create('author', 7, ['title' => 'Objective', 'learner_statement' => 'I can do it.']);
			$this->fail('expected validation failure');
		} catch (ValidationException $e) {
			$this->assertSame('objective_title_duplicate', $e->getErrorCode());
		}
	}

	public function testCreateRejectsWhitespaceLearnerStatementBeforeWrite(): void
	{
		$this->objectives->expects($this->never())->method('insert');
		$this->expectException(ValidationException::class);
		$this->service->create('author', 7, ['title' => 'New', 'learner_statement' => "  \n\t "]);
	}

	public function testUpdateStaleRevisionProducesConflict(): void
	{
		$this->objectives->method('findById')->willReturn($this->objective());
		$this->objectives->method('applyCas')->willReturn(false);
		$this->locking->expects($this->once())->method('acquireLock');
		$this->locking->expects($this->once())->method('releaseLock');
		try {
			$this->service->update('author', 9, ['expected_revision' => 3, 'title' => 'Renamed']);
			$this->fail('expected conflict');
		} catch (DomainException $e) {
			$this->assertSame('conflict_stale_objective', $e->getErrorCode());
			$this->assertSame(409, $e->getHttpStatus());
		}
	}

	public function testReplaceLinksRejectsTargetFromAnotherCourseBeforeWrite(): void
	{
		$this->objectives->method('findById')->willReturn($this->objective());
		$pool = new Pool();
		$pool->setId(2);
		$pool->setCourseId(99);
		$this->pools->method('findById')->with(2)->willReturn($pool);
		$this->db->expects($this->never())->method('beginTransaction');
		$this->expectException(ValidationException::class);
		$this->service->replaceLinks('author', 9, [
			'expected_revision' => 4,
			'links' => [['target_type' => 'pool', 'target_id' => 2, 'weight' => 3]],
		]);
	}

	public function testReplaceLinksDeduplicatesLatestWeightInsideOneTransaction(): void
	{
		$this->objectives->method('findById')->willReturn($this->objective());
		$pool = new Pool();
		$pool->setId(2);
		$pool->setCourseId(7);
		$this->pools->method('findById')->with(2)->willReturn($pool);
		$this->objectives->expects($this->once())->method('incrementRevisionCas')->with(9, 4)->willReturn(true);
		$this->links->expects($this->once())->method('deleteByObjective')->with(9);
		$this->links->expects($this->once())->method('insert')->willReturnCallback(static function ($link) {
			\PHPUnit\Framework\Assert::assertSame(5, $link->getWeight());
			return $link;
		});
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->links->method('findByObjective')->willReturn([]);

		$this->service->replaceLinks('author', 9, [
			'expected_revision' => 4,
			'links' => [
				['target_type' => 'pool', 'target_id' => 2, 'weight' => 1],
				['target_type' => 'pool', 'target_id' => 2, 'weight' => 5],
			],
		]);
	}

	public function testPrerequisiteCycleIsRejected(): void
	{
		$objectiveB = $this->objective(10, 7);
		$objectiveA = $this->objective(9, 7);
		$this->objectives->method('findById')->willReturnCallback(static fn (int $id) => $id === 10 ? $objectiveB : $objectiveA);
		$edge = new ObjectivePrereq();
		$edge->setObjectiveId(9);
		$edge->setPrereqObjectiveId(10);
		$this->prereqs->method('findByCourse')->with(7)->willReturn([$edge]);
		$this->db->expects($this->never())->method('beginTransaction');
		try {
			$this->service->replacePrereqs('author', 10, ['expected_revision' => 4, 'prereq_objective_ids' => [9]]);
			$this->fail('expected cycle rejection');
		} catch (DomainException $e) {
			$this->assertSame('objective_prereq_cycle', $e->getErrorCode());
		}
	}

	public function testLearnerCannotReadArchivedObjectiveDirectly(): void
	{
		$objective = $this->objective();
		$objective->setActive(0);
		$course = new Course();
		$course->setId(7);
		$this->objectives->method('findById')->willReturn($objective);
		$this->courses->method('requireVisible')->with('learner', 7)->willReturn($course);
		$this->courses->method('canEdit')->with('learner', $course)->willReturn(false);
		$this->expectException(NotFoundException::class);
		$this->service->getForUser('learner', 9);
	}


}
