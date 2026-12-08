<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Objective;
use OCA\LearnCheck\Db\ObjectiveLink;
use OCA\LearnCheck\Db\ObjectiveLinkMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Db\ObjectiveMasteryMapper;
use OCA\LearnCheck\Db\ObjectivePrereqMapper;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\MasteryProjectionService;
use OCP\DB\IResult;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;
use Test\TestCase;

final class MasteryProjectionServiceTest extends TestCase
{
	private ObjectiveMapper $objectives;
	private ObjectiveLinkMapper $links;
	private ObjectivePrereqMapper $prereqs;
	private IDBConnection $db;
	private MasteryProjectionService $service;

	protected function setUp(): void
	{
		$this->objectives = $this->createMock(ObjectiveMapper::class);
		$this->links = $this->createMock(ObjectiveLinkMapper::class);
		$this->prereqs = $this->createMock(ObjectivePrereqMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->service = new MasteryProjectionService(
			$this->objectives,
			$this->links,
			$this->prereqs,
			$this->createMock(ObjectiveMasteryMapper::class),
			$this->createMock(CourseService::class),
			$this->db,
			$this->createMock(ILockingProvider::class),
			$this->createMock(LoggerInterface::class),
		);
		$this->prereqs->method('findByCourse')->willReturn([]);
	}

	private function objective(int $id = 10, int $threshold = 80): Objective
	{
		$objective = new Objective();
		$objective->setId($id);
		$objective->setCourseId(7);
		$objective->setTitle('Objective ' . $id);
		$objective->setLearnerStatement('I can demonstrate objective ' . $id);
		$objective->setPosition($id);
		$objective->setMasteryThreshold($threshold);
		$objective->setActive(1);
		$objective->setRevision(1);
		return $objective;
	}

	private function questionLink(int $objectiveId, int $questionId, int $weight): ObjectiveLink
	{
		$link = new ObjectiveLink();
		$link->setCourseId(7);
		$link->setObjectiveId($objectiveId);
		$link->setTargetType('question');
		$link->setTargetId($questionId);
		$link->setWeight($weight);
		return $link;
	}

	private function result(array $rows): IResult
	{
		$result = $this->createMock(IResult::class);
		$result->method('fetchAll')->willReturn($rows);
		return $result;
	}

	private function response(array $overrides = []): array
	{
		static $nextId = 1;
		return array_merge([
			'response_id' => $nextId++,
			'question_id' => 100,
			'responded_at' => '2026-12-01 00:00:00',
			'auto_correct' => 1,
			'auto_needs_review' => 0,
			'verdict' => null,
			'attempt_row_id' => null,
			'quiz_kind' => null,
			'module_id' => null,
			'module_kind' => null,
			'submitted_at' => null,
		], $overrides);
	}

	/** @param list<array<string,mixed>> $responses */
	private function arrange(array $responses, array $objectives = [], array $links = [], array $questionRows = [], array $moduleRows = []): void
	{
		if ($objectives === []) {
			$objectives = [$this->objective()];
		}
		if ($links === []) {
			$links = [$this->questionLink(10, 100, 1)];
		}
		if ($questionRows === []) {
			$questionRows = [['id' => 100, 'pool_id' => 20]];
		}
		$this->objectives->method('findByCourse')->with(7, false)->willReturn($objectives);
		$this->links->method('findByObjectives')->willReturn($links);
		$this->links->method('findRowsByObjectives')->willReturn(array_map(static fn (ObjectiveLink $link): array => [
			'objective_id' => (int)$link->getObjectiveId(),
			'target_type' => (string)$link->getTargetType(),
			'target_id' => (int)$link->getTargetId(),
			'weight' => (int)$link->getWeight(),
		], $links));
		$this->db->method('executeQuery')->willReturnCallback(function (string $sql) use ($moduleRows, $questionRows, $responses): IResult {
			if (str_contains($sql, 'FROM *PREFIX*lrc_module')) {
				return $this->result($moduleRows);
			}
			if (str_contains($sql, 'FROM *PREFIX*lrc_question q')) {
				return $this->result($questionRows);
			}
			if (str_contains($sql, 'FROM *PREFIX*lrc_response r')) {
				return $this->result($responses);
			}
			self::fail('unexpected projection query: ' . $sql);
		});
	}

	private function projectedRow(array $output, int $objectiveId = 10): array
	{
		foreach ($output['objectives'] as $row) {
			if ((int)$row['objective_id'] === $objectiveId) {
				return $row;
			}
		}
		self::fail('objective missing from projection');
	}

	public function testEvidenceSourceWeightsAreExact(): void
	{
		$asOf = new \DateTimeImmutable('2026-12-01T00:00:00+00:00');
		$this->arrange([
			$this->response(['auto_correct' => 1]),
			$this->response(['auto_correct' => 0, 'module_kind' => 'lesson']),
			$this->response(['auto_correct' => 1, 'module_kind' => 'quiz']),
			$this->response(['auto_correct' => 0, 'quiz_kind' => 'exam', 'submitted_at' => '2026-12-01 00:00:00']),
		]);

		$projection = $this->service->project('learner', 7, $asOf);
		$row = $this->projectedRow($projection['output']);
		self::assertSame(4, $row['evidence_count']);
		self::assertSame(45.8, $row['mastery_score']);
		self::assertSame('needs_review', $row['state']);
		self::assertCount(1, $projection['persist_rows']);
		self::assertEqualsWithDelta(2.2, $projection['persist_rows'][0]->getWeightedCorrect(), 0.000001);
		self::assertEqualsWithDelta(4.8, $projection['persist_rows'][0]->getWeightedTotal(), 0.000001);
	}

	public function testRecencyDecayIsFlooredAtFivePercent(): void
	{
		$asOf = new \DateTimeImmutable('2026-12-01T00:00:00+00:00');
		$this->arrange(
			[$this->response(['responded_at' => '2026-07-04 00:00:00', 'auto_correct' => 1])],
			[$this->objective()],
			[$this->questionLink(10, 100, 3)],
		);

		$projection = $this->service->project('learner', 7, $asOf);
		$row = $this->projectedRow($projection['output']);
		self::assertSame(100.0, $row['mastery_score']);
		self::assertSame('building', $row['state']);
		self::assertSame(0.707, $row['uncertainty']);
		self::assertEqualsWithDelta(0.15, $projection['persist_rows'][0]->getWeightedTotal(), 0.000001, '150 days old evidence keeps the 0.05 floor rather than decaying toward zero');
	}

	public function testWholeDayAgeDoesNotRoundPartialDaysUp(): void
	{
		$asOf = new \DateTimeImmutable('2026-12-03T00:00:00+00:00');
		$this->arrange([
			$this->response(['responded_at' => '2026-12-01 01:00:00', 'auto_correct' => 1]),
		]);

		$projection = $this->service->project('learner', 7, $asOf);
		$expected = 1.0 * pow(0.5, 1 / 30);
		self::assertEqualsWithDelta($expected, $projection['persist_rows'][0]->getWeightedTotal(), 0.000001, '47 hours old is integer age_days=1, not 2');
	}

	public function testSecureTransitionsToDecayingWhenLastEvidenceIsOlderThanThirtyDays(): void
	{
		$asOf = new \DateTimeImmutable('2026-12-31T00:00:00+00:00');
		$responses = [];
		for ($i = 0; $i < 5; $i++) {
			$responses[] = $this->response(['responded_at' => '2026-11-20 00:00:0' . $i, 'auto_correct' => 1]);
		}
		$this->arrange($responses);

		$row = $this->projectedRow($this->service->project('learner', 7, $asOf)['output']);
		self::assertSame(5, $row['evidence_count']);
		self::assertSame(100.0, $row['mastery_score']);
		self::assertSame('decaying', $row['state']);
		self::assertSame('2026-11-20T00:00:04+00:00', $row['last_evidence_at']);
	}

	public function testNeedsReviewPrecedenceWinsEvenWhenThresholdWouldOtherwiseBeSecure(): void
	{
		$asOf = new \DateTimeImmutable('2026-12-01T00:00:00+00:00');
		$responses = [];
		for ($i = 0; $i < 5; $i++) {
			$responses[] = $this->response(['auto_correct' => $i === 0 ? 1 : 0]);
		}
		$this->arrange($responses, [$this->objective(10, 10)]);

		$row = $this->projectedRow($this->service->project('learner', 7, $asOf)['output']);
		self::assertSame(20.0, $row['mastery_score']);
		self::assertSame('needs_review', $row['state'], 'documented precedence evaluates needs_review before secure/decaying');
	}

	public function testIdenticalInputsReplayByteIdentically(): void
	{
		$asOf = new \DateTimeImmutable('2026-12-01T00:00:00+00:00');
		$this->arrange([
			$this->response(['auto_correct' => 1]),
			$this->response(['auto_correct' => 0, 'responded_at' => '2026-11-30 00:00:00']),
		]);

		$first = $this->service->project('learner', 7, $asOf)['output'];
		$second = $this->service->project('learner', 7, $asOf)['output'];
		self::assertSame($first, $second);
	}

	public function testZeroEvidenceHasNullScoreAndIsNotPersisted(): void
	{
		$this->arrange([]);
		$projection = $this->service->project('learner', 7, new \DateTimeImmutable('2026-12-01T00:00:00+00:00'));
		$row = $this->projectedRow($projection['output']);
		self::assertSame('not_started', $row['state']);
		self::assertNull($row['mastery_score']);
		self::assertSame(1.0, $row['uncertainty']);
		self::assertSame([], $projection['persist_rows']);
	}

	public function testPoolLinkMapsEvidenceToObjective(): void
	{
		// target_type='pool' expands through $questionsByPool — a regression in
		// that indexing silently drops all mapped evidence for the objective.
		$poolLink = new ObjectiveLink();
		$poolLink->setCourseId(7);
		$poolLink->setObjectiveId(10);
		$poolLink->setTargetType('pool');
		$poolLink->setTargetId(20);
		$poolLink->setWeight(2);
		$this->arrange(
			[
				$this->response(['question_id' => 100, 'auto_correct' => 1]),
				$this->response(['question_id' => 101, 'auto_correct' => 0]),
			],
			[$this->objective()],
			[$poolLink],
			[['id' => 100, 'pool_id' => 20], ['id' => 101, 'pool_id' => 20]],
		);

		$projection = $this->service->project('learner', 7, new \DateTimeImmutable('2026-12-01T00:00:00+00:00'));
		$row = $this->projectedRow($projection['output']);
		self::assertSame(2, $row['evidence_count']);
		self::assertSame(50.0, $row['mastery_score']);
		self::assertTrue($row['remediation']['practice_available']);
	}

	public function testModuleLinkMapsEvidenceThroughRefPool(): void
	{
		// target_type='module' resolves the module's ref_pool_id, then expands
		// through the same pool index.
		$moduleLink = new ObjectiveLink();
		$moduleLink->setCourseId(7);
		$moduleLink->setObjectiveId(10);
		$moduleLink->setTargetType('module');
		$moduleLink->setTargetId(5);
		$moduleLink->setWeight(1);
		$this->arrange(
			[$this->response(['question_id' => 100, 'auto_correct' => 1])],
			[$this->objective()],
			[$moduleLink],
			[['id' => 100, 'pool_id' => 20]],
			[['id' => 5, 'kind' => 'quiz', 'ref_pool_id' => 20, 'position' => 1]],
		);

		$row = $this->projectedRow($this->service->project('learner', 7, new \DateTimeImmutable('2026-12-01T00:00:00+00:00'))['output']);
		self::assertSame(1, $row['evidence_count']);
		self::assertSame(100.0, $row['mastery_score']);
	}
}
