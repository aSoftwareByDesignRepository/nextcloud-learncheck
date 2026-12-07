<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use Test\TestCase;

final class InterleavePracticeIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	private AttemptService $attempts;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'attempt' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		foreach (['lrc_course', 'lrc_pool', 'lrc_question', 'lrc_module', 'lrc_attempt'] as $table) {
			if (!$this->db->tableExists($table)) {
				$this->markTestSkipped($table . ' not present; run schema repair first.');
			}
		}
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
		$this->attempts = \OCP\Server::get(AttemptService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['attempt'] as $attemptId) {
			foreach ([['lrc_attempt_event', 'attempt_id'], ['lrc_attempt_proj', 'attempt_id'], ['lrc_attsnap', 'attempt_id'], ['lrc_response', 'attempt_id']] as [$table, $column]) {
				$this->deleteWhere($table, $column, $attemptId);
			}
		}
		foreach (['attempt' => 'lrc_attempt', 'module' => 'lrc_module', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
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

	/** @return array<string,int> */
	private function fixture(bool $interleave): array
	{
		$token = 'interleave-int-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Interleave integration ' . $token,
			'visibility' => 'private',
			'adaptive_practice' => 0,
			'interleave' => $interleave ? 1 : 0,
			'source_ref' => $token,
		]);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;
		$poolA = $this->questions->createPool(self::OWNER, $cid, ['title' => 'A ' . $token, 'source_ref' => $token . ':a']);
		$poolB = $this->questions->createPool(self::OWNER, $cid, ['title' => 'B ' . $token, 'source_ref' => $token . ':b']);
		$poolExam = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Exam ' . $token, 'source_ref' => $token . ':exam']);
		foreach ([$poolA, $poolB, $poolExam] as $pool) {
			$this->ids['pool'][] = (int)$pool->getId();
		}
		$qids = [];
		foreach ([
			[(int)$poolA->getId(), 'math', 'a1'],
			[(int)$poolA->getId(), 'math', 'a2'],
			[(int)$poolB->getId(), 'science', 'b1'],
			[(int)$poolB->getId(), 'science', 'b2'],
		] as [$poolId, $tag, $suffix]) {
			$q = $this->questions->createQuestion(self::OWNER, $poolId, [
				'type' => 'truefalse',
				'stem' => $suffix . ' ' . $token,
				'payload' => ['correct' => true],
				'tags' => [$tag],
				'source_ref' => $token . ':' . $suffix,
			]);
			$qids[$suffix] = (int)$q->getId();
			$this->ids['question'][] = (int)$q->getId();
		}
		$examQuestion = $this->questions->createQuestion(self::OWNER, (int)$poolExam->getId(), [
			'type' => 'truefalse', 'stem' => 'exam ' . $token, 'payload' => ['correct' => true], 'tags' => ['exam'], 'source_ref' => $token . ':examq',
		]);
		$this->ids['question'][] = (int)$examQuestion->getId();
		$examModule = $this->modules->create(self::OWNER, $cid, [
			'title' => 'Exam module ' . $token,
			'kind' => 'exam',
			'payload' => ['pool_id' => (int)$poolExam->getId(), 'question_count' => 1, 'duration_minutes' => 10, 'pass_percent' => 80],
			'source_ref' => $token . ':exam-module',
		]);
		$this->ids['module'][] = (int)$examModule->getId();
		$quiz = $this->modules->create(self::OWNER, $cid, [
			'title' => 'Quiz module ' . $token,
			'kind' => 'quiz',
			'payload' => ['pool_id' => (int)$poolA->getId(), 'question_count' => 4, 'pass_percent' => 0],
			'source_ref' => $token . ':quiz-module',
		]);
		$this->ids['module'][] = (int)$quiz->getId();
		return [
			'course' => $cid,
			'module' => (int)$quiz->getId(),
			'exam_question' => (int)$examQuestion->getId(),
			'a1' => $qids['a1'], 'a2' => $qids['a2'], 'b1' => $qids['b1'], 'b2' => $qids['b2'],
		];
	}

	public function testInterleavedPracticeCrossesNonExamPoolsAndAlternatesTopics(): void
	{
		$f = $this->fixture(true);
		$attempt = $this->attempts->start(self::OWNER, $f['module'], 'int-interleave-' . bin2hex(random_bytes(6)));
		$this->ids['attempt'][] = (int)$attempt->getId();
		$ids = array_map('intval', json_decode((string)$attempt->getQuestionIds(), true));

		self::assertCount(4, $ids);
		self::assertEmpty(array_diff($ids, [$f['a1'], $f['a2'], $f['b1'], $f['b2']]));
		self::assertNotContains($f['exam_question'], $ids);
		$topics = array_map(static fn (int $id): string => in_array($id, [$f['a1'], $f['a2']], true) ? 'math' : 'science', $ids);
		foreach ($topics as $i => $topic) {
			if ($i > 0) {
				self::assertNotSame($topics[$i - 1], $topic);
			}
		}
	}

	public function testInterleaveOffKeepsPracticeInBoundPool(): void
	{
		$f = $this->fixture(false);
		$attempt = $this->attempts->start(self::OWNER, $f['module'], 'int-boundary-' . bin2hex(random_bytes(6)));
		$this->ids['attempt'][] = (int)$attempt->getId();
		$ids = array_map('intval', json_decode((string)$attempt->getQuestionIds(), true));

		self::assertCount(2, $ids);
		self::assertEmpty(array_diff($ids, [$f['a1'], $f['a2']]));
	}
}
