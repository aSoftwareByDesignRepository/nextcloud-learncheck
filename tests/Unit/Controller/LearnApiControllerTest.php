<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\LearnApiController;
use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CompletionService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\FlashcardReviewService;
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
		?CardStateService $cards = null,
		?ModuleService $modules = null,
		?QuestionService $questions = null,
		?ScoringService $scoring = null,
		?AttemptService $attempts = null,
		?FlashcardReviewService $flashcardReviews = null,
		?IRequest $request = null,
	): LearnApiController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$gamification = $this->createMock(GamificationService::class);
		$gamification->method('xpFor')->willReturn(0);
		$gamification->method('streak')->willReturn(0);
		$gamification->method('freezeStatus')->willReturn(['earned' => 1, 'used' => 0, 'available' => 1]);
		$gamification->method('history')->willReturn([]);
		return new LearnApiController(
			$request ?? $this->createMock(IRequest::class),
			$session,
			$this->createMock(AccessControlService::class),
			$attempts ?? $this->createMock(AttemptService::class),
			$cards ?? $this->createMock(CardStateService::class),
			$this->createMock(CompletionService::class),
			$gamification,
			$modules ?? $this->createMock(ModuleService::class),
			$courses,
			$obligations,
			$questions ?? $this->createMock(QuestionService::class),
			$scoring ?? $this->createMock(ScoringService::class),
			$this->createMock(PreferenceService::class),
			$this->createMock(MisconceptionFeedbackService::class),
			$assignmentMapper,
			$flashcardReviews ?? $this->createMock(FlashcardReviewService::class),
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
		$this->assertSame(['earned' => 1, 'used' => 0, 'available' => 1], $data['freezes']);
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
	public function testCardQueueCarriesPracticeFeedbackPacingExplanationAndMnemonic(): void
	{
		$state = new Cardstate();
		$state->setQuestionId(21);
		$state->setBox(2);
		$state->setDueAt(new \DateTime('2026-01-04T10:00:00+00:00'));
		$cards = $this->createMock(CardStateService::class);
		$cards->method('dueQueue')->with('learner1', 7)->willReturn([$state]);

		$question = new Question();
		$question->setId(21);
		$question->setPoolId(10);
		$question->setType('single');
		$question->setStem('What protects your head?');
		$question->setPayload(json_encode(['mnemonic' => 'Helmet first', 'options' => []], JSON_THROW_ON_ERROR));
		$question->setExplanation('Head injuries are severe.');
		$question->setActive(1);
		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$pool->setFeedback('deferred');
		$pool->setSessionCap(5);
		$questions = $this->createMock(QuestionService::class);
		$questions->method('requireQuestion')->with('learner1', 21)->willReturn($question);
		$questions->method('requirePool')->with('learner1', 10)->willReturn($pool);

		$modules = $this->createMock(ModuleService::class);
		$modules->method('examPoolIds')->with(7)->willReturn([]);
		$scoring = $this->createMock(ScoringService::class);
		$scoring->method('learnerPayload')->willReturn(['options' => []]);
		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('recallFirstForQuestion')->with($question)->willReturn(false);
		$courses = $this->createMock(CourseService::class);
		$courses->method('requireVisible')->with('learner1', 7);

		$data = $this->controller(
			$this->createMock(ObligationService::class),
			$this->createMock(AssignmentMapper::class),
			$courses,
			$cards,
			$modules,
			$questions,
			$scoring,
			$attempts,
		)->cardQueue(7)->getData();

		$this->assertSame('deferred', $data['queue'][0]['feedback']);
		$this->assertSame(5, $data['queue'][0]['session_cap']);
		$this->assertSame('Head injuries are severe.', $data['queue'][0]['explanation']);
		$this->assertSame('Helmet first', $data['queue'][0]['mnemonic']);
	}

	public function testSubmitReturnsReviewSnapshotsAndSubmittedTimestamp(): void
	{
		$attempt = new Attempt();
		$attempt->setId(99);
		$attempt->setQuizKind('practice');
		$attempt->setPoolId(10);
		$attempt->setModuleId(null);
		$attempt->setState('submitted');
		$attempt->setScore(100.0);
		$attempt->setPassed(1);
		$attempt->setSubmittedAt(new \DateTime('2026-03-04T12:30:00+00:00'));

		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('submit')->with('learner1', 99)->willReturn($attempt);
		$attempts->method('reviewSnapshots')->with($attempt)->willReturn([
			['question_id' => 21, 'type' => 'single', 'stem' => 'What protects your head?'],
		]);
		$attempts->method('recallFirstFor')->with($attempt)->willReturn(false);

		$data = $this->controller(
			$this->createMock(ObligationService::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(CourseService::class),
			null,
			null,
			null,
			null,
			$attempts,
		)->submit(99)->getData();

		$this->assertTrue($data['attempt']['submitted']);
		$this->assertSame('2026-03-04T12:30:00+00:00', $data['attempt']['submitted_at']);
		$this->assertTrue($data['attempt']['review_mode']);
		$this->assertSame(21, $data['attempt']['questions'][0]['question_id']);
	}

	public function testSubmitAttemptExposesSessionCapBreakState(): void
	{
		$attempt = new Attempt();
		$attempt->setId(100);
		$attempt->setQuizKind('practice');
		$attempt->setState('submitted');
		$attempt->setScore(100.0);
		$attempt->setPassed(1);
		$attempt->setSubmittedAt(new \DateTime('2026-03-04T12:30:00+00:00'));
		$attempt->setConfigJson(json_encode(['session_cap' => 5, 'session_capped' => true]));

		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('submit')->with('learner1', 100)->willReturn($attempt);
		$attempts->method('reviewSnapshots')->with($attempt)->willReturn([]);
		$attempts->method('recallFirstFor')->with($attempt)->willReturn(false);

		$data = $this->controller(
			$this->createMock(ObligationService::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(CourseService::class),
			null,
			null,
			null,
			null,
			$attempts,
		)->submit(100)->getData();

		$this->assertSame(5, $data['attempt']['session_cap']);
		$this->assertTrue($data['attempt']['session_capped']);
	}

	public function testReviewCardPassesConfidenceAndSelfGradeRecallIntoDurableReviewService(): void
	{
		$uuid = 'fcvalid123456789';
		$recall = ['mode' => 'self_grade', 'committed' => true, 'options_revealed' => true];
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static function (string $name, mixed $default = null) use ($uuid, $recall) {
			return [
				'correct' => true,
				'client_uuid' => $uuid,
				'confidence' => 2,
				'recall' => $recall,
			][$name] ?? $default;
		});

		$question = new Question();
		$question->setId(21);
		$question->setPoolId(10);
		$question->setType('single');
		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$questions = $this->createMock(QuestionService::class);
		$questions->method('requireQuestion')->with('learner1', 21)->willReturn($question);
		$questions->method('requirePool')->with('learner1', 10)->willReturn($pool);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('examPoolIds')->with(7)->willReturn([]);
		$state = new Cardstate();
		$state->setBox(2);
		$state->setDueAt(new \DateTime('2026-12-08T08:00:00+00:00'));
		$reviews = $this->createMock(FlashcardReviewService::class);
		$reviews->expects($this->once())
			->method('record')
			->with('learner1', 21, true, 7, $uuid, 2, $recall)
			->willReturn(['state' => $state, 'deduplicated' => false]);

		$data = $this->controller(
			$this->createMock(ObligationService::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(CourseService::class),
			null,
			$modules,
			$questions,
			null,
			null,
			$reviews,
			$request,
		)->reviewCard(21)->getData();

		$this->assertSame(2, $data['box']);
		$this->assertSame('2026-12-08T08:00:00+00:00', $data['due_at']);
	}

}
