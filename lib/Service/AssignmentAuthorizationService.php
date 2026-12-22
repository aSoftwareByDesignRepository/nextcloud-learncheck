<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\AssigneeMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\RoleDeniedException;
use OCP\Group\ISubAdmin;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Compliance authorization boundary. Assignments and per-user obligation
 * state are manager data: the creator, an app admin, or a Nextcloud
 * subadmin of a targeted group may manage them. Course authorship alone is
 * never enough — authors write content, they do not read compliance PII.
 */
class AssignmentAuthorizationService
{
	public function __construct(
		private readonly AssignmentMapper $assignments,
		private readonly AssigneeMapper $assignees,
		private readonly CourseService $courses,
		private readonly AccessControlService $access,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly ISubAdmin $subAdmin,
	) {
	}

	public function assertManager(string $uid): void
	{
		$this->access->assertAccess($uid);
		if (!$this->access->isManager($uid)) {
			throw new RoleDeniedException('manager_required');
		}
	}


	/**
	 * Bulk authorization projection for the manager collection endpoint.
	 * App admins see all assignments; managers see their own; targeted-group
	 * subadmins see assignments for groups they administer. Rows outside that
	 * boundary are simply absent from the collection.
	 *
	 * @return list<Assignment>
	 */
	public function listManageable(string $uid, bool $activeOnly = false): array
	{
		$this->access->assertAccess($uid);
		$user = $this->userManager->get($uid);
		$subAdminGroupIds = [];
		if ($user !== null && $this->subAdmin->isSubAdmin($user)) {
			foreach ($this->subAdmin->getSubAdminsGroups($user) as $group) {
				$subAdminGroupIds[] = $group->getGID();
			}
		}
		if (!$this->access->isManager($uid) && $subAdminGroupIds === []) {
			throw new RoleDeniedException('manager_required');
		}
		return $this->assignments->findManageable(
			$uid,
			array_values(array_unique($subAdminGroupIds)),
			$this->access->isAppAdmin($uid),
			$activeOnly,
		);
	}

	public function requireManageable(string $uid, int $assignmentId): Assignment
	{
		$a = $this->assignments->findById($assignmentId);
		if ($a === null) {
			throw new NotFoundException();
		}
		$this->access->assertAccess($uid);
		if (!$this->canManage($uid, $a)) {
			// Uniform 404: existence of another manager's compliance surface
			// must not become an oracle.
			throw new NotFoundException();
		}
		return $a;
	}

	/**
	 * Assignment-id form for callers holding a stored row (certificate
	 * registry / PDF) instead of an entity. Same rule as canManage: app
	 * admins see everything, managers only what they administer.
	 */
	public function canManageAssignmentId(string $uid, ?int $assignmentId): bool
	{
		if ($this->access->isAppAdmin($uid)) {
			return true;
		}
		if ($assignmentId === null || $assignmentId <= 0) {
			return false;
		}
		$assignment = $this->assignments->findById($assignmentId);
		return $assignment !== null && $this->canManage($uid, $assignment);
	}

	public function canManage(string $uid, Assignment $assignment): bool
	{
		if ($this->access->isAppAdmin($uid)) {
			return true;
		}
		if ($assignment->getCreatorUid() === $uid && $this->access->isManager($uid)) {
			return true;
		}
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return false;
		}
		foreach ($this->assignees->findByAssignment((int)$assignment->getId()) as $target) {
			if ($target->getTargetType() !== 'group') {
				continue;
			}
			$group = $this->groupManager->get($target->getTargetId());
			if ($group !== null && $this->subAdmin->isSubAdminOfGroup($user, $group)) {
				return true;
			}
		}
		return false;
	}

	/** Manager role plus visibility of the assigned course. Authorship is not
	 * required: assigning a published course is a manager workflow, while
	 * private courses remain invisible unless explicitly shared. */
	public function assertCanCreateForCourse(string $uid, int $courseId): void
	{
		$this->assertManager($uid);
		$this->courses->requireVisible($uid, $courseId);
	}
}
