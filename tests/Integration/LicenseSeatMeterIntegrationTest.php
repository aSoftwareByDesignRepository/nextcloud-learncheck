<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Service\LicenseService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Verifies the seat-meter SQL against a real database: only active
 * obligation statuses consume seats, distinct users count once.
 */
final class LicenseSeatMeterIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private LicenseService $license;
	/** @var list<int> */
	private array $insertedIds = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->license = \OCP\Server::get(LicenseService::class);
		if (!$this->db->tableExists('lrc_obligation')) {
			self::markTestSkipped('LearnCheck tables not present in this instance.');
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->insertedIds as $id) {
			$this->db->getQueryBuilder()
				->delete('lrc_obligation')
				->where('id = ' . (int)$id)
				->executeStatement();
		}
		$this->insertedIds = [];
		parent::tearDown();
	}

	private function insertObligation(string $userId, string $status, string $windowStart = '2026-01-01 00:00:00'): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_obligation')
			->values([
				'assignment_id' => $qb->createNamedParameter(990000001),
				'user_id' => $qb->createNamedParameter($userId),
				'window_start' => $qb->createNamedParameter($windowStart),
				'status' => $qb->createNamedParameter($status),
				'cycle' => $qb->createNamedParameter(0),
				'created_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
				'updated_at' => $qb->createNamedParameter('2026-01-01 00:00:00'),
			]);
		$qb->executeStatement();
		$this->insertedIds[] = (int)$this->db->lastInsertId('lrc_obligation');
	}

	public function testOnlyActiveStatusesConsumeSeats(): void
	{
		$base = $this->license->seatsInUse();
		$tag = 'lrcseat' . bin2hex(random_bytes(4));
		$this->insertObligation($tag . '_active1', 'open');
		$this->insertObligation($tag . '_active1', 'in_progress', '2026-02-01 00:00:00'); // same user twice → counts once
		$this->insertObligation($tag . '_active2', 'overdue');
		$this->insertObligation($tag . '_done', 'done');
		$this->insertObligation($tag . '_waived', 'waived');
		$this->insertObligation($tag . '_removed', 'removed');
		$this->insertObligation($tag . '_declined', 'declined');
		self::assertSame($base + 2, $this->license->seatsInUse(),
			'done/waived/removed/declined must release the seat; distinct active users count once');
	}

	public function testScheduledAndRenewalStatusesConsumeSeats(): void
	{
		$base = $this->license->seatsInUse();
		$tag = 'lrcseat' . bin2hex(random_bytes(4));
		$this->insertObligation($tag . '_sched', 'scheduled');
		$this->insertObligation($tag . '_renewal', 'expired_renewal');
		self::assertSame($base + 2, $this->license->seatsInUse());
	}
}
