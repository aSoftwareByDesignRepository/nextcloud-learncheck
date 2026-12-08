<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Db\Cardtransition;
use OCA\LearnCheck\Db\CardtransitionMapper;
use OCA\LearnCheck\Service\ErasureService;
use OCA\LearnCheck\Service\FsrsLiteScheduler;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Real-database contract for append-only scheduler transition facts (§10.9g L1).
 */
final class CardtransitionMapperIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private CardtransitionMapper $transitions;
	private string $uid;

	protected function setUp(): void
	{
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->transitions = \OCP\Server::get(CardtransitionMapper::class);
		$this->uid = 'lrct' . bin2hex(random_bytes(4));
		if (!$this->db->tableExists('lrc_cardtrans')) {
			self::markTestSkipped('lrc_cardtrans not present; run app upgrade first.');
		}
	}

	protected function tearDown(): void
	{
		if ($this->db->tableExists('lrc_cardtrans')) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('lrc_cardtrans')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($this->uid)))->executeStatement();
		}
		parent::tearDown();
	}

	private function row(int $questionId, string $engine, int $correct, string $occurredAt): Cardtransition
	{
		$row = new Cardtransition();
		$row->setUserId($this->uid);
		$row->setQuestionId($questionId);
		$row->setEngine($engine);
		$row->setCorrect($correct);
		$row->setBox($correct === 1 ? 2 : 1);
		$row->setDueAt(new \DateTime('2026-01-03 00:00:00'));
		$row->setLapses($correct === 1 ? 0 : 1);
		$row->setStability(1.25);
		$row->setDifficulty(5.5);
		$row->setReps(1);
		$row->setOccurredAt(new \DateTime($occurredAt));
		return $row;
	}

	public function testInsertPersistsTypedSchedulerFactsAndCreatedAt(): void
	{
		$first = $this->transitions->insert($this->row(990010001, 'leitner', 1, '2026-01-01 10:00:00'));
		$second = $this->transitions->insert($this->row(990010001, 'fsrs', 0, '2026-01-02 10:00:00'));

		self::assertNotNull($first->getId());
		self::assertNotNull($first->getCreatedAt(), 'LrcMapper must stamp the NOT NULL created_at column');
		$rows = $this->transitions->findForUserQuestion($this->uid, 990010001);
		self::assertCount(2, $rows);
		self::assertSame(['leitner', 'fsrs'], array_map(static fn (Cardtransition $r): string => $r->getEngine(), $rows));
		self::assertSame([1, 0], array_map(static fn (Cardtransition $r): int => (int)$r->getCorrect(), $rows));
		self::assertSame(5.5, (float)$rows[0]->getDifficulty());
		self::assertNotSame($first->getId(), $second->getId());
	}


	public function testRealTransitionHistoryProducesDeterministicFourParameterFit(): void
	{
		// Same deterministic shape as the unit proof, replayed through the real
		// DB mapper so datetime/integer decoding cannot silently change the fit.
		$patterns = [
			990020042 => [[1.0, true], [2.0, true], [1.0, true], [8.0, false], [1.0, true], [2.0, true], [10.0, false], [1.0, true]],
			990020043 => [[1.0, false], [0.2, true], [1.0, false], [0.2, true], [2.0, false], [0.2, true], [4.0, false], [0.5, true]],
			990020044 => [[1.0, true], [3.0, true], [5.0, false], [1.0, true], [2.0, true], [7.0, false], [1.0, true], [2.0, true]],
		];
		foreach ($patterns as $questionId => $events) {
			$at = new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC'));
			foreach ($events as [$gapDays, $correct]) {
				$at = $at->modify('+' . (int)round($gapDays * 24 * 60) . ' minutes');
				$row = $this->row((int)$questionId, 'fsrs', $correct ? 1 : 0, $at->format('Y-m-d H:i:s'));
				$this->transitions->insert($row);
			}
		}

		$scheduler = new FsrsLiteScheduler($this->transitions);
		$params = $scheduler->fittedParametersForUser($this->uid);
		self::assertNotNull($params);
		self::assertSame(['intercept', 'interval_decay', 'success_evidence', 'lapse_penalty'], array_keys($params));
		self::assertEqualsWithDelta(1.421223, $params['intercept'], 0.000001);
		self::assertEqualsWithDelta(-1.850007, $params['interval_decay'], 0.000001);
		self::assertEqualsWithDelta(0.991662, $params['success_evidence'], 0.000001);
		self::assertEqualsWithDelta(-0.048142, $params['lapse_penalty'], 0.000001);
		self::assertSame($params, $scheduler->fittedParametersForUser($this->uid));
	}

	public function testMapperIsAppendOnlyForUpdateAndDelete(): void
	{
		$row = $this->transitions->insert($this->row(990010002, 'fsrs', 1, '2026-01-01 10:00:00'));
		foreach (['update', 'delete'] as $method) {
			try {
				$this->transitions->{$method}($row);
				self::fail($method . ' must not mutate append-only scheduler history');
			} catch (\LogicException $e) {
				self::assertStringContainsString('append-only', $e->getMessage());
			}
		}
		self::assertCount(1, $this->transitions->findForUserQuestion($this->uid, 990010002));
	}

	public function testAccountErasureWipesSchedulerTransitionAndSyncFacts(): void
	{
		$this->transitions->insert($this->row(990010003, 'fsrs', 1, '2026-01-01 10:00:00'));
		self::assertCount(1, $this->transitions->findForUserQuestion($this->uid, 990010003));
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_syncevent')->values([
			'user_id' => $qb->createNamedParameter($this->uid),
			'question_id' => $qb->createNamedParameter(990010003),
			'correct' => $qb->createNamedParameter(1),
			'occurred_at' => $qb->createNamedParameter('2026-01-01 10:00:00'),
			'client_uuid' => $qb->createNamedParameter('erase-integration-' . $this->uid),
			'created_at' => $qb->createNamedParameter('2026-01-01 10:00:00'),
		])->executeStatement();

		$qb2 = $this->db->getQueryBuilder();
		$qb2->insert('lrc_objmast')->values([
			'user_id' => $qb2->createNamedParameter($this->uid),
			'course_id' => $qb2->createNamedParameter(990010003),
			'objective_id' => $qb2->createNamedParameter(990010003),
			'algorithm_version' => $qb2->createNamedParameter('objmast_v1'),
			'mastery_score' => $qb2->createNamedParameter(50.0),
			'evidence_count' => $qb2->createNamedParameter(1),
			'weighted_correct' => $qb2->createNamedParameter(0.5),
			'weighted_total' => $qb2->createNamedParameter(1.0),
			'uncertainty' => $qb2->createNamedParameter(0.5),
			'state' => $qb2->createNamedParameter('learning'),
			'last_evidence_at' => $qb2->createNamedParameter('2026-01-01 10:00:00'),
			'projection_stale' => $qb2->createNamedParameter(0),
			'created_at' => $qb2->createNamedParameter('2026-01-01 10:00:00'),
			'updated_at' => $qb2->createNamedParameter('2026-01-01 10:00:00'),
		])->executeStatement();

		\OCP\Server::get(ErasureService::class)->eraseUser($this->uid);

		self::assertSame([], $this->transitions->findForUserQuestion($this->uid, 990010003));
		foreach (['lrc_syncevent', 'lrc_objmast'] as $table) {
			$countQb = $this->db->getQueryBuilder();
			$count = $countQb
				->select($countQb->func()->count('*'))
				->from($table)
				->where($countQb->expr()->eq('user_id', $countQb->createNamedParameter($this->uid)))
				->executeQuery()->fetchOne();
			self::assertSame(0, (int)$count, $table . ' rows must be erased');
		}
	}
}
