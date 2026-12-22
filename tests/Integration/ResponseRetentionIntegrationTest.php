<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\BackgroundJob\RetentionPurgeJob;
use OCA\LearnCheck\Db\AijobMapper;
use OCA\LearnCheck\Db\AiUsageMapper;
use OCA\LearnCheck\Db\AnonattemptMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Test\TestCase;

final class ResponseRetentionIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private string $uid;

	protected function setUp(): void
	{
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->uid = 'lrcret' . bin2hex(random_bytes(5));
		foreach (['lrc_response', 'lrc_review', 'lrc_qflag', 'lrc_cardtrans', 'lrc_syncevent'] as $table) {
			if (!$this->db->tableExists($table)) {
				self::markTestSkipped('LearnCheck response retention tables not present.');
			}
		}
	}

	protected function tearDown(): void
	{
		foreach (['lrc_qflag', 'lrc_response', 'lrc_cardtrans', 'lrc_syncevent'] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($this->uid)))->executeStatement();
		}
		parent::tearDown();
	}

	public function testRetentionJobPurgesOnlyExpiredResponsesAndDetachesEvidence(): void
	{
		$oldId = $this->insertResponse('old', new \DateTime('-25 months'));
		$newId = $this->insertResponse('new', new \DateTime('now'));
		$this->insertReview($oldId);
		$this->insertFlag($oldId);
		$this->insertHistory('lrc_cardtrans', ['engine' => 'leitner'], new \DateTime('-25 months'));
		$this->insertHistory('lrc_cardtrans', ['engine' => 'leitner'], new \DateTime('now'));
		$this->insertHistory('lrc_syncevent', [], new \DateTime('-25 months'));
		$this->insertHistory('lrc_syncevent', [], new \DateTime('now'));

		$settings = $this->createMock(SettingsService::class);
		$settings->method('getAnonRetentionMonths')->willReturn(0);
		$settings->method('getResponseRetentionMonths')->willReturn(24);
		$aiJobs = $this->createMock(AijobMapper::class);
		$aiJobs->method('findOlderThan')->willReturn([]);
		$job = new RetentionPurgeJob(
			$this->createMock(ITimeFactory::class),
			$this->db,
			$this->createMock(AnonattemptMapper::class),
			$aiJobs,
			$this->createMock(AiUsageMapper::class),
			$settings,
		);
		$run = new \ReflectionMethod($job, 'run');
		$run->invoke($job, null);

		self::assertSame(0, $this->countWhere('lrc_response', 'id = ' . $oldId));
		self::assertSame(1, $this->countWhere('lrc_response', 'id = ' . $newId));
		self::assertSame(0, $this->countWhere('lrc_review', 'response_id = ' . $oldId));
		self::assertSame(1, $this->countWhere('lrc_qflag', "user_id = '{$this->uid}'"));
		// Append-only history follows the same retention; the newest row stays.
		self::assertSame(1, $this->countWhere('lrc_cardtrans', "user_id = '{$this->uid}'"));
		self::assertSame(1, $this->countWhere('lrc_syncevent', "user_id = '{$this->uid}'"));
		$qb = $this->db->getQueryBuilder();
		$qb->select('response_id')->from('lrc_qflag')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($this->uid)));
		self::assertNull($qb->executeQuery()->fetchOne());
	}

	public function testOnlyDocumentedRetentionChoicesAreAccepted(): void
	{
		$this->expectException(ValidationException::class);
		\OCP\Server::get(SettingsService::class)->saveToggles(['response_retention_months' => 25]);
	}

	private function insertResponse(string $suffix, \DateTime $respondedAt): int
	{
		$uuid = substr('rr-' . $suffix . '-' . bin2hex(random_bytes(10)), 0, 64);
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_response')->values([
			'question_id' => $qb->createNamedParameter(990000010, IQueryBuilder::PARAM_INT),
			'user_id' => $qb->createNamedParameter($this->uid),
			'payload' => $qb->createNamedParameter('{"answer":{"option_id":"a"}}'),
			'correct' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			'auto_scored' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			'needs_review' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
			'responded_at' => $qb->createNamedParameter($respondedAt->format('Y-m-d H:i:s')),
			'client_uuid' => $qb->createNamedParameter($uuid),
			'created_at' => $qb->createNamedParameter($respondedAt->format('Y-m-d H:i:s')),
		])->executeStatement();
		return (int)$this->db->lastInsertId('lrc_response');
	}

	private function insertReview(int $responseId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_review')->values([
			'response_id' => $qb->createNamedParameter($responseId, IQueryBuilder::PARAM_INT),
		])->executeStatement();
	}

	private function insertFlag(int $responseId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_qflag')->values([
			'question_id' => $qb->createNamedParameter(990000010, IQueryBuilder::PARAM_INT),
			'user_id' => $qb->createNamedParameter($this->uid),
			'reason' => $qb->createNamedParameter('wrong_answer'),
			'response_id' => $qb->createNamedParameter($responseId, IQueryBuilder::PARAM_INT),
			'status' => $qb->createNamedParameter('open'),
			'created_at' => $qb->createNamedParameter((new \DateTime())->format('Y-m-d H:i:s')),
		])->executeStatement();
	}

	private function insertHistory(string $table, array $extra, \DateTime $occurredAt): void
	{
		$qb = $this->db->getQueryBuilder();
		$values = [
			'user_id' => $qb->createNamedParameter($this->uid),
			'question_id' => $qb->createNamedParameter(990000010, IQueryBuilder::PARAM_INT),
			'occurred_at' => $qb->createNamedParameter($occurredAt->format('Y-m-d H:i:s')),
			'created_at' => $qb->createNamedParameter($occurredAt->format('Y-m-d H:i:s')),
		];
		if ($table === 'lrc_syncevent') {
			$values['correct'] = $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT);
			$values['client_uuid'] = $qb->createNamedParameter(substr('se-' . bin2hex(random_bytes(12)), 0, 64));
		}
		foreach ($extra as $k => $v) {
			$values[$k] = $qb->createNamedParameter($v);
		}
		$qb->insert($table)->values($values)->executeStatement();
	}

	private function countWhere(string $table, string $where): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($table)->where($where);
		return (int)$qb->executeQuery()->fetchOne();
	}
}
