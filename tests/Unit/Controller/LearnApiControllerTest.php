<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\LearnApiController;
use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CompletionService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\GamificationService;
use OCA\LearnCheck\Service\MisconceptionFeedbackService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObligationService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\ScoringService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class LearnApiControllerTest extends TestCase
{
	private function controller(
		ObligationService $obligations,
		AssignmentMapper $assignmentMapper,
		CourseService $courses,
	): LearnApiController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$gamification = $this->createMock(GamificationService::class);
		$gamification->method('xpFor')->willReturn(0);
		$gamification->method('streak')->willReturn(0);
		$gamification->method('history')->willReturn([]);
		return new LearnApiController(
			$this->createMock(IRequest::class),
			$session,
			$this->createMock(AccessControlService::class),
			$this->createMock(AttemptService::class),
			$this->createMock(CardStateService::class),
			$this->createMock(CompletionService::class),
			$gamification,
			$this->createMock(ModuleService::class),
			$courses,
			$obligations,
			$this->createMock(QuestionService::class),
			$this->createMock(ScoringService::class),
			$this->createMock(PreferenceService::class),
			$this->createMock(MisconceptionFeedbackService::class),
			$assignmentMapper,
		);
	}

	private function obligationFixture(): array
	{
		$obligation = new Obligation();
		$obligation->setAssignmentId(42);
		$obligation->setStatus('open');
		$obligation->setWindowDue(new \DateTime('2026-02-03T12:00:00+00:00'));

		$assignment = new Assignment();
		$assignment->setCourseId(7);
		$assignment->setTitle('Annual safety refresh');

		$course = new Course();
		$course->setId(7);
		$course->setTitle('Safety basics');
		return [$obligation, $assignment, $course];
	}

	public function testMyStatsEnrichesVisibleObligationWithAssignmentAndCourseLabels(): void
	{
		[$obligation, $assignment, $course] = $this->obligationFixture();
		$obligations = $this->createMock(ObligationService::class);
		$obligations->method('openFor')->with('learner1')->willReturn([$obligation]);
		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('findById')->with(42)->willReturn($assignment);
		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->with(7)->willReturn($course);
		$courses->method('canView')->with('learner1', $course)->willReturn(true);

		$data = $this->controller($obligations, $assignments, $courses)->myStats()->getData();
		$this->assertSame('Annual safety refresh', $data['obligations'][0]['assignment_title']);
		$this->assertSame(7, $data['obligations'][0]['course_id']);
		$this->assertSame('Safety basics', $data['obligations'][0]['course_title']);
		$this->assertSame('2026-02-03T12:00:00+00:00', $data['obligations'][0]['window_due']);
	}

	public function testMyStatsDoesNotExposeCourseLinkOrTitleWhenCourseIsNotVisible(): void
	{
		[$obligation, $assignment, $course] = $this->obligationFixture();
		$obligations = $this->createMock(ObligationService::class);
		$obligations->method('openFor')->willReturn([$obligation]);
		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('findById')->willReturn($assignment);
		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->willReturn($course);
		$courses->method('canView')->willReturn(false);

		$data = $this->controller($obligations, $assignments, $courses)->myStats()->getData();
		$this->assertSame('Annual safety refresh', $data['obligations'][0]['assignment_title']);
		$this->assertNull($data['obligations'][0]['course_id']);
		$this->assertNull($data['obligations'][0]['course_title']);
	}
}
