<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Ledger;
use OCA\LearnCheck\Db\LedgerMapper;
use OCA\LearnCheck\Db\Leaderoptin;
use OCA\LearnCheck\Db\LeaderoptinMapper;
use OCA\LearnCheck\Db\PrefMapper;
use OCA\LearnCheck\Exception\ValidationException;

/**
 * Gamification (§10.8): append-only XP ledger + user-local streaks +
 * per-course opt-in pseudonymous leaderboards (MH-09 triple gate:
 * instance toggle + course toggle + per-course opt-in; n≥10 floor, NN-06).
 */
class GamificationService
{
	public function __construct(
		private readonly LedgerMapper $ledger,
		private readonly LeaderoptinMapper $optins,
		private readonly SettingsService $settings,
		private readonly UserClock $clock,
		private readonly ?PrefMapper $prefs = null,
	) {
	}

	/**
	 * Award points for an event. Append-only (NN-02) — corrections are
	 * compensating entries, never edits. Idempotent on client_uuid.
	 */
	public function award(string $uid, string $kind, int $points, ?int $courseId = null, ?string $clientUuid = null, ?string $payload = null, ?string $day = null): Ledger
	{
		if ($clientUuid !== null && $clientUuid !== '') {
			$existing = $this->ledger->findByClientUuid($uid, $clientUuid);
			if ($existing !== null) {
				return $existing;
			}
		}
		$entry = new Ledger();
		$entry->setUserId($uid);
		$entry->setKind($kind);
		$entry->setPoints($points);
		$entry->setCourseId($courseId);
		$entry->setClientUuid($clientUuid);
		$entry->setPayload($payload);
		$entry->setDay($day ?? $this->clock->dayFor($uid));
		if ($points > 0 && $this->xpOptedOut($uid)) {
			$entry->setPoints(0);
		}
		$entry->setCreatedAt(new \DateTime());
		try {
			return $this->ledger->insert($entry);
		} catch (\Throwable $e) {
			// Concurrent replay lost the claim race on lrc_ledger_uuid_uq —
			// the winner's row is the canonical entry (edge 14).
			if ($clientUuid !== null && $clientUuid !== '' && $this->isUniqueViolation($e)) {
				$existing = $this->ledger->findByClientUuid($uid, $clientUuid);
				if ($existing !== null) {
					return $existing;
				}
			}
			throw $e;
		}
	}

	/**
	 * Atomic claim variant for workflows that must gate side effects on the
	 * ledger claim itself (daily challenge). Returns false when the unique
	 * client_uuid already exists or was concurrently claimed.
	 */
	public function awardClaimed(string $uid, string $kind, int $points, ?int $courseId, string $clientUuid, ?string $payload = null, ?string $day = null): bool
	{
		if ($this->ledger->findByClientUuid($uid, $clientUuid) !== null) {
			return false;
		}
		$activityDay = $day ?? $this->clock->dayFor($uid);
		$this->consumeFreezesForGap($uid, $activityDay);
		$entry = new Ledger();
		$entry->setUserId($uid);
		$entry->setKind($kind);
		$entry->setPoints($this->xpOptedOut($uid) ? 0 : $points);
		$entry->setCourseId($courseId);
		$entry->setClientUuid($clientUuid);
		$entry->setPayload($payload);
		$entry->setDay($activityDay);
		$entry->setCreatedAt(new \DateTime());
		try {
			$this->ledger->insert($entry);
			$this->postReviewProgress($uid, $courseId, $activityDay);
			return true;
		} catch (\Throwable $e) {
			if ($this->isUniqueViolation($e)) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * Attempt-finished award. Idempotent per attempt: deterministic
	 * server-side dedupe keys (`srv:att:<id>:<event>`) ride the ledger's
	 * client_uuid uniqueness, so a retried/double submit never pays twice.
	 */
	public function awardAttempt(Attempt $attempt, ?Course $course): void
	{
		if ($course !== null && $course->getGamificationOff() === 1) {
			return;
		}
		// NN-10: an abandoned attempt is a terminal unscored state. submit()
		// returns it idempotently (submitted_at is the abandon close stamp),
		// so without this guard the controller awards attempt_submit XP for a
		// run the learner explicitly destroyed. Rescore is guarded in
		// AttemptService for the same reason.
		if ($attempt->getState() === 'abandoned') {
			return;
		}
		$uid = $attempt->getUserId();
		$courseId = $course !== null ? (int)$course->getId() : null;
		$key = 'srv:att:' . $attempt->getId() . ':';
		$this->award($uid, 'attempt_submit', 10, $courseId, $key . 'submit');
		if ($attempt->getPassed() === 1) {
			$this->award($uid, 'attempt_pass', 25, $courseId, $key . 'pass');
			$this->awardBadge($uid, 'first_pass', $courseId);
			if ($attempt->getScore() !== null && $attempt->getScore() >= 100.0) {
				$this->award($uid, 'perfect_score', 15, $courseId, $key . 'perfect');
				$this->awardBadge($uid, 'perfect_score', $courseId);
			}
		}
		foreach ([100 => 'xp_100', 500 => 'xp_500', 1000 => 'xp_1000'] as $threshold => $badge) {
			if ($this->xpFor($uid) >= $threshold) {
				$this->awardBadge($uid, $badge, $courseId);
			}
		}
	}

	/** Dedupe probe: has this client_uuid already been recorded? */
	public function hasClientEntry(string $uid, string $clientUuid): bool
	{
		return $this->ledger->findByClientUuid($uid, $clientUuid) !== null;
	}

	/**
	 * Reconcile time-based freeze consumption through the current user-local
	 * day. Reads must perform this lazy state transition too: a learner who
	 * opens the app after a missed day has to see the shield consumed and the
	 * streak preserved before any new review activity is written.
	 */
	public function reconcileFreezeConsumption(string $uid): void
	{
		if ($this->streaksOptedOut($uid)) {
			return;
		}
		$this->consumeFreezesForGap($uid, $this->clock->dayFor($uid));
	}

	/** A card review keeps the streak alive (kind 'review', 1–2 pts). */
	public function recordReview(string $uid, int $questionId, bool $correct, ?int $courseId = null, ?string $clientUuid = null, ?\DateTimeInterface $occurredAt = null): void
	{
		$activityDay = $this->clock->dayFor($uid, $occurredAt);
		$this->consumeFreezesForGap($uid, $activityDay);
		$entry = $this->award($uid, 'review', $correct ? 2 : 1, $courseId, $clientUuid, null, $activityDay);
		$this->postReviewProgress($uid, $courseId, $activityDay);
	}

	/**
	 * Atomic claim for offline-sync events: returns false when the
	 * client_uuid was already claimed (replay → caller must not apply
	 * side effects again). The ledger unique index is the claim ticket,
	 * so concurrent replays of the same event apply exactly once.
	 */
	public function recordReviewClaimed(string $uid, int $questionId, bool $correct, ?int $courseId, string $clientUuid, ?array $payload = null, ?\DateTimeInterface $occurredAt = null): bool
	{
		if ($clientUuid === '') {
			return false;
		}
		if ($this->ledger->findByClientUuid($uid, $clientUuid) !== null) {
			return false;
		}
		$activityDay = $this->clock->dayFor($uid, $occurredAt);
		$this->consumeFreezesForGap($uid, $activityDay);
		$entry = new Ledger();
		$entry->setUserId($uid);
		$entry->setKind('review');
		$points = $correct ? 2 : 1;
		$entry->setPoints($this->xpOptedOut($uid) ? 0 : $points);
		$entry->setCourseId($courseId);
		$entry->setClientUuid($clientUuid);
		$entry->setPayload(json_encode(array_merge(['question_id' => $questionId], $payload ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		$entry->setDay($activityDay);
		$entry->setCreatedAt(new \DateTime());
		try {
			$this->ledger->insert($entry);
			$this->postReviewProgress($uid, $courseId, $activityDay);
			return true;
		} catch (\Throwable $e) {
			if ($this->isUniqueViolation($e)) {
				return false;
			}
			throw $e;
		}
	}

	public function xpFor(string $uid): int
	{
		return $this->ledger->xpSumForUser($uid);
	}

	/** @return list<Ledger> */
	public function history(string $uid, int $limit = 100): array
	{
		return $this->ledger->findForUser($uid, $limit);
	}

	/**
	 * Streak in user-local days: consecutive ledger days ending today or
	 * yesterday (an unreviewed in-progress day doesn't break it).
	 */
	public function streak(string $uid): int
	{
		if ($this->streaksOptedOut($uid)) {
			return 0;
		}
		$this->reconcileFreezeConsumption($uid);
		return $this->streakCurrent($uid);
	}

	/** Streak projection at the current ledger state, without lazy time transitions. */
	private function streakCurrent(string $uid): int
	{
		$days = array_flip($this->ledger->streakQualifyingDaysForUser($uid, max(1, (int)$this->pref($uid, 'daily_goal'))));
		if ($days === []) {
			return 0;
		}
		$tz = $this->clock->timezoneFor($uid);
		$cursor = new \DateTimeImmutable('today', $tz);
		if (!isset($days[$cursor->format('Y-m-d')])) {
			$cursor = $cursor->modify('-1 day');
		}
		$streak = 0;
		for ($i = 0; $i < 370; $i++) {
			if (!isset($days[$cursor->format('Y-m-d')])) {
				break;
			}
			$streak++;
			$cursor = $cursor->modify('-1 day');
		}
		return $streak;
	}

	// ── Leaderboards (MH-09: instance + course + per-course opt-in) ──

	public function setOptIn(string $uid, int $courseId, bool $enabled, ?string $pseudonym = null): void
	{
		$row = $this->optins->findForUserCourse($uid, $courseId);
		if ($enabled) {
			$name = $this->validatePseudonym($pseudonym) ?? $this->pseudonym($uid, $courseId);
			if ($row === null) {
				$row = new Leaderoptin();
				$row->setUserId($uid);
				$row->setCourseId($courseId);
				$row->setPseudonym($name);
				$row->setCreatedAt(new \DateTime());
				try {
					$this->optins->insert($row);
				} catch (\Throwable $e) {
					if (!$this->isUniqueViolation($e)) {
						throw $e;
					}
					// Unique (course_id, pseudonym) collision or user race. The
					// exact DB constraint decides; surface collisions as validation.
					throw new ValidationException(['pseudonym' => 'already taken in this course']);
				}
			} elseif ($pseudonym !== null && trim($pseudonym) !== '' && $row->getPseudonym() !== $name) {
				$row->setPseudonym($name);
				$this->optins->update($row);
			}
			return; // already opted in — idempotent
		}
		if ($row !== null) {
			$this->optins->delete($row);
		}
	}

	public function isOptedIn(string $uid, int $courseId): bool
	{
		return $this->optins->findForUserCourse($uid, $courseId) !== null;
	}

	/**
	 * Board for a course: opted-in learners' in-course XP, ranked.
	 * Empty below the n≥10 privacy floor (NN-06); pseudonyms, never UIDs.
	 * @return list<array{rank:int,pseudonym:string,xp:int,self:bool}>
	 */
	public function board(string $uid, int $courseId, ?Course $course): array
	{
		if (!$this->settings->areLeaderboardsEnabled() || $course === null || $course->getLeaderboardOn() !== 1) {
			return [];
		}
		$members = $this->optins->findForCourse($courseId);
		if (count($members) < 10) {
			return []; // privacy floor — never show sparse boards
		}
		$rows = [];
		foreach ($members as $opt) {
			$rows[] = [
				'user_id' => $opt->getUserId(),
				'pseudonym' => $opt->getPseudonym(),
				'xp' => $this->ledger->xpSumForUserCourse($opt->getUserId(), $courseId),
			];
		}
		usort($rows, fn ($a, $b) => $b['xp'] <=> $a['xp']);
		$out = [];
		foreach ($rows as $i => $r) {
			$out[] = [
				'rank' => $i + 1,
				'pseudonym' => $r['pseudonym'],
				'xp' => $r['xp'],
				'self' => $r['user_id'] === $uid,
			];
		}
		return $out;
	}

	/** Rich profile: XP, curve level, badges, streak economy and today's goal. */
	public function profile(string $uid, ?int $courseId = null): array
	{
		$xp = $this->xpFor($uid);
		$badges = [];
		foreach ($this->ledger->findForUser($uid, 1000) as $entry) {
			if ($entry->getKind() === 'badge') {
				$payload = json_decode((string)$entry->getPayload(), true) ?: [];
				if (isset($payload['badge'])) {
					$badges[] = (string)$payload['badge'];
				}
			}
		}
		$goal = max(1, (int)$this->pref($uid, 'daily_goal'));
		$today = $this->clock->dayFor($uid);
		$todayXp = $this->ledger->xpSumForUserDay($uid, $today);
		$reviewsToday = $this->ledger->reviewCountForUserDay($uid, $today);
		$challengeToday = $this->ledger->countKindForUserDay($uid, 'daily_challenge', $today) > 0;
		return [
			'xp' => $xp,
			'level' => (int)floor(sqrt(max(0, $xp) / 100)) + 1,
			'level_progress' => max(0, $xp) % 100,
			'badges' => array_values(array_unique($badges)),
			'streak' => $this->streak($uid),
			'freezes' => $this->freezeStatus($uid),
			'daily_goal' => [
				'target' => $goal,
				'reviews_today' => $reviewsToday,
				'xp_today' => $todayXp,
				'daily_challenge_completed' => $challengeToday,
				'met' => $reviewsToday >= $goal || $challengeToday,
			],
		];
	}

	public function awardBadge(string $uid, string $badge, ?int $courseId = null, ?string $day = null): void
	{
		if (!preg_match('/^[a-z0-9_]{3,40}$/', $badge)) {
			throw new ValidationException(['badge' => 'invalid badge id']);
		}
		$this->award($uid, 'badge', 0, $courseId, 'srv:badge:' . substr(hash('sha256', $uid . '|' . $badge), 0, 32), json_encode(['badge' => $badge]), $day);
	}

	/** Earned minus consumed streak freezes, capped at two held. */
	public function freezeStatus(string $uid): array
	{
		$this->reconcileFreezeConsumption($uid);
		return $this->freezeCounts($uid);
	}

	/** Raw freeze counts without triggering the time-based reconciliation. */
	private function freezeCounts(string $uid): array
	{
		$earned = $this->ledger->countKindForUser($uid, 'freeze_earned');
		$used = $this->ledger->countKindForUser($uid, 'freeze_used');
		return ['earned' => $earned, 'used' => $used, 'available' => max(0, min(2, $earned - $used))];
	}

	private function postReviewProgress(string $uid, ?int $courseId, string $activityDay): void
	{
		$streak = $this->streakCurrent($uid);
		if ($streak > 0 && $streak % 7 === 0) {
			$status = $this->freezeCounts($uid);
			if ($status['available'] < 2) {
				$this->award($uid, 'freeze_earned', 0, $courseId, 'srv:freeze-earned:' . substr(hash('sha256', $uid . '|' . $streak), 0, 32), json_encode(['streak' => $streak]), $activityDay);
			}
			$this->awardBadge($uid, 'streak_7', $courseId, $activityDay);
		}
		$goal = max(1, (int)$this->pref($uid, 'daily_goal'));
		if ($this->ledger->reviewCountForUserDay($uid, $activityDay) >= $goal) {
			$this->award($uid, 'daily_goal', 5, $courseId, 'srv:dailygoal:' . substr(hash('sha256', $uid . '|' . $activityDay), 0, 32), null, $activityDay);
		}
	}

	/**
	 * Consume held freezes for missed user-local days before a new activity.
	 * Ledger ids are insertion-ordered, not event-ordered: a delayed offline
	 * event can be older than rows synced before it, so the gap calculation
	 * must use the maximum real activity day rather than the newest row id.
	 */
	private function consumeFreezesForGap(string $uid, string $activityDay): void
	{
		if ($this->streaksOptedOut($uid)) {
			return;
		}
		$latest = null;
		foreach ($this->ledger->streakQualifyingDaysForUser($uid, max(1, (int)$this->pref($uid, 'daily_goal'))) as $day) {
			$day = (string)$day;
			if ($latest === null || $day > $latest) {
				$latest = $day;
			}
		}
		$available = $this->freezeCounts($uid)['available'];
		if ($latest === null || $available < 1) {
			return;
		}
		$tz = $this->clock->timezoneFor($uid);
		$last = \DateTimeImmutable::createFromFormat('!Y-m-d', $latest, $tz);
		$activity = \DateTimeImmutable::createFromFormat('!Y-m-d', $activityDay, $tz);
		if (!$last || !$activity) {
			return;
		}
		$missed = $last->modify('+1 day');
		while ($missed < $activity && $available > 0) {
			$this->award($uid, 'freeze_used', 0, null, 'srv:freeze-used:' . substr(hash('sha256', $uid . '|' . $missed->format('Y-m-d')), 0, 32), json_encode(['missed_day' => $missed->format('Y-m-d')]), $missed->format('Y-m-d'));
			$available--;
			$missed = $missed->modify('+1 day');
		}
	}

	private function xpOptedOut(string $uid): bool
	{
		return $this->pref($uid, 'gamification_off') === '1' || $this->pref($uid, 'xp_opt_out') === '1';
	}

	private function streaksOptedOut(string $uid): bool
	{
		return $this->pref($uid, 'gamification_off') === '1' || $this->pref($uid, 'streaks_opt_out') === '1';
	}

	private function pref(string $uid, string $key): string
	{
		$row = $this->prefs?->findForUserKey($uid, $key);
		return $row !== null ? (string)$row->getValue() : (\OCA\LearnCheck\Service\PreferenceService::DEFAULTS[$key] ?? '');
	}

	private function validatePseudonym(?string $name): ?string
	{
		if ($name === null || trim($name) === '') {
			return null;
		}
		$name = trim($name);
		if (!preg_match('/^[\pL\pN][\pL\pN ._-]{2,31}$/u', $name) || str_contains(strtolower($name), 'learner-')) {
			throw new ValidationException(['pseudonym' => '3–32 letters/numbers/spaces; reserved prefix not allowed']);
		}
		return $name;
	}


	private function isUniqueViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof \Throwable && $this->isUniqueViolation($previous);
	}

	private function pseudonym(string $uid, int $courseId): string
	{
		// Generated fallback names are random, not a uid hash: usernames are
		// often guessable, and an unsalted deterministic hash would let other
		// learners test whether a known account sits behind a board pseudonym.
		// Stability comes from the persisted opt-in row, not from derivability.
		return 'Learner-' . strtoupper(bin2hex(random_bytes(6)));
	}
}
