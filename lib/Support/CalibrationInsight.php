<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Support;

/**
 * L4 calibration metric (§10.9g): confidence-vs-accuracy curve plus
 * tag-level overconfidence evidence. The tag insight is intentionally
 * suppressed until thirty confidence-marked answers exist; below that the
 * curve may be shown, but a few noisy answers must not become a diagnosis.
 */
final class CalibrationInsight
{
	public const MIN_CONFIDENCE_ANSWERS = 30;

	public static function init(): array
	{
		return [
			'buckets' => [
				0 => ['answers' => 0, 'correct' => 0],
				1 => ['answers' => 0, 'correct' => 0],
				2 => ['answers' => 0, 'correct' => 0],
			],
			'confidence_answers' => 0,
			'tags' => [],
		];
	}

	/** @param list<string> $tags */
	public static function add(array &$state, ?int $confidence, ?int $correct, array $tags = []): void
	{
		if ($confidence === null || $correct === null || $confidence < 0 || $confidence > 2) {
			return;
		}
		$isCorrect = $correct === 1;
		$state['buckets'][$confidence]['answers']++;
		$state['buckets'][$confidence]['correct'] += $isCorrect ? 1 : 0;
		$state['confidence_answers']++;

		foreach (self::uniqueTags($tags) as $tag) {
			$state['tags'][$tag] ??= [
				'answers' => 0,
				'correct' => 0,
				'high_confidence_answers' => 0,
				'high_confidence_correct' => 0,
				'confident_wrong' => 0,
			];
			$state['tags'][$tag]['answers']++;
			$state['tags'][$tag]['correct'] += $isCorrect ? 1 : 0;
			if ($confidence === 2) {
				$state['tags'][$tag]['high_confidence_answers']++;
				$state['tags'][$tag]['high_confidence_correct'] += $isCorrect ? 1 : 0;
				if (!$isCorrect) {
					$state['tags'][$tag]['confident_wrong']++;
				}
			}
		}
	}

	public static function finish(array $state): array
	{
		$labels = [0 => 'low', 1 => 'medium', 2 => 'high'];
		$buckets = [];
		foreach ($state['buckets'] as $confidence => $bucket) {
			$accuracy = $bucket['answers'] > 0 ? $bucket['correct'] / $bucket['answers'] : null;
			$expected = ($confidence + 1) / 3;
			$buckets[] = [
				'confidence' => $confidence,
				'label' => $labels[$confidence],
				'answers' => $bucket['answers'],
				'accuracy' => $accuracy === null ? null : round($accuracy, 4),
				'calibration_gap' => $accuracy === null ? null : round($accuracy - $expected, 4),
			];
		}

		$confidenceAnswers = (int)$state['confidence_answers'];
		$sufficient = $confidenceAnswers >= self::MIN_CONFIDENCE_ANSWERS;
		$tags = [];
		if ($sufficient) {
			foreach ($state['tags'] as $tag => $s) {
				if ($s['confident_wrong'] < 1) {
					continue;
				}
				$tags[] = [
					'tag' => $tag,
					'answers' => $s['answers'],
					'accuracy' => round($s['correct'] / max(1, $s['answers']), 4),
					'high_confidence_answers' => $s['high_confidence_answers'],
					'high_confidence_accuracy' => round($s['high_confidence_correct'] / max(1, $s['high_confidence_answers']), 4),
					'confident_wrong' => $s['confident_wrong'],
				];
			}
			usort($tags, static function (array $a, array $b): int {
				return ($b['confident_wrong'] <=> $a['confident_wrong'])
					?: ($a['high_confidence_accuracy'] <=> $b['high_confidence_accuracy'])
					?: strcasecmp($a['tag'], $b['tag']);
			});
		}

		return [
			'buckets' => $buckets,
			'confidence_answers' => $confidenceAnswers,
			'required_confidence_answers' => self::MIN_CONFIDENCE_ANSWERS,
			'sufficient_data' => $sufficient,
			'overconfident_tags' => $tags,
		];
	}

	/** @return list<string> */
	public static function tagsFromJson(?string $json): array
	{
		if ($json === null || trim($json) === '') {
			return [];
		}
		$decoded = json_decode($json, true);
		if (!is_array($decoded)) {
			return [];
		}
		$tags = [];
		foreach ($decoded as $value) {
			if (is_string($value) || is_numeric($value)) {
				$tags[] = (string)$value;
			}
		}
		return $tags;
	}

	/** @param list<string> $tags @return list<string> */
	private static function uniqueTags(array $tags): array
	{
		$out = [];
		foreach ($tags as $tag) {
			$tag = trim((string)$tag);
			if ($tag !== '') {
				$out[$tag] = true;
			}
		}
		return array_keys($out);
	}
}
