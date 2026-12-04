<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\MisconceptionFeedbackService;
use OCA\LearnCheck\Service\MisconceptionService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB FM-07 proof: taxonomy CRUD/CAS, immediate feedback metadata, and practice debrief. */
final class MisconceptionFeedbackIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	private ObjectiveService $objectives;
	private MisconceptionService $misconceptions;
	private MisconceptionFeedbackService $feedback;
	private AttemptService $attempts;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'objective' => [], 'misconception' => [], 'attempt' => [], 'response' => [], 'review' => [], 'cardstate' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		\OC_App::loadApp('learncheck');
		$this->db = \OCP\Server::get(IDBConnection::class);
		if (!$this->db->tableExists('lrc_miscon')) {
			$this->markTestSkipped('lrc_miscon not present; run schema repair first.');
		}
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
		$this->objectives = \OCP\Server::get(ObjectiveService::class);
		$this->misconceptions = \OCP\Server::get(MisconceptionService::class);
		$this->feedback = \OCP\Server::get(MisconceptionFeedbackService::class);
		$this->attempts = \OCP\Server::get(AttemptService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['review'] as $id) { $this->deleteWhere('lrc_review', 'id', $id); }
		foreach ($this->ids['cardstate'] as $id) { $this->deleteWhere('lrc_cardstate', 'id', $id); }
		foreach ($this->ids['response'] as $id) { $this->deleteWhere('lrc_response', 'id', $id); }
		foreach ($this->ids['attempt'] as $id) {
			foreach ([['lrc_attempt_event', 'attempt_id'], ['lrc_attempt_proj', 'attempt_id'], ['lrc_attsnap', 'attempt_id'], ['lrc_attempt', 'id']] as [$table, $column]) {
				$this->deleteWhere($table, $column, $id);
			}
		}
		foreach ($this->ids['objective'] as $id) {
			foreach ([['lrc_objlink', 'objective_id'], ['lrc_objprereq', 'objective_id'], ['lrc_objprereq', 'prereq_objective_id'], ['lrc_objmast', 'objective_id']] as [$table, $column]) {
				$this->deleteWhere($table, $column, $id);
			}
		}
		foreach (['misconception' => 'lrc_miscon', 'objective' => 'lrc_objective', 'module' => 'lrc_module', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
			foreach ($this->ids[$kind] as $id) { $this->deleteWhere($table, 'id', $id); }
		}
		parent::tearDown();
	}

	private function deleteWhere(string $table, string $column, int $id): void
	{
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($id)))->executeStatement();
		} catch (\Throwable) {
		}
	}

	/** @return array<string,int> */
	private function fixture(string $feedbackMode = 'immediate'): array
	{
		$token = 'fm07-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, ['title' => 'FM07 ' . $token, 'path_mode' => 'free', 'source_ref' => $token]);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;
		$pool = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Practice ' . $token, 'feedback' => $feedbackMode, 'source_ref' => $token . ':pool']);
		$pid = (int)$pool->getId();
		$this->ids['pool'][] = $pid;
		$question = $this->questions->createQuestion(self::OWNER, $pid, [
			'type' => 'single',
			'stem' => 'Choose the correct concept?',
			'explanation' => 'Generic explanation.',
			'payload' => ['options' => [
				['id' => 'a', 'text' => 'Correct', 'correct' => true],
				['id' => 'b', 'text' => 'Distractor', 'correct' => false, 'feedback' => 'This confuses X with Y.', 'misconception_code' => 'x_vs_y'],
			]],
			'source_ref' => $token . ':q',
		]);
		$qid = (int)$question->getId();
		$this->ids['question'][] = $qid;
		$lesson = $this->modules->create(self::OWNER, $cid, ['title' => 'Lesson ' . $token, 'kind' => 'lesson', 'payload' => ['body_markdown' => 'Lesson body'], 'position' => 1, 'source_ref' => $token . ':lesson']);
		$lessonId = (int)$lesson->getId();
		$this->ids['module'][] = $lessonId;
		$quiz = $this->modules->create(self::OWNER, $cid, ['title' => 'Quiz ' . $token, 'kind' => 'quiz', 'payload' => ['pool_id' => $pid, 'question_count' => 1, 'pass_percent' => 0], 'position' => 2, 'source_ref' => $token . ':quiz']);
		$quizId = (int)$quiz->getId();
		$this->ids['module'][] = $quizId;
		$objective = $this->objectives->create(self::OWNER, $cid, ['title' => 'Objective ' . $token, 'learner_statement' => 'I can distinguish X from Y.', 'mastery_threshold' => 80]);
		$oid = (int)$objective['id'];
		$this->ids['objective'][] = $oid;
		$this->objectives->replaceLinks(self::OWNER, $oid, ['expected_revision' => 1, 'links' => [
			['target_type' => 'question', 'target_id' => $qid, 'weight' => 3],
			['target_type' => 'module', 'target_id' => $lessonId, 'weight' => 1],
		]]);
		$misconception = $this->misconceptions->create(self::OWNER, $cid, ['code' => 'x_vs_y', 'title' => 'Confuses X with Y', 'objective_id' => $oid]);
		$mid = (int)$misconception['id'];
		$this->ids['misconception'][] = $mid;
		return ['course' => $cid, 'pool' => $pid, 'question' => $qid, 'lesson' => $lessonId, 'quiz' => $quizId, 'objective' => $oid, 'misconception' => $mid];
	}

	public function testMisconceptionCasValidationAndImmediateFeedbackAndDebrief(): void
	{
		$f = $this->fixture();
		try {
			$this->misconceptions->create(self::OWNER, $f['course'], ['code' => 'x_vs_y', 'title' => 'Duplicate']);
			self::fail('duplicate course code must be rejected');
		} catch (ValidationException $e) {
			self::assertSame('misconception_code_duplicate', $e->getErrorCode());
		}
		foreach ([0, 999] as $staleRevision) {
			try {
				$this->misconceptions->update(self::OWNER, $f['misconception'], ['expected_revision' => $staleRevision, 'title' => 'Stale']);
				self::fail('stale revision must conflict');
			} catch (DomainException $e) {
				self::assertSame('conflict_stale_misconception', $e->getErrorCode());
				self::assertSame(409, $e->getHttpStatus());
			}
		}
		$updated = $this->misconceptions->update(self::OWNER, $f['misconception'], ['expected_revision' => 1, 'description' => 'Targets the X/Y confusion']);
		self::assertSame(2, $updated['revision']);
		self::assertSame('Targets the X/Y confusion', $updated['description']);

		$attempt = $this->attempts->start(self::OWNER, $f['quiz'], 'fm07-' . bin2hex(random_bytes(6)));
		$this->ids['attempt'][] = (int)$attempt->getId();
		$response = $this->attempts->respond(self::OWNER, (int)$attempt->getId(), $f['question'], 'b', 'resp-' . bin2hex(random_bytes(6)), 2, 1000);
		$this->ids['response'][] = (int)$response->getId();
		$this->ids['cardstate'] = array_map('intval', array_column($this->db->executeQuery('SELECT id FROM *PREFIX*lrc_cardstate WHERE question_id = ?', [$f['question']])->fetchAll(), 'id'));

		$snapshot = $this->feedback->snapshotPayload((int)$attempt->getId(), $f['question']);
		$out = $this->feedback->feedbackForResponse($attempt, $response, (string)$snapshot['type'], (array)$snapshot['payload']);
		self::assertCount(1, $out['option_feedback']);
		self::assertSame('b', $out['option_feedback'][0]['option_id']);
		self::assertFalse($out['option_feedback'][0]['correct']);
		self::assertSame('This confuses X with Y.', $out['option_feedback'][0]['feedback']);
		self::assertSame(['code' => 'x_vs_y', 'title' => 'Confuses X with Y'], $out['option_feedback'][0]['misconception']);
		self::assertSame($f['objective'], $out['remediation']['objective']['id']);
		self::assertSame($f['lesson'], $out['remediation']['lesson_module_id']);
		$practiceDeeplink = (string)$out['remediation']['practice_deeplink'];
		self::assertTrue(str_starts_with($practiceDeeplink, '/apps/') || str_starts_with($practiceDeeplink, '/index.php/apps/'), var_export($practiceDeeplink, true));
		self::assertStringEndsWith(
			'/apps/learncheck/courses/' . $f['course'] . '/practice?objective_id=' . $f['objective'] . '&size=10',
			$practiceDeeplink
		);

		$submitted = $this->attempts->submit(self::OWNER, (int)$attempt->getId());
		$debrief = $this->feedback->debriefForAttempt($submitted);
		self::assertNotNull($debrief);
		self::assertSame('objmast_v1', $debrief['algorithm_version']);
		self::assertSame(1, $debrief['objective_results'][0]['answered']);
		self::assertSame(0, $debrief['objective_results'][0]['correct']);
		self::assertSame(1, $debrief['objective_results'][0]['incorrect']);
		self::assertSame(['code' => 'x_vs_y', 'title' => 'Confuses X with Y', 'count' => 1], $debrief['objective_results'][0]['top_misconception']);
		self::assertTrue($debrief['objective_results'][0]['remediation']['practice_available']);
		self::assertSame(1, $debrief['calibration']['confident_wrong']);
		self::assertSame(1, $debrief['calibration']['confidence_answered']);
		self::assertSame('practice_objective', $debrief['next_action']['type']);
		self::assertSame($f['objective'], $debrief['next_action']['objective_id']);
		self::assertSame($f['lesson'], $debrief['next_action']['lesson_module_id']);
		self::assertSame('highest_error_count', $debrief['next_action']['reason']);
	}

	public function testDeferredDebriefPrecedenceAndLearningHelpIdempotence(): void
	{
		$f = $this->fixture('deferred');
		$attempt = $this->attempts->start(self::OWNER, $f['quiz'], 'fm07d-' . bin2hex(random_bytes(6)));
		$this->ids['attempt'][] = (int)$attempt->getId();
		$response = $this->attempts->respond(self::OWNER, (int)$attempt->getId(), $f['question'], 'b', 'respd-' . bin2hex(random_bytes(6)), 2, 900);
		$this->ids['response'][] = (int)$response->getId();
		$submitted = $this->attempts->submit(self::OWNER, (int)$attempt->getId());
		$debrief = $this->feedback->debriefForAttempt($submitted);
		self::assertNotNull($debrief);
		self::assertSame('review_deferred_feedback', $debrief['next_action']['type']);
		self::assertSame('highest_error_count', $debrief['next_action']['reason']);

		$first = $this->feedback->recordLearningHelp(self::OWNER, (int)$response->getId(), 'debrief');
		$second = $this->feedback->recordLearningHelp(self::OWNER, (int)$response->getId(), 'debrief');
		self::assertFalse($first['duplicate']);
		self::assertTrue($second['duplicate']);
		$events = array_values(array_filter(
			\OCP\Server::get(\OCA\LearnCheck\Db\AttemptEventMapper::class)->findByAttempt((int)$attempt->getId()),
			static fn ($event): bool => $event->getKind() === 'learning_help'
		));
		self::assertCount(1, $events);
		$payload = json_decode((string)$events[0]->getPayloadJson(), true);
		self::assertSame((int)$response->getId(), $payload['response_id']);
		self::assertSame($f['question'], $payload['question_id']);
		self::assertSame('debrief', $payload['source']);
		$freshResponse = \OCP\Server::get(\OCA\LearnCheck\Db\ResponseMapper::class)->findById((int)$response->getId());
		self::assertSame($response->getPayload(), $freshResponse?->getPayload());
		self::assertSame($response->getCorrect(), $freshResponse?->getCorrect());
	}

	public function testErrorsWithoutPracticeOrLessonProduceHonestNoEligibleQuestionsAction(): void
	{
		$f = $this->fixture();
		$this->objectives->replaceLinks(self::OWNER, $f['objective'], [
			'expected_revision' => 2,
			'links' => [['target_type' => 'question', 'target_id' => $f['question'], 'weight' => 3]],
		]);
		$attempt = $this->attempts->start(self::OWNER, $f['quiz'], 'fm07ne-' . bin2hex(random_bytes(6)));
		$this->ids['attempt'][] = (int)$attempt->getId();
		$response = $this->attempts->respond(self::OWNER, (int)$attempt->getId(), $f['question'], 'b', 'respne-' . bin2hex(random_bytes(6)), null, 800);
		$this->ids['response'][] = (int)$response->getId();
		$this->questions->updateQuestion(self::OWNER, $f['question'], ['active' => 0]);
		$submitted = $this->attempts->submit(self::OWNER, (int)$attempt->getId());
		$debrief = $this->feedback->debriefForAttempt($submitted);
		self::assertNotNull($debrief);
		self::assertSame(['type' => 'none', 'reason' => 'no_eligible_questions'], $debrief['next_action']);
	}

	public function testNoMetadataFallsBackWithoutEmptyRemediationCardData(): void
	{
		$token = 'fm07bare-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, ['title' => 'FM07 bare ' . $token, 'path_mode' => 'free', 'source_ref' => $token]);
		$this->ids['course'][] = (int)$course->getId();
		$pool = $this->questions->createPool(self::OWNER, (int)$course->getId(), ['title' => 'Bare ' . $token, 'feedback' => 'immediate', 'source_ref' => $token . ':pool']);
		$this->ids['pool'][] = (int)$pool->getId();
		$question = $this->questions->createQuestion(self::OWNER, (int)$pool->getId(), [
			'type' => 'single',
			'stem' => 'Unmapped question?',
			'explanation' => 'Generic fallback.',
			'payload' => ['options' => [
				['id' => 'a', 'text' => 'Correct', 'correct' => true],
				['id' => 'b', 'text' => 'Wrong', 'correct' => false],
			]],
			'source_ref' => $token . ':q',
		]);
		$this->ids['question'][] = (int)$question->getId();
		$quiz = $this->modules->create(self::OWNER, (int)$course->getId(), ['title' => 'Quiz ' . $token, 'kind' => 'quiz', 'payload' => ['pool_id' => (int)$pool->getId(), 'question_count' => 1, 'pass_percent' => 0], 'position' => 1, 'source_ref' => $token . ':quiz']);
		$this->ids['module'][] = (int)$quiz->getId();
		$attempt = $this->attempts->start(self::OWNER, (int)$quiz->getId(), 'fm07b-' . bin2hex(random_bytes(6)));
		$this->ids['attempt'][] = (int)$attempt->getId();
		$response = $this->attempts->respond(self::OWNER, (int)$attempt->getId(), (int)$question->getId(), 'b', 'respb-' . bin2hex(random_bytes(6)), null, 800);
		$this->ids['response'][] = (int)$response->getId();
		$snapshot = $this->feedback->snapshotPayload((int)$attempt->getId(), (int)$question->getId());
		$out = $this->feedback->feedbackForResponse($attempt, $response, (string)$snapshot['type'], (array)$snapshot['payload']);
		self::assertSame([], $out['option_feedback']);
		self::assertNull($out['remediation']);
		$submitted = $this->attempts->submit(self::OWNER, (int)$attempt->getId());
		$debrief = $this->feedback->debriefForAttempt($submitted);
		self::assertNotNull($debrief);
		self::assertSame([], $debrief['objective_results']);
		self::assertSame(['type' => 'none', 'reason' => 'no_mapped_objectives'], $debrief['next_action']);
	}
}
