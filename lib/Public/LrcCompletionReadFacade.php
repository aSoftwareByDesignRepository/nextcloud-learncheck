<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Public;

use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Db\CompletionMapper;

/**
 * Family integration producer half (§12.6): sibling apps (DutyCheck training
 * gates, ArbeitszeitCheck team compliance views) ask LearnCheck whether a
 * user completed a course. Server-side contract, never public HTTP.
 * Read-only on `lrc_completion`.
 *
 * Fail-closed on infrastructure errors: a half-upgraded LearnCheck or a
 * missing table must never 500 inside a sibling's request path — the
 * sibling decides its own degradation (DutyCheck: fail-open with audit).
 *
 * hasCompleted('alice', 7)        → bool (valid, non-expired completion)
 * completionFor('alice', 7)       → array|null (allow-listed fields only —
 *                                   never the verify token hash or cert keys)
 */
class LrcCompletionReadFacade
{
	public const FACADE_VERSION = 1;

	public function __construct(private readonly CompletionMapper $completions)
	{
	}

	/**
	 * True when the user holds a completion for the course that is not
	 * expired (validUntil null or in the future). Any error → false.
	 */
	public function hasCompleted(string $uid, int $courseId): bool
	{
		if ($uid === '' || $courseId <= 0) {
			return false;
		}
		try {
			$completion = $this->completions->findForUserCourse($uid, $courseId);
			return $completion !== null && $this->isValid($completion);
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Latest completion row for (user, course), allow-listed fields only.
	 * Null when no completion exists or the read fails. Consumers must
	 * check the `valid` flag — an expired certificate is still evidence
	 * of past training, just not of current qualification.
	 *
	 * @return array{completionId:int, courseId:int, courseTitle:?string,
	 *               score:?float, certId:?string, issuedAt:?string,
	 *               validUntil:?string, valid:bool, lateCompletion:bool}|null
	 */
	public function completionFor(string $uid, int $courseId): ?array
	{
		if ($uid === '' || $courseId <= 0) {
			return null;
		}
		try {
			$completion = $this->completions->findForUserCourse($uid, $courseId);
			if ($completion === null) {
				return null;
			}
			return [
				'completionId' => (int)$completion->getId(),
				'courseId' => (int)$completion->getCourseId(),
				'courseTitle' => $completion->getCourseTitle(),
				'score' => $completion->getScore(),
				'certId' => $completion->getCertId(),
				'issuedAt' => $completion->getIssuedAt()?->format(\DateTime::ATOM),
				'validUntil' => $completion->getValidUntil()?->format(\DateTime::ATOM),
				'valid' => $this->isValid($completion),
				'lateCompletion' => (int)$completion->getLateCompletion() === 1,
			];
		} catch (\Throwable) {
			return null;
		}
	}

	private function isValid(Completion $completion): bool
	{
		$validUntil = $completion->getValidUntil();
		return $validUntil === null || $validUntil > new \DateTime();
	}
}
