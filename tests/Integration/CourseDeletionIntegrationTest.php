<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB deletion contract: no orphan authoring rows, no deletion of learner history. */
final class CourseDeletionIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'attempt' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		foreach (['lrc_course', 'lrc_module', 'lrc_pool', 'lrc_question', 'lrc_attempt'] as $table) {
			if (!$this->db->tableExists($table)) {
				$this->markTestSkipped($table . ' not present; run app upgrade first.');
			}
		}
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['attempt'] as $id) {
			$this->deleteRow('lrc_attempt', 'id', $id);
		}
		foreach ($this->ids['module'] as $id) {
			$this->deleteRow('lrc_modprog', 'module_id', $id);
			$this->deleteRow('lrc_module', 'id', $id);
		}
		foreach ($this->ids['question'] as $id) {
			$this->deleteRow('lrc_question', 'id', $id);
		}
		foreach ($this->ids['pool'] as $id) {
			$this->deleteRow('lrc_pool', 'id', $id);
		}
		foreach ($this->ids['course'] as $id) {
			foreach (['lrc_share', 'lrc_objective', 'lrc_objlink', 'lrc_objprereq', 'lrc_objmast', 'lrc_miscon', 'lrc_bprint', 'lrc_assignment', 'lrc_leaderoptin', 'lrc_pubshare', 'lrc_extgate', 'lrc_studyplan', 'lrc_daily'] as $table) {
				if ($this->db->tableExists($table)) {
					$this->deleteRow($table, 'course_id', $id);
				}
			}
			$this->deleteRow('lrc_course', 'id', $id);
		}
		parent::tearDown();
	}

	public function testDeleteUnusedCourseCascadesAuthoringScaffoldInOneContract(): void
	{
		$fixture = $this->fixture();

		$this->courses->delete(self::OWNER, $fixture['course']);

		foreach (['lrc_module', 'lrc_pool', 'lrc_question', 'lrc_course'] as $table) {
			$column = $table === 'lrc_course' ? 'id' : ($table === 'lrc_question' ? 'pool_id' : 'course_id');
			$value = $table === 'lrc_question' ? $fixture['pool'] : $fixture['course'];
			self::assertSame(0, $this->countWhere($table, $column, $value), $table . ' must not survive course deletion');
		}
	}

	public function testDeleteCourseWithLearnerHistoryFailsClosedAndLeavesEverythingIntact(): void
	{
		$fixture = $this->fixture();
		$now = gmdate('Y-m-d H:i:s');
		$token = 'lrcdel-' . bin2hex(random_bytes(8));
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_attempt')->values([
			'quiz_kind' => $qb->createNamedParameter('practice'),
			'pool_id' => $qb->createNamedParameter($fixture['pool']),
			'module_id' => $qb->createNamedParameter($fixture['quiz_module']),
			'user_id' => $qb->createNamedParameter(self::OWNER),
			'started_at' => $qb->createNamedParameter($now),
			'seed' => $qb->createNamedParameter(hash('sha256', $token)),
			'question_ids' => $qb->createNamedParameter(json_encode([$fixture['question']])),
			'request_id' => $qb->createNamedParameter($token),
			'created_at' => $qb->createNamedParameter($now),
		])->executeStatement();
		$this->ids['attempt'][] = (int)$this->db->lastInsertId('lrc_attempt');

		try {
			$this->courses->delete(self::OWNER, $fixture['course']);
			self::fail('a course with immutable learner history must not be hard-deleted');
		} catch (DomainException $e) {
			self::assertSame('course_in_use', $e->getErrorCode());
			self::assertSame(409, $e->getHttpStatus());
		}

		self::assertSame(1, $this->countWhere('lrc_course', 'id', $fixture['course']));
		self::assertSame(1, $this->countWhere('lrc_pool', 'id', $fixture['pool']));
		self::assertSame(1, $this->countWhere('lrc_question', 'id', $fixture['question']));
		self::assertSame(2, $this->countWhere('lrc_module', 'course_id', $fixture['course']));
	}

	/** @return array{course:int,pool:int,question:int,lesson_module:int,quiz_module:int} */
	private function fixture(): array
	{
		$token = 'lrcdel-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Deletion integration ' . $token,
			'visibility' => 'private',
			'source_ref' => $token,
		]);
		$courseId = (int)$course->getId();
		$this->ids['course'][] = $courseId;
		$pool = $this->questions->createPool(self::OWNER, $courseId, [
			'title' => 'Deletion pool ' . $token,
			'source_ref' => $token . ':pool',
		]);
		$poolId = (int)$pool->getId();
		$this->ids['pool'][] = $poolId;
		$question = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'truefalse',
			'stem' => 'Deletion integration statement?',
			'payload' => ['correct' => true],
			'source_ref' => $token . ':question',
		]);
		$questionId = (int)$question->getId();
		$this->ids['question'][] = $questionId;
		$lesson = $this->modules->create(self::OWNER, $courseId, [
			'title' => 'Deletion lesson ' . $token,
			'kind' => 'lesson',
			'payload' => ['body_markdown' => 'Deletion fixture lesson'],
			'source_ref' => $token . ':lesson',
		]);
		$quiz = $this->modules->create(self::OWNER, $courseId, [
			'title' => 'Deletion quiz ' . $token,
			'kind' => 'quiz',
			'payload' => ['pool_id' => $poolId],
			'source_ref' => $token . ':quiz',
		]);
		$this->ids['module'][] = (int)$lesson->getId();
		$this->ids['module'][] = (int)$quiz->getId();
		return [
			'course' => $courseId,
			'pool' => $poolId,
			'question' => $questionId,
			'lesson_module' => (int)$lesson->getId(),
			'quiz_module' => (int)$quiz->getId(),
		];
	}

	private function countWhere(string $table, string $column, int $value): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function deleteRow(string $table, string $column, int $value): void
	{
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($value)))->executeStatement();
		} catch (\Throwable) {
		}
	}
}
