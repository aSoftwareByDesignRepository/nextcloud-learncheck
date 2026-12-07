<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CompletionService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\ReportingService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB L8 proof: diagnostic pretests neither gate nor grade, but feed baseline→final growth. */
final class PretestIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	private AttemptService $attempts;
	private CompletionService $completion;
	private ReportingService $reports;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'attempt' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		if (!$this->db->tableExists('lrc_module')) {
			$this->markTestSkipped('lrc_module not present; run schema repair first.');
		}
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
		$this->attempts = \OCP\Server::get(AttemptService::class);
		$this->completion = \OCP\Server::get(CompletionService::class);
		$this->reports = \OCP\Server::get(ReportingService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['attempt'] as $id) {
			foreach ([['lrc_response', 'attempt_id'], ['lrc_attsnap', 'attempt_id'], ['lrc_attempt_event', 'attempt_id'], ['lrc_attempt_proj', 'attempt_id']] as [$table, $column]) {
				$this->deleteWhere($table, $column, $id);
			}
			$this->deleteWhere('lrc_attempt', 'id', $id);
		}
		foreach ($this->ids['module'] as $id) {
			$this->deleteWhere('lrc_modprog', 'module_id', $id);
		}
		foreach ($this->ids['question'] as $id) {
			$this->deleteWhere('lrc_cardstate', 'question_id', $id);
		}
		foreach ($this->ids['course'] as $id) {
			$this->deleteWhere('lrc_completion', 'course_id', $id);
		}
		foreach (['module' => 'lrc_module', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
			foreach ($this->ids[$kind] as $id) {
				$this->deleteWhere($table, 'id', $id);
			}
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

	/** @return array{course:int,pool:int,question:int,token:string} */
	private function fixture(string $pathMode = 'free'): array
	{
		$token = 'pretest-int-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Pretest integration ' . $token,
			'visibility' => 'private',
			'path_mode' => $pathMode,
			'source_ref' => $token,
		]);
		$courseId = (int)$course->getId();
		$this->ids['course'][] = $courseId;
		$pool = $this->questions->createPool(self::OWNER, $courseId, ['title' => 'Pretest pool ' . $token, 'source_ref' => $token]);
		$poolId = (int)$pool->getId();
		$this->ids['pool'][] = $poolId;
		$question = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'truefalse',
			'stem' => 'Pretest integration statement?',
			'payload' => ['correct' => true],
			'source_ref' => $token . ':q',
		]);
		$questionId = (int)$question->getId();
		$this->ids['question'][] = $questionId;
		return ['course' => $courseId, 'pool' => $poolId, 'question' => $questionId, 'token' => $token];
	}

	private function createQuiz(int $courseId, int $poolId, string $title, array $extra = []): int
	{
		$module = $this->modules->create(self::OWNER, $courseId, array_merge([
			'title' => $title,
			'kind' => 'quiz',
			'payload' => ['pool_id' => $poolId, 'pass_percent' => 60],
		], $extra));
		$id = (int)$module->getId();
		$this->ids['module'][] = $id;
		return $id;
	}

	private function forceRequired(int $moduleId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update('lrc_module')
			->set('required', $qb->createNamedParameter(1))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($moduleId)))
			->executeStatement();
	}

	public function testPretestValidationAndBooleanCoercion(): void
	{
		$f = $this->fixture();
		$pretestId = $this->createQuiz($f['course'], $f['pool'], 'Diagnostic pretest', ['pretest' => true]);
		$pretest = $this->modules->requireModule(self::OWNER, $pretestId, true);
		$this->assertSame(1, $pretest->getPretest());
		$this->assertSame(0, $pretest->getRequired());

		$ordinaryId = $this->createQuiz($f['course'], $f['pool'], 'Ordinary quiz', ['pretest' => 'false', 'required' => 'false']);
		$ordinary = $this->modules->requireModule(self::OWNER, $ordinaryId, true);
		$this->assertSame(0, $ordinary->getPretest());
		$this->assertSame(0, $ordinary->getRequired());

		try {
			$this->createQuiz($f['course'], $f['pool'], 'Contradictory pretest', ['pretest' => true, 'required' => true]);
			$this->fail('required diagnostic pretest must be rejected');
		} catch (ValidationException) {
		}
		try {
			$this->createQuiz($f['course'], $f['pool'], 'Invalid boolean pretest', ['pretest' => 2]);
			$this->fail('non-boolean pretest must be rejected');
		} catch (ValidationException) {
		}

		$this->expectException(ValidationException::class);
		$this->modules->create(self::OWNER, $f['course'], [
			'title' => 'Invalid exam pretest',
			'kind' => 'exam',
			'pretest' => true,
			'payload' => ['pool_id' => $f['pool'], 'pass_percent' => 60, 'duration_minutes' => 10],
		]);
	}

	public function testPretestDoesNotGateOrGradeCompletion(): void
	{
		$f = $this->fixture('sequential');
		$pretestId = $this->createQuiz($f['course'], $f['pool'], 'Diagnostic pretest', ['pretest' => true]);
		$lesson = $this->modules->create(self::OWNER, $f['course'], [
			'title' => 'Required lesson',
			'kind' => 'lesson',
			'payload' => ['body_markdown' => 'Read me'],
		]);
		$lessonId = (int)$lesson->getId();
		$this->ids['module'][] = $lessonId;

		// Simulate legacy/hand-edited inconsistent rows: even if a pretest is
		// marked required in storage, the gating and grading predicates exclude it.
		$this->forceRequired($pretestId);
		$freshPretest = $this->modules->requireModule(self::OWNER, $pretestId);
		$freshLesson = $this->modules->requireModule(self::OWNER, $lessonId);
		$this->assertTrue($this->modules->isUnlocked(self::OWNER, $freshPretest));
		$this->assertTrue($this->modules->isUnlocked(self::OWNER, $freshLesson));

		$this->modules->markDone(self::OWNER, $lessonId);
		$this->assertNotNull($this->completion->evaluate(self::OWNER, $f['course']));
	}

	public function testTranscriptReportsFrozenBaselineToFinalDelta(): void
	{
		$f = $this->fixture();
		$pretestId = $this->createQuiz($f['course'], $f['pool'], 'Diagnostic pretest', ['pretest' => true]);
		$finalId = $this->createQuiz($f['course'], $f['pool'], 'Final quiz');

		$baselineAttempt = $this->attempts->start(self::OWNER, $pretestId, 'pretest-base-' . $f['token']);
		$this->ids['attempt'][] = (int)$baselineAttempt->getId();
		$this->attempts->respond(self::OWNER, (int)$baselineAttempt->getId(), $f['question'], false);
		$this->attempts->submit(self::OWNER, (int)$baselineAttempt->getId());

		$finalAttempt = $this->attempts->start(self::OWNER, $finalId, 'pretest-final-' . $f['token']);
		$this->ids['attempt'][] = (int)$finalAttempt->getId();
		$this->attempts->respond(self::OWNER, (int)$finalAttempt->getId(), $f['question'], true);
		$this->attempts->submit(self::OWNER, (int)$finalAttempt->getId());

		// A later pretest retake may improve its own score but must never rewrite
		// the baseline used for the growth measurement.
		$retake = $this->attempts->start(self::OWNER, $pretestId, 'pretest-retake-' . $f['token']);
		$this->ids['attempt'][] = (int)$retake->getId();
		$this->attempts->respond(self::OWNER, (int)$retake->getId(), $f['question'], true);
		$this->attempts->submit(self::OWNER, (int)$retake->getId());

		$transcript = $this->reports->transcript(self::OWNER);
		$row = null;
		foreach ($transcript['courses'] as $courseRow) {
			if ((int)$courseRow['course_id'] === $f['course']) {
				$row = $courseRow;
				break;
			}
		}
		$this->assertNotNull($row);
		$this->assertSame(0.0, (float)$row['pretest_baseline_score']);
		$this->assertSame(100.0, (float)$row['final_assessment_score']);
		$this->assertSame(100.0, (float)$row['baseline_final_delta']);
		$this->assertSame('ready', $row['baseline_final_status']);
	}
}
