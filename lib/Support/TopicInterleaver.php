<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Support;

use OCA\LearnCheck\Db\Question;

final class TopicInterleaver
{
	public static function order(array $questions): array
	{
		$remaining = array_values($questions);
		$out = [];
		$previousTopic = null;
		while ($remaining !== []) {
			$chosen = 0;
			foreach ($remaining as $index => $question) {
				if ($previousTopic === null || self::topicKey($question) !== $previousTopic) {
					$chosen = $index;
					break;
				}
			}
			$question = $remaining[$chosen];
			array_splice($remaining, $chosen, 1);
			$out[] = $question;
			$previousTopic = self::topicKey($question);
		}
		return $out;
	}

	private static function topicKey(Question $question): string
	{
		$tags = json_decode($question->getTags() ?: '[]', true);
		if (is_array($tags)) {
			$tags = array_values(array_filter(array_map(static fn ($tag): string => mb_strtolower(trim((string)$tag)), $tags), static fn (string $tag): bool => $tag !== ''));
			sort($tags, SORT_STRING);
			if ($tags !== []) {
				return 'tag:' . $tags[0];
			}
		}
		return 'pool:' . (int)$question->getPoolId();
	}
}
