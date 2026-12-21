<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\CourseApiController;
use OCA\LearnCheck\Db\AttemptProjectionMapper;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\ImportMapper;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\MarkdownRenderer;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\ObligationService;
use OCA\LearnCheck\Service\PoolMaintenanceService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\QuestionImportService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Test\TestCase;

/**
 * FM-07/AS-06: an obligated course must ignore a stored hidden flag on the
 * READ path, not only in the write validator (a course can become obligated
 * after it was hidden). The payload is what every client filters on.
 */
final class CourseApiControllerHiddenObligatedTest extends TestCase
{
	public function testObligatedCourseIsNotReportedHidden(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$course = new Course();
		$course->setId(34);
		$course->setTitle('Compliance training');

		$courses = $this->createMock(CourseService::class);
		$courses->method('listFor')->with('learner1', false)->willReturn([$course]);
		$courses->method('canEdit')->willReturn(false);

		$preferences = $this->createMock(PreferenceService::class);
		$preferences->method('hiddenCourseIds')->with('learner1')->willReturn([34]);
		$obligations = $this->createMock(ObligationService::class);
		$obligations->method('obligatedCourseIds')->with('learner1')->willReturn([34]);

		$controller = new CourseApiController(
			$this->createMock(IRequest::class),
			$session,
			$this->createMock(AccessControlService::class),
			$courses,
			$this->createMock(QuestionService::class),
			$this->createMock(QuestionImportService::class),
			$this->createMock(ImportMapper::class),
			$this->createMock(ModuleService::class),
			$this->createMock(MarkdownRenderer::class),
			$this->createMock(SettingsService::class),
			$this->createMock(PoolMaintenanceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(QuestionMapper::class),
			$this->createMock(AttemptProjectionMapper::class),
			$preferences,
			$obligations,
		);

		$payload = $controller->listCourses()->getData()['courses'][0];

		$this->assertTrue($payload['obligated'], 'the course is flagged as obligated');
		$this->assertFalse($payload['hidden'], 'an obligated course must not be hidden from clients');
	}
}
