<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\Share;
use OCA\LearnCheck\Db\ShareMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Integration\CirclesBridge;
use OCA\LearnCheck\Service\CourseDeletionService;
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
	private CirclesBridge $circles;
	private CourseService $service;

	protected function setUp(): void
	{
		$this->courses = $this->createMock(CourseMapper::class);
		$this->shares = $this->createMock(ShareMapper::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->circles = $this->createMock(CirclesBridge::class);
		$this->service = new CourseService(
			$this->courses,
			$this->shares,
			$this->groupManager,
			$this->userManager,
			$this->access,
			$this->circles,
			$this->createMock(CourseDeletionService::class),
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
	public function testCreateCoercesInterleaveAndStringBooleanValues(): void
	{
		$this->access->method('assertAuthor')->with('author1');
		$this->courses->method('insert')->willReturnCallback(static function (Course $course): Course {
			$course->setId(9);
			return $course;
		});

		$course = $this->service->create('author1', [
			'title' => 'Interleaving course',
			'adaptive_practice' => 'false',
			'interleave' => 'true',
			'cert_track' => 'false',
			'gamification_off' => 'false',
			'leaderboard_on' => 'false',
			'published' => 'false',
		]);

		$this->assertSame(0, $course->getAdaptivePractice(), 'form string "false" must not become true');
		$this->assertSame(1, $course->getInterleave());
		$this->assertSame(0, $course->getCertTrack());
		$this->assertSame(0, $course->getGamificationOff());
		$this->assertSame(0, $course->getLeaderboardOn());
		$this->assertSame(0, $course->getPublished());
	}

	public function testCreateDefaultsInterleaveOffAndAdaptiveOn(): void
	{
		$this->access->method('assertAuthor')->with('author1');
		$this->courses->method('insert')->willReturnArgument(0);

		$course = $this->service->create('author1', ['title' => 'Defaults']);

		$this->assertSame(1, $course->getAdaptivePractice());
		$this->assertSame(0, $course->getInterleave());
	}

	public function testCreateAcceptsTeamCircleOnlyForActiveMember(): void
	{
		$this->access->method('assertAuthor')->with('author1');
		$this->circles->method('available')->willReturn(true);
		$this->circles->expects($this->once())->method('isActiveMember')->with('author1', 'circle123')->willReturn(true);
		$this->courses->method('insert')->willReturnArgument(0);

		$course = $this->service->create('author1', ['title' => 'Team course', 'team_circle_id' => ' circle123 ']);

		$this->assertSame('circle123', $course->getTeamCircleId());
	}

	public function testCreateRejectsTeamCircleWhenRequesterIsNotMember(): void
	{
		$this->access->method('assertAuthor')->with('author1');
		$this->circles->method('available')->willReturn(true);
		$this->circles->method('isActiveMember')->willReturn(false);
		$this->courses->expects($this->never())->method('insert');

		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->service->create('author1', ['title' => 'Team course', 'team_circle_id' => 'circle123']);
	}

	public function testUpdateCanClearTeamCircleWithoutCirclesLookup(): void
	{
		$course = new Course();
		$course->setId(7);
		$course->setOwnerUid('author1');
		$course->setTeamCircleId('circle123');
		$this->courses->method('findById')->with(7)->willReturn($course);
		$this->access->method('isAppAdmin')->with('author1')->willReturn(false);
		$this->circles->expects($this->never())->method('available');
		$this->courses->method('update')->willReturnArgument(0);

		$updated = $this->service->update('author1', 7, ['team_circle_id' => '']);

		$this->assertNull($updated->getTeamCircleId());
	}

}
