<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Support;

/**
 * Deterministic `lsp1` practice-session composition engine.
 *
 * This class is intentionally pure: all evidence facts are supplied by
 * SessionPlanService and the algorithm neither reads nor writes application
 * state. Keeping the scoring/reordering core pure makes the specified replay
 * vectors executable without a database.
 */
final class SessionPlanner
{
	public const VERSION = 'lsp1';

	private const REASON_PRECEDENCE = ['due', 'weak_objective', 'new', 'maintenance', 'transfer'];

	/**
	 * Score one candidate exactly according to the lsp1 mode table.
	 *
	 * @param array<string,mixed> $candidate
	 * @param array<int,array{state:string,mastery_score:?float,threshold:int,archived:bool}> $objectiveStates
	 * @return array{total:float,contributions:array{due:float,weak_objective:float,new:float,maintenance:float,transfer:float},difficulty_points:float}
	 */
	public static function scoreCandidate(array $candidate, array $objectiveStates, string $mode, bool $adaptive, int $generatedAt): array
	{
		$dueAt = $candidate['due_at_unix'] ?? null;
		$isDue = $dueAt !== null && (int)$dueAt <= $generatedAt;
		$duePoints = $isDue ? ($mode === 'challenge' ? 80.0 : 100.0) : 0.0;

		$weakPoints = 0.0;
		if ($adaptive) {
			$weakBase = match ($mode) {
				'guided' => 60.0,
				'challenge' => 100.0,
				default => 80.0,
			};
			foreach (($candidate['objective_ids'] ?? []) as $objectiveId) {
				$objective = $objectiveStates[(int)$objectiveId] ?? null;
				if ($objective === null || $objective['archived'] || !in_array($objective['state'], ['needs_review', 'decaying'], true)) {
					continue;
				}
				$threshold = max(1, (int)$objective['threshold']);
				$score = $objective['mastery_score'];
				$need = $score === null ? 1.0 : ($threshold - (float)$score) / $threshold;
				$need = max(0.0, min(1.0, $need));
				$weakPoints = max($weakPoints, $weakBase * $need);
			}
		}

		$hasResponses = (bool)($candidate['has_response'] ?? false);
		$newPoints = !$hasResponses
			? ($mode === 'guided' ? 40.0 : 30.0)
			: 0.0;
		$maintenancePoints = ($hasResponses && !$isDue)
			? ($mode === 'challenge' ? 15.0 : 10.0)
			: 0.0;

		$difficultyPoints = 0.0;
		if ($adaptive && $mode !== 'guided') {
			$difficulty = $candidate['difficulty'] === null ? 5.0 : (float)$candidate['difficulty'];
			$excess = max(0.0, $difficulty - 5.0);
			$difficultyPoints = $mode === 'challenge'
				? min(20.0, $excess * 4.0)
				: min(10.0, $excess * 2.0);
		}

		$contributions = [
			'due' => $duePoints,
			'weak_objective' => $weakPoints,
			'new' => $newPoints,
			'maintenance' => $maintenancePoints,
			'transfer' => 0.0,
		];
		return [
			'total' => $duePoints + $weakPoints + $newPoints + $maintenancePoints + $difficultyPoints,
			'contributions' => $contributions,
			'difficulty_points' => $difficultyPoints,
		];
	}

	/**
	 * Compose the deterministic lsp1 wire object.
	 *
	 * Required input keys are produced by SessionPlanService; no hidden clock,
	 * random source, or database state is consulted here.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public static function compose(array $input): array
	{
		$generatedAt = (int)$input['generated_at_unix'];
		$mode = (string)$input['mode'];
		$requestedSize = (int)$input['requested_size'];
		$effectiveSize = (int)$input['effective_size'];
		$adaptive = (bool)$input['adaptive'];
		$interleave = (bool)$input['interleave'];
		$seedPayload = [
			(string)$input['user_id'],
			(int)$input['course_id'],
			(string)$input['user_local_day'],
			$requestedSize,
			$mode,
			$input['module_id'] === null ? null : (int)$input['module_id'],
			$input['pool_id'] === null ? null : (int)$input['pool_id'],
			$input['objective_id'] === null ? null : (int)$input['objective_id'],
			(bool)$input['include_prereqs'],
		];
		$encoded = json_encode($seedPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($encoded === false) {
			throw new \RuntimeException('lsp1 seed canonical JSON encoding failed');
		}
		$seed = hash('sha256', $encoded);

		$ranked = [];
		foreach (($input['candidates'] ?? []) as $candidate) {
			$objectiveIds = array_values(array_unique(array_map('intval', $candidate['objective_ids'] ?? [])));
			sort($objectiveIds, SORT_NUMERIC);
			$score = self::scoreCandidate($candidate, $input['objective_states'] ?? [], $mode, $adaptive, $generatedAt);
			$questionId = (int)$candidate['question_id'];
			$ranked[] = [
				'question_id' => $questionId,
				'pool_id' => (int)$candidate['pool_id'],
				'objective_ids' => $objectiveIds,
				'recall_first' => (bool)($candidate['recall_first'] ?? false),
				'score' => $score['total'],
				'contributions' => $score['contributions'],
				'tie_hash' => hash('sha256', $seed . ':' . $questionId),
				'topic_key' => self::topicKey((int)$candidate['pool_id'], $objectiveIds),
			];
		}

		usort($ranked, static function (array $a, array $b): int {
			if ($a['score'] !== $b['score']) {
				return $a['score'] > $b['score'] ? -1 : 1;
			}
			$byHash = strcmp((string)$a['tie_hash'], (string)$b['tie_hash']);
			if ($byHash !== 0) {
				return $byHash;
			}
			return $a['question_id'] <=> $b['question_id'];
		});

		$selected = array_slice($ranked, 0, max(0, $effectiveSize));
		$ordered = $interleave ? self::greedyInterleave($selected) : $selected;
		$composition = [
			'due' => 0,
			'weak_objective' => 0,
			'new' => 0,
			'maintenance' => 0,
			'transfer' => 0,
		];
		$items = [];
		foreach ($ordered as $row) {
			$reason = self::primaryReason($row['contributions']);
			$composition[$reason]++;
			$items[] = [
				'question_id' => $row['question_id'],
				'pool_id' => $row['pool_id'],
				'objective_ids' => $row['objective_ids'],
				'reason' => $reason,
				'recall_first' => $row['recall_first'],
			];
		}

		$excluded = $input['excluded'] ?? [];
		$excluded['cap_truncated'] = (int)($input['cap_truncated'] ?? 0);
		$itemCount = count($items);
		$scopeRecallFirst = (bool)($input['scope_recall_first'] ?? false);
		$allRecallFirst = $items !== [];
		foreach ($items as $item) {
			$allRecallFirst = $allRecallFirst && $item['recall_first'];
		}
		return [
			'plan_version' => self::VERSION,
			'generated_at' => gmdate('Y-m-d\\TH:i:s+00:00', $generatedAt),
			'seed' => $seed,
			'course_id' => (int)$input['course_id'],
			'size' => $itemCount,
			'requested_size' => $requestedSize,
			'partial' => $itemCount < $requestedSize,
			'mode' => $mode,
			'recall_first' => $items === [] ? $scopeRecallFirst : $allRecallFirst,
			'adaptive' => $adaptive,
			'interleave' => $interleave,
			'composition' => $composition,
			'ordering' => [
				'interleaving_enabled' => $interleave,
				'cross_topic_switches' => self::crossTopicSwitches($ordered),
			],
			'items' => $items,
			'excluded' => [
				'exam_pool_questions' => (int)($excluded['exam_pool_questions'] ?? 0),
				'inactive_questions' => (int)($excluded['inactive_questions'] ?? 0),
				'cap_truncated' => (int)($excluded['cap_truncated'] ?? 0),
			],
		];
	}

	/** @param array{due:float,weak_objective:float,new:float,maintenance:float,transfer:float} $contributions */
	private static function primaryReason(array $contributions): string
	{
		$best = 'transfer';
		$bestValue = -1.0;
		foreach (self::REASON_PRECEDENCE as $reason) {
			$value = (float)($contributions[$reason] ?? 0.0);
			if ($value > $bestValue) {
				$best = $reason;
				$bestValue = $value;
			}
		}
		return $best;
	}

	/** @param list<int> $objectiveIds */
	private static function topicKey(int $poolId, array $objectiveIds): string
	{
		return $objectiveIds !== [] ? 'objective:' . $objectiveIds[0] : 'pool:' . $poolId;
	}

	/**
	 * Greedy deterministic reordering: at every position choose the highest
	 * ranked remaining item whose topic differs from the previous topic. If no
	 * differing topic remains, the highest ranked remaining item wins.
	 *
	 * @param list<array<string,mixed>> $ranked
	 * @return list<array<string,mixed>>
	 */
	private static function greedyInterleave(array $ranked): array
	{
		$remaining = array_values($ranked);
		$out = [];
		$previousTopic = null;
		while ($remaining !== []) {
			$chosen = 0;
			foreach ($remaining as $index => $row) {
				if ($previousTopic === null || $row['topic_key'] !== $previousTopic) {
					$chosen = $index;
					break;
				}
			}
			$row = $remaining[$chosen];
			array_splice($remaining, $chosen, 1);
			$out[] = $row;
			$previousTopic = $row['topic_key'];
		}
		return $out;
	}

	/** @param list<array<string,mixed>> $ordered */
	private static function crossTopicSwitches(array $ordered): int
	{
		$count = 0;
		$previous = null;
		foreach ($ordered as $row) {
			if ($previous !== null && $row['topic_key'] !== $previous) {
				$count++;
			}
			$previous = $row['topic_key'];
		}
		return $count;
	}
}
