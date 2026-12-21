<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\CourseApiController;
use OCA\LearnCheck\Controller\LearnApiController;
use OCA\LearnCheck\Db\AttemptProjectionMapper;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\ImportMapper;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CompletionService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\FlashcardReviewService;
use OCA\LearnCheck\Service\GamificationService;
use OCA\LearnCheck\Service\MarkdownRenderer;
use OCA\LearnCheck\Service\MisconceptionFeedbackService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\ObligationService;
use OCA\LearnCheck\Service\PoolMaintenanceService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\QuestionImportService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\ScoringService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Test\TestCase;

/**
 * FM-08 (test-v2 slice): author/admin preview of locked modules —
 * uniform-404 for non-authors, metadata-only for quiz/exam, read-only
 * guard on every write that could carry a preview flag.
 */
final class ModulePreviewTest extends TestCase
{
	private function session(string $uid): IUserSession
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}

	private function request(array $params): IRequest
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => $params[$key] ?? $default
		);
		return $request;
	}

	private function module(int $id, string $kind, ?string $payload = null, int $position = 3): Module
	{
		$m = new Module();
		$m->setId($id);
		$m->setCourseId(7);
		$m->setKind($kind);
		$m->setTitle('Locked ' . $kind);
		$m->setPosition($position);
		$m->setRequired(1);
		$m->setPayloadJson($payload);
		return $m;
	}

	private function course(): Course
	{
		$c = new Course();
		$c->setId(7);
		$c->setOwnerUid('owner1');
		$c->setTitle('Compliance 101');
		$c->setPathMode('sequential');
		return $c;
	}

	private function courseController(
		IRequest $request,
		ModuleService $modules,
		CourseService $courses,
		?QuestionService $questions = null,
		?QuestionMapper $questionMapper = null,
	): CourseApiController {
		return new CourseApiController(
			$request,
			$this->session('author1'),
			$this->createMock(AccessControlService::class),
			$courses,
			$questions ?? $this->createMock(QuestionService::class),
			$this->createMock(QuestionImportService::class),
			$this->createMock(ImportMapper::class),
			$modules,
			new MarkdownRenderer($this->createMock(IURLGenerator::class)),
			$this->createMock(SettingsService::class),
			$this->createMock(PoolMaintenanceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(ResponseMapper::class),
			$questionMapper ?? $this->createMock(QuestionMapper::class),
			$this->createMock(AttemptProjectionMapper::class),
		);
	}

	public function testListModulesEmitsPreviewableForAuthorsOnly(): void
	{
		$modules = $this->createMock(ModuleService::class);
		$modules->method('listFor')->willReturn([$this->module(1, 'lesson', json_encode(['body_markdown' => 'locked secret']))]);
		$modules->method('progressMap')->willReturn([]);
		$modules->method('isUnlocked')->willReturn(false);

		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->with(7)->willReturn($this->course());
		$courses->method('canEdit')->willReturn(true);

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $k, $d = null) => $k === 'author' ? null : $d
		);

		$projections = $this->createMock(AttemptProjectionMapper::class);
		$projections->method('findOpenForCourse')->willReturn([]);

		$controller = new CourseApiController(
			$request,
			$this->session('author1'),
			$this->createMock(AccessControlService::class),
			$courses,
			$this->createMock(QuestionService::class),
			$this->createMock(QuestionImportService::class),
			$this->createMock(ImportMapper::class),
			$modules,
			new MarkdownRenderer($this->createMock(IURLGenerator::class)),
			$this->createMock(SettingsService::class),
			$this->createMock(PoolMaintenanceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(QuestionMapper::class),
			$projections,
		);

		$row = $controller->listModules(7)->getData()['modules'][0];
		$this->assertTrue($row['previewable']);
		$this->assertSame('locked secret', $row['payload']['body_markdown'], 'author keeps the payload');

		$courses2 = $this->createMock(CourseService::class);
		$courses2->method('get')->willReturn($this->course());
		$courses2->method('canEdit')->willReturn(false);
		$controller2 = new CourseApiController(
			$request,
			$this->session('learner1'),
			$this->createMock(AccessControlService::class),
			$courses2,
			$this->createMock(QuestionService::class),
			$this->createMock(QuestionImportService::class),
			$this->createMock(ImportMapper::class),
			$modules,
			new MarkdownRenderer($this->createMock(IURLGenerator::class)),
			$this->createMock(SettingsService::class),
			$this->createMock(PoolMaintenanceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(QuestionMapper::class),
			$this->createMock(AttemptProjectionMapper::class),
		);
		$request->method('getParam')->willReturnCallback(static fn (string $k, $d = null) => $d);
		$row2 = $controller2->listModules(7)->getData()['modules'][0];
		$this->assertFalse($row2['previewable']);
		$this->assertSame([], $row2['payload'], 'locked module payload never reaches a learner');
	}

	public function testPreviewBodyUniform404ForNonAuthor(): void
	{
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->willReturn($this->module(1, 'lesson', json_encode(['body_markdown' => 'secret'])));

		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->willReturn($this->course());
		$courses->method('canEdit')->willReturn(false);

		$controller = $this->courseController($this->request(['preview' => '1']), $modules, $courses);
		$this->expectException(NotFoundException::class);
		$controller->moduleBody(1);
	}

	public function testPreviewBodyReturnsLessonReadOnlyForAuthor(): void
	{
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->willReturn($this->module(1, 'lesson', json_encode(['body_markdown' => 'Hello **preview**'])));
		// Preview never consults the unlock chain — that is its purpose.
		$modules->expects($this->never())->method('isUnlocked');

		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->willReturn($this->course());
		$courses->method('canEdit')->willReturn(true);

		$objectives = $this->createMock(ObjectiveService::class);
		$objectives->method('listForUser')->willReturn([]);

		$settings = $this->createMock(SettingsService::class);
		$settings->method('isExternalMediaAllowed')->willReturn(false);

		$controller = new CourseApiController(
			$this->request(['preview' => '1']),
			$this->session('author1'),
			$this->createMock(AccessControlService::class),
			$courses,
			$this->createMock(QuestionService::class),
			$this->createMock(QuestionImportService::class),
			$this->createMock(ImportMapper::class),
			$modules,
			new MarkdownRenderer($this->createMock(IURLGenerator::class)),
			$settings,
			$this->createMock(PoolMaintenanceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$objectives,
			$this->createMock(ResponseMapper::class),
			$this->createMock(QuestionMapper::class),
			$this->createMock(AttemptProjectionMapper::class),
		);

		$body = $controller->moduleBody(1)->getData();
		$this->assertTrue($body['preview']);
		$this->assertSame('lesson', $body['kind']);
		$this->assertStringContainsString('preview', $body['html']);
	}

	public function testPreviewBodyQuizIsMetadataOnly(): void
	{
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->willReturn(
			$this->module(2, 'quiz', json_encode(['pool_id' => 10, 'question_count' => 6, 'pass_percent' => 80]))
		);

		$pool = new Pool();
		$pool->setId(10);
		$pool->setTitle('Safety pool');
		$questions = $this->createMock(QuestionService::class);
		$questions->method('requirePool')->willReturn($pool);

		$q1 = new \OCA\LearnCheck\Db\Question();
		$q1->setId(1);
		$q1->setActive(1);
		$q1->setStem('STEM MUST NOT LEAK');
		$q2 = new \OCA\LearnCheck\Db\Question();
		$q2->setId(2);
		$q2->setActive(0);
		$questionMapper = $this->createMock(QuestionMapper::class);
		$questionMapper->method('findByPool')->willReturn([$q1, $q2]);

		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->willReturn($this->course());
		$courses->method('canEdit')->willReturn(true);

		$controller = $this->courseController(
			$this->request(['preview' => '1']), $modules, $courses, $questions, $questionMapper
		);
		$body = $controller->moduleBody(2)->getData();

		$this->assertTrue($body['preview']);
		$this->assertSame('quiz', $body['kind']);
		$this->assertSame('Safety pool', $body['pool_title']);
		$this->assertSame(1, $body['question_count']);
		$this->assertSame(6, $body['configured_question_count']);
		$this->assertSame(80, $body['pass_percent']);
		// Metadata-only contract: no stems, options, payloads, or answers.
		$flat = json_encode($body);
		$this->assertStringNotContainsString('STEM MUST NOT LEAK', $flat);
		$this->assertArrayNotHasKey('html', $body);
		$this->assertArrayNotHasKey('payload', $body);
		$this->assertArrayNotHasKey('options', $body);
	}

	public function testPreviewBodyExamIsMetadataOnly(): void
	{
		// FM-08 AC3: exam preview is metadata only too — an exam pool must
		// never become an answer oracle outside an attempt, even in preview.
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->willReturn(
			$this->module(4, 'exam', json_encode(['pool_id' => 12, 'question_count' => 10, 'pass_percent' => 70]))
		);

		$pool = new Pool();
		$pool->setId(12);
		$pool->setTitle('Final exam pool');
		$questions = $this->createMock(QuestionService::class);
		$questions->method('requirePool')->willReturn($pool);

		$q1 = new \OCA\LearnCheck\Db\Question();
		$q1->setId(1);
		$q1->setActive(1);
		$q1->setStem('EXAM STEM MUST NOT LEAK');
		$q1->setPayload('{"options":[{"id":"a","text":"SECRET OPTION","correct":true}]}');
		$questionMapper = $this->createMock(QuestionMapper::class);
		$questionMapper->method('findByPool')->willReturn([$q1]);

		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->willReturn($this->course());
		$courses->method('canEdit')->willReturn(true);

		$controller = $this->courseController(
			$this->request(['preview' => '1']), $modules, $courses, $questions, $questionMapper
		);
		$body = $controller->moduleBody(4)->getData();

		$this->assertTrue($body['preview']);
		$this->assertSame('exam', $body['kind']);
		$this->assertSame('Final exam pool', $body['pool_title']);
		$this->assertSame(1, $body['question_count']);
		$this->assertSame(10, $body['configured_question_count']);
		$this->assertSame(70, $body['pass_percent']);
		$flat = json_encode($body);
		$this->assertStringNotContainsString('EXAM STEM MUST NOT LEAK', $flat);
		$this->assertStringNotContainsString('SECRET OPTION', $flat);
		$this->assertArrayNotHasKey('payload', $body);
		$this->assertArrayNotHasKey('options', $body);
	}

	public function testPreviewBodyAckShowsStatement(): void
	{
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->willReturn(
			$this->module(3, 'ack', json_encode(['statement' => 'I have read the safety policy.']))
		);
		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->willReturn($this->course());
		$courses->method('canEdit')->willReturn(true);

		$controller = $this->courseController($this->request(['preview' => '1']), $modules, $courses);
		$body = $controller->moduleBody(3)->getData();
		$this->assertTrue($body['preview']);
		$this->assertSame('I have read the safety policy.', $body['statement']);
	}

	public function testRecordDwellUnderPreviewIsRefused(): void
	{
		$modules = $this->createMock(ModuleService::class);
		$modules->expects($this->never())->method('recordDwell');
		$controller = $this->courseController(
			$this->request(['preview' => '1', 'seconds' => 5]),
			$modules,
			$this->createMock(CourseService::class)
		);
		try {
			$controller->recordDwell(1);
			$this->fail('expected DomainException');
		} catch (DomainException $e) {
			$this->assertSame('preview_readonly', $e->getErrorCode());
			$this->assertSame(403, $e->getHttpStatus());
		}
	}

	public function testStartAttemptUnderPreviewIsRefused(): void
	{
		$attempts = $this->createMock(AttemptService::class);
		$attempts->expects($this->never())->method('start');
		$controller = new LearnApiController(
			$this->request(['preview' => true]),
			$this->session('author1'),
			$this->createMock(AccessControlService::class),
			$attempts,
			$this->createMock(CardStateService::class),
			$this->createMock(CompletionService::class),
			$this->createMock(GamificationService::class),
			$this->createMock(ModuleService::class),
			$this->createMock(CourseService::class),
			$this->createMock(ObligationService::class),
			$this->createMock(QuestionService::class),
			$this->createMock(ScoringService::class),
			$this->createMock(PreferenceService::class),
			$this->createMock(MisconceptionFeedbackService::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(FlashcardReviewService::class),
		);
		try {
			$controller->startAttempt(1);
			$this->fail('expected DomainException');
		} catch (DomainException $e) {
			$this->assertSame('preview_readonly', $e->getErrorCode());
			$this->assertSame(403, $e->getHttpStatus());
		}
	}

	public function testAcknowledgeUnderPreviewIsRefused(): void
	{
		$completions = $this->createMock(CompletionService::class);
		$completions->expects($this->never())->method('acknowledge');
		$controller = new LearnApiController(
			$this->request(['preview' => '1']),
			$this->session('author1'),
			$this->createMock(AccessControlService::class),
			$this->createMock(AttemptService::class),
			$this->createMock(CardStateService::class),
			$completions,
			$this->createMock(GamificationService::class),
			$this->createMock(ModuleService::class),
			$this->createMock(CourseService::class),
			$this->createMock(ObligationService::class),
			$this->createMock(QuestionService::class),
			$this->createMock(ScoringService::class),
			$this->createMock(PreferenceService::class),
			$this->createMock(MisconceptionFeedbackService::class),
			$this->createMock(AssignmentMapper::class),
			$this->createMock(FlashcardReviewService::class),
		);
		try {
			$controller->acknowledge(1);
			$this->fail('expected DomainException');
		} catch (DomainException $e) {
			$this->assertSame('preview_readonly', $e->getErrorCode());
			$this->assertSame(403, $e->getHttpStatus());
		}
	}
}
