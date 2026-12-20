<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Db\ObligationMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Integration\TasksBridge;
use OCP\IURLGenerator;

/**
 * Obligations (§10.9d): per-user duty rows fanned out from assignments.
 *
 * `done` is the legacy stored label for the spec's `completed` state; the
 * lifecycle implemented here is scheduled → open → in_progress → done, with
 * overdue/expired_renewal as actionable escalation states. Voluntary
 * assignments additionally support terminal `declined`. Rows are immutable per
 * training window: renewal creates the next cycle row instead of rewriting the
 * completed one, while `removed_from_status` lets group leave/rejoin reconcile
 * without losing the original lifecycle state.
 */
class ObligationService
{
	public const STATUS_SCHEDULED = 'scheduled';
	public const STATUS_OPEN = 'open';
	public const STATUS_IN_PROGRESS = 'in_progress';
	public const STATUS_DONE = 'done';
	public const STATUS_OVERDUE = 'overdue';
	public const STATUS_EXPIRED_RENEWAL = 'expired_renewal';
	public const STATUS_DECLINED = 'declined';
	public const STATUS_WAIVED = 'waived';
	public const STATUS_REMOVED = 'removed';

	private const ACTIONABLE_STATUSES = [
		self::STATUS_OPEN,
		self::STATUS_IN_PROGRESS,
		self::STATUS_OVERDUE,
		self::STATUS_EXPIRED_RENEWAL,
	];

	private const RESTORABLE_STATUSES = [
		self::STATUS_SCHEDULED,
		self::STATUS_OPEN,
		self::STATUS_IN_PROGRESS,
		self::STATUS_DONE,
		self::STATUS_OVERDUE,
		self::STATUS_EXPIRED_RENEWAL,
	];

	public function __construct(
		private readonly ObligationMapper $obligations,
		private readonly AssignmentMapper $assignments,
		private readonly CompletionMapper $completions,
		private readonly AssignmentTargetResolver $targetResolver,
		private readonly AssignmentAuthorizationService $assignmentAuthorization,
		private readonly TasksBridge $tasks,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	/** Fan out obligations to every resolved target; idempotent per concrete window. */
	public function fanOut(int $assignmentId): int
	{
		$assignment = $this->assignments->findById($assignmentId);
		if ($assignment === null || $assignment->getActive() !== 1) {
			return 0;
		}
		$now = new \DateTime();
		$windowStart = $this->initialWindowStart($assignment, $now);
		$created = 0;
		foreach ($this->targetResolver->resolve($assignment) as $uid) {
			$existing = $this->obligations->findForUserWindow($uid, $assignmentId, $windowStart);
			if ($existing !== null) {
				if ($existing->getStatus() === self::STATUS_REMOVED) {
					$this->reactivateRemoved($existing, $now);
				}
				continue;
			}
			$o = new Obligation();
			$o->setAssignmentId($assignmentId);
			$o->setUserId($uid);
			$o->setStatus($windowStart > $now ? self::STATUS_SCHEDULED : self::STATUS_OPEN);
			$o->setWindowStart($windowStart);
			$o->setWindowDue($assignment->getDueAt());
			$o->setCycle(1);
			$o->setCreatedAt($now);
			$o->setUpdatedAt($now);
			// Prior completion satisfies the duty at fan-out — otherwise a
			// user who already passed would sit "open"/"overdue" forever.
			$existingCompletion = $this->completions->findForUserCourse($uid, (int)$assignment->getCourseId());
			if ($existingCompletion !== null
				&& ($existingCompletion->getValidUntil() === null || $existingCompletion->getValidUntil() > $now)
				&& $now >= $windowStart) {
				$o->setStatus(self::STATUS_DONE);
				$o->setCompletedAt($now);
				$o->setCompletionId((int)$existingCompletion->getId());
			}
			if ($this->insertIdempotently($o)) {
				$this->createTaskForObligation($assignment, $o);
				$created++;
			} else {
				// A concurrent reconcile/fan-out won the unique-key race. If that
				// row is the rejoin-restored row, leave it alone; never duplicate it.
				$winner = $this->obligations->findForUserWindow($uid, $assignmentId, $windowStart);
				if ($winner !== null && $winner->getStatus() === self::STATUS_REMOVED) {
					$this->reactivateRemoved($winner, $now);
				}
			}
		}
		return $created;
	}

	/** Reconcile group churn without losing lifecycle state on leave/rejoin races. */
	public function reconcile(int $assignmentId): void
	{
		$assignment = $this->assignments->findById($assignmentId);
		if ($assignment === null) {
			return;
		}
		$now = new \DateTime();
		$targets = array_flip($this->targetResolver->resolve($assignment));
		foreach ($this->obligations->findByAssignment($assignmentId) as $o) {
			if (isset($targets[$o->getUserId()])) {
				if ($assignment->getActive() === 1 && $o->getStatus() === self::STATUS_REMOVED) {
					$this->reactivateRemoved($o, $now);
				}
				continue;
			}
			// Declined and waived are recorded decisions, not target membership
			// state. They must survive leave/rejoin exactly as written.
			if (in_array($o->getStatus(), [self::STATUS_REMOVED, self::STATUS_DECLINED, self::STATUS_WAIVED], true)) {
				continue;
			}
			$o->setRemovedFromStatus($o->getStatus());
			$o->setStatus(self::STATUS_REMOVED);
			$o->setUpdatedAt($now);
			$this->obligations->update($o);
		}
		$this->fanOut($assignmentId);
	}

	/**
	 * Completion hook: mark the current actionable window done when completion
	 * happens inside it. Scheduled windows deliberately cannot be completed early
	 * (edge 50); terminal declined/waived rows are never revived.
	 */
	public function onCourseCompleted(string $uid, int $courseId, ?int $completionId = null): void
	{
		$now = new \DateTime();
		foreach ($this->assignments->findByCourse($courseId) as $assignment) {
			if ($assignment->getActive() !== 1) {
				continue;
			}
			$o = $this->obligations->findForUser($uid, (int)$assignment->getId());
			if ($o === null) {
				continue;
			}
			if ($o->getStatus() === self::STATUS_DONE) {
				// A learner may redo the course before the renewal window opens.
				// Keep the obligation done, but point it at the newest completion so
				// the next re-arm is calculated from the newest validity horizon.
				$this->refreshDoneCompletionReference($o, $completionId, $now);
				continue;
			}
			if (!in_array($o->getStatus(), self::ACTIONABLE_STATUSES, true)) {
				continue;
			}
			$start = $o->getWindowStart();
			if ($start === null || $now >= $start) {
				$o->setStatus(self::STATUS_DONE);
				$o->setCompletedAt($now);
				$o->setCompletionId($completionId);
				$o->setUpdatedAt($now);
				$this->obligations->update($o);
			}
		}
	}

	/** Hourly sweep: scheduled activation, overdue/expired flip, renewal re-arm. */
	public function sweep(): array
	{
		$now = new \DateTime();
		$result = ['activated' => 0, 'overdue' => 0, 'expired_renewal' => 0, 'renewed' => 0];

		foreach ($this->obligations->findScheduledReady($now->format('Y-m-d H:i:s')) as $o) {
			$o->setStatus(self::STATUS_OPEN);
			$o->setUpdatedAt($now);
			$this->obligations->update($o);
			$result['activated']++;
		}

		$assignmentCache = [];
		foreach ($this->obligations->findDueBefore($now->format('Y-m-d H:i:s')) as $o) {
			$assignmentId = (int)$o->getAssignmentId();
			if (!array_key_exists($assignmentId, $assignmentCache)) {
				$assignmentCache[$assignmentId] = $this->assignments->findById($assignmentId);
			}
			$assignment = $assignmentCache[$assignmentId];
			if (!$assignment instanceof Assignment || $assignment->getActive() !== 1 || $assignment->getMandatory() !== 1) {
				continue; // voluntary invitations never escalate or become overdue
			}
			if ($o->getCycle() > 1) {
				$o->setStatus(self::STATUS_EXPIRED_RENEWAL);
				$result['expired_renewal']++;
			} else {
				$o->setStatus(self::STATUS_OVERDUE);
				$result['overdue']++;
			}
			$o->setUpdatedAt($now);
			$this->obligations->update($o);
		}

		foreach ($this->assignments->findActive() as $assignment) {
			foreach ($this->latestDoneRowsByUser((int)$assignment->getId()) as $doneRow) {
				$renewal = $this->buildRenewalRow($assignment, $doneRow, $now);
				if ($renewal !== null && $this->insertIdempotently($renewal)) {
					$this->createTaskForObligation($assignment, $renewal);
					$result['renewed']++;
				}
			}
		}
		return $result;
	}

	/** @return list<Obligation> active/actionable rows for the learner. */
	public function openFor(string $uid): array
	{
		return $this->obligations->findOpenForUser($uid);
	}

	/**
	 * FM-07 (test-v2 slice): course ids the user is currently obligated to —
	 * open obligations resolve through their assignment to the course.
	 * Obligated courses cannot be hidden (compliance beats preference, AS-06).
	 *
	 * @return list<int>
	 */
	public function obligatedCourseIds(string $uid): array
	{
		$ids = [];
		foreach ($this->openFor($uid) as $obligation) {
			$assignment = $this->assignments->findById((int)$obligation->getAssignmentId());
			if ($assignment !== null) {
				$ids[(int)$assignment->getCourseId()] = true;
			}
		}
		return array_keys($ids);
	}

	/** @return list<Obligation> all rows for an assignment (matrix/history). */
	public function byAssignment(int $assignmentId): array
	{
		return $this->obligations->findByAssignment($assignmentId);
	}

	/**
	 * Learner decline for voluntary invitations. Decline is terminal for this
	 * assignment by design: re-invite means creating a new assignment (edge 48).
	 */
	public function decline(string $uid, int $obligationId): Obligation
	{
		$o = $this->obligations->findById($obligationId);
		if ($o === null || $o->getUserId() !== $uid) {
			throw new NotFoundException();
		}
		$assignment = $this->assignments->findById((int)$o->getAssignmentId());
		if ($assignment === null) {
			throw new NotFoundException();
		}
		if ($assignment->getMandatory() === 1) {
			throw new DomainException('mandatory_not_declinable', 'Mandatory training cannot be declined', 409);
		}
		if ($o->getStatus() === self::STATUS_DECLINED) {
			return $o; // idempotent retry of the same terminal choice
		}
		if (!in_array($o->getStatus(), [self::STATUS_SCHEDULED, self::STATUS_OPEN, self::STATUS_IN_PROGRESS, self::STATUS_OVERDUE], true)) {
			throw new DomainException('obligation_closed', 'This obligation can no longer be declined', 409);
		}
		$now = new \DateTime();
		$o->setStatus(self::STATUS_DECLINED);
		$o->setDeclinedAt($now);
		$o->setUpdatedAt($now);
		$this->obligations->update($o);
		return $o;
	}

	/**
	 * Manager waiver. Service-level course-editor check complements the
	 * controller's manager-role gate; actor/time/reason make the decision auditable.
	 */
	public function waive(string $uid, int $obligationId, ?string $reason = null): Obligation
	{
		$o = $this->obligations->findById($obligationId);
		if ($o === null) {
			throw new NotFoundException();
		}
		$this->assignmentAuthorization->requireManageable($uid, (int)$o->getAssignmentId());
		if ($o->getStatus() === self::STATUS_WAIVED) {
			return $o; // idempotent retry; do not rewrite the original audit stamp
		}
		if (!in_array($o->getStatus(), [self::STATUS_SCHEDULED, ...self::ACTIONABLE_STATUSES], true)) {
			throw new DomainException('obligation_closed', 'This obligation can no longer be waived', 409);
		}
		$reason = trim((string)$reason);
		if (mb_strlen($reason) > 500) {
			throw new DomainException('waiver_reason_too_long', 'waiver_reason must be at most 500 characters', 422, ['waiver_reason' => 'max 500 chars']);
		}
		$now = new \DateTime();
		$o->setStatus(self::STATUS_WAIVED);
		$o->setWaivedBy($uid);
		$o->setWaivedAt($now);
		$o->setWaiverReason($reason !== '' ? $reason : null);
		$o->setUpdatedAt($now);
		$this->obligations->update($o);
		return $o;
	}

	private function initialWindowStart(Assignment $assignment, \DateTime $now): \DateTime
	{
		$start = $assignment->getAvailableFrom() ?? $assignment->getCreatedAt();
		return $start !== null ? (clone $start) : (clone $now);
	}

	private function reactivateRemoved(Obligation $o, \DateTime $now): void
	{
		$status = $o->getRemovedFromStatus();
		if (!in_array($status, self::RESTORABLE_STATUSES, true)) {
			if ($o->getCompletedAt() !== null || $o->getCompletionId() !== null) {
				$status = self::STATUS_DONE;
			} elseif ($o->getWindowStart() !== null && $o->getWindowStart() > $now) {
				$status = self::STATUS_SCHEDULED;
			} else {
				$status = self::STATUS_OPEN;
			}
		}
		$o->setStatus($status);
		$o->setRemovedFromStatus(null);
		$o->setUpdatedAt($now);
		$this->obligations->update($o);
	}

	private function refreshDoneCompletionReference(Obligation $o, ?int $completionId, \DateTime $now): void
	{
		if ($completionId === null || $completionId === $o->getCompletionId()) {
			return;
		}
		$completion = $this->completions->findById($completionId);
		if ($completion === null) {
			return;
		}
		$issuedAt = $completion->getIssuedAt();
		$currentAt = $o->getCompletedAt();
		if ($issuedAt !== null && $currentAt !== null && $issuedAt <= $currentAt) {
			return;
		}
		$o->setCompletionId($completionId);
		$o->setCompletedAt($issuedAt ?? $now);
		$o->setUpdatedAt($now);
		$this->obligations->update($o);
	}

	/** @return array<string,Obligation> latest done row keyed by user id */
	private function latestDoneRowsByUser(int $assignmentId): array
	{
		$latest = [];
		foreach ($this->obligations->findByAssignment($assignmentId) as $o) {
			if ($o->getStatus() !== self::STATUS_DONE) {
				continue;
			}
			$uid = $o->getUserId();
			$current = $latest[$uid] ?? null;
			if ($current === null
				|| $o->getCycle() > $current->getCycle()
				|| ($o->getCycle() === $current->getCycle() && (int)$o->getId() > (int)$current->getId())) {
				$latest[$uid] = $o;
			}
		}
		return $latest;
	}

	private function buildRenewalRow(Assignment $assignment, Obligation $doneRow, \DateTime $now): ?Obligation
	{
		$completion = null;
		if ($doneRow->getCompletionId() !== null) {
			$completion = $this->completions->findById((int)$doneRow->getCompletionId());
		}
		if (!$completion instanceof Completion) {
			$completion = $this->completions->findForUserCourse($doneRow->getUserId(), (int)$assignment->getCourseId());
		}
		if (!$completion instanceof Completion) {
			return null;
		}
		$completedAt = $doneRow->getCompletedAt() ?? $completion->getIssuedAt();
		if ($completedAt === null) {
			return null;
		}
		$expiry = $this->renewalExpiry($assignment, $completion, $completedAt);
		if ($expiry === null) {
			return null;
		}
		$windowDays = $assignment->getRenewalWindowDays() ?? 60;
		$windowDays = max(0, min(365, $windowDays));
		$windowStart = $expiry->sub(new \DateInterval('P' . $windowDays . 'D'));
		if ($windowStart > $now) {
			return null; // the existing certificate is still outside its renewal window
		}
		if ($this->obligations->findForUserWindow($doneRow->getUserId(), (int)$assignment->getId(), $windowStart) !== null) {
			return null;
		}

		$o = new Obligation();
		$o->setAssignmentId((int)$assignment->getId());
		$o->setUserId($doneRow->getUserId());
		$o->setStatus($expiry <= $now ? self::STATUS_EXPIRED_RENEWAL : self::STATUS_OPEN);
		$o->setWindowStart(\DateTime::createFromImmutable($windowStart));
		$o->setWindowDue(\DateTime::createFromImmutable($expiry));
		$o->setCycle($doneRow->getCycle() + 1);
		$o->setCreatedAt($now);
		$o->setUpdatedAt($now);
		return $o;
	}

	private function renewalExpiry(Assignment $assignment, Completion $completion, \DateTimeInterface $completedAt): ?\DateTimeImmutable
	{
		if ($completion->getValidUntil() !== null) {
			return \DateTimeImmutable::createFromInterface($completion->getValidUntil());
		}
		$months = $assignment->getRecurMonths();
		if ($assignment->getRecurMode() === 'fixed' && $assignment->getAnchorMonth() !== null) {
			return $this->nextFixedAnchor($assignment, $completedAt);
		}
		if ($months === null || $months < 1) {
			return null;
		}
		return \DateTimeImmutable::createFromInterface($completedAt)->modify("+{$months} months");
	}

	/**
	 * Fixed recurrence anchors always resolve forward (edge 49). With only an
	 * anchor month in the contract, the anchor day is the assignment due day when
	 * it already names that month; otherwise the anchor month's last day.
	 */
	private function nextFixedAnchor(Assignment $assignment, \DateTimeInterface $after): \DateTimeImmutable
	{
		$anchorMonth = (int)$assignment->getAnchorMonth();
		$months = $assignment->getRecurMonths() ?? 12;
		$yearStep = max(1, (int)ceil(max(1, $months) / 12));
		$anchorDay = null;
		$due = $assignment->getDueAt();
		if ($due !== null && (int)$due->format('n') === $anchorMonth) {
			$anchorDay = (int)$due->format('j');
		}
		$year = (int)$after->format('Y');
		while (true) {
			$first = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $anchorMonth));
			$lastDay = (int)$first->format('t');
			$day = min($anchorDay ?? $lastDay, $lastDay);
			$candidate = $first->setDate($year, $anchorMonth, $day)->setTime(23, 59, 59);
			if ($candidate > $after) {
				return $candidate;
			}
			$year += $yearStep;
		}
	}

	private function createTaskForObligation(Assignment $assignment, Obligation $obligation): void
	{
		if ($assignment->getCreateTask() !== 1 || $obligation->getId() === null) {
			return;
		}
		if (!in_array($obligation->getStatus(), [self::STATUS_SCHEDULED, self::STATUS_OPEN, self::STATUS_IN_PROGRESS, self::STATUS_OVERDUE, self::STATUS_EXPIRED_RENEWAL], true)) {
			return;
		}
		$courseUrl = null;
		try {
			$courseUrl = $this->urlGenerator->linkToRouteAbsolute('learncheck.page.course', ['courseId' => (int)$assignment->getCourseId()]);
		} catch (\Throwable) {
		}
		$this->tasks->createObligationTask(
			$obligation->getUserId(),
			(int)$obligation->getId(),
			$assignment->getTitle() ?? ('Course #' . $assignment->getCourseId()),
			$obligation->getWindowDue(),
			$courseUrl,
		);
	}

	private function insertIdempotently(Obligation $o): bool
	{
		try {
			$this->obligations->insert($o);
			return true;
		} catch (\Throwable $e) {
			if ($this->isUniqueViolation($e)) {
				return false;
			}
			throw $e;
		}
	}

	private function isUniqueViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof \Throwable && $this->isUniqueViolation($previous);
	}
}
