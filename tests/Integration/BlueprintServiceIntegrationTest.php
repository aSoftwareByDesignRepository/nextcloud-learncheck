<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Service\BlueprintService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB FM-02 proof: blueprint projection, author-only access, and durable cache. */
final class BlueprintServiceIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private BlueprintService $blueprints;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	private ObjectiveService $objectives;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'objective' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		if (!$this->db->tableExists('lrc_bprint')) {
			$this->markTestSkipped('lrc_bprint not present; run app upgrade first.');
		}
		$this->blueprints = \OCP\Server::get(BlueprintService::class);
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
		$this->objectives = \OCP\Server::get(ObjectiveService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['course'] as $courseId) {
			foreach (['lrc_bprint' => 'course_id', 'lrc_objlink' => 'course_id', 'lrc_objprereq' => 'course_id'] as $table => $column) {
				try {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($courseId)));
					$qb->executeStatement();
				} catch (\Throwable) {
				}
			}
		}
		foreach (['objective' => 'lrc_objective', 'module' => 'lrc_module', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
			foreach ($this->ids[$kind] as $id) {
				try {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq('id', $qb->createNamedParameter($id)));
					$qb->executeStatement();
				} catch (\Throwable) {
				}
			}
		}
		parent::tearDown();
	}

	public function testBlueprintComputesCurrentCoverageAndDurableCache(): void
	{
		$token = 'bpint-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, ['title' => 'Blueprint integration ' . $token, 'visibility' => 'private', 'source_ref' => $token]);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;

		$practicePool = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Practice ' . $token, 'source_ref' => $token . ':practice']);
		$examPool = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Exam ' . $token, 'source_ref' => $token . ':exam']);
		$this->ids['pool'][] = (int)$practicePool->getId();
		$this->ids['pool'][] = (int)$examPool->getId();
		$practiceQuestion = $this->questions->createQuestion(self::OWNER, (int)$practicePool->getId(), [
			'type' => 'truefalse', 'stem' => 'Practice blueprint stem?', 'payload' => ['correct' => true], 'source_ref' => $token . ':pq',
		]);
		$examQuestion = $this->questions->createQuestion(self::OWNER, (int)$examPool->getId(), [
			'type' => 'truefalse', 'stem' => 'Exam blueprint stem?', 'payload' => ['correct' => true], 'source_ref' => $token . ':eq',
		]);
		$this->ids['question'][] = (int)$practiceQuestion->getId();
		$this->ids['question'][] = (int)$examQuestion->getId();
		$lesson = $this->modules->create(self::OWNER, $cid, [
			'title' => 'Lesson ' . $token, 'kind' => 'lesson', 'payload' => ['body_markdown' => 'Lesson'], 'source_ref' => $token . ':lesson',
		]);
		$exam = $this->modules->create(self::OWNER, $cid, [
			'title' => 'Exam ' . $token,
			'kind' => 'exam',
			'payload' => ['pool_id' => (int)$examPool->getId(), 'pass_percent' => 60, 'duration_minutes' => 30],
			'source_ref' => $token . ':exam-module',
		]);
		$this->ids['module'][] = (int)$lesson->getId();
		$this->ids['module'][] = (int)$exam->getId();

		$objective = $this->objectives->create(self::OWNER, $cid, [
			'title' => 'Covered objective ' . $token,
			'learner_statement' => 'I can demonstrate the covered objective.',
			'blueprint_weight' => 100,
		]);
		$oid = (int)$objective['id'];
		$this->ids['objective'][] = $oid;
		$this->objectives->replaceLinks(self::OWNER, $oid, [
			'expected_revision' => 1,
			'links' => [
				['target_type' => 'module', 'target_id' => (int)$lesson->getId(), 'weight' => 3],
				['target_type' => 'pool', 'target_id' => (int)$practicePool->getId(), 'weight' => 3],
				['target_type' => 'pool', 'target_id' => (int)$examPool->getId(), 'weight' => 3],
			],
		]);

		$out = $this->blueprints->blueprintForEditor(self::OWNER, $cid);
		self::assertSame('valid', $out['status']);
		self::assertFalse($out['stale']);
		self::assertSame([], $out['course_warnings']);
		self::assertSame([], $out['exam_warnings']);
		$row = $out['objectives'][0];
		self::assertTrue($row['taught']);
		self::assertTrue($row['practiced']);
		self::assertTrue($row['assessed']);
		self::assertSame(2, $row['active_question_count']);
		self::assertSame(100.0, $row['actual_exam_percent']);
		self::assertSame(1, $this->cacheRowCount($cid), 'first read stores exactly one durable projection cache row');

		$uncovered = $this->objectives->create(self::OWNER, $cid, [
			'title' => 'Uncovered objective ' . $token,
			'learner_statement' => 'I need authored coverage.',
		]);
		$this->ids['objective'][] = (int)$uncovered['id'];
		$updated = $this->blueprints->blueprintForEditor(self::OWNER, $cid);
		$byId = array_column($updated['objectives'], null, 'objective_id');
		self::assertSame('warnings', $updated['status']);
		self::assertContains('objective_uncovered', $byId[(int)$uncovered['id']]['warnings']);
		self::assertSame(1, $this->cacheRowCount($cid), 'cache is an upserted projection row, not an append-only duplicate');

		$stored = $this->cachedPayload($cid);
		self::assertSame('warnings', $stored['status'] ?? null, 'durable cache reflects current state after recalculation');
		self::assertCount(2, $stored['objectives'] ?? []);
	}

	public function testNonEditorReceivesUniformNotFoundBeforeProjectionRead(): void
	{
		$course = $this->courses->create(self::OWNER, ['title' => 'Blueprint private ' . bin2hex(random_bytes(5)), 'visibility' => 'private']);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;
		$this->expectException(NotFoundException::class);
		try {
			$this->blueprints->blueprintForEditor('lrc_e2e_member', $cid);
		} finally {
			self::assertSame(0, $this->cacheRowCount($cid), 'denied access never creates a projection cache row');
		}
	}

	private function cacheRowCount(int $courseId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from('lrc_bprint')
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function cachedPayload(int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('payload_json')->from('lrc_bprint')
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId)));
		$json = $qb->executeQuery()->fetchOne();
		self::assertIsString($json);
		$payload = json_decode($json, true);
		self::assertIsArray($payload);
		return $payload;
	}
}
