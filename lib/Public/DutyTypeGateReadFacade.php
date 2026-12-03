<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Public;

use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\ExtgateMapper;
use OCA\LearnCheck\Db\Ledger;
use OCA\LearnCheck\Db\LedgerMapper;
use Psr\Log\LoggerInterface;

/**
 * US-081 producer half — DutyCheck asks LearnCheck whether a user may be
 * assigned a duty type that is gated on training completion. The gate
 * configuration lives in `lrc_extgate` rows of kind `dc_dutytype` whose
 * `ext_ref` is the DutyCheck duty-type reference; each row names one
 * required course. Server-side contract, never public HTTP.
 *
 * Fail-open-with-audit semantics (US-081 AC-2): a deleted course or an
 * unreadable table must never brick DutyCheck scheduling. When the gate
 * cannot be evaluated, the verdict is `bypassed` — the consumer treats it
 * as pass — and the bypass is recorded in the append-only `lrc_ledger`
 * (kind `extgate_bypass`, zero points) plus the instance log. The audit
 * write itself is best-effort: a failed audit insert must not change the
 * verdict either.
 *
 * verdictFor('alice', '42') → [
 *   'required'           => bool,   // a gate is configured for this duty type
 *   'completed'          => bool,   // every required course validly completed
 *   'bypassed'           => bool,   // evaluation impossible → treat as pass
 *   'reason'             => string, // no_gate|satisfied|blocked|bypassed_course_missing|bypassed_error
 *   'requiredCourseIds'  => list<int>,
 *   'pendingCourseIds'   => list<int>,  // required but not (validly) completed
 *   'missingCourseIds'   => list<int>,  // configured but course deleted
 * ]
 */
class DutyTypeGateReadFacade
{
	public const FACADE_VERSION = 1;
	public const GATE_KIND = 'dc_dutytype';
	public const LEDGER_KIND_BYPASS = 'extgate_bypass';

	public function __construct(
		private readonly ExtgateMapper $extgates,
		private readonly CourseMapper $courses,
		private readonly LrcCompletionReadFacade $completions,
		private readonly LedgerMapper $ledger,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @return array{required:bool, completed:bool, bypassed:bool, reason:string,
	 *               requiredCourseIds:list<int>, pendingCourseIds:list<int>, missingCourseIds:list<int>}
	 */
	public function verdictFor(string $uid, string $dutyTypeRef): array
	{
		$base = [
			'required' => false,
			'completed' => false,
			'bypassed' => false,
			'reason' => 'no_gate',
			'requiredCourseIds' => [],
			'pendingCourseIds' => [],
			'missingCourseIds' => [],
		];
		if ($uid === '' || trim($dutyTypeRef) === '') {
			return $base;
		}

		try {
			$gates = $this->extgates->findByKindRef(self::GATE_KIND, $dutyTypeRef);
		} catch (\Throwable $e) {
			// Table missing half-way through an upgrade → fail open, audit.
			$this->auditBypass($uid, null, $dutyTypeRef, 'bypassed_error');
			$this->logger->warning('learncheck duty-type gate read failed', ['exception' => $e->getMessage()]);
			return array_merge($base, [
				'required' => true,
				'completed' => true,
				'bypassed' => true,
				'reason' => 'bypassed_error',
			]);
		}

		if ($gates === []) {
			return $base;
		}

		$required = [];
		$pending = [];
		$missing = [];
		$readError = false;
		foreach ($gates as $gate) {
			$courseId = (int)$gate->getCourseId();
			if ($courseId <= 0) {
				continue;
			}
			$required[] = $courseId;
			try {
				$course = $this->courses->findById($courseId);
			} catch (\Throwable) {
				$readError = true;
				continue;
			}
			if ($course === null) {
				// Deleted course must not brick scheduling (AC-2): drop it
				// from the requirement, but leave an audit trail.
				$missing[] = $courseId;
				$this->auditBypass($uid, $courseId, $dutyTypeRef, 'bypassed_course_missing');
				continue;
			}
			if (!$this->completions->hasCompleted($uid, $courseId)) {
				$pending[] = $courseId;
			}
		}

		$verdict = array_merge($base, [
			'required' => true,
			'requiredCourseIds' => $required,
			'pendingCourseIds' => $pending,
			'missingCourseIds' => $missing,
		]);

		if ($readError) {
			$this->auditBypass($uid, null, $dutyTypeRef, 'bypassed_error');
			$verdict['completed'] = true;
			$verdict['bypassed'] = true;
			$verdict['reason'] = 'bypassed_error';
			return $verdict;
		}

		if ($pending === []) {
			$verdict['completed'] = true;
			if ($missing !== []) {
				// Every surviving requirement is met, but part of the gate
				// silently rotted — surface that in the verdict.
				$verdict['bypassed'] = true;
				$verdict['reason'] = 'bypassed_course_missing';
			} else {
				$verdict['reason'] = 'satisfied';
			}
			return $verdict;
		}

		$verdict['reason'] = 'blocked';
		return $verdict;
	}

	/**
	 * Append-only audit row for a fail-open bypass. Best-effort by design:
	 * a ledger failure is logged but never escalates into the verdict path.
	 */
	private function auditBypass(string $uid, ?int $courseId, string $dutyTypeRef, string $reason): void
	{
		// best-effort: secondary audit write.
		try {
			$entry = new Ledger();
			$entry->setUserId($uid);
			$entry->setCourseId($courseId);
			$entry->setKind(self::LEDGER_KIND_BYPASS);
			$entry->setPayload((string)json_encode([
				'dutyTypeRef' => $dutyTypeRef,
				'reason' => $reason,
				'gateKind' => self::GATE_KIND,
			]));
			$entry->setPoints(0);
			$entry->setDay((new \DateTime())->format('Y-m-d'));
			$entry->setCreatedAt(new \DateTime());
			$this->ledger->insert($entry);
		} catch (\Throwable $e) {
			$this->logger->warning('learncheck extgate bypass audit write failed', ['exception' => $e->getMessage()]);
		}
	}
}
