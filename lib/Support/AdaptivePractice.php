<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Support;

/**
 * E1 adaptive-practice weighting (§10.9f). Difficulty is the pool-health
 * wrong rate in normalized 0..1 form; below twenty answers the contract
 * uses the neutral 0.5 fallback rather than fake precision.
 */
final class AdaptivePractice
{
	public const EVIDENCE_FLOOR = 20;
	public const UNSEEN_BOOST = 1.5;
	public const MAX_BOX = 5;

	public static function weight(?int $box, int $responseCount, int $correctCount): float
	{
		$unseen = $box === null || $box <= 0;
		$mastery = $unseen ? 0.0 : min(self::MAX_BOX, $box) / self::MAX_BOX;
		$difficulty = 0.5;
		if ($responseCount >= self::EVIDENCE_FLOOR) {
			$correctRatio = max(0.0, min(1.0, $correctCount / max(1, $responseCount)));
			$difficulty = 1.0 - $correctRatio;
		}
		return round((1.0 - $mastery) * $difficulty * ($unseen ? self::UNSEEN_BOOST : 1.0), 6);
	}
}
