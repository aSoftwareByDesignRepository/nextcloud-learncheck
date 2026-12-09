<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Service\ErasureService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB GDPR erasure contract for the append-only attempt tree. */
final class ErasureServiceIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private string $uid;
	private int $attemptId = 0;
	private int $responseId = 0;

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		foreach (['lrc_attempt', 'lrc_attempt_proj', 'lrc_attempt_event', 'lrc_attsnap', 'lrc_response', 'lrc_review'] as $table) {
			if (!$this->db->tableExists($table)) {
				$this->markTestSkipped($table . ' not present; run app upgrade first.');
			}
		}
		$this->uid = 'lrce' . bin2hex(random_bytes(5));
	}

	protected function tearDown(): void
	{
		if ($this->responseId > 0 && $this->db->tableExists('lrc_review')) {
			$this->deleteWhere('lrc_review', 'response_id', $this->responseId);
		}
		foreach (['lrc_response', 'lrc_attsnap', 'lrc_attempt_event', 'lrc_attempt_proj'] as $table) {
			if ($this->attemptId > 0 && $this->db->tableExists($table)) {
				$this->deleteWhere($table, 'attempt_id', $this->attemptId);
			}
		}
		if ($this->db->tableExists('lrc_response')) {
			$this->deleteWhere('lrc_response', 'user_id', $this->uid);
		}
		if ($this->db->tableExists('lrc_attempt')) {
			$this->deleteWhere('lrc_attempt', 'user_id', $this->uid);
		}
		parent::tearDown();
	}

	public function testEraseUserRemovesWholeAttemptFactProjectionAndResponseTree(): void
	{
		$now = gmdate('Y-m-d H:i:s');
		$token = 'lrce-' . bin2hex(random_bytes(8));
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_attempt')->values([
			'quiz_kind' => $qb->createNamedParameter('practice'),
			'pool_id' => $qb->createNamedParameter(990099001),
			'user_id' => $qb->createNamedParameter($this->uid),
			'started_at' => $qb->createNamedParameter($now),
			'seed' => $qb->createNamedParameter(hash('sha256', $token)),
			'question_ids' => $qb->createNamedParameter(json_encode([990099002])),
			'request_id' => $qb->createNamedParameter($token),
			'created_at' => $qb->createNamedParameter($now),
		])->executeStatement();
		$this->attemptId = (int)$this->db->lastInsertId('lrc_attempt');

		$rows = [
			'lrc_attempt_proj' => [
				'attempt_id' => $this->attemptId,
				'state' => 'in_progress',
				'open_user_id' => $this->uid,
				'open_module_id' => 990099003,
				'created_at' => $now,
				'updated_at' => $now,
			],
			'lrc_attempt_event' => [
				'attempt_id' => $this->attemptId,
				'kind' => 'submitted',
				'payload_json' => '{}',
				'created_at' => $now,
			],
			'lrc_attsnap' => [
				'attempt_id' => $this->attemptId,
				'question_id' => 990099002,
				'position' => 0,
				'snapshot_json' => '{}',
				'created_at' => $now,
			],
			'lrc_response' => [
				'attempt_id' => $this->attemptId,
				'question_id' => 990099002,
				'user_id' => $this->uid,
				'payload' => json_encode(['answer' => 'a']),
				'correct' => 1,
				'responded_at' => $now,
				'client_uuid' => $token . '-response',
				'created_at' => $now,
			],
		];
		foreach ($rows as $table => $values) {
			$insert = $this->db->getQueryBuilder();
			$insert->insert($table);
			foreach ($values as $column => $value) {
				$insert->setValue($column, $insert->createNamedParameter($value));
			}
			$insert->executeStatement();
			if ($table === 'lrc_response') {
				$this->responseId = (int)$this->db->lastInsertId('lrc_response');
			}
		}
		$review = $this->db->getQueryBuilder();
		$review->insert('lrc_review')
			->setValue('response_id', $review->createNamedParameter($this->responseId))
			->executeStatement();

		$usage = $this->db->getQueryBuilder();
		$usage->insert('lrc_aiusage')
			->setValue('scope', $usage->createNamedParameter('user'))
			->setValue('owner_uid', $usage->createNamedParameter($this->uid))
			->setValue('day', $usage->createNamedParameter('2099-01-01'))
			->setValue('used_count', $usage->createNamedParameter(3))
			->setValue('updated_at', $usage->createNamedParameter($now))
			->executeStatement();

		\OCP\Server::get(ErasureService::class)->eraseUser($this->uid);

		foreach (['lrc_response', 'lrc_attsnap', 'lrc_attempt_event', 'lrc_attempt_proj'] as $table) {
			self::assertSame(0, $this->countWhere($table, 'attempt_id', $this->attemptId), $table . ' must be erased with the account');
		}
		self::assertSame(0, $this->countWhere('lrc_review', 'response_id', $this->responseId), 'pending reviews for erased responses must not survive as orphans');
		self::assertSame(0, $this->countWhere('lrc_attempt', 'user_id', $this->uid), 'attempt facts must be erased with the account');
		self::assertSame(0, $this->countWhere('lrc_aiusage', 'owner_uid', $this->uid), 'per-user AI usage counters must not retain the erased uid');
	}

	private function countWhere(string $table, string $column, mixed $value): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function deleteWhere(string $table, string $column, mixed $value): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($value)))->executeStatement();
	}
}
