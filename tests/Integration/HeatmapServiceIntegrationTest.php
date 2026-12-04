<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\AssignmentService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\HeatmapService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\MisconceptionService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB FM-10 proof: assignment scoping, aggregate shape, reteach filtering, privacy floor. */
final class HeatmapServiceIntegrationTest extends TestCase
{
	private const OWNER = 'admin';
	private const LEARNER = 'lrc_e2e';
	private const STRANGER = 'lrwa_stranger_vvugj';

	private IDBConnection $db;
	private HeatmapService $heatmaps;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	private ObjectiveService $objectives;
	private MisconceptionService $misconceptions;
	private AssignmentService $assignments;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'objective' => [], 'misconception' => [], 'assignment' => [], 'objmast' => [], 'attempt' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		\OC_App::loadApp('learncheck');
		$this->db = \OCP\Server::get(IDBConnection::class);
		foreach (['lrc_objmast', 'lrc_assignment', 'lrc_obligation'] as $table) {
			if (!$this->db->tableExists($table)) {
				$this->markTestSkipped($table . ' not present; run schema repair first.');
			}
		}
		$this->heatmaps = \OCP\Server::get(HeatmapService::class);
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
		$this->objectives = \OCP\Server::get(ObjectiveService::class);
		$this->misconceptions = \OCP\Server::get(MisconceptionService::class);
		$this->assignments = \OCP\Server::get(AssignmentService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['attempt'] as $id) {
			foreach ([['lrc_attsnap', 'attempt_id'], ['lrc_response', 'attempt_id'], ['lrc_attempt_event', 'attempt_id'], ['lrc_attempt_proj', 'attempt_id'], ['lrc_attempt', 'id']] as [$table, $column]) {
				$this->deleteWhere($table, $column, $id);
			}
		}
		foreach ($this->ids['misconception'] as $id) { $this->deleteWhere('lrc_miscon', 'id', $id); }
		foreach ($this->ids['objmast'] as $id) { $this->deleteWhere('lrc_objmast', 'id', $id); }
		foreach ($this->ids['assignment'] as $id) {
			foreach ([['lrc_obligation', 'assignment_id'], ['lrc_assignee', 'assignment_id'], ['lrc_assignment', 'id']] as [$table, $column]) {
				$this->deleteWhere($table, $column, $id);
			}
		}
		foreach ($this->ids['objective'] as $id) {
			foreach ([['lrc_objlink', 'objective_id'], ['lrc_objprereq', 'objective_id'], ['lrc_objprereq', 'prereq_objective_id'], ['lrc_objmast', 'objective_id']] as [$table, $column]) {
				$this->deleteWhere($table, $column, $id);
			}
		}
		foreach (['objective' => 'lrc_objective', 'module' => 'lrc_module', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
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
	private function fixture(): array
	{
		$token = 'fm10-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, ['title' => 'FM10 ' . $token, 'path_mode' => 'free', 'source_ref' => $token]);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;
		$pool = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Practice ' . $token, 'source_ref' => $token . ':pool']);
		$pid = (int)$pool->getId();
		$this->ids['pool'][] = $pid;
		$question = $this->questions->createQuestion(self::OWNER, $pid, [
			'type' => 'single',
			'stem' => 'Heatmap objective question?',
			'payload' => ['options' => [
				['id' => 'a', 'text' => 'Correct concept', 'correct' => true],
				['id' => 'b', 'text' => 'Confused concept', 'correct' => false, 'feedback' => 'This confuses X with Y.', 'misconception_code' => 'x_vs_y'],
			]],
			'source_ref' => $token . ':q',
		]);
		$qid = (int)$question->getId();
		$this->ids['question'][] = $qid;
		$quiz = $this->modules->create(self::OWNER, $cid, ['title' => 'Quiz ' . $token, 'kind' => 'quiz', 'payload' => ['pool_id' => $pid, 'question_count' => 1, 'pass_percent' => 0], 'position' => 1, 'source_ref' => $token . ':quiz']);
		$this->ids['module'][] = (int)$quiz->getId();
		$objective = $this->objectives->create(self::OWNER, $cid, ['title' => 'Objective ' . $token, 'learner_statement' => 'I can answer the heatmap objective.', 'mastery_threshold' => 80]);
		$oid = (int)$objective['id'];
		$this->ids['objective'][] = $oid;
		$this->objectives->replaceLinks(self::OWNER, $oid, ['expected_revision' => 1, 'links' => [['target_type' => 'question', 'target_id' => $qid, 'weight' => 2]]]);
		$misconception = $this->misconceptions->create(self::OWNER, $cid, ['code' => 'x_vs_y', 'title' => 'Confuses X with Y', 'objective_id' => $oid]);
		$this->ids['misconception'][] = (int)$misconception['id'];
		$assignment = $this->assignments->create(self::OWNER, [
			'course_id' => $cid,
			'title' => 'FM10 assignment ' . $token,
			'targets' => [['target_type' => 'user', 'target_id' => self::LEARNER]],
		]);
		$aid = (int)$assignment->getId();
		$this->ids['assignment'][] = $aid;
		return ['course' => $cid, 'pool' => $pid, 'question' => $qid, 'objective' => $oid, 'assignment' => $aid];
	}

	/** Arrange one immutable wrong single-choice response fact with frozen distractor metadata. */
	private function insertMisconceptionEvidence(array $f): void
	{
		$now = gmdate('Y-m-d H:i:s');
		$token = 'hm-miscon-' . bin2hex(random_bytes(8));
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_attempt')->values([
			'quiz_kind' => $qb->createNamedParameter('practice'),
			'pool_id' => $qb->createNamedParameter($f['pool']),
			'assignment_id' => $qb->createNamedParameter($f['assignment']),
			'user_id' => $qb->createNamedParameter(self::LEARNER),
			'started_at' => $qb->createNamedParameter($now),
			'seed' => $qb->createNamedParameter(hash('sha256', $token)),
			'question_ids' => $qb->createNamedParameter(json_encode([$f['question']])),
			'request_id' => $qb->createNamedParameter($token),
			'created_at' => $qb->createNamedParameter($now),
		])->executeStatement();
		$attemptId = (int)$this->db->lastInsertId('lrc_attempt');
		$this->ids['attempt'][] = $attemptId;

		$snapshot = json_encode([
			'type' => 'single',
			'stem' => 'Heatmap objective question?',
			'payload' => ['options' => [
				['id' => 'a', 'text' => 'Correct concept', 'correct' => true],
				['id' => 'b', 'text' => 'Confused concept', 'correct' => false, 'feedback' => 'This confuses X with Y.', 'misconception_code' => 'x_vs_y'],
			]],
		], JSON_UNESCAPED_SLASHES);
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_attsnap')->values([
			'attempt_id' => $qb->createNamedParameter($attemptId),
			'question_id' => $qb->createNamedParameter($f['question']),
			'position' => $qb->createNamedParameter(1),
			'snapshot_json' => $qb->createNamedParameter($snapshot),
			'created_at' => $qb->createNamedParameter($now),
		])->executeStatement();

		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_response')->values([
			'attempt_id' => $qb->createNamedParameter($attemptId),
			'question_id' => $qb->createNamedParameter($f['question']),
			'user_id' => $qb->createNamedParameter(self::LEARNER),
			'payload' => $qb->createNamedParameter(json_encode('b')),
			'correct' => $qb->createNamedParameter(0),
			'auto_scored' => $qb->createNamedParameter(1),
			'needs_review' => $qb->createNamedParameter(0),
			'responded_at' => $qb->createNamedParameter($now),
			'client_uuid' => $qb->createNamedParameter($token . ':r'),
			'created_at' => $qb->createNamedParameter($now),
		])->executeStatement();
	}

	private function insertMastery(int $courseId, int $objectiveId, string $uid, int $evidenceCount, float $correct, float $total): void
	{
		$now = gmdate('Y-m-d H:i:s');
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_objmast')->values([
			'user_id' => $qb->createNamedParameter($uid),
			'course_id' => $qb->createNamedParameter($courseId),
			'objective_id' => $qb->createNamedParameter($objectiveId),
			'algorithm_version' => $qb->createNamedParameter('objmast_v1'),
			'mastery_score' => $qb->createNamedParameter(round(100 * $correct / max(0.001, $total), 1)),
			'evidence_count' => $qb->createNamedParameter($evidenceCount),
			'weighted_correct' => $qb->createNamedParameter($correct),
			'weighted_total' => $qb->createNamedParameter($total),
			'uncertainty' => $qb->createNamedParameter(0.5),
			'state' => $qb->createNamedParameter('needs_review'),
			'last_evidence_at' => $qb->createNamedParameter($now),
			'projection_stale' => $qb->createNamedParameter(0),
			'created_at' => $qb->createNamedParameter($now),
			'updated_at' => $qb->createNamedParameter($now),
		])->executeStatement();
		$this->ids['objmast'][] = (int)$this->db->lastInsertId('lrc_objmast');
	}

	public function testAssignmentHeatmapShapeAndReteachObjectiveFilter(): void
	{
		$f = $this->fixture();
		$this->insertMastery($f['course'], $f['objective'], self::LEARNER, 4, 1.5, 4.0);
		$out = $this->heatmaps->assignmentHeatmap(self::OWNER, $f['assignment']);
		self::assertSame(['type' => 'assignment', 'id' => $f['assignment']], $out['scope']);
		self::assertSame('objmast_v1', $out['algorithm_version']);
		self::assertFalse($out['privacy']['suppressed']);
		self::assertCount(1, $out['rows']);
		$row = $out['rows'][0];
		self::assertSame($f['objective'], $row['objective_id']);
		self::assertSame(4, $row['evidence_count']);
		self::assertSame(1, $row['learner_count']);
		self::assertSame('needs_review', $row['mastery_band']);
		self::assertNull($row['top_misconception']);
		self::assertNotNull($row['last_activity_at']);
		self::assertSame(1, $row['reteach']['eligible_question_count']);
		self::assertTrue($row['reteach']['available']);
		self::assertStringContainsString('/apps/learncheck/courses/' . $f['course'] . '/practice', (string)$row['reteach']['deeplink']);

		$reteach = $this->heatmaps->reteach(self::OWNER, $f['assignment'], $f['objective'], 5)['reteach'];
		self::assertTrue($reteach['available']);
		self::assertSame(1, $reteach['eligible_question_count']);
		self::assertSame('lsp1', $reteach['session_plan']['plan_version']);
		self::assertCount(1, $reteach['session_plan']['items']);
		self::assertSame($f['question'], $reteach['session_plan']['items'][0]['question_id']);
		self::assertContains($f['objective'], $reteach['session_plan']['items'][0]['objective_ids']);
		self::assertStringContainsString('objective_id=' . $f['objective'], $reteach['deeplink']);
	}

	public function testCrossAssignmentAccessIsUniform404(): void
	{
		$f = $this->fixture();
		try {
			$this->heatmaps->assignmentHeatmap(self::STRANGER, $f['assignment']);
			self::fail('stranger must not see assignment heatmap');
		} catch (NotFoundException $e) {
			self::assertSame('not_found', $e->getMessage());
		}
		try {
			$this->heatmaps->reteach(self::STRANGER, $f['assignment'], $f['objective']);
			self::fail('stranger must not reteach assignment');
		} catch (NotFoundException $e) {
			self::assertSame('not_found', $e->getMessage());
		}
	}

	public function testCourseAggregateBelowPrivacyFloorSuppressesValues(): void
	{
		$f = $this->fixture();
		$this->insertMastery($f['course'], $f['objective'], self::LEARNER, 4, 1.5, 4.0);
		$out = $this->heatmaps->courseHeatmap(self::OWNER, $f['course']);
		self::assertTrue($out['privacy']['suppressed']);
		self::assertSame(10, $out['privacy']['floor']);
		$row = $out['rows'][0];
		self::assertTrue($row['suppressed']);
		self::assertSame('privacy_floor', $row['suppression_reason']);
		self::assertNull($row['mastery_band']);
		self::assertNull($row['evidence_count']);
		self::assertNull($row['learner_count']);
		self::assertNull($row['top_misconception']);
	}

	public function testTopMisconceptionUsesHistoricalEvidenceAfterQuestionDeactivation(): void
	{
		$f = $this->fixture();
		$this->insertMastery($f['course'], $f['objective'], self::LEARNER, 4, 1.5, 4.0);
		$this->insertMisconceptionEvidence($f);
		$this->questions->updateQuestion(self::OWNER, $f['question'], ['active' => false]);

		$out = $this->heatmaps->assignmentHeatmap(self::OWNER, $f['assignment']);
		$top = $out['rows'][0]['top_misconception'];
		self::assertSame('x_vs_y', $top['code']);
		self::assertSame('Confuses X with Y', $top['title']);
		self::assertSame(1, $top['count']);
	}

	public function testReteachWithoutEligibleQuestionsIsPreciseValidationError(): void
	{
		$f = $this->fixture();
		$this->objectives->replaceLinks(self::OWNER, $f['objective'], ['expected_revision' => 2, 'links' => []]);
		try {
			$this->heatmaps->reteach(self::OWNER, $f['assignment'], $f['objective']);
			self::fail('empty reteach question set must be rejected');
		} catch (ValidationException $e) {
			self::assertSame('reteach_no_eligible_questions', $e->getErrorCode());
			self::assertArrayHasKey('objective_id', $e->getFields());
		}
	}
}
