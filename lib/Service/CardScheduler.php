<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Cardstate;

/**
 * Spaced-repetition engine contract (§10.9g L1/L2): the engine is recorded per
 * cardstate so history replays cleanly when a learner swaps engines. L2
 * self-grades map to distinct spacing outcomes without weakening the binary
 * correctness fact.
 */
interface CardScheduler
{
	public const ENGINE = 'leitner';

	/**
	 * Compute the next box + due instant after a review event.
	 *
	 * @return array{box:int, due_at:\DateTimeImmutable}
	 */
	public function schedule(Cardstate $state, bool $correct, \DateTimeInterface $now, \DateTimeZone $userTz): array;

	/**
	 * Compute the next box + due instant for a three-way self-grade.
	 * Legacy two-way reviews without a grade stay on schedule().
	 *
	 * @param string $grade wrong|close|right
	 * @return array{box:int, due_at:\DateTimeImmutable}
	 */
	public function scheduleSelfGrade(Cardstate $state, string $grade, \DateTimeInterface $now, \DateTimeZone $userTz): array;
}
