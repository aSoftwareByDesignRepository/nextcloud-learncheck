<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\BlueprintCacheMapper;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\Share;
use OCA\LearnCheck\Db\ShareMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use Test\TestCase;

final class CourseServiceTest extends TestCase
{
	private CourseMapper $courses;
	private ShareMapper $shares;
	private IGroupManager $groupManager;
	private IUserManager $userManager;
	private AccessControlService $access;
	private CourseService $service;

	protected function setUp(): void
	{
		$this->courses = $this->createMock(CourseMapper::class);
		$this->shares = $this->createMock(ShareMapper::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->service = new CourseService(
			$this->courses,
			$this->shares,
			$this->createMock(BlueprintCacheMapper::class),
			$this->groupManager,
			$this->userManager,
			$this->access,
		);
	}

	public function testAuthorScopeResolvesUserObjectBeforeGroupLookup(): void
	{
		$user = $this->createMock(IUser::class);
		$this->access->method('isAppAdmin')->with('author1')->willReturn(false);
		$this->userManager->expects($this->once())->method('get')->with('author1')->willReturn($user);
		$this->groupManager->expects($this->once())->method('getUserGroupIds')->with($user)->willReturn(['team-blue']);
		$this->courses->method('findByOwner')->with('author1')->willReturn([]);

		$share = new Share();
		$share->setCourseId(7);
		$share->setTargetType('group');
		$share->setTargetId('team-blue');
		$share->setRole('author');
		$this->shares->expects($this->once())->method('findForUser')->with('author1', ['team-blue'])->willReturn([$share]);

		$course = new Course();
		$course->setId(7);
		$course->setTitle('Shared course');
		$this->courses->method('findById')->with(7)->willReturn($course);

		$this->assertSame([$course], $this->service->listFor('author1', true));
	}

	public function testAuthorScopeMissingUserHasNoGroupsAndDoesNotThrow(): void
	{
		$this->access->method('isAppAdmin')->with('ghost')->willReturn(false);
		$this->userManager->expects($this->once())->method('get')->with('ghost')->willReturn(null);
		$this->groupManager->expects($this->never())->method('getUserGroupIds');
		$this->courses->method('findByOwner')->with('ghost')->willReturn([]);
		$this->shares->expects($this->once())->method('findForUser')->with('ghost', [])->willReturn([]);

		$this->assertSame([], $this->service->listFor('ghost', true));
	}
}
