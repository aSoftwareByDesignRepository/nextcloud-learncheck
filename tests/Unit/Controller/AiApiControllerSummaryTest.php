<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\AiApiController;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AiAssistService;
use OCA\LearnCheck\Service\CourseService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Test\TestCase;

/**
 * The AI compliance summary aggregates obligation/completion counts for a
 * course id supplied by the client. It must never be an oracle for a course
 * the caller cannot see.
 */
final class AiApiControllerSummaryTest extends TestCase
{
	private function controller(AccessControlService $access, CourseService $courses, AiAssistService $ai): AiApiController
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('mgr1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return new AiApiController($this->createMock(IRequest::class), $session, $access, $ai, $courses);
	}

	public function testInvisibleCourseIsUniform404AndNeverQueuesAJob(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('assertManager')->with('mgr1')->willReturn('mgr1');
		$courses = $this->createMock(CourseService::class);
		$courses->expects($this->once())->method('requireVisible')->with('mgr1', 99)
			->willThrowException(new NotFoundException());
		$ai = $this->createMock(AiAssistService::class);
		$ai->expects($this->never())->method('submit');

		$this->expectException(NotFoundException::class);
		$this->controller($access, $courses, $ai)->summary(99);
	}

	public function testNonManagerIsRejectedBeforeCourseLookup(): void
	{
		$access = $this->createMock(AccessControlService::class);
		$access->method('assertManager')->willThrowException(new \OCA\LearnCheck\Exception\RoleDeniedException('manager_required'));
		$courses = $this->createMock(CourseService::class);
		$courses->expects($this->never())->method('requireVisible');
		$ai = $this->createMock(AiAssistService::class);
		$ai->expects($this->never())->method('submit');

		$this->expectException(\OCA\LearnCheck\Exception\RoleDeniedException::class);
		$this->controller($access, $courses, $ai)->summary(99);
	}
}
