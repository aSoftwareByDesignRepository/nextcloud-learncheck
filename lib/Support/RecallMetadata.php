<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Support;

use OCA\LearnCheck\Exception\ValidationException;

/**
 * Recall-first metadata contract (§11.5). The final answer remains the scored
 * answer; this only records how the learner arrived at it. Raw typed recall
 * text is deliberately never accepted into persistence for any question type:
 * for freetext the answer itself is the retrieval artifact, and for every other
 * type the server must strip it (FM-05 security no-no).
 */
final class RecallMetadata
{
	public const MODES = [
		'mental_commit',
		'typed_recall',
		'reveal_without_commit',
		'self_grade',
		'not_applicable',
	];

	/**
	 * Question types whose answer surface can be hidden behind a recall gate.
	 * numeric/freetext already require generation, and ordering relies on its
	 * items being visible, so those fall back to normal rendering (AC-104-5).
	 */
	public const RECALL_FIRST_TYPES = ['single', 'multi', 'truefalse'];

	public static function supports(string $questionType): bool
	{
		return in_array($questionType, self::RECALL_FIRST_TYPES, true);
	}

	/**
	 * Validate and normalize the additive `recall` object.
	 *
	 * @param mixed $raw Client-supplied value (null when omitted).
	 * @return array{mode:string,committed:bool,options_revealed:bool}|null
	 * @throws ValidationException on malformed input or exam attempts.
	 */
	public static function normalize(mixed $raw, string $questionType, bool $isExam): ?array
	{
		if ($raw === null) {
			return null;
		}
		if ($isExam) {
			// Exams use the standardized state machine only (AC-104-4).
			throw new ValidationException(['recall' => 'recall metadata is not allowed for exams']);
		}
		if (!is_array($raw)) {
			throw new ValidationException(['recall' => 'recall must be an object']);
		}
		$mode = isset($raw['mode']) ? (string)$raw['mode'] : '';
		if (!in_array($mode, self::MODES, true)) {
			throw new ValidationException(['recall.mode' => 'unknown recall mode']);
		}
		$committed = self::boolValue($raw['committed'] ?? false);
		$revealed = self::boolValue($raw['options_revealed'] ?? false);

		if ($mode === 'mental_commit' || $mode === 'typed_recall') {
			if (!$committed) {
				throw new ValidationException(['recall.committed' => 'must be true for a committed recall']);
			}
		}
		if ($mode === 'reveal_without_commit' && $committed) {
			throw new ValidationException(['recall.committed' => 'must be false when revealing without commit']);
		}
		if ($mode === 'not_applicable') {
			// Explicit no-op: don't persist meaningless metadata.
			return null;
		}

		// `recall_text` is never copied, regardless of question type.
		return [
			'mode' => $mode,
			'committed' => $committed,
			'options_revealed' => $revealed,
		];
	}

	private static function boolValue(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if ($value === 1 || $value === '1' || $value === 'true') {
			return true;
		}
		if ($value === 0 || $value === '0' || $value === 'false' || $value === null) {
			return false;
		}
		throw new ValidationException(['recall' => 'committed/options_revealed must be booleans']);
	}
}
