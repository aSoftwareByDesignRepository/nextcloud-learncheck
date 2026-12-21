<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\LearnApiController;
use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Ledger;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\Modprog;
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
		?GamificationService $gamificationOverride = null,
		?\OCA\LearnCheck\Support\TfLabels $tfLabels = null,
	): LearnApiController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$gamification = $gamificationOverride ?? $this->createMock(GamificationService::class);
		if ($gamificationOverride === null) {
			$gamification->method('xpFor')->willReturn(0);
		$gamification->method('streak')->willReturn(0);
		$gamification->method('freezeStatus')->willReturn(['earned' => 1, 'used' => 0, 'available' => 1]);
			$gamification->method('history')->willReturn([]);
		}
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
			$tfLabels,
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
		$question->setType('truefalse');
		$question->setStem('What protects your head?');
		$question->setPayload(json_encode(['mnemonic' => 'Helmet first', 'lang' => 'en', 'correct' => true, 'options' => []], JSON_THROW_ON_ERROR));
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
			tfLabels: $this->tfLabelsFromCatalogs(),
		)->cardQueue(7)->getData();

		$this->assertSame('deferred', $data['queue'][0]['feedback']);
		$this->assertSame(5, $data['queue'][0]['session_cap']);
		$this->assertSame('Head injuries are severe.', $data['queue'][0]['explanation']);
		$this->assertSame('Helmet first', $data['queue'][0]['mnemonic']);
		// FM-04: the flashcard/card-queue payload carries content-language
		// true/false labels too, not only the session attempt payload.
		$this->assertSame('True', $data['queue'][0]['tf_labels']['true']);
		$this->assertSame('False', $data['queue'][0]['tf_labels']['false']);
	}

	/** Catalog-backed labels: rendered label == shipped l10n source. */
	private function tfLabelsFromCatalogs(): \OCA\LearnCheck\Support\TfLabels
	{
		$factory = $this->createMock(\OCP\L10N\IFactory::class);
		$factory->method('get')->willReturnCallback(function (string $app, ?string $lang = null): \OCP\IL10N {
			$catalog = json_decode(
				(string)file_get_contents(dirname(__DIR__, 3) . '/l10n/' . $lang . '.json'),
				true
			);
			$l10n = $this->createMock(\OCP\IL10N::class);
			$l10n->method('t')->willReturnCallback(
				static fn (string $text, array $parameters = []): string => $catalog['translations'][$text] ?? $text
			);
			return $l10n;
		});
		return new \OCA\LearnCheck\Support\TfLabels($factory);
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

	public function testReviewAttemptUsesSameSealedReviewSerializationAsAttemptDetail(): void
	{
		$attempt = new Attempt();
		$attempt->setId(99);
		$attempt->setQuizKind('practice');
		$attempt->setState('submitted');
		$attempt->setScore(100.0);
		$attempt->setPassed(1);
		$attempt->setSubmittedAt(new \DateTime('2026-03-04T12:30:00+00:00'));
		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('requireVisibleAttempt')->with('learner1', 99)->willReturn($attempt);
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
		)->reviewAttempt(99)->getData();

		$this->assertTrue($data['attempt']['review_mode']);
		$this->assertSame(21, $data['attempt']['questions'][0]['question_id']);
	}

	public function testMyCardQueueAggregatesVisibleDueCardsAcrossCourses(): void
	{
		$state = new Cardstate();
		$state->setQuestionId(21);
		$state->setBox(2);
		$state->setDueAt(new \DateTime('2026-01-04T10:00:00+00:00'));
		$cards = $this->createMock(CardStateService::class);
		$cards->method('dueQueue')->with('learner1')->willReturn([$state]);

		$question = new Question();
		$question->setId(21);
		$question->setPoolId(10);
		$question->setType('single');
		$question->setStem('What protects your head?');
		$question->setPayload(json_encode(['options' => []], JSON_THROW_ON_ERROR));
		$question->setActive(1);
		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$pool->setFeedback('immediate');
		$questions = $this->createMock(QuestionService::class);
		$questions->method('requireQuestion')->with('learner1', 21)->willReturn($question);
		$questions->method('requirePool')->with('learner1', 10)->willReturn($pool);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('examPoolIds')->with(7)->willReturn([]);
		$scoring = $this->createMock(ScoringService::class);
		$scoring->method('learnerPayload')->willReturn(['options' => []]);
		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('recallFirstForQuestion')->with($question)->willReturn(false);

		$data = $this->controller(
			$this->createMock(ObligationService::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(CourseService::class),
			$cards,
			$modules,
			$questions,
			$scoring,
			$attempts,
		)->myCardQueue()->getData();

		$this->assertSame(1, $data['count']);
		$this->assertSame(7, $data['queue'][0]['course_id']);
		$this->assertFalse($data['interleave']);
	}

	public function testModuleProgressReturnsExplicitStateMachineShape(): void
	{
		$module = new Module();
		$module->setId(5);
		$module->setCourseId(7);
		$module->setRequired(1);
		$module->setMinDwellSeconds(30);
		$progress = new Modprog();
		$progress->setStatus('in_progress');
		$progress->setDwellSeconds(12);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->with('learner1', 5)->willReturn($module);
		$modules->method('progressMap')->with('learner1', 7)->willReturn([5 => $progress]);
		$modules->method('isUnlocked')->with('learner1', $module)->willReturn(true);

		$data = $this->controller(
			$this->createMock(ObligationService::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(CourseService::class),
			null,
			$modules,
		)->moduleProgress(5)->getData();

		$this->assertSame('in_progress', $data['progress']['status']);
		$this->assertTrue($data['progress']['unlocked']);
		$this->assertTrue($data['progress']['required']);
		$this->assertSame(12, $data['progress']['dwell_seconds']);
		$this->assertSame(30, $data['progress']['min_dwell_seconds']);
	}

	public function testMyLedgerReturnsChronicleRows(): void
	{
		$entry = new Ledger();
		$entry->setKind('review_correct');
		$entry->setPoints(3);
		$entry->setDay('2026-12-08');
		$entry->setCourseId(7);
		$entry->setCreatedAt(new \DateTime('2026-12-08T10:00:00+00:00'));
		$gamification = $this->createMock(GamificationService::class);
		$gamification->method('history')->with('learner1', 100)->willReturn([$entry]);

		$data = $this->controller(
			$this->createMock(ObligationService::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(CourseService::class),
			null,
			null,
			null,
			null,
			null,
			null,
			null,
			$gamification,
		)->myLedger()->getData();

		$this->assertSame('review_correct', $data['ledger'][0]['kind']);
		$this->assertSame(3, $data['ledger'][0]['points']);
		$this->assertSame('2026-12-08', $data['ledger'][0]['day']);
		$this->assertSame(7, $data['ledger'][0]['course_id']);
	}

	public function testModuleProgressDerivesOpenForUnlockedStoredLockedRow(): void
	{
		$module = new Module();
		$module->setId(6);
		$module->setCourseId(7);
		$module->setRequired(1);
		$progress = new Modprog();
		$progress->setStatus('locked');
		$progress->setDwellSeconds(0);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->with('learner1', 6)->willReturn($module);
		$modules->method('progressMap')->with('learner1', 7)->willReturn([6 => $progress]);
		$modules->method('isUnlocked')->with('learner1', $module)->willReturn(true);

		$data = $this->controller(
			$this->createMock(ObligationService::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(CourseService::class),
			null,
			$modules,
		)->moduleProgress(6)->getData();

		$this->assertSame('open', $data['progress']['status']);
	}

	// ── first-run usability FM-02/FM-03 payload contract ──────────

	private function respondController(string $quizKind, string $poolFeedback, ?array $storedAnswer): array
	{
		$payload = ['options' => [
			['id' => 'a', 'text' => 'Alpha', 'correct' => true],
			['id' => 'b', 'text' => 'Beta', 'correct' => false],
			['id' => 'c', 'text' => 'Gamma', 'correct' => true],
		]];

		$attempt = new Attempt();
		$attempt->setId(55);
		$attempt->setQuizKind($quizKind);

		$question = new Question();
		$question->setId(21);
		$question->setType('multi');
		$question->setPoolId(10);
		$question->setPayload(json_encode($payload));
		$question->setExplanation('Because Alpha and Gamma.');

		$pool = new Pool();
		$pool->setId(10);
		$pool->setFeedback($poolFeedback);

		$response = new Response();
		$response->setId(77);
		$response->setCorrect(0);
		$response->setNeedsReview(0);
		$response->setPayload($storedAnswer === null ? null : json_encode($storedAnswer));

		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('respond')->willReturn($response);
		$attempts->method('requireVisibleAttempt')->willReturn($attempt);

		$questions = $this->createMock(QuestionService::class);
		$questions->method('requireQuestion')->willReturn($question);
		$questions->method('requirePool')->willReturn($pool);

		$misconceptions = $this->createMock(MisconceptionFeedbackService::class);
		$misconceptions->method('snapshotPayload')->willReturn(['payload' => $payload, 'type' => 'multi']);
		$misconceptions->method('feedbackForResponse')->willReturn(['option_feedback' => null, 'remediation' => null]);

		$request = $this->createMock(IRequest::class);
		$params = ['question_id' => 21, 'answer' => $storedAnswer, 'client_uuid' => 'uuid-1'];
		$request->method('getParam')->willReturnCallback(static fn (string $name, $default = null) => $params[$name] ?? $default);

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$controller = new LearnApiController(
			$request,
			$session,
			$this->createMock(AccessControlService::class),
			$attempts,
			$this->createMock(CardStateService::class),
			$this->createMock(CompletionService::class),
			$this->createMock(GamificationService::class),
			$this->createMock(ModuleService::class),
			$this->createMock(CourseService::class),
			$this->createMock(ObligationService::class),
			$questions,
			new ScoringService(),
			$this->createMock(PreferenceService::class),
			$misconceptions,
			$this->createMock(AssignmentMapper::class),
			$this->createMock(FlashcardReviewService::class),
		);
		return [$controller, $payload];
	}

	public function testRespondPracticeImmediateCarriesCorrectAnswerAndPartial(): void
	{
		[$controller] = $this->respondController('practice', 'immediate', ['a']);
		$data = $controller->respond(55)->getData();
		$this->assertTrue($data['feedback_deferred'] === false);
		$this->assertSame(['a', 'c'], $data['correct_answer']);
		$this->assertTrue($data['partial']);
	}

	public function testRespondPracticeImmediateFullyWrongIsNotPartial(): void
	{
		[$controller] = $this->respondController('practice', 'immediate', ['b']);
		$data = $controller->respond(55)->getData();
		$this->assertFalse($data['partial']);
		$this->assertSame(['a', 'c'], $data['correct_answer']);
	}

	public function testRespondExamRevealsNothing(): void
	{
		[$controller] = $this->respondController('exam', 'immediate', ['a']);
		$data = $controller->respond(55)->getData();
		$this->assertTrue($data['feedback_deferred']);
		$this->assertNull($data['correct']);
		$this->assertArrayNotHasKey('correct_answer', $data);
		$this->assertArrayNotHasKey('partial', $data);
		$this->assertArrayNotHasKey('explanation', $data);
	}

	public function testRespondDeferredPoolRevealsNothing(): void
	{
		[$controller] = $this->respondController('practice', 'deferred', ['a']);
		$data = $controller->respond(55)->getData();
		$this->assertTrue($data['feedback_deferred']);
		$this->assertArrayNotHasKey('correct_answer', $data);
		$this->assertArrayNotHasKey('partial', $data);
	}

	public function testSubmitExposesPassPercentAndCourseIdentity(): void
	{
		$attempt = new Attempt();
		$attempt->setId(101);
		$attempt->setQuizKind('exam');
		$attempt->setModuleId(6);
		$attempt->setState('submitted');
		$attempt->setScore(42.0);
		$attempt->setPassed(0);
		$attempt->setConfigJson(json_encode(['pass_percent' => 60]));

		$module = new Module();
		$module->setId(6);
		$module->setCourseId(7);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->with('learner1', 6)->willReturn($module);

		$course = new Course();
		$course->setId(7);
		$course->setTitle('IREB Foundation');
		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->with(7)->willReturn($course);

		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('submit')->with('learner1', 101)->willReturn($attempt);
		$attempts->method('reviewSnapshots')->with($attempt)->willReturn([]);
		$attempts->method('recallFirstFor')->with($attempt)->willReturn(false);

		$data = $this->controller(
			$this->createMock(ObligationService::class),
			$this->createMock(AssignmentMapper::class),
			$courses,
			null,
			$modules,
			null,
			null,
			$attempts,
		)->submit(101)->getData();

		$this->assertSame(60.0, $data['attempt']['pass_percent']);
		$this->assertSame(7, $data['attempt']['course_id']);
		$this->assertSame('IREB Foundation', $data['attempt']['course_title']);
	}

	public function testSubmitWithoutPassPercentConfigExposesNullNotFabricatedNumber(): void
	{
		$attempt = new Attempt();
		$attempt->setId(102);
		$attempt->setQuizKind('practice');
		$attempt->setModuleId(null);
		$attempt->setState('submitted');
		$attempt->setScore(28.0);
		$attempt->setPassed(1);
		$attempt->setConfigJson(json_encode(['pool_id' => 10]));

		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('submit')->with('learner1', 102)->willReturn($attempt);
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
		)->submit(102)->getData();

		$this->assertNull($data['attempt']['pass_percent']);
		$this->assertNull($data['attempt']['course_id']);
		$this->assertNull($data['attempt']['course_title']);
	}

}
