<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Pref;
use OCA\LearnCheck\Db\PrefMapper;
use OCA\LearnCheck\Exception\ValidationException;

/**
 * Per-learner preferences (§10.9f). Keys are allowlisted because these values
 * steer security/privacy-relevant UX and scheduling behavior; unknown keys are
 * rejected rather than silently persisted.
 */
class PreferenceService
{
	public const DEFAULTS = [
		'editor_mode' => 'auto',
		'srs_engine' => 'leitner',
		'daily_goal' => '10',
		'gamification_off' => '0',
		'streaks_opt_out' => '0',
		'xp_opt_out' => '0',
		'leaderboard_opt_out' => '0',
		'reminder_time' => '',
		'accessibility_large_text' => '0',
		'accessibility_reduced_motion' => '0',
		'confidence_capture' => '1',
		'low_load' => '0',
		'hidden_course_ids' => '',
	];

	public function __construct(
		private readonly PrefMapper $prefs,
		private readonly ?CourseService $courses = null,
		private readonly ?ObligationService $obligations = null,
	) {
	}

	/** @return array<string,string> */
	public function all(string $uid): array
	{
		return array_merge(self::DEFAULTS, $this->prefs->valuesForUser($uid));
	}

	/** @param array<string,mixed> $values @return array<string,string> */
	public function update(string $uid, array $values): array
	{
		$validated = [];
		foreach ($values as $key => $value) {
			if (!array_key_exists((string)$key, self::DEFAULTS)) {
				throw new ValidationException(['preferences' => 'unknown preference: ' . (string)$key]);
			}
			$validated[(string)$key] = $this->validate($uid, (string)$key, $value);
		}

		foreach ($validated as $key => $value) {
			$row = $this->prefs->findForUserKey($uid, $key) ?? new Pref();
			$row->setUserId($uid);
			$row->setKey($key);
			$row->setValue($value);
			$row->setUpdatedAt(new \DateTime());
			if ($row->getId() === null) {
				try {
					$this->prefs->insert($row);
					continue;
				} catch (\Throwable $e) {
					// Two first writes race on lrc_pref_uq: the loser adopts
					// the winner's row and updates it instead of failing.
					$winner = $this->prefs->findForUserKey($uid, $key);
					if ($winner === null) {
						throw $e;
					}
					$winner->setValue($value);
					$winner->setUpdatedAt(new \DateTime());
					$row = $winner;
				}
			}
			$this->prefs->update($row);
		}
		return $this->all($uid);
	}

	public function get(string $uid, string $key): string
	{
		if (!array_key_exists($key, self::DEFAULTS)) {
			return '';
		}
		return $this->all($uid)[$key];
	}

	public function lowLoadEnabled(string $uid): bool
	{
		return $this->get($uid, 'low_load') === '1';
	}

	/**
	 * FM-07 (test-v2 slice): parsed hidden-course preference as int list.
	 *
	 * @return list<int>
	 */
	public function hiddenCourseIds(string $uid): array
	{
		$raw = $this->get($uid, 'hidden_course_ids');
		if ($raw === '') {
			return [];
		}
		return array_values(array_map('intval', explode(',', $raw)));
	}

	public function confidenceCaptureEnabled(string $uid): bool
	{
		return !$this->lowLoadEnabled($uid) && $this->get($uid, 'confidence_capture') === '1';
	}

	private function validate(string $uid, string $key, mixed $value): string
	{
		$value = trim((string)$value);
		return match ($key) {
			'editor_mode' => in_array($value, ['auto', 'rich', 'markdown'], true) ? $value : throw new ValidationException(['editor_mode' => 'auto, rich or markdown']),
			'srs_engine' => in_array($value, ['leitner', 'fsrs'], true) ? $value : throw new ValidationException(['srs_engine' => 'leitner or fsrs']),
			'daily_goal' => (string)max(1, min(200, (int)$value)),
			'gamification_off', 'streaks_opt_out', 'xp_opt_out', 'leaderboard_opt_out', 'accessibility_large_text', 'accessibility_reduced_motion', 'confidence_capture', 'low_load' => in_array($value, ['1', 'true', 'yes', 'on'], true) ? '1' : '0',
			'reminder_time' => $value === '' || preg_match('/^([01]\\d|2[0-3]):[0-5]\\d$/', $value) ? $value : throw new ValidationException(['reminder_time' => 'HH:MM or empty']),
			'hidden_course_ids' => $this->validateHiddenCourseIds($uid, $value),
			default => throw new ValidationException(['preferences' => 'unknown preference']),
		};
	}

	/**
	 * Digits/commas only; ids that are not a visible course or that belong to
	 * an obligated course are silently dropped — never a 422, which would be
	 * an existence/compliance oracle (FM-07). Capped at 500 ids (AS-05).
	 */
	private function validateHiddenCourseIds(string $uid, string $value): string
	{
		if ($value === '') {
			return '';
		}
		if (!preg_match('/^\d+(,\s*\d+)*$/', $value)) {
			throw new ValidationException(['hidden_course_ids' => 'comma-separated course ids']);
		}
		$ids = array_values(array_unique(array_map('intval', preg_split('/,\s*/', $value))));
		sort($ids);
		if ($this->courses !== null && $uid !== '') {
			$visible = [];
			foreach ($this->courses->listFor($uid) as $course) {
				$visible[(int)$course->getId()] = true;
			}
			$obligated = $this->obligations !== null
				? array_fill_keys($this->obligations->obligatedCourseIds($uid), true)
				: [];
			$ids = array_values(array_filter($ids, static function (int $id) use ($visible, $obligated): bool {
				return isset($visible[$id]) && !isset($obligated[$id]);
			}));
		}
		if (count($ids) > 500) {
			$ids = array_slice($ids, 0, 500);
		}
		return implode(',', $ids);
	}
}
