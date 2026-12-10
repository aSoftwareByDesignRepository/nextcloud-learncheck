<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\ValidationException;

/**
 * Question scoring per §10.2 — pure functions over payload+answer.
 *
 * Result: ['correct' => bool|null, 'needs_review' => bool, 'auto_scored' => bool]
 *  - correct null + needs_review true → free-text fallback (NN-04: never a
 *    silent auto-fail).
 *
 * Mutation-test surface: every boundary is a named comparison so a flipped
 * operator is a failing test, not a silent scoring drift.
 */
final class ScoringService
{
	public const TYPES = ['single', 'multi', 'truefalse', 'freetext', 'numeric', 'ordering'];

	/**
	 * @param array<string,mixed> $payload question payload (per §10.2)
	 * @param mixed $answer learner answer (shape depends on type)
	 * @return array{correct:?bool,needs_review:bool,auto_scored:bool,matched_rule:?string}
	 */
	public function score(string $type, array $payload, mixed $answer): array
	{
		return match ($type) {
			'single' => $this->scoreSingle($payload, $answer),
			'multi' => $this->scoreMulti($payload, $answer),
			'truefalse' => $this->scoreTrueFalse($payload, $answer),
			'freetext' => $this->scoreFreeText($payload, $answer),
			'numeric' => $this->scoreNumeric($payload, $answer),
			'ordering' => $this->scoreOrdering($payload, $answer),
			default => throw new DomainException('invalid_type', 'Unknown question type: ' . $type, 422),
		};
	}

	// ── Type scorers ───────────────────────────────────────────────

	private function scoreSingle(array $payload, mixed $answer): array
	{
		$options = $payload['options'] ?? [];
		$chosen = is_array($answer) ? ($answer['option_id'] ?? $answer[0] ?? null) : $answer;
		$correct = null;
		foreach ($options as $opt) {
			if (($opt['correct'] ?? false) === true) {
				$correct = (string)($opt['id'] ?? '');
				break;
			}
		}
		$hit = $correct !== null && (string)$chosen === $correct;
		return $this->result($hit);
	}

	private function scoreMulti(array $payload, mixed $answer): array
	{
		$options = $payload['options'] ?? [];
		$selected = [];
		foreach ((array)$answer as $a) {
			$selected[] = is_array($a) ? (string)($a['id'] ?? $a['option_id'] ?? '') : (string)$a;
		}
		$correctSet = [];
		foreach ($options as $opt) {
			if (($opt['correct'] ?? false) === true) {
				$correctSet[] = (string)($opt['id'] ?? '');
			}
		}
		sort($selected);
		sort($correctSet);
		// All-or-nothing (v1): exact set equality.
		return $this->result($selected === $correctSet && $correctSet !== []);
	}

	private function scoreTrueFalse(array $payload, mixed $answer): array
	{
		$expected = (bool)($payload['correct'] ?? false);
		$given = is_array($answer) ? ($answer['value'] ?? null) : $answer;
		if (is_string($given)) {
			$given = in_array(strtolower($given), ['true', '1', 'yes'], true);
		}
		return $this->result(is_bool($given) && $given === $expected);
	}

	private function scoreFreeText(array $payload, mixed $answer): array
	{
		$text = is_array($answer) ? (string)($answer['text'] ?? '') : (string)$answer;
		if (trim($text) === '') {
			return $this->result(false);
		}
		$rules = (array)($payload['match'] ?? []);
		$accepted = (array)($payload['accepted'] ?? []);
		$threshold = isset($payload['similarity']) ? (float)$payload['similarity'] : null;

		$normalized = TextNormalizer::normalize($text, $rules);
		foreach ($accepted as $acc) {
			$target = TextNormalizer::normalize((string)$acc, $rules);
			if ($normalized === $target) {
				return $this->result(true, 'exact');
			}
		}
		if ($threshold !== null) {
			foreach ($accepted as $acc) {
				$target = TextNormalizer::normalize((string)$acc, $rules);
				if (TextNormalizer::similarity($normalized, $target) >= $threshold) {
					return $this->result(true, 'similarity');
				}
			}
		}
		// NN-04: unmatched free text is never auto-failed — review queue.
		return [
			'correct' => null,
			'needs_review' => true,
			'auto_scored' => false,
			'matched_rule' => null,
		];
	}

	private function scoreNumeric(array $payload, mixed $answer): array
	{
		$expected = (float)($payload['value'] ?? 0);
		$givenRaw = is_array($answer) ? ($answer['value'] ?? $answer['text'] ?? null) : $answer;
		if ($givenRaw === null || trim((string)$givenRaw) === '' || !is_numeric(str_replace(',', '.', trim((string)$givenRaw)))) {
			return $this->result(false);
		}
		$given = (float)str_replace(',', '.', trim((string)$givenRaw));
		$tol = (array)($payload['tolerance'] ?? []);
		$mode = (string)($tol['mode'] ?? 'abs');
		$amount = (float)($tol['amount'] ?? 0);
		$diff = abs($given - $expected);
		$limit = $mode === 'percent'
			? abs($expected) * $amount / 100.0
			: $amount;
		return $this->result($diff <= $limit);
	}

	private function scoreOrdering(array $payload, mixed $answer): array
	{
		$expected = array_map('strval', (array)($payload['items'] ?? []));
		$given = [];
		foreach ((array)$answer as $a) {
			$given[] = is_array($a) ? (string)($a['id'] ?? $a['item'] ?? '') : (string)$a;
		}
		return $this->result($given === $expected && $expected !== []);
	}

	private function result(bool $correct, ?string $rule = null): array
	{
		return [
			'correct' => $correct,
			'needs_review' => false,
			'auto_scored' => true,
			'matched_rule' => $rule,
		];
	}


	/**
	 * Learner-safe payload (§9 answer hiding): strips every secret that is
	 * only needed for scoring. Explanations/mnemonics are feedback and are
	 * never part of a pre-answer payload.
	 *
	 * Ordering items are deterministically shuffled with the attempt seed:
	 * the stored/scoring payload keeps the canonical order, while learners
	 * cannot infer correctness from the initial presentation order.
	 *
	 * @param array<string,mixed> $payload
	 * @return array<string,mixed>
	 */
	public function learnerPayload(string $type, array $payload, ?string $seed = null): array
	{
		$out = $payload;
		switch ($type) {
			case 'single':
			case 'multi':
				$out['options'] = array_map(static function ($opt) {
					if (!is_array($opt)) {
						return $opt;
					}
					unset($opt['correct'], $opt['explanation'], $opt['feedback'], $opt['misconception_code']);
					return $opt;
				}, (array)($out['options'] ?? []));
				break;
			case 'truefalse':
				unset($out['correct']);
				break;
			case 'freetext':
				unset($out['accepted'], $out['similarity']);
				break;
			case 'numeric':
				unset($out['value'], $out['tolerance']);
				break;
			case 'ordering':
				$items = array_values((array)($out['items'] ?? []));
				if ($seed !== null && count($items) > 1) {
					$items = $this->seededShuffle($items, $seed);
				}
				$out['items'] = $items;
				break;
		}
		unset($out['correct'], $out['accepted'], $out['value'], $out['tolerance'], $out['similarity'], $out['correct_answer'], $out['answer_key'], $out['mnemonic'], $out['explanation'], $out['remediation']);
		return $out;
	}

	/**
	 * Recall-first pre-commit payload: same learner-safe shape, but with the
	 * recognition surface removed. The stem/type stay visible; option text is
	 * released only by the explicit recall-reveal endpoint. This is a learning
	 * boundary for practice UX, not an exam secrecy boundary.
	 *
	 * @param array<string,mixed> $payload already learner-sanitized payload
	 * @return array<string,mixed>
	 */
	public function recallHiddenPayload(string $type, array $payload): array
	{
		$out = $payload;
		if ($type === 'single' || $type === 'multi') {
			$out['options'] = [];
		}
		return $out;
	}

	/**
	 * Canonical correct-answer representation for post-submit review and
	 * author tooling. Never expose this before the attempt policy allows it.
	 * @param array<string,mixed> $payload
	 */
	public function correctAnswer(string $type, array $payload): mixed
	{
		return match ($type) {
			'single' => array_values(array_map(static fn ($o) => (string)($o['id'] ?? ''), array_filter((array)($payload['options'] ?? []), static fn ($o) => is_array($o) && ($o['correct'] ?? false) === true)))[0] ?? null,
			'multi' => array_values(array_map(static fn ($o) => (string)($o['id'] ?? ''), array_filter((array)($payload['options'] ?? []), static fn ($o) => is_array($o) && ($o['correct'] ?? false) === true))),
			'truefalse' => (bool)($payload['correct'] ?? false),
			'freetext' => array_values((array)($payload['accepted'] ?? [])),
			'numeric' => ['value' => (float)($payload['value'] ?? 0), 'tolerance' => (array)($payload['tolerance'] ?? [])],
			'ordering' => array_values((array)($payload['items'] ?? [])),
			default => null,
		};
	}

	/**
	 * Partial credit shape for display only (scoring stays all-or-nothing):
	 * a multi-select answer that includes at least one correct option but
	 * does not equal the correct set. Drives the "Not quite" badge so a
	 * fully-wrong answer can honestly say "Incorrect" (first-run usability
	 * spec FM-02). Never true for single/truefalse (binary by nature).
	 */
	public function isPartial(string $type, array $payload, mixed $answer): bool
	{
		if ($type !== 'multi') {
			return false;
		}
		$selected = [];
		foreach ((array)$answer as $a) {
			$selected[] = is_array($a) ? (string)($a['id'] ?? $a['option_id'] ?? '') : (string)$a;
		}
		$correctSet = [];
		foreach ((array)($payload['options'] ?? []) as $opt) {
			if (is_array($opt) && ($opt['correct'] ?? false) === true) {
				$correctSet[] = (string)($opt['id'] ?? '');
			}
		}
		if ($correctSet === [] || $selected === []) {
			return false;
		}
		$hits = array_intersect($selected, $correctSet);
		if ($hits === []) {
			return false;
		}
		$sortedSelected = $selected;
		$sortedCorrect = $correctSet;
		sort($sortedSelected);
		sort($sortedCorrect);
		return $sortedSelected !== $sortedCorrect;
	}

	/** @param list<mixed> $items @return list<mixed> */
	private function seededShuffle(array $items, string $seed): array
	{
		$decorated = [];
		foreach ($items as $i => $item) {
			$decorated[] = ['k' => hash('sha256', $seed . '|' . $i . '|' . json_encode($item)), 'i' => $i, 'v' => $item];
		}
		usort($decorated, static fn ($a, $b) => [$a['k'], $a['i']] <=> [$b['k'], $b['i']]);
		return array_map(static fn ($x) => $x['v'], $decorated);
	}

	// ── Validation (author-side, shared by API + importer) ─────────

	/**
	 * Validate a question payload for $type. Throws ValidationException with
	 * a fields map — zero-correct-option questions never save (edge 19).
	 * @param array<string,mixed> $payload
	 */
	public function validatePayload(string $type, array $payload): void
	{
		if (!in_array($type, self::TYPES, true)) {
			throw new ValidationException(['type' => 'unknown question type']);
		}
		switch ($type) {
			case 'single':
				$this->requireOptions($payload, 2);
				$correct = $this->countCorrect($payload);
				if ($correct !== 1) {
					throw new ValidationException(['options' => 'single-choice needs exactly one correct option']);
				}
				break;
			case 'multi':
				$this->requireOptions($payload, 2);
				if ($this->countCorrect($payload) < 1) {
					throw new ValidationException(['options' => 'at least one option must be correct']);
				}
				break;
			case 'truefalse':
				if (!array_key_exists('correct', $payload)) {
					throw new ValidationException(['correct' => 'missing correct value']);
				}
				break;
			case 'freetext':
				$accepted = array_filter(array_map('trim', (array)($payload['accepted'] ?? [])), fn ($s) => $s !== '');
				if ($accepted === []) {
					throw new ValidationException(['accepted' => 'at least one accepted answer required']);
				}
				if (isset($payload['similarity']) && (!is_numeric($payload['similarity']) || $payload['similarity'] < 0 || $payload['similarity'] > 1)) {
					throw new ValidationException(['similarity' => 'threshold must be between 0 and 1']);
				}
				break;
			case 'numeric':
				if (!array_key_exists('value', $payload) || !is_numeric($payload['value'])) {
					throw new ValidationException(['value' => 'numeric expected value required']);
				}
				$tol = (array)($payload['tolerance'] ?? []);
				if (isset($tol['amount']) && (!is_numeric($tol['amount']) || $tol['amount'] < 0)) {
					throw new ValidationException(['tolerance' => 'tolerance must be >= 0']);
				}
				break;
			case 'ordering':
				$items = array_filter(array_map('strval', (array)($payload['items'] ?? [])), fn ($s) => trim($s) !== '');
				if (count($items) < 2) {
					throw new ValidationException(['items' => 'ordering needs at least two items']);
				}
				break;
		}
	}

	private function requireOptions(array $payload, int $min): void
	{
		$options = (array)($payload['options'] ?? []);
		if (count($options) < $min) {
			throw new ValidationException(['options' => "at least {$min} options required"]);
		}
		foreach ($options as $i => $opt) {
			if (trim((string)($opt['text'] ?? '')) === '' && empty($opt['media'])) {
				throw new ValidationException(['options' => 'every option needs text or media']);
			}
		}
	}

	private function countCorrect(array $payload): int
	{
		$n = 0;
		foreach ((array)($payload['options'] ?? []) as $opt) {
			if (($opt['correct'] ?? false) === true) {
				$n++;
			}
		}
		return $n;
	}
}
