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
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use Test\TestCase;

/**
 * §9.4 boundary vectors for the objective mutation surface (VAL-1..VAL-8).
 * Every rejected payload must fail before any write; accepted boundary values
 * must reach the mapper with normalized data.
 */
final class ObjectiveValidationBoundaryTest extends TestCase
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

	private function createPayload(array $overrides = []): array
	{
		return array_merge(['title' => 'Objective', 'learner_statement' => 'I can do it.'], $overrides);
	}

	private function assertCreateRejected(array $data, string $field): void
	{
		$this->objectives->expects($this->never())->method('insert');
		try {
			$this->service->create('author', 7, $data);
			self::fail('expected validation failure');
		} catch (ValidationException $e) {
			self::assertArrayHasKey($field, $e->getFields());
		}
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

	/** @return iterable<string,array{0:mixed}> */
	public static function badTitles(): iterable
	{
		yield 'missing' => [null];
		yield 'empty' => [''];
		yield 'whitespace only' => ["  \n\t "];
		yield 'array' => [['x']];
		yield 'overlong 192' => [str_repeat('a', 192)];
	}

	/**
	 * @dataProvider badTitles
	 */
	public function testTitleBoundaryRejections(mixed $title): void
	{
		$this->assertCreateRejected($this->createPayload(['title' => $title]), 'title');
	}

	public function testTitleAt191CharsIsAccepted(): void
	{
		$title = str_repeat('ö', 191);
		$this->objectives->method('findByTitle')->willReturn(null);
		$this->objectives->expects($this->once())->method('insert')
			->willReturnCallback(static function (Objective $o) use ($title) {
				\PHPUnit\Framework\Assert::assertSame($title, $o->getTitle());
				\PHPUnit\Framework\Assert::assertSame(1, $o->getRevision());
				return $o;
			});
		$out = $this->service->create('author', 7, $this->createPayload(['title' => $title]));
		self::assertSame($title, $out['title']);
	}

	public function testUnicodeAndRtlTitleIsAcceptedVerbatim(): void
	{
		// Leading whitespace is trimmed by the validator; RTL and emoji bytes
		// survive normalization untouched.
		$title = "الأهداف  emoji 🎯";
		$this->objectives->method('findByTitle')->willReturn(null);
		$this->objectives->expects($this->once())->method('insert')->willReturnArgument(0);
		$out = $this->service->create('author', 7, $this->createPayload(['title' => $title]));
		self::assertSame($title, $out['title']);
	}

	/** @return iterable<string,array{0:mixed}> */
	public static function badStatements(): iterable
	{
		yield 'missing' => [null];
		yield 'empty' => [''];
		yield 'overlong 501' => [str_repeat('x', 501)];
	}

	/**
	 * @dataProvider badStatements
	 */
	public function testLearnerStatementBoundaryRejections(mixed $statement): void
	{
		$this->assertCreateRejected($this->createPayload(['learner_statement' => $statement]), 'learner_statement');
	}

	public function testLearnerStatementAt500CharsIsAccepted(): void
	{
		$this->objectives->method('findByTitle')->willReturn(null);
		$this->objectives->expects($this->once())->method('insert')
			->willReturnCallback(static function (Objective $o) {
				\PHPUnit\Framework\Assert::assertSame(500, mb_strlen((string)$o->getLearnerStatement()));
				return $o;
			});
		$this->service->create('author', 7, $this->createPayload(['learner_statement' => str_repeat('ß', 500)]));
	}

	/** @return iterable<string,array{0:mixed}> */
	public static function badThresholds(): iterable
	{
		yield 'zero' => [0];
		yield 'over max' => [101];
		yield 'negative' => [-5];
		yield 'non numeric' => ['high'];
		yield 'float string' => ['3.5'];
	}

	/**
	 * @dataProvider badThresholds
	 */
	public function testMasteryThresholdBoundaryRejections(mixed $value): void
	{
		$this->assertCreateRejected($this->createPayload(['mastery_threshold' => $value]), 'mastery_threshold');
	}

	public function testMasteryThresholdEdgesAccepted(): void
	{
		foreach ([1, 100, '80'] as $value) {
			$this->setUp();
			$this->objectives->method('findByTitle')->willReturn(null);
			$this->objectives->expects($this->once())->method('insert')
				->willReturnCallback(static function (Objective $o) {
					\PHPUnit\Framework\Assert::assertContains($o->getMasteryThreshold(), [1, 80, 100]);
					return $o;
				});
			$this->service->create('author', 7, $this->createPayload(['mastery_threshold' => $value]));
		}
	}

	public function testBlueprintWeightRejectsOutOfRangeAndAcceptsNull(): void
	{
		$this->assertCreateRejected($this->createPayload(['blueprint_weight' => 0]), 'blueprint_weight');

		$this->setUp();
		$this->assertCreateRejected($this->createPayload(['blueprint_weight' => 101]), 'blueprint_weight');

		$this->setUp();
		$this->objectives->method('findByTitle')->willReturn(null);
		$this->objectives->expects($this->once())->method('insert')
			->willReturnCallback(static function (Objective $o) {
				\PHPUnit\Framework\Assert::assertNull($o->getBlueprintWeight());
				return $o;
			});
		$this->service->create('author', 7, $this->createPayload(['blueprint_weight' => null]));
	}

	/** @return iterable<string,array{0:mixed,1:string}> */
	public static function badLinks(): iterable
	{
		yield 'links not array' => ['not-an-array', 'links'];
		yield 'link row not object' => [['not-an-array'], 'links'];
		yield 'unknown target_type' => [[['target_type' => 'assignment', 'target_id' => 1, 'weight' => 1]], 'target_type'];
		yield 'weight zero' => [[['target_type' => 'pool', 'target_id' => 1, 'weight' => 0]], 'weight'];
		yield 'weight above five' => [[['target_type' => 'pool', 'target_id' => 1, 'weight' => 6]], 'weight'];
		yield 'weight non numeric' => [[['target_type' => 'pool', 'target_id' => 1, 'weight' => 'heavy']], 'weight'];
		yield 'target_id zero' => [[['target_type' => 'pool', 'target_id' => 0, 'weight' => 1]], 'target_id'];
	}

	/**
	 * @dataProvider badLinks
	 */
	public function testLinkPayloadBoundaryRejections(mixed $links, string $field): void
	{
		$this->objectives->method('findById')->willReturn($this->objective());
		$this->db->expects($this->never())->method('beginTransaction');
		try {
			$this->service->replaceLinks('author', 9, ['expected_revision' => 4, 'links' => $links]);
			self::fail('expected validation failure');
		} catch (ValidationException $e) {
			self::assertArrayHasKey($field, $e->getFields());
		}
	}

	public function testLinkWeightBoundaryFiveAccepted(): void
	{
		$this->objectives->method('findById')->willReturn($this->objective());
		$pool = new Pool();
		$pool->setId(2);
		$pool->setCourseId(7);
		$this->pools->method('findById')->with(2)->willReturn($pool);
		$this->objectives->method('incrementRevisionCas')->willReturn(true);
		$this->links->method('findByObjective')->willReturn([]);
		$this->links->expects($this->once())->method('insert')
			->willReturnCallback(static function ($link) {
				\PHPUnit\Framework\Assert::assertSame(5, $link->getWeight());
				return $link;
			});
		$this->service->replaceLinks('author', 9, [
			'expected_revision' => 4,
			'links' => [['target_type' => 'pool', 'target_id' => 2, 'weight' => 5]],
		]);
	}

	public function testPrereqSelfReferenceRejectedBeforeWrite(): void
	{
		$this->objectives->method('findById')->willReturn($this->objective());
		$this->db->expects($this->never())->method('beginTransaction');
		try {
			$this->service->replacePrereqs('author', 9, ['expected_revision' => 4, 'prereq_objective_ids' => [9]]);
			self::fail('expected validation failure');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('prereq_objective_ids', $e->getFields());
		}
	}

	public function testPrereqCrossCourseRejectedBeforeWrite(): void
	{
		$foreign = $this->objective(11, 99);
		$own = $this->objective(9, 7);
		$this->objectives->method('findById')->willReturnCallback(
			static fn (int $id) => $id === 11 ? $foreign : $own
		);
		$this->db->expects($this->never())->method('beginTransaction');
		try {
			$this->service->replacePrereqs('author', 9, ['expected_revision' => 4, 'prereq_objective_ids' => [11]]);
			self::fail('expected validation failure');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('prereq_objective_ids', $e->getFields());
		}
	}

	public function testIndirectPrereqCycleIsRejected(): void
	{
		// A requires B, B requires C; adding "C requires A" must close-loop reject.
		$objectiveA = $this->objective(9, 7);
		$objectiveC = $this->objective(12, 7);
		$this->objectives->method('findById')->willReturnCallback(
			static fn (int $id) => $id === 12 ? $objectiveC : $objectiveA
		);
		$ab = new ObjectivePrereq();
		$ab->setObjectiveId(9);
		$ab->setPrereqObjectiveId(10);
		$bc = new ObjectivePrereq();
		$bc->setObjectiveId(10);
		$bc->setPrereqObjectiveId(12);
		$this->prereqs->method('findByCourse')->with(7)->willReturn([$ab, $bc]);
		$this->db->expects($this->never())->method('beginTransaction');
		try {
			$this->service->replacePrereqs('author', 12, ['expected_revision' => 4, 'prereq_objective_ids' => [9]]);
			self::fail('expected cycle rejection');
		} catch (DomainException $e) {
			self::assertSame('objective_prereq_cycle', $e->getErrorCode());
		}
	}

	public function testExpectedRevisionMissingIsRejectedOnUpdate(): void
	{
		$this->objectives->method('findById')->willReturn($this->objective());
		$this->objectives->expects($this->never())->method('applyCas');
		try {
			$this->service->update('author', 9, ['title' => 'Renamed']);
			self::fail('expected validation failure');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('expected_revision', $e->getFields());
		}
	}

	public function testUpdateWithoutMutableFieldIsRejected(): void
	{
		$this->objectives->method('findById')->willReturn($this->objective());
		$this->objectives->expects($this->never())->method('applyCas');
		$this->expectException(ValidationException::class);
		$this->service->update('author', 9, ['expected_revision' => 4]);
	}

	public function testParentSelfReferenceRejectedOnUpdate(): void
	{
		$this->objectives->method('findById')->willReturn($this->objective());
		$this->objectives->expects($this->never())->method('applyCas');
		try {
			$this->service->update('author', 9, ['expected_revision' => 4, 'parent_objective_id' => 9]);
			self::fail('expected validation failure');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('parent_objective_id', $e->getFields());
		}
	}
}
