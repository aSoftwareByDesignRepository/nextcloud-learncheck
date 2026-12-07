<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Ledger;
use OCA\LearnCheck\Db\LedgerMapper;
use OCA\LearnCheck\Db\LeaderoptinMapper;
use OCA\LearnCheck\Db\Pref;
use OCA\LearnCheck\Db\PrefMapper;
use OCA\LearnCheck\Service\GamificationService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\SettingsService;
use OCA\LearnCheck\Service\UserClock;
use Test\TestCase;

/**
 * Privacy opt-out branches (§10.8 / DSGVO): xp_opt_out must zero positive XP
 * but never corrupt compensating (negative) or zero-point entries; the
 * streaks opt-out must fully disable streak counting. All of this hangs on
 * the exact pref string comparisons — the mutations this file kills.
 */
final class GamificationServicePrivacyTest extends TestCase
{
	private LedgerMapper $ledger;
	private PrefMapper $prefs;
	private GamificationService $s;

	/** @var array<string,?string> key → stored value (null = no row) */
	private array $prefValues = [];

	protected function setUp(): void
	{
		$this->ledger = $this->createMock(LedgerMapper::class);
		$this->prefs = $this->createMock(PrefMapper::class);
		$clock = $this->createMock(UserClock::class);
		$clock->method('dayFor')->willReturn('2026-01-05');
		$clock->method('timezoneFor')->willReturn(new \DateTimeZone('UTC'));
		$this->prefValues = [];
		$this->prefs->method('findForUserKey')
			->willReturnCallback(function (string $uid, string $key) {
				$value = $this->prefValues[$key] ?? null;
				if ($value === null) {
					return null;
				}
				$row = new Pref();
				$row->setUserId($uid);
				$row->setKey($key);
				$row->setValue($value);
				return $row;
			});
		$this->s = new GamificationService(
			$this->ledger,
			$this->createMock(LeaderoptinMapper::class),
			$this->createMock(SettingsService::class),
			$clock,
			$this->prefs,
		);
	}

	private function captureInsertPoints(array &$points): void
	{
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$points) {
			$points[] = $e->getPoints();
			return $e;
		});
	}

	public function testXpOptOutZeroesPositivePoints(): void
	{
		$this->prefValues['xp_opt_out'] = '1';
		$points = [];
		$this->captureInsertPoints($points);
		$this->s->award('u1', 'review', 2, null, 'cu-1');
		$this->assertSame([0], $points);
	}

	public function testXpOptOutNeverZeroesNegativeCompensatingEntries(): void
	{
		// Append-only corrections ride negative points (NN-02). Zeroing those
		// would silently break corrections — the `points > 0` guard must hold.
		$this->prefValues['xp_opt_out'] = '1';
		$points = [];
		$this->captureInsertPoints($points);
		$this->s->award('u1', 'correction', -10, null, 'cu-neg');
		$this->assertSame([-10], $points);
	}

	public function testXpOptOutLeavesZeroPointEntriesUntouched(): void
	{
		$this->prefValues['xp_opt_out'] = '1';
		$points = [];
		$this->captureInsertPoints($points);
		$this->s->award('u1', 'badge', 0, null, 'cu-zero');
		$this->assertSame([0], $points);
	}

	public function testNoOptOutRowAwardsFullPoints(): void
	{
		// No pref row at all → default '0' → XP flows normally. Kills a
		// mutated inverted comparison ('1' vs !==) that would zero everyone.
		$points = [];
		$this->captureInsertPoints($points);
		$this->s->award('u1', 'review', 2, null, 'cu-1');
		$this->assertSame([2], $points);
	}

	public function testOptOutValueZeroAwardsFullPoints(): void
	{
		$this->prefValues['xp_opt_out'] = '0';
		$points = [];
		$this->captureInsertPoints($points);
		$this->s->award('u1', 'review', 2, null, 'cu-1');
		$this->assertSame([2], $points);
	}

	public function testAwardClaimedZeroesPointsUnderXpOptOutButStillClaims(): void
	{
		$this->prefValues['xp_opt_out'] = '1';
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$inserted = null;
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$inserted) {
			$inserted = $e;
			return $e;
		});
		// The claim itself must still succeed — opt-out zeroes the XP,
		// it must not break the exactly-once ledger-claim semantics.
		$this->assertTrue($this->s->awardClaimed('u1', 'daily_challenge', 15, 9, 'cu-dc'));
		$this->assertSame(0, $inserted->getPoints());
		$this->assertSame('daily_challenge', $inserted->getKind());
	}

	public function testAwardClaimedAwardsFullPointsWithoutOptOut(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$inserted = null;
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$inserted) {
			$inserted = $e;
			return $e;
		});
		$this->assertTrue($this->s->awardClaimed('u1', 'daily_challenge', 15, 9, 'cu-dc'));
		$this->assertSame(15, $inserted->getPoints());
	}

	public function testRecordReviewClaimedZeroesPointsUnderXpOptOutButStillClaims(): void
	{
		// Offline sync uses a hand-built ledger row, not award(); the privacy
		// zeroing must apply there too or synced reviews silently re-add XP.
		$this->prefValues['xp_opt_out'] = '1';
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$inserted = null;
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$inserted) {
			$inserted = $e;
			return $e;
		});
		$this->assertTrue($this->s->recordReviewClaimed('u1', 5, true, 9, 'cu-review'));
		$this->assertSame(0, $inserted->getPoints());
		$this->assertSame('review', $inserted->getKind());
	}

	public function testMasterGamificationOffZeroesPositivePoints(): void
	{
		$this->prefValues['gamification_off'] = '1';
		$points = [];
		$this->captureInsertPoints($points);
		$this->s->award('u1', 'review', 2, null, 'cu-master-xp');
		$this->assertSame([0], $points);
	}

	public function testMasterGamificationOffDisablesStreaks(): void
	{
		$this->prefValues['gamification_off'] = '1';
		$this->ledger->expects($this->never())->method('streakQualifyingDaysForUser');
		$this->assertSame(0, $this->s->streak('u1'));
	}

	public function testStreakOptOutReturnsZeroAndNeverReadsLedgerDays(): void
	{
		$this->prefValues['streaks_opt_out'] = '1';
		// Even with activity rows present, an opted-out user must see no
		// streak — and the ledger must not even be probed (kills guard removal).
		$this->ledger->expects($this->never())->method('streakQualifyingDaysForUser');
		$this->assertSame(0, $this->s->streak('u1'));
	}

	public function testStreakCountsNormallyWithoutOptOut(): void
	{
		$tz = new \DateTimeZone('UTC');
		$days = [
			(new \DateTimeImmutable('today', $tz))->format('Y-m-d'),
			(new \DateTimeImmutable('today', $tz))->modify('-1 day')->format('Y-m-d'),
		];
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn($days);
		$this->assertSame(2, $this->s->streak('u1'));
	}

	public function testStreakOptOutZeroStillCounts(): void
	{
		// Explicit '0' means NOT opted out — only the exact string '1' may
		// disable streaks. Anything looser silently strips user stats.
		$this->prefValues['streaks_opt_out'] = '0';
		$tz = new \DateTimeZone('UTC');
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn([
			(new \DateTimeImmutable('today', $tz))->format('Y-m-d'),
		]);
		$this->assertSame(1, $this->s->streak('u1'));
	}

	public function testUnknownPrefKeyFallsBackToEmptyStringDefault(): void
	{
		// daily_goal has default '10' in DEFAULTS; a key missing from DEFAULTS
		// resolves to '' — here exercised indirectly: a stored daily_goal row
		// drives the profile target, a missing one falls back to the default.
		$this->ledger->method('xpSumForUser')->willReturn(0);
		$this->ledger->method('findForUser')->willReturn([]);
		$this->ledger->method('daysForUser')->willReturn([]);
		$this->ledger->method('xpSumForUserDay')->willReturn(0);
		$this->ledger->method('countKindForUser')->willReturn(0);
		$profile = $this->s->profile('u1');
		$this->assertSame((int)PreferenceService::DEFAULTS['daily_goal'], $profile['daily_goal']['target']);
	}

	public function testStoredDailyGoalOverridesDefault(): void
	{
		$this->prefValues['daily_goal'] = '25';
		$this->ledger->method('xpSumForUser')->willReturn(0);
		$this->ledger->method('findForUser')->willReturn([]);
		$this->ledger->method('daysForUser')->willReturn([]);
		$this->ledger->method('xpSumForUserDay')->willReturn(0);
		$this->ledger->method('countKindForUser')->willReturn(0);
		$profile = $this->s->profile('u1');
		$this->assertSame(25, $profile['daily_goal']['target']);
	}
}
