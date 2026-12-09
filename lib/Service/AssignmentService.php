<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Assignee;
use OCA\LearnCheck\Db\AssigneeMapper;
use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Integration\CirclesBridge;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Assignments (§10.7): course + assignee target rows (user/group/all) +
 * window + recurrence. Fan-out lives in ObligationService.
 */
class AssignmentService
{
	public const TARGETS = ['user', 'group', 'circle', 'guest', 'all'];

	public function __construct(
		private readonly AssignmentMapper $assignments,
		private readonly AssigneeMapper $assignees,
		private readonly CourseService $courses,
		private readonly ObligationService $obligations,
		private readonly AssignmentTargetResolver $targetResolver,
		private readonly AssignmentAuthorizationService $authorization,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly CirclesBridge $circles,
		private readonly IDBConnection $db,
	) {
	}

	public function create(string $uid, array $data): Assignment
	{
		$courseId = (int)($data['course_id'] ?? 0);
		$this->authorization->assertCanCreateForCourse($uid, $courseId);
		$targets = array_values(array_filter((array)($data['targets'] ?? [])));
		if ($targets === []) {
			// Never guess: an absent/misspelled targets list must NOT
			// silently fan out to the whole instance — 'all' has to be
			// asked for explicitly.
			throw new ValidationException(['targets' => 'at least one target required (user, group, circle, guest or all)']);
		}
		// validate every target up-front — never persist a partial fan-out
		foreach ($targets as $t) {
			$type = is_array($t) ? (string)($t['target_type'] ?? '') : '';
			$id = is_array($t) ? (string)($t['target_id'] ?? '') : '';
			if (!in_array($type, self::TARGETS, true)) {
				throw new ValidationException(['targets' => 'target_type must be user, group, circle, guest or all']);
			}
			if (($type === 'user' || $type === 'guest') && !$this->userManager->userExists($id)) {
				throw new ValidationException(['targets' => "unknown user: {$id}"]);
			}
			if ($type === 'group' && !$this->groupManager->groupExists($id)) {
				throw new ValidationException(['targets' => "unknown group: {$id}"]);
			}
			if ($type === 'circle' && !$this->circles->isActiveMember($uid, $id)) {
				throw new ValidationException(['targets' => 'unknown or inaccessible circle']);
			}
		}
		$a = new Assignment();
		$a->setCourseId($courseId);
		$a->setCreatorUid($uid);
		$a->setTitle(isset($data['title']) ? (string)$data['title'] : null);
		// form-encoded "false" is a string, not false (api-security §4)
		$a->setMandatory(array_key_exists('mandatory', $data) ? (int)$this->boolValue($data['mandatory']) : 1);
		$a->setActive(1);
		foreach (['available_from' => 'setAvailableFrom', 'due_at' => 'setDueAt'] as $key => $setter) {
			$v = trim((string)($data[$key] ?? ''));
			if ($v !== '') {
				$dt = \DateTime::createFromFormat('!Y-m-d', $v) ?: \DateTime::createFromFormat('!Y-m-d H:i:s', $v);
				if ($dt === false) {
					throw new ValidationException([$key => 'YYYY-MM-DD']);
				}
				$a->$setter($dt);
			}
		}
		if ($a->getAvailableFrom() !== null && $a->getDueAt() !== null && $a->getDueAt() <= $a->getAvailableFrom()) {
			throw new ValidationException(['due_at' => 'must be after available_from']);
		}
		if (isset($data['recur_months']) && $data['recur_months'] !== null) {
			$m = (int)$data['recur_months'];
			if ($m < 0 || $m > 120) {
				throw new ValidationException(['recur_months' => '0..120']);
			}
			$a->setRecurMonths($m > 0 ? $m : null);
		}
		$renewalWindowDays = 60;
		if (array_key_exists('renewal_window_days', $data) && $data['renewal_window_days'] !== null && $data['renewal_window_days'] !== '') {
			if (!is_numeric($data['renewal_window_days'])) {
				throw new ValidationException(['renewal_window_days' => '0..365']);
			}
			$renewalWindowDays = (int)$data['renewal_window_days'];
			if ($renewalWindowDays < 0 || $renewalWindowDays > 365) {
				throw new ValidationException(['renewal_window_days' => '0..365']);
			}
		}
		$a->setRenewalWindowDays($renewalWindowDays);
		$recurMode = strtolower(trim((string)($data['recur_mode'] ?? 'rolling')));
		if (!in_array($recurMode, ['rolling', 'fixed'], true)) {
			throw new ValidationException(['recur_mode' => 'rolling or fixed']);
		}
		$anchorMonth = null;
		if (array_key_exists('anchor_month', $data) && $data['anchor_month'] !== null && $data['anchor_month'] !== '') {
			if (!is_numeric($data['anchor_month'])) {
				throw new ValidationException(['anchor_month' => '1..12']);
			}
			$anchorMonth = (int)$data['anchor_month'];
			if ($anchorMonth < 1 || $anchorMonth > 12) {
				throw new ValidationException(['anchor_month' => '1..12']);
			}
		}
		if ($recurMode === 'fixed' && $anchorMonth === null) {
			throw new ValidationException(['anchor_month' => 'required for fixed recurrence']);
		}
		$a->setRecurMode($recurMode);
		$a->setAnchorMonth($anchorMonth);
		foreach ([
			'pass_required' => 'setPassRequired',
			'proof_mode' => 'setProofMode',
			'gamification_off' => 'setGamificationOff',
			'create_task' => 'setCreateTask',
		] as $key => $setter) {
			if (array_key_exists($key, $data)) {
				$a->$setter((int)$this->boolValue($data[$key]));
			}
		}
		$now = new \DateTime();
		$a->setCreatedAt($now);
		$a->setUpdatedAt($now);
		$this->db->beginTransaction();
		try {
			$a = $this->assignments->insert($a);
			foreach ($targets as $t) {
				$row = new Assignee();
				$row->setAssignmentId((int)$a->getId());
				$row->setTargetType((string)$t['target_type']);
				$row->setTargetId((string)$t['target_id']);
				$this->assignees->insert($row);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->obligations->fanOut((int)$a->getId());
		return $a;
	}

	public function archive(string $uid, int $assignmentId): void
	{
		$a = $this->requireEditable($uid, $assignmentId);
		$a->setActive(0);
		$a->setUpdatedAt(new \DateTime());
		$this->assignments->update($a);
	}

	public function requireEditable(string $uid, int $assignmentId): Assignment
	{
		return $this->authorization->requireManageable($uid, $assignmentId);
	}

	/** Bulk collection for the manager assignments surface (avoids per-course N+1 calls). @return list<Assignment> */
	public function listManageable(string $uid, bool $activeOnly = false): array
	{
		return $this->authorization->listManageable($uid, $activeOnly);
	}

	/** @return list<Assignment> */
	public function listForCourse(string $uid, int $courseId): array
	{
		$this->authorization->assertManager($uid);
		$this->courses->requireVisible($uid, $courseId);
		$out = [];
		foreach ($this->assignments->findByCourse($courseId) as $assignment) {
			if ($this->authorization->canManage($uid, $assignment)) {
				$out[] = $assignment;
			}
		}
		return $out;
	}

	/** Effective user set for an assignment. @return list<string> */
	public function resolveTargets(Assignment $assignment): array
	{
		return $this->targetResolver->resolve($assignment);
	}

	private function boolValue(mixed $value): bool
	{
		if (is_string($value)) {
			return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
		}
		return (bool)$value;
	}
}
