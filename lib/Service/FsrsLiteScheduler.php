<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Cardstate;

/**
 * FSRS-lite scheduler (v1.1 L1): a compact stability/difficulty implementation
 * that preserves Leitner-compatible box projection for existing UI/readiness
 * consumers. It is intentionally deterministic and local-day aligned.
 *
 * This is not a claim of full upstream FSRS parity; the persisted stability,
 * difficulty and repetition counters make the state forward-compatible with a
 * full FSRS engine while already scheduling by memory stability rather than a
 * fixed ladder.
 */
final class FsrsLiteScheduler implements CardScheduler
{
	public const ENGINE_NAME = 'fsrs';

	public function schedule(Cardstate $state, bool $correct, \DateTimeInterface $now, \DateTimeZone $userTz): array
	{
		$stability = $state->getStability() ?? 1.0;
		$difficulty = $state->getDifficulty() ?? 5.0;
		$reps = $state->getReps() ?? 0;
		if ($correct) {
			$reps++;
			$difficulty = max(1.0, $difficulty - 0.25);
			$stability = min(365.0, $reps === 1 ? 1.2 : $stability * (1.35 + (10.0 - $difficulty) / 20.0));
		} else {
			$difficulty = min(10.0, $difficulty + 0.6);
			$stability = max(0.25, min(1.0, $stability * 0.35));
		}
		$intervalDays = max(0, (int)floor($stability));
		$local = \DateTimeImmutable::createFromInterface($now)->setTimezone($userTz)->setTime(0, 0);
		$due = $correct ? $local->modify('+' . max(1, $intervalDays) . ' days') : $local;
		// Box projection: keeps legacy dashboards meaningful while the real
		// scheduling signal lives in stability/difficulty/reps.
		$box = $correct ? min(LeitnerScheduler::MAX_BOX, max(1, (int)ceil(log(max(1.0, $stability + 1.0), 2)))) : 1;
		return [
			'box' => $box,
			'due_at' => $due,
			'stability' => round($stability, 4),
			'difficulty' => round($difficulty, 4),
			'reps' => $reps,
		];
	}
}
