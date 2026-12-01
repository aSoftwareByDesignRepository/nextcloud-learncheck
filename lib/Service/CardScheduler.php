<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Cardstate;

/**
 * Spaced-repetition engine contract (§10.9g L1): the engine is recorded per
 * cardstate so history replays cleanly when a learner swaps engines (FSRS
 * slots in behind this interface in v1.1 without a data migration).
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
}
