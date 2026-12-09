<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\AssigneeMapper;
use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Integration\CirclesBridge;
use OCP\IGroupManager;
use OCP\IUserManager;

/** Effective user-set resolution for assignment targets. */
class AssignmentTargetResolver
{
	public function __construct(
		private readonly AssigneeMapper $assignees,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
		private readonly CirclesBridge $circles,
	) {
	}

	/** @return list<string> */
	public function resolve(Assignment $assignment): array
	{
		$rows = $this->assignees->findByAssignment((int)$assignment->getId());
		$uids = [];
		foreach ($rows as $r) {
			switch ($r->getTargetType()) {
				case 'all':
					$this->userManager->callForAllUsers(function ($u) use (&$uids) {
						$uids[$u->getUID()] = true;
					});
					break;
				case 'user':
				case 'guest':
					$uids[$r->getTargetId()] = true;
					break;
				case 'group':
					$group = $this->groupManager->get($r->getTargetId());
					if ($group !== null) {
						foreach ($group->getUsers() as $u) {
							$uids[$u->getUID()] = true;
						}
					}
					break;
				case 'circle':
					$memberIds = $this->circles->memberUserIds($r->getTargetId());
					if ($memberIds !== null) {
						foreach ($memberIds as $memberUid) {
							$uids[$memberUid] = true;
						}
					}
					break;
			}
		}
		return array_keys($uids);
	}
}
