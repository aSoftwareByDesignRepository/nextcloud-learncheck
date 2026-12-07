<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Db\Ledger;
use OCA\LearnCheck\Db\LedgerMapper;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Streak qualification against the real database: only days that meet the
 * review goal, complete a daily challenge, or are filled by a consumed
 * freeze count toward the streak (PRODUCT-SPEC daily-goal semantics).
 */
final class LedgerStreakIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private LedgerMapper $ledger;
	private string $uid;

	protected function setUp(): void
	{
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->ledger = \OCP\Server::get(LedgerMapper::class);
		$this->uid = 'lrcstreak' . bin2hex(random_bytes(4));
		if (!$this->db->tableExists('lrc_ledger')) {
			self::markTestSkipped('LearnCheck ledger table not present in this instance.');
		}
	}

	protected function tearDown(): void
	{
		if ($this->db->tableExists('lrc_ledger')) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('lrc_ledger')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($this->uid)))->executeStatement();
		}
		parent::tearDown();
	}

	private function row(string $kind, string $day, int $points = 1): void
	{
		$e = new Ledger();
		$e->setUserId($this->uid);
		$e->setKind($kind);
		$e->setPoints($points);
		$e->setCourseId(null);
		$e->setClientUuid('it-' . bin2hex(random_bytes(8)));
		$e->setPayload(null);
		$e->setDay($day);
		$e->setCreatedAt(new \DateTime());
		$this->ledger->insert($e);
	}

	public function testReviewDayBelowGoalDoesNotQualify(): void
	{
		for ($i = 0; $i < 9; $i++) {
			$this->row('review', '2026-01-02');
		}
		self::assertSame([], $this->ledger->streakQualifyingDaysForUser($this->uid, 10));
	}

	public function testReviewDayAtGoalQualifies(): void
	{
		for ($i = 0; $i < 10; $i++) {
			$this->row('review', '2026-01-02');
		}
		self::assertSame(['2026-01-02'], $this->ledger->streakQualifyingDaysForUser($this->uid, 10));
	}

	public function testXpSideEffectsNeverQualifyAlone(): void
	{
		// Badge/attempt/xp rows are effects of activity, not causes:
		// they must never keep a streak alive by themselves.
		foreach (['badge', 'attempt_submit', 'attempt_pass', 'perfect_score'] as $kind) {
			$this->row($kind, '2026-01-02', 5);
		}
		$this->row('freeze_earned', '2026-01-02', 0);
		self::assertSame([], $this->ledger->streakQualifyingDaysForUser($this->uid, 10));
	}

	public function testPersistedDailyGoalRowQualifies(): void
	{
		// Backward compatibility: rows written when the goal trigger was
		// XP-based are still durable evidence of a met goal that day.
		$this->row('daily_goal', '2026-01-02', 5);
		self::assertSame(['2026-01-02'], $this->ledger->streakQualifyingDaysForUser($this->uid, 10));
	}

	public function testDailyChallengeCompletionQualifies(): void
	{
		$this->row('daily_challenge', '2026-01-03', 15);
		self::assertSame(['2026-01-03'], $this->ledger->streakQualifyingDaysForUser($this->uid, 10));
	}

	public function testConsumedFreezeFillsMissedDay(): void
	{
		$this->row('freeze_used', '2026-01-04', 0);
		self::assertSame(['2026-01-04'], $this->ledger->streakQualifyingDaysForUser($this->uid, 10));
	}

	public function testConfigurableGoalIsRespected(): void
	{
		for ($i = 0; $i < 5; $i++) {
			$this->row('review', '2026-01-05');
		}
		self::assertSame([], $this->ledger->streakQualifyingDaysForUser($this->uid, 10));
		self::assertSame(['2026-01-05'], $this->ledger->streakQualifyingDaysForUser($this->uid, 5));
	}

	public function testReviewCountAndKindCountForUserDay(): void
	{
		$this->row('review', '2026-01-06');
		$this->row('review', '2026-01-06');
		$this->row('review', '2026-01-07');
		$this->row('daily_challenge', '2026-01-06', 15);
		self::assertSame(2, $this->ledger->reviewCountForUserDay($this->uid, '2026-01-06'));
		self::assertSame(1, $this->ledger->reviewCountForUserDay($this->uid, '2026-01-07'));
		self::assertSame(1, $this->ledger->countKindForUserDay($this->uid, 'daily_challenge', '2026-01-06'));
		self::assertSame(0, $this->ledger->countKindForUserDay($this->uid, 'daily_challenge', '2026-01-07'));
	}
}
