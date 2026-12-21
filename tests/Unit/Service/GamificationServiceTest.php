<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Ledger;
use OCA\LearnCheck\Db\LedgerMapper;
use OCA\LearnCheck\Db\Leaderoptin;
use OCA\LearnCheck\Db\LeaderoptinMapper;
use OCA\LearnCheck\Service\GamificationService;
use OCA\LearnCheck\Service\SettingsService;
use OCA\LearnCheck\Service\UserClock;
use Test\TestCase;

final class GamificationServiceTest extends TestCase
{
	private LedgerMapper $ledger;
	private LeaderoptinMapper $optins;
	private SettingsService $settings;
	private UserClock $clock;
	private GamificationService $s;

	protected function setUp(): void
	{
		$this->ledger = $this->createMock(LedgerMapper::class);
		$this->optins = $this->createMock(LeaderoptinMapper::class);
		$this->settings = $this->createMock(SettingsService::class);
		$this->clock = $this->createMock(UserClock::class);
		$this->clock->method('dayFor')->willReturnCallback(function (string $uid, ?\DateTimeInterface $at = null): string {
			if ($at !== null) {
				return \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
			}
			return '2026-01-05';
		});
		$this->clock->method('timezoneFor')->willReturn(new \DateTimeZone('UTC'));
		$this->s = new GamificationService(
			$this->ledger,
			$this->optins,
			$this->settings,
			$this->clock,
		);
	}

	private function attempt(int $id, int $passed, ?float $score = 100.0): Attempt
	{
		$a = new Attempt();
		$a->setId($id);
		$a->setUserId('u1');
		$a->setPassed($passed);
		$a->setScore($score);
		return $a;
	}

	// ── award / dedupe ────────────────────────────────────────────

	public function testAwardInsertsEntryWithDay(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$inserted = null;
		$this->ledger->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Ledger $e) use (&$inserted) {
				$inserted = $e;
				return $e;
			});
		$this->s->award('u1', 'review', 2, 9, 'cu-1', '{"q":1}');
		$this->assertSame('u1', $inserted->getUserId());
		$this->assertSame('review', $inserted->getKind());
		$this->assertSame(2, $inserted->getPoints());
		$this->assertSame(9, $inserted->getCourseId());
		$this->assertSame('cu-1', $inserted->getClientUuid());
		$this->assertSame('2026-01-05', $inserted->getDay());
	}

	public function testAwardDedupeReturnsExisting(): void
	{
		$existing = new Ledger();
		$this->ledger->method('findByClientUuid')->with('u1', 'cu-x')->willReturn($existing);
		$this->ledger->expects($this->never())->method('insert');
		$this->assertSame($existing, $this->s->award('u1', 'review', 2, null, 'cu-x'));
	}

	public function testAwardWithoutClientUuidNeverDedupes(): void
	{
		// null and '' uuid both skip the dedupe probe entirely.
		$this->ledger->expects($this->never())->method('findByClientUuid');
		$this->ledger->expects($this->exactly(2))->method('insert')->willReturnArgument(0);
		$this->s->award('u1', 'review', 2, null, null);
		$this->s->award('u1', 'review', 2, null, '');
	}

	public function testHasClientEntry(): void
	{
		$this->ledger->method('findByClientUuid')->willReturnOnConsecutiveCalls(new Ledger(), null);
		$this->assertTrue($this->s->hasClientEntry('u1', 'a'));
		$this->assertFalse($this->s->hasClientEntry('u1', 'b'));
	}

	// ── awardAttempt ──────────────────────────────────────────────

	public function testPassedAttemptAwardsEntriesAndBadgesDeduped(): void
	{
		$uuids = [];
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->expects($this->exactly(5))
			->method('insert')
			->willReturnCallback(function (Ledger $e) use (&$uuids) {
				$uuids[] = $e->getClientUuid();
				return $e;
			});
		$this->s->awardAttempt($this->attempt(7, 1), null);
		sort($uuids);
		$attemptKeys = array_values(array_filter($uuids, fn ($u) => str_starts_with((string)$u, 'srv:att:7:')));
		$this->assertSame(['srv:att:7:pass', 'srv:att:7:perfect', 'srv:att:7:submit'], $attemptKeys);
		$this->assertCount(2, array_filter($uuids, fn ($u) => str_starts_with((string)$u, 'srv:badge:')));
	}

	public function testFailedAttemptAwardsOnlySubmit(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->expects($this->once())->method('insert')->willReturnArgument(0);
		$this->s->awardAttempt($this->attempt(7, 0, 40.0), null);
	}

	public function testRetryIsIdempotentWhenEntriesExist(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(new Ledger());
		$this->ledger->expects($this->never())->method('insert');
		$this->s->awardAttempt($this->attempt(7, 1), null);
	}

	public function testAbandonedAttemptAwardsNothing(): void
	{
		// NN-10: submit() returns an abandoned attempt idempotently, so the
		// award boundary itself must refuse it (no attempt_submit XP).
		$this->ledger->expects($this->never())->method('insert');
		$a = $this->attempt(7, 0, null);
		$a->setState('abandoned');
		$this->s->awardAttempt($a, null);
	}

	public function testGamificationOffCourseAwardsNothing(): void
	{
		$course = new Course();
		$course->setGamificationOff(1);
		$this->ledger->expects($this->never())->method('insert');
		$this->s->awardAttempt($this->attempt(7, 1), $course);
	}

	public function testPassedBelowPerfectScoreSkipsPerfectEntry(): void
	{
		// score 99.9 < 100 → submit + pass only. Kills the >= boundary.
		$kinds = [];
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->expects($this->exactly(3))
			->method('insert')
			->willReturnCallback(function (Ledger $e) use (&$kinds) {
				$kinds[] = $e->getKind();
				return $e;
			});
		$this->s->awardAttempt($this->attempt(7, 1, 99.9), null);
		$this->assertSame(['attempt_submit', 'attempt_pass', 'badge'], $kinds);
	}

	public function testPassedNullScoreSkipsPerfectEntry(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->expects($this->exactly(3))->method('insert')->willReturnArgument(0);
		$this->s->awardAttempt($this->attempt(7, 1, null), null);
	}

	public function testAwardAttemptPointsAndCourseId(): void
	{
		$entries = [];
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$entries) {
			$entries[] = [$e->getKind(), $e->getPoints(), $e->getCourseId()];
			return $e;
		});
		$course = new Course();
		$course->setId(9);
		$this->s->awardAttempt($this->attempt(7, 1, 100.0), $course);
		$this->assertSame([
			['attempt_submit', 10, 9],
			['attempt_pass', 25, 9],
			['badge', 0, 9],
			['perfect_score', 15, 9],
			['badge', 0, 9],
		], $entries);
	}

	// ── recordReview / reads ──────────────────────────────────────

	public function testRecordReviewPoints(): void
	{
		$points = [];
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$points) {
			$points[] = $e->getPoints();
			return $e;
		});
		$this->s->recordReview('u1', 5, true, 9, 'k1');
		$this->s->recordReview('u1', 5, false, 9, 'k2');
		$this->assertSame([2, 1], $points);
	}

	// ── recordReviewClaimed (offline-sync atomic claim) ────────────

	public function testRecordReviewClaimedInsertsAndReturnsTrue(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$inserted = null;
		$this->ledger->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Ledger $e) use (&$inserted) {
				$inserted = $e;
				return $e;
			});
		$this->assertTrue($this->s->recordReviewClaimed('u1', 5, true, 9, 'cu-new'));
		$this->assertSame('review', $inserted->getKind());
		$this->assertSame(2, $inserted->getPoints());
		$this->assertSame('cu-new', $inserted->getClientUuid());
		$this->assertSame('{"question_id":5}', $inserted->getPayload());
	}

	public function testRecordReviewClaimedDedupesExistingUuid(): void
	{
		$this->ledger->method('findByClientUuid')->with('u1', 'cu-old')->willReturn(new Ledger());
		$this->ledger->expects($this->never())->method('insert');
		$this->assertFalse($this->s->recordReviewClaimed('u1', 5, true, 9, 'cu-old'));
	}

	public function testRecordReviewClaimedRejectsEmptyUuid(): void
	{
		$this->ledger->expects($this->never())->method('findByClientUuid');
		$this->ledger->expects($this->never())->method('insert');
		$this->assertFalse($this->s->recordReviewClaimed('u1', 5, true, 9, ''));
	}

	public function testRecordReviewClaimedLosesClaimRaceReturnsFalse(): void
	{
		// Concurrent replay: findByClientUuid misses, insert hits the
		// unique index → claim lost, event must not apply side effects.
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('insert')->willThrowException($this->uniqueViolation());
		$this->assertFalse($this->s->recordReviewClaimed('u1', 5, false, 9, 'cu-race'));
	}

	public function testRecordReviewClaimedUsesOccurredAtUserLocalDay(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('findForUser')->willReturn([]);
		$this->ledger->method('countKindForUser')->willReturn(0);
		$this->ledger->method('daysForUser')->willReturn([]);
		$this->ledger->method('xpSumForUserDay')->willReturn(0);
		$inserted = null;
		$this->ledger->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Ledger $e) use (&$inserted) {
				$inserted = $e;
				return $e;
			});

		$this->assertTrue($this->s->recordReviewClaimed(
			'u1',
			5,
			true,
			9,
			'cu-delayed',
			null,
			new \DateTimeImmutable('2026-01-03T23:30:00+00:00')
		));
		$this->assertSame('2026-01-03', $inserted->getDay());
	}

	public function testDelayedReviewConsumesFreezesForMissedEventDays(): void
	{
		$prior = new Ledger();
		$prior->setKind('review');
		$prior->setDay('2026-01-01');
		$this->ledger->method('findForUser')->willReturn([$prior]);
		$this->ledger->method('countKindForUser')->willReturnCallback(
			fn (string $uid, string $kind): int => $kind === 'freeze_earned' ? 2 : 0
		);
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn(['2026-01-01']);
		$this->ledger->method('xpSumForUserDay')->willReturn(0);
		$inserted = [];
		$this->ledger->expects($this->exactly(3))
			->method('insert')
			->willReturnCallback(function (Ledger $e) use (&$inserted) {
				$inserted[] = [$e->getKind(), $e->getDay(), $e->getPoints()];
				return $e;
			});

		$this->assertTrue($this->s->recordReviewClaimed(
			'u1',
			5,
			true,
			9,
			'cu-delayed-gap',
			null,
			new \DateTimeImmutable('2026-01-04T10:00:00+00:00')
		));
		$this->assertSame([
			['freeze_used', '2026-01-02', 0],
			['freeze_used', '2026-01-03', 0],
			['review', '2026-01-04', 2],
		], $inserted);
	}

	public function testFreezeGapUsesLatestRealActivityDayNotInsertionOrder(): void
	{
		$olderSyncedFirst = new Ledger();
		$olderSyncedFirst->setKind('review');
		$olderSyncedFirst->setDay('2026-01-01');
		$latestReal = new Ledger();
		$latestReal->setKind('review');
		$latestReal->setDay('2026-01-03');
		$this->ledger->method('findForUser')->willReturn([$olderSyncedFirst, $latestReal]);
		$this->ledger->method('countKindForUser')->willReturnCallback(
			fn (string $uid, string $kind): int => $kind === 'freeze_earned' ? 2 : 0
		);
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn(['2026-01-01', '2026-01-03']);
		$this->ledger->method('xpSumForUserDay')->willReturn(0);
		$kinds = [];
		$this->ledger->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Ledger $e) use (&$kinds) {
				$kinds[] = $e->getKind();
				return $e;
			});

		$this->assertTrue($this->s->recordReviewClaimed(
			'u1',
			5,
			true,
			9,
			'cu-contiguous',
			null,
			new \DateTimeImmutable('2026-01-04T10:00:00+00:00')
		));
		$this->assertSame(['review'], $kinds);
	}

	public function testDelayedReviewDailyGoalUsesEventDayNotSyncDay(): void
	{
		$this->ledger->method('findForUser')->willReturn([]);
		$this->ledger->method('countKindForUser')->willReturn(0);
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn([]);
		$this->ledger->method('reviewCountForUserDay')->willReturn(10);
		$inserted = [];
		$this->ledger->expects($this->exactly(2))
			->method('insert')
			->willReturnCallback(function (Ledger $e) use (&$inserted) {
				$inserted[] = [$e->getKind(), $e->getDay()];
				return $e;
			});

		$this->assertTrue($this->s->recordReviewClaimed(
			'u1',
			5,
			true,
			9,
			'cu-delayed-goal',
			null,
			new \DateTimeImmutable('2026-01-03T10:00:00+00:00')
		));
		$this->assertSame([
			['review', '2026-01-03'],
			['daily_goal', '2026-01-03'],
		], $inserted);
	}

	// ── awardClaimed (atomic claim for daily-challenge gating) ─────

	public function testAwardClaimedInsertsAndReturnsTrue(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$inserted = null;
		$this->ledger->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Ledger $e) use (&$inserted) {
				$inserted = $e;
				return $e;
			});
		$this->assertTrue($this->s->awardClaimed('u1', 'daily_challenge', 15, 9, 'cu-dc', '{"correct":5}'));
		$this->assertSame('u1', $inserted->getUserId());
		$this->assertSame('daily_challenge', $inserted->getKind());
		$this->assertSame(15, $inserted->getPoints());
		$this->assertSame(9, $inserted->getCourseId());
		$this->assertSame('cu-dc', $inserted->getClientUuid());
		$this->assertSame('{"correct":5}', $inserted->getPayload());
		$this->assertSame('2026-01-05', $inserted->getDay());
	}

	public function testAwardClaimedReturnsFalseWhenUuidAlreadyExists(): void
	{
		$this->ledger->method('findByClientUuid')->with('u1', 'cu-dup')->willReturn(new Ledger());
		$this->ledger->expects($this->never())->method('insert');
		$this->assertFalse($this->s->awardClaimed('u1', 'daily_challenge', 15, 9, 'cu-dup'));
	}

	public function testAwardClaimedLosesRaceReturnsFalse(): void
	{
		// findByClientUuid misses, but a concurrent claim hits the unique
		// index first: insert raises the violation → caller must treat the
		// submission as a no-op (false), not an error.
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('insert')->willThrowException($this->uniqueViolation());
		$this->assertFalse($this->s->awardClaimed('u1', 'daily_challenge', 5, 9, 'cu-race'));
	}

	public function testAwardClaimedRethrowsNonUniqueInsertErrors(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('insert')->willThrowException(new \RuntimeException('db down'));
		$this->expectException(\RuntimeException::class);
		$this->s->awardClaimed('u1', 'daily_challenge', 5, 9, 'cu-x');
	}

	public function testAwardClaimedDetectsUniqueViolationNestedInPrevious(): void
	{
		// NC wraps DBAL exceptions — the unique-constraint reason can live on
		// a previous exception. isUniqueViolation must recurse, or the loser
		// of the claim race would see a fatal error instead of `false`.
		$inner = $this->uniqueViolation();
		$outer = new \RuntimeException('wrapper', 0, $inner);
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('insert')->willThrowException($outer);
		$this->assertFalse($this->s->awardClaimed('u1', 'daily_challenge', 5, 9, 'cu-nested'));
	}

	public function testAwardDetectsUniqueViolationNestedInPrevious(): void
	{
		$winner = new Ledger();
		$this->ledger->method('findByClientUuid')
			->willReturnOnConsecutiveCalls(null, $winner);
		$outer = new \RuntimeException('wrapper', 0, $this->uniqueViolation());
		$this->ledger->method('insert')->willThrowException($outer);
		$this->assertSame($winner, $this->s->award('u1', 'review', 2, null, 'cu-nested'));
	}

	public function testNonUniqueViolationReasonIsNotTreatedAsClaimLoss(): void
	{
		// A DB exception with a *different* reason must propagate — otherwise
		// genuine outages would be silently swallowed as dedupe.
		$otherReason = new class extends \OCP\DB\Exception {
			public function getReason(): ?int
			{
				return self::REASON_FOREIGN_KEY_VIOLATION;
			}
		};
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('insert')->willThrowException($otherReason);
		$this->expectException(\OCP\DB\Exception::class);
		$this->s->awardClaimed('u1', 'daily_challenge', 5, 9, 'cu-fk');
	}

	private function uniqueViolation(): \OCP\DB\Exception
	{
		// OCP\DB\Exception::getReason() is a stub returning null; the real
		// reason lives on the server-side DbalException. Subclass to fake it.
		return new class extends \OCP\DB\Exception {
			public function getReason(): ?int
			{
				return self::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		};
	}

	public function testRecordReviewClaimedRethrowsNonUniqueErrors(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('insert')->willThrowException(new \RuntimeException('db down'));
		$this->expectException(\RuntimeException::class);
		$this->s->recordReviewClaimed('u1', 5, true, 9, 'cu-x');
	}

	public function testAwardReturnsWinnerEntryOnClaimRace(): void
	{
		// findByClientUuid: miss, then hit after the unique-violation retry.
		$winner = new Ledger();
		$this->ledger->method('findByClientUuid')
			->willReturnOnConsecutiveCalls(null, $winner);
		$this->ledger->method('insert')->willThrowException($this->uniqueViolation());
		$this->assertSame($winner, $this->s->award('u1', 'review', 2, null, 'cu-race'));
	}

	public function testAwardRethrowsUniqueViolationWhenNoWinnerFound(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('insert')->willThrowException($this->uniqueViolation());
		$this->expectException(\OCP\DB\Exception::class);
		$this->s->award('u1', 'review', 2, null, 'cu-race');
	}

	public function testAwardRethrowsNonUniqueInsertErrors(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('insert')->willThrowException(new \RuntimeException('db down'));
		$this->expectException(\RuntimeException::class);
		$this->s->award('u1', 'review', 2, null, 'cu-x');
	}

	public function testXpForAndHistoryPassThrough(): void
	{
		$this->ledger->method('xpSumForUser')->with('u1')->willReturn(42);
		$this->assertSame(42, $this->s->xpFor('u1'));
		$rows = [new Ledger(), new Ledger()];
		$this->ledger->method('findForUser')->with('u1', 50)->willReturn($rows);
		$this->assertSame($rows, $this->s->history('u1', 50));
	}

	// ── daily-goal / daily-challenge streak semantics ─────────────

	public function testReviewBelowGoalDoesNotAwardDailyGoalRow(): void
	{
		// 9 of 10 reviews: XP accrues per review but the daily_goal row (and
		// thus the streak-qualifying day) must not materialize early.
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn([]);
		$this->ledger->method('countKindForUser')->willReturn(0);
		$this->ledger->method('reviewCountForUserDay')->willReturn(9);
		$kinds = [];
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$kinds) {
			$kinds[] = $e->getKind();
			return $e;
		});
		$this->s->recordReview('u1', 5, true, 9, 'cu-below-goal');
		$this->assertSame(['review'], $kinds);
	}

	public function testReviewAtGoalAwardsDailyGoalRow(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn([]);
		$this->ledger->method('countKindForUser')->willReturn(0);
		$this->ledger->method('reviewCountForUserDay')->willReturn(10);
		$kinds = [];
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$kinds) {
			$kinds[] = $e->getKind();
			return $e;
		});
		$this->s->recordReview('u1', 5, true, 9, 'cu-at-goal');
		$this->assertSame(['review', 'daily_goal'], $kinds);
	}

	public function testDailyChallengeClaimConsumesFreezeForGapBeforeInsert(): void
	{
		// Last qualifying day Jan 1, daily challenge completed Jan 4 with two
		// freezes held: the missed Jan 2/3 are filled BEFORE the challenge row
		// lands, so the streak survives unbroken.
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn(['2026-01-01']);
		$this->ledger->method('countKindForUser')->willReturnCallback(
			fn (string $uid, string $kind): int => $kind === 'freeze_earned' ? 2 : 0
		);
		$this->ledger->method('reviewCountForUserDay')->willReturn(0);
		$inserted = [];
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$inserted) {
			$inserted[] = [$e->getKind(), $e->getDay()];
			return $e;
		});
		$this->assertTrue($this->s->awardClaimed('u1', 'daily_challenge', 15, 9, 'cu-dc-gap', null, '2026-01-04'));
		$this->assertSame([
			['freeze_used', '2026-01-02'],
			['freeze_used', '2026-01-03'],
			['daily_challenge', '2026-01-04'],
		], $inserted);
	}

	public function testReadTimeStreakReconcilesAutoConsumedFreezeBeforeRendering(): void
	{
		// The last qualifying activity day is two user-local days ago and one
		// freeze is held. Merely reading the streak must consume that freeze for
		// yesterday. Otherwise the learner returns after one missed day and sees
		// a broken streak even though the spec says the freeze is auto-consumed.
		$tz = new \DateTimeZone('UTC');
		$today = new \DateTimeImmutable('today', $tz);
		$todayDay = $today->format('Y-m-d');
		$lastDay = $today->modify('-2 days')->format('Y-m-d');
		$missedDay = $today->modify('-1 day')->format('Y-m-d');
		$clock = $this->createMock(UserClock::class);
		$clock->method('timezoneFor')->willReturn($tz);
		$clock->method('dayFor')->willReturnCallback(static fn (string $uid, ?\DateTimeInterface $at = null): string =>
			$at === null ? $todayDay : \DateTimeImmutable::createFromInterface($at)->setTimezone($tz)->format('Y-m-d')
		);
		$service = new GamificationService($this->ledger, $this->optins, $this->settings, $clock);
		$days = [$lastDay => true];
		$counts = ['freeze_earned' => 1, 'freeze_used' => 0];
		$this->ledger->method('streakQualifyingDaysForUser')->willReturnCallback(
			static function () use (&$days): array { return array_keys($days); }
		);
		$this->ledger->method('countKindForUser')->willReturnCallback(
			static function (string $uid, string $kind) use (&$counts): int { return (int)($counts[$kind] ?? 0); }
		);
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$inserted = [];
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$inserted, &$days, &$counts) {
			$inserted[] = [$e->getKind(), $e->getDay()];
			if ($e->getKind() === 'freeze_used') {
				$days[(string)$e->getDay()] = true;
				$counts['freeze_used'] = (int)($counts['freeze_used'] ?? 0) + 1;
			}
			return $e;
		});

		$this->assertSame(2, $service->streak('u1'));
		$this->assertSame([['freeze_used', $missedDay]], $inserted);
		$status = $service->freezeStatus('u1');
		$this->assertSame(1, $status['used']);
		$this->assertSame(0, $status['available']);
	}

	public function testContiguousDailyChallengeConsumesNoFreeze(): void
	{
		$this->ledger->method('findByClientUuid')->willReturn(null);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn(['2026-01-04']);
		$this->ledger->method('countKindForUser')->willReturnCallback(
			fn (string $uid, string $kind): int => $kind === 'freeze_earned' ? 2 : 0
		);
		$this->ledger->method('reviewCountForUserDay')->willReturn(0);
		$kinds = [];
		$this->ledger->method('insert')->willReturnCallback(function (Ledger $e) use (&$kinds) {
			$kinds[] = $e->getKind();
			return $e;
		});
		$this->assertTrue($this->s->awardClaimed('u1', 'daily_challenge', 5, 9, 'cu-dc-contig', null, '2026-01-05'));
		$this->assertSame(['daily_challenge'], $kinds);
	}

	public function testProfileDailyGoalMetByReviewCount(): void
	{
		$this->ledger->method('xpSumForUser')->willReturn(0);
		$this->ledger->method('findForUser')->willReturn([]);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn([]);
		$this->ledger->method('xpSumForUserDay')->willReturn(0);
		$this->ledger->method('countKindForUser')->willReturn(0);
		$this->ledger->method('reviewCountForUserDay')->willReturn(10);
		$this->ledger->method('countKindForUserDay')->willReturn(0);
		$profile = $this->s->profile('u1');
		$this->assertSame(10, $profile['daily_goal']['reviews_today']);
		$this->assertTrue($profile['daily_goal']['met']);
		$this->assertFalse($profile['daily_goal']['daily_challenge_completed']);
	}

	public function testProfileDailyGoalMetByChallengeCompletion(): void
	{
		$this->ledger->method('xpSumForUser')->willReturn(0);
		$this->ledger->method('findForUser')->willReturn([]);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn([]);
		$this->ledger->method('xpSumForUserDay')->willReturn(0);
		$this->ledger->method('countKindForUser')->willReturn(0);
		$this->ledger->method('reviewCountForUserDay')->willReturn(0);
		$this->ledger->method('countKindForUserDay')->willReturnCallback(
			fn (string $uid, string $kind, string $day): int => $kind === 'daily_challenge' ? 1 : 0
		);
		$profile = $this->s->profile('u1');
		$this->assertTrue($profile['daily_goal']['met']);
		$this->assertTrue($profile['daily_goal']['daily_challenge_completed']);
	}

	public function testProfileDailyGoalUnmetBelowCountWithoutChallenge(): void
	{
		$this->ledger->method('xpSumForUser')->willReturn(0);
		$this->ledger->method('findForUser')->willReturn([]);
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn([]);
		$this->ledger->method('xpSumForUserDay')->willReturn(999);
		$this->ledger->method('countKindForUser')->willReturn(0);
		$this->ledger->method('reviewCountForUserDay')->willReturn(9);
		$this->ledger->method('countKindForUserDay')->willReturn(0);
		$profile = $this->s->profile('u1');
		// High XP (e.g. a passed attempt) must not fake a met card-review goal.
		$this->assertFalse($profile['daily_goal']['met']);
	}

	// ── streaks ───────────────────────────────────────────────────

	public function testStreakEmptyIsZero(): void
	{
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn([]);
		$this->assertSame(0, $this->s->streak('u1'));
	}

	public function testStreakCountsConsecutiveDaysEndingToday(): void
	{
		$tz = new \DateTimeZone('UTC');
		$days = [
			(new \DateTimeImmutable('today', $tz))->format('Y-m-d'),
			(new \DateTimeImmutable('today', $tz))->modify('-1 day')->format('Y-m-d'),
			(new \DateTimeImmutable('today', $tz))->modify('-2 days')->format('Y-m-d'),
		];
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn($days);
		$this->assertSame(3, $this->s->streak('u1'));
	}

	public function testStreakToleratesUnfinishedToday(): void
	{
		// Today not yet reviewed: streak anchored at yesterday still counts.
		$tz = new \DateTimeZone('UTC');
		$days = [
			(new \DateTimeImmutable('today', $tz))->modify('-1 day')->format('Y-m-d'),
			(new \DateTimeImmutable('today', $tz))->modify('-2 days')->format('Y-m-d'),
		];
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn($days);
		$this->assertSame(2, $this->s->streak('u1'));
	}

	public function testStreakBreaksOnGap(): void
	{
		$tz = new \DateTimeZone('UTC');
		$days = [
			(new \DateTimeImmutable('today', $tz))->format('Y-m-d'),
			(new \DateTimeImmutable('today', $tz))->modify('-3 days')->format('Y-m-d'),
		];
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn($days);
		$this->assertSame(1, $this->s->streak('u1'));
	}

	public function testStreakEndsWhenNeitherTodayNorYesterday(): void
	{
		$tz = new \DateTimeZone('UTC');
		$days = [(new \DateTimeImmutable('today', $tz))->modify('-2 days')->format('Y-m-d')];
		$this->ledger->method('streakQualifyingDaysForUser')->willReturn($days);
		$this->assertSame(0, $this->s->streak('u1'));
	}

	// ── opt-in / leaderboard ──────────────────────────────────────

	public function testSetOptInCreatesRowWithPseudonym(): void
	{
		$this->optins->method('findForUserCourse')->willReturn(null);
		$inserted = null;
		$this->optins->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Leaderoptin $r) use (&$inserted) {
				$inserted = $r;
				return $r;
			});
		$this->s->setOptIn('u1', 9, true);
		$this->assertSame('u1', $inserted->getUserId());
		$this->assertSame(9, $inserted->getCourseId());
		$this->assertMatchesRegularExpression('/^Learner-[0-9A-F]{12}$/', $inserted->getPseudonym());
		// Privacy regression: the fallback must not be derivable from the uid
		// with the legacy unsalted hash construction.
		$legacy = 'Learner-' . strtoupper(substr(hash('sha256', 'lrc-lb-u1-9'), 0, 12));
		$this->assertNotSame($legacy, $inserted->getPseudonym());
	}

	public function testSetOptInIdempotentWhenAlreadyOpted(): void
	{
		$this->optins->method('findForUserCourse')->willReturn(new Leaderoptin());
		$this->optins->expects($this->never())->method('insert');
		$this->s->setOptIn('u1', 9, true);
	}

	public function testSetOptOutDeletesExistingRow(): void
	{
		$row = new Leaderoptin();
		$this->optins->method('findForUserCourse')->willReturn($row);
		$this->optins->expects($this->once())->method('delete')->with($row);
		$this->s->setOptIn('u1', 9, false);
	}

	public function testSetOptOutNoRowIsNoop(): void
	{
		$this->optins->method('findForUserCourse')->willReturn(null);
		$this->optins->expects($this->never())->method('delete');
		$this->s->setOptIn('u1', 9, false);
	}

	public function testIsOptedIn(): void
	{
		$this->optins->method('findForUserCourse')->willReturnOnConsecutiveCalls(new Leaderoptin(), null);
		$this->assertTrue($this->s->isOptedIn('u1', 9));
		$this->assertFalse($this->s->isOptedIn('u1', 9));
	}

	private function leaderboardCourse(): Course
	{
		$c = new Course();
		$c->setId(9);
		$c->setLeaderboardOn(1);
		return $c;
	}

	public function testBoardHiddenWhenInstanceToggleOff(): void
	{
		$this->settings->method('areLeaderboardsEnabled')->willReturn(false);
		$this->optins->expects($this->never())->method('findForCourse');
		$this->assertSame([], $this->s->board('u1', 9, $this->leaderboardCourse()));
	}

	public function testBoardHiddenWhenCourseNullOrToggleOff(): void
	{
		$this->settings->method('areLeaderboardsEnabled')->willReturn(true);
		$this->assertSame([], $this->s->board('u1', 9, null));
		$off = new Course();
		$off->setLeaderboardOn(0);
		$this->assertSame([], $this->s->board('u1', 9, $off));
	}

	public function testBoardHiddenBelowPrivacyFloor(): void
	{
		$this->settings->method('areLeaderboardsEnabled')->willReturn(true);
		$members = array_map(function () { return new Leaderoptin(); }, range(1, 9));
		$this->optins->method('findForCourse')->willReturn($members);
		$this->ledger->expects($this->never())->method('xpSumForUserCourse');
		$this->assertSame([], $this->s->board('u1', 9, $this->leaderboardCourse()));
	}

	public function testBoardRanksPseudonymsAndFlagsSelf(): void
	{
		$this->settings->method('areLeaderboardsEnabled')->willReturn(true);
		$members = [];
		for ($i = 1; $i <= 10; $i++) {
			$o = new Leaderoptin();
			$o->setUserId("u{$i}");
			$o->setPseudonym("P{$i}");
			$members[] = $o;
		}
		$this->optins->method('findForCourse')->willReturn($members);
		// u3 has the most XP → rank 1; map all others to 10.
		$this->ledger->method('xpSumForUserCourse')
			->willReturnCallback(fn ($uid, $cid) => $uid === 'u3' ? 500 : 10);
		$board = $this->s->board('u2', 9, $this->leaderboardCourse());
		$this->assertCount(10, $board);
		$this->assertSame('P3', $board[0]['pseudonym']);
		$this->assertSame(1, $board[0]['rank']);
		$this->assertSame(500, $board[0]['xp']);
		$this->assertFalse($board[0]['self']);
		// u2 ranked among the ties — self flag true somewhere.
		$selfRow = array_values(array_filter($board, fn ($r) => $r['self']));
		$this->assertCount(1, $selfRow);
		$this->assertSame('P2', $selfRow[0]['pseudonym']);
		// Never leak raw user ids.
		foreach ($board as $r) {
			$this->assertArrayNotHasKey('user_id', $r);
		}
	}
}
