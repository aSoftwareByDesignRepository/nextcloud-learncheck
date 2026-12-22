<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Assignee;
use OCA\LearnCheck\Db\AssigneeMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AssignmentAuthorizationService;
use OCA\LearnCheck\Service\CourseService;
use OCP\Group\ISubAdmin;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use Test\TestCase;

final class AssignmentAuthorizationServiceTest extends TestCase
{
	private function service(
		AssignmentMapper $assignments,
		AssigneeMapper $assignees,
		CourseService $courses,
		AccessControlService $access,
		IUserManager $users,
		IGroupManager $groups,
		ISubAdmin $subAdmin,
	): AssignmentAuthorizationService {
		return new AssignmentAuthorizationService($assignments, $assignees, $courses, $access, $users, $groups, $subAdmin);
	}

	private function mocks(): array
	{
		return [
			$this->createMock(AssignmentMapper::class),
			$this->createMock(AssigneeMapper::class),
			$this->createMock(CourseService::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(IUserManager::class),
			$this->createMock(IGroupManager::class),
			$this->createMock(ISubAdmin::class),
		];
	}

	public function testAssignmentIdPredicateIsAdminWideButManagerScoped(): void
	{
		[$assignments, $assignees, $courses, $access, $users, $groups, $subAdmin] = $this->mocks();
		$access->method('isAppAdmin')->willReturnCallback(static fn (string $u): bool => $u === 'root');
		$access->method('isManager')->willReturnCallback(static fn (string $u): bool => $u === 'mgr');
		$a = new Assignment();
		$a->setId(5);
		$a->setCreatorUid('mgr');
		$assignments->method('findById')->willReturnMap([[5, $a], [99, null]]);
		$svc = $this->service($assignments, $assignees, $courses, $access, $users, $groups, $subAdmin);

		self::assertTrue($svc->canManageAssignmentId('root', null), 'admin needs no assignment id');
		self::assertFalse($svc->canManageAssignmentId('someone', null), 'no id -> no for non-admins');
		self::assertFalse($svc->canManageAssignmentId('someone', 5), 'foreign manager -> no');
		self::assertFalse($svc->canManageAssignmentId('mgr', 99), 'unknown id -> no');
		self::assertTrue($svc->canManageAssignmentId('mgr', 5), 'manager of that assignment -> yes');
	}

	public function testCreateRequiresManagerButNotCourseEdit(): void
	{
		[$assignments, $assignees, $courses, $access, $users, $groups, $subAdmin] = $this->mocks();
		$access->method('isManager')->with('mgr')->willReturn(true);
		$courses->expects($this->once())->method('requireVisible')->with('mgr', 7);
		$courses->expects($this->never())->method('requireEditable');
		$this->service($assignments, $assignees, $courses, $access, $users, $groups, $subAdmin)
			->assertCanCreateForCourse('mgr', 7);
	}

	public function testCreatorLosesManagementWhenManagerRoleRevoked(): void
	{
		[$assignments, $assignees, $courses, $access, $users, $groups, $subAdmin] = $this->mocks();
		$a = new Assignment();
		$a->setId(5);
		$a->setCreatorUid('former');
		$access->method('isAppAdmin')->willReturn(false);
		$access->method('isManager')->with('former')->willReturn(false);
		$users->method('get')->willReturn(null);
		$this->assertFalse($this->service($assignments, $assignees, $courses, $access, $users, $groups, $subAdmin)->canManage('former', $a));
	}

	public function testTargetedGroupSubadminCanManageWithoutGlobalManagerRole(): void
	{
		[$assignments, $assignees, $courses, $access, $users, $groups, $subAdmin] = $this->mocks();
		$a = new Assignment();
		$a->setId(5);
		$a->setCreatorUid('creator');
		$target = new Assignee();
		$target->setAssignmentId(5);
		$target->setTargetType('group');
		$target->setTargetId('ops');
		$assignees->method('findByAssignment')->with(5)->willReturn([$target]);
		$user = $this->createMock(IUser::class);
		$group = $this->createMock(IGroup::class);
		$users->method('get')->with('lead')->willReturn($user);
		$groups->method('get')->with('ops')->willReturn($group);
		$subAdmin->method('isSubAdminOfGroup')->with($user, $group)->willReturn(true);
		$this->assertTrue($this->service($assignments, $assignees, $courses, $access, $users, $groups, $subAdmin)->canManage('lead', $a));
	}
	public function testListManageableUsesBulkMapperProjectionForManager(): void
	{
		[$assignments, $assignees, $courses, $access, $users, $groups, $subAdmin] = $this->mocks();
		$user = $this->createMock(IUser::class);
		$users->method('get')->with('mgr')->willReturn($user);
		$subAdmin->method('isSubAdmin')->with($user)->willReturn(false);
		$access->method('isManager')->with('mgr')->willReturn(true);
		$access->method('isAppAdmin')->with('mgr')->willReturn(false);
		$rows = [new Assignment()];
		$assignments->expects($this->once())->method('findManageable')->with('mgr', [], false, true)->willReturn($rows);

		$this->assertSame($rows, $this->service($assignments, $assignees, $courses, $access, $users, $groups, $subAdmin)->listManageable('mgr', true));
	}

	public function testListManageableIncludesTargetedSubadminGroups(): void
	{
		[$assignments, $assignees, $courses, $access, $users, $groups, $subAdmin] = $this->mocks();
		$user = $this->createMock(IUser::class);
		$group = $this->createMock(IGroup::class);
		$group->method('getGID')->willReturn('ops');
		$users->method('get')->with('lead')->willReturn($user);
		$subAdmin->method('isSubAdmin')->with($user)->willReturn(true);
		$subAdmin->method('getSubAdminsGroups')->with($user)->willReturn([$group]);
		$access->method('isManager')->with('lead')->willReturn(false);
		$access->method('isAppAdmin')->with('lead')->willReturn(false);
		$assignments->expects($this->once())->method('findManageable')->with('lead', ['ops'], false, false)->willReturn([]);

		$this->assertSame([], $this->service($assignments, $assignees, $courses, $access, $users, $groups, $subAdmin)->listManageable('lead'));
	}

	public function testListManageableDeniesPlainLearner(): void
	{
		[$assignments, $assignees, $courses, $access, $users, $groups, $subAdmin] = $this->mocks();
		$user = $this->createMock(IUser::class);
		$users->method('get')->with('learner')->willReturn($user);
		$subAdmin->method('isSubAdmin')->with($user)->willReturn(false);
		$access->method('isManager')->with('learner')->willReturn(false);
		$assignments->expects($this->never())->method('findManageable');

		$this->expectException(\OCA\LearnCheck\Exception\RoleDeniedException::class);
		$this->service($assignments, $assignees, $courses, $access, $users, $groups, $subAdmin)->listManageable('learner');
	}

}
