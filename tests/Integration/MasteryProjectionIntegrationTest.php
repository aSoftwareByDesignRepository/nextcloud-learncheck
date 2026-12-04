<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\MasteryProjectionService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB FM-03 proof: deterministic replay, weighting gates, review semantics, persistence. */
final class MasteryProjectionIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private MasteryProjectionService $mastery;
	private ObjectiveService $objectives;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'objective' => [], 'response' => [], 'review' => [], 'attempt' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		foreach (['lrc_objective', 'lrc_objlink', 'lrc_objmast'] as $table) {
			if (!$this->db->tableExists($table)) {
				$this->markTestSkipped($table . ' not present; run schema repair first.');
			}
		}
		$this->mastery = \OCP\Server::get(MasteryProjectionService::class);
		$this->objectives = \OCP\Server::get(ObjectiveService::class);
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['objective'] as $id) {
			foreach ([['lrc_objmast', 'objective_id'], ['lrc_objlink', 'objective_id'], ['lrc_objprereq', 'objective_id'], ['lrc_objprereq', 'prereq_objective_id']] as [$table, $column]) {
				try {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($id)))->executeStatement();
				} catch (\Throwable) {
				}
			}
		}
		foreach ($this->ids['attempt'] as $attemptId) {
			try {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('lrc_attempt_proj')->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId)))->executeStatement();
			} catch (\Throwable) {
			}
		}
		foreach (['review' => 'lrc_review', 'response' => 'lrc_response', 'attempt' => 'lrc_attempt', 'objective' => 'lrc_objective', 'module' => 'lrc_module', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
			foreach ($this->ids[$kind] as $id) {
				try {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq('id', $qb->createNamedParameter($id)))->executeStatement();
				} catch (\Throwable) {
				}
			}
		}
		parent::tearDown();
	}

	/** @return array{0:int,1:int,2:int,3:int,4:int} course,pool,question,unmapped question,lesson module */
	private function fixture(): array
	{
		$token = 'mastint-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Mastery integration ' . $token,
			'visibility' => 'private',
			'source_ref' => $token,
		]);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;
		$pool = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Pool ' . $token, 'source_ref' => $token . ':pool']);
		$poolId = (int)$pool->getId();
		$this->ids['pool'][] = $poolId;
		$q1 = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'truefalse', 'stem' => 'Mapped statement?', 'payload' => ['correct' => true], 'source_ref' => $token . ':q1',
		]);
		$q2 = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'truefalse', 'stem' => 'Unmapped statement?', 'payload' => ['correct' => true], 'source_ref' => $token . ':q2',
		]);
		$this->ids['question'][] = (int)$q1->getId();
		$this->ids['question'][] = (int)$q2->getId();
		$module = $this->modules->create(self::OWNER, $cid, [
			'title' => 'Lesson ' . $token, 'kind' => 'lesson', 'payload' => ['body_markdown' => 'Lesson'], 'source_ref' => $token . ':module',
		]);
		$this->ids['module'][] = (int)$module->getId();
		return [$cid, $poolId, (int)$q1->getId(), (int)$q2->getId(), (int)$module->getId()];
	}

	private function insertResponse(int $questionId, ?int $correct, string $respondedAt, int $needsReview = 0, ?int $attemptId = null): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_response')
			->values([
				'attempt_id' => $qb->createNamedParameter($attemptId),
				'question_id' => $qb->createNamedParameter($questionId),
				'user_id' => $qb->createNamedParameter(self::OWNER),
				'payload' => $qb->createNamedParameter('true'),
				'correct' => $qb->createNamedParameter($correct),
				'auto_scored' => $qb->createNamedParameter($correct === null ? 0 : 1),
				'needs_review' => $qb->createNamedParameter($needsReview),
				'responded_at' => $qb->createNamedParameter($respondedAt),
				'created_at' => $qb->createNamedParameter($respondedAt),
			])->executeStatement();
		$id = (int)$this->db->lastInsertId('lrc_response');
		$this->ids['response'][] = $id;
		return $id;
	}

	private function objectiveAt(int $cid, string $title, int $questionId, int $moduleId, int $weight = 1): int
	{
		$created = $this->objectives->create(self::OWNER, $cid, [
			'title' => $title,
			'learner_statement' => 'I can demonstrate ' . $title,
			'mastery_threshold' => 80,
		]);
		$oid = (int)$created['id'];
		$this->ids['objective'][] = $oid;
		$this->objectives->replaceLinks(self::OWNER, $oid, [
			'expected_revision' => 1,
			'links' => [
				['target_type' => 'question', 'target_id' => $questionId, 'weight' => $weight],
				['target_type' => 'module', 'target_id' => $moduleId, 'weight' => 1],
			],
		]);
		return $oid;
	}

	public function testProjectionIsReplayableAndPersistsEvidenceBearingRows(): void
	{
		[$cid, , $qid, $unmappedQid, $moduleId] = $this->fixture();
		$secureId = $this->objectiveAt($cid, 'Secure integration objective', $qid, $moduleId);
		$emptyCreated = $this->objectives->create(self::OWNER, $cid, [
			'title' => 'Empty integration objective',
			'learner_statement' => 'I can demonstrate an empty objective state.',
			'mastery_threshold' => 80,
		]);
		$emptyId = (int)$emptyCreated['id'];
		$this->ids['objective'][] = $emptyId;
		$this->objectives->replaceLinks(self::OWNER, $emptyId, [
			'expected_revision' => 1,
			'links' => [['target_type' => 'module', 'target_id' => $moduleId, 'weight' => 1]],
		]);
		for ($i = 0; $i < 5; $i++) {
			$this->insertResponse($qid, 1, '2026-12-01 10:00:0' . $i);
		}
		$this->insertResponse($unmappedQid, 0, '2026-12-01 11:00:00');

		$asOf = new \DateTimeImmutable('2026-12-02T12:00:00+00:00');
		$first = $this->mastery->project(self::OWNER, $cid, $asOf)['output'];
		$second = $this->mastery->project(self::OWNER, $cid, $asOf)['output'];
		self::assertSame($first, $second, 'identical evidence/config/as-of replay is byte-identical');

		$byId = [];
		foreach ($first['objectives'] as $row) {
			$byId[(int)$row['objective_id']] = $row;
		}
		self::assertSame('secure', $byId[$secureId]['state']);
		self::assertSame(100.0, $byId[$secureId]['mastery_score']);
		self::assertSame(5, $byId[$secureId]['evidence_count']);
		self::assertSame($moduleId, $byId[$secureId]['remediation']['lesson_module_id']);
		self::assertSame('not_started', $byId[$emptyId]['state']);
		self::assertNull($byId[$emptyId]['mastery_score']);
		self::assertFalse(isset($byId[$emptyId]['mastery_score']) && is_float($byId[$emptyId]['mastery_score']), 'no fake numeric precision for empty evidence');
		self::assertSame(1, $first['unmapped_coverage']['question_count']);
		self::assertSame(1, $first['unmapped_coverage']['response_count']);

		$this->mastery->rebuildForUserCourse(self::OWNER, $cid, $asOf);
		$rows = $this->mastery->project(self::OWNER, $cid, $asOf)['persist_rows'];
		self::assertCount(1, $rows, 'zero-evidence presentation rows are not persisted as fake evidence');
		self::assertSame($secureId, $rows[0]->getObjectiveId());
		self::assertSame(5, $rows[0]->getEvidenceCount());
		self::assertSame(0.408, $rows[0]->getUncertainty());
	}

	public function testPendingReviewExcludedUntilVerdictAndExamExcludedUntilSubmit(): void
	{
		[$cid, $poolId, $qid, , $moduleId] = $this->fixture();
		$oid = $this->objectiveAt($cid, 'Review gated objective', $qid, $moduleId);
		$responseId = $this->insertResponse($qid, null, '2026-12-01 10:00:00', 1);
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_review')->values(['response_id' => $qb->createNamedParameter($responseId)])->executeStatement();
		$reviewId = (int)$this->db->lastInsertId('lrc_review');
		$this->ids['review'][] = $reviewId;

		$asOf = new \DateTimeImmutable('2026-12-02T12:00:00+00:00');
		$out = $this->mastery->project(self::OWNER, $cid, $asOf)['output'];
		$row = array_values(array_filter($out['objectives'], static fn ($r) => (int)$r['objective_id'] === $oid))[0];
		self::assertSame(0, $row['evidence_count'], 'pending free-text review contributes no mastery');

		$qb = $this->db->getQueryBuilder();
		$qb->update('lrc_review')->set('verdict', $qb->createNamedParameter('accepted'))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($reviewId)))->executeStatement();
		$out = $this->mastery->project(self::OWNER, $cid, $asOf)['output'];
		$row = array_values(array_filter($out['objectives'], static fn ($r) => (int)$r['objective_id'] === $oid))[0];
		self::assertSame(1, $row['evidence_count'], 'accepted review becomes effective correct evidence');
		self::assertSame(100.0, $row['mastery_score']);

		// Exam responses are not practice leakage: before submit they are invisible,
		// after the standardized submit boundary they carry the 1.5 exam weight.
		$now = '2026-12-01 12:00:00';
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_attempt')->values([
			'quiz_kind' => $qb->createNamedParameter('exam'),
			'pool_id' => $qb->createNamedParameter($poolId),
			'user_id' => $qb->createNamedParameter(self::OWNER),
			'started_at' => $qb->createNamedParameter($now),
			'seed' => $qb->createNamedParameter('exam-fixture-' . $poolId),
			'created_at' => $qb->createNamedParameter($now),
		])->executeStatement();
		$attemptId = (int)$this->db->lastInsertId('lrc_attempt');
		$this->ids['attempt'][] = $attemptId;
		$examResponse = $this->insertResponse($qid, 1, $now, 0, $attemptId);
		self::assertGreaterThan(0, $examResponse);
		$out = $this->mastery->project(self::OWNER, $cid, $asOf)['output'];
		$row = array_values(array_filter($out['objectives'], static fn ($r) => (int)$r['objective_id'] === $oid))[0];
		self::assertSame(1, $row['evidence_count'], 'unsubmitted exam response remains excluded');

		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_attempt_proj')->values([
			'attempt_id' => $qb->createNamedParameter($attemptId),
			'state' => $qb->createNamedParameter('submitted'),
			'submitted_at' => $qb->createNamedParameter('2026-12-01 12:30:00'),
			'created_at' => $qb->createNamedParameter($now),
			'updated_at' => $qb->createNamedParameter($now),
		])->executeStatement();
		$out = $this->mastery->project(self::OWNER, $cid, $asOf)['output'];
		$row = array_values(array_filter($out['objectives'], static fn ($r) => (int)$r['objective_id'] === $oid))[0];
		self::assertSame(2, $row['evidence_count'], 'submitted exam response becomes mastery evidence');
	}

	public function testArchivedObjectiveRetainsEvidenceAndIsLabeledInProjection(): void
	{
		[$cid, , $qid, , $moduleId] = $this->fixture();
		$oid = $this->objectiveAt($cid, 'Archived evidence objective', $qid, $moduleId);
		$this->insertResponse($qid, 1, '2026-12-01 10:00:00');

		$deleted = $this->objectives->delete(self::OWNER, $oid, ['expected_revision' => 2]);
		self::assertFalse($deleted['deleted']);
		self::assertTrue($deleted['archived']);

		$out = $this->mastery->project(self::OWNER, $cid, new \DateTimeImmutable('2026-12-02T12:00:00+00:00'))['output'];
		$row = array_values(array_filter($out['objectives'], static fn ($r) => (int)$r['objective_id'] === $oid))[0];
		self::assertTrue($row['archived']);
		self::assertSame(1, $row['evidence_count'], 'archiving does not erase append-only mastery evidence');
		self::assertSame(100.0, $row['mastery_score']);
	}

	public function testWeakPrerequisiteIsExposedBeforeDependentObjective(): void
	{
		[$cid, , $qid, , $moduleId] = $this->fixture();
		$weakId = $this->objectiveAt($cid, 'Prerequisite objective', $qid, $moduleId);
		$dependentId = $this->objectiveAt($cid, 'Dependent objective', $qid, $moduleId);
		$this->objectives->replacePrereqs(self::OWNER, $dependentId, [
			'expected_revision' => 2,
			'prereq_objective_ids' => [$weakId],
		]);
		for ($i = 0; $i < 3; $i++) {
			$this->insertResponse($qid, 0, '2026-12-01 09:00:0' . $i);
		}
		$out = $this->mastery->project(self::OWNER, $cid, new \DateTimeImmutable('2026-12-02T12:00:00+00:00'))['output'];
		$byId = [];
		foreach ($out['objectives'] as $row) {
			$byId[(int)$row['objective_id']] = $row;
		}
		self::assertSame('needs_review', $byId[$weakId]['state']);
		self::assertSame([$weakId], $byId[$dependentId]['weak_prereq_objective_ids']);
	}
}
