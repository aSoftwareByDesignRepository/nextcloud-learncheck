<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Cardstate;

/**
 * Leitner v1 (§10.4): boxes 1–5; correct → box+1 with interval
 * {1d,3d,7d,14d,30d}; wrong → box 1, due today. Intervals land on the
 * user-local day boundary so "due today" means the learner's day, not UTC.
 */
final class LeitnerScheduler implements CardScheduler
{
	public const MAX_BOX = 5;
	private const INTERVAL_DAYS = [1 => 1, 2 => 3, 3 => 7, 4 => 14, 5 => 30];

	public function schedule(Cardstate $state, bool $correct, \DateTimeInterface $now, \DateTimeZone $userTz): array
	{
		$box = $state->getBox();
		if ($correct) {
			$box = min(self::MAX_BOX, $box + 1);
		} else {
			$box = 1;
		}
		$local = \DateTimeImmutable::createFromInterface($now)->setTimezone($userTz)->setTime(0, 0);
		$due = $correct ? $local->modify('+' . self::INTERVAL_DAYS[$box] . ' days') : $local;
		return ['box' => $box, 'due_at' => $due];
	}

	/**
	 * Three-way recall-first self-grade (§10.9g L2): wrong/close/right map to
	 * Leitner box 1/2/3+. `3+` means a fully recalled card never drops below
	 * box 3, while an already stronger card still follows the normal increment.
	 *
	 * @return array{box:int, due_at:\DateTimeImmutable}
	 */
	public function scheduleSelfGrade(Cardstate $state, string $grade, \DateTimeInterface $now, \DateTimeZone $userTz): array
	{
		$box = match ($grade) {
			'wrong' => 1,
			'close' => 2,
			'right' => max(3, min(self::MAX_BOX, max(1, (int)$state->getBox()) + 1)),
			default => throw new \InvalidArgumentException('unknown recall self-grade'),
		};
		$local = \DateTimeImmutable::createFromInterface($now)->setTimezone($userTz)->setTime(0, 0);
		$due = $grade === 'wrong' ? $local : $local->modify('+' . self::INTERVAL_DAYS[$box] . ' days');
		return ['box' => $box, 'due_at' => $due];
	}

	/** First exposure: new cards enter box 1 due immediately. */
	public function initialDue(\DateTimeInterface $now, \DateTimeZone $userTz): \DateTimeImmutable
	{
		return \DateTimeImmutable::createFromInterface($now)->setTimezone($userTz);
	}
}
