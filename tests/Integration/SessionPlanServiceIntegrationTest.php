<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\SessionPlanService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB FM-04 proof: deterministic lsp1 composition, exclusion rules, filters, side-effect freedom. */
final class SessionPlanServiceIntegrationTest extends TestCase
{
	private const OWNER = 'admin';
	private const AS_OF = '2026-12-04T12:00:00+00:00';

	private IDBConnection $db;
	private SessionPlanService $plans;
	private ObjectiveService $objectives;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'objective' => [], 'response' => [], 'cardstate' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		foreach (['lrc_objective', 'lrc_objlink', 'lrc_objmast', 'lrc_cardstate'] as $table) {
			if (!$this->db->tableExists($table)) {
				$this->markTestSkipped($table . ' not present; run schema repair first.');
			}
		}
		$this->plans = \OCP\Server::get(SessionPlanService::class);
		$this->objectives = \OCP\Server::get(ObjectiveService::class);
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['cardstate'] as $id) {
			$this->deleteWhere('lrc_cardstate', 'id', $id);
		}
		foreach ($this->ids['objective'] as $id) {
			foreach ([['lrc_objmast', 'objective_id'], ['lrc_objlink', 'objective_id'], ['lrc_objprereq', 'objective_id'], ['lrc_objprereq', 'prereq_objective_id']] as [$table, $column]) {
				$this->deleteWhere($table, $column, $id);
			}
		}
		foreach (['response' => 'lrc_response', 'objective' => 'lrc_objective', 'module' => 'lrc_module', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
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

	private function asOf(): \DateTimeImmutable
	{
		return new \DateTimeImmutable(self::AS_OF);
	}

	/** @return array<string,int> */
	private function fixture(string $tokenSuffix = ''): array
	{
		$token = 'planint-' . bin2hex(random_bytes(8)) . $tokenSuffix;
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Planner integration ' . $token,
			'visibility' => 'private',
			'adaptive_practice' => 1,
			'interleave' => 0,
			'source_ref' => $token,
		]);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;

		$pool = $this->questions->createPool(self::OWNER, $cid, [
			'title' => 'Practice ' . $token,
			'recall_first' => 1,
			'source_ref' => $token . ':practice',
		]);
		$poolId = (int)$pool->getId();
		$this->ids['pool'][] = $poolId;
		$examPool = $this->questions->createPool(self::OWNER, $cid, [
			'title' => 'Exam ' . $token,
			'source_ref' => $token . ':exam',
		]);
		$examPoolId = (int)$examPool->getId();
		$this->ids['pool'][] = $examPoolId;

		$q1 = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'truefalse', 'stem' => 'Mapped planner statement?', 'payload' => ['correct' => true], 'source_ref' => $token . ':q1',
		]);
		$q2 = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'truefalse', 'stem' => 'Prerequisite planner statement?', 'payload' => ['correct' => true], 'source_ref' => $token . ':q2',
		]);
		$inactive = $this->questions->createQuestion(self::OWNER, $poolId, [
			'type' => 'truefalse', 'stem' => 'Inactive planner statement?', 'payload' => ['correct' => true], 'source_ref' => $token . ':inactive',
		]);
		$this->questions->updateQuestion(self::OWNER, (int)$inactive->getId(), ['active' => 0]);
		$examQuestion = $this->questions->createQuestion(self::OWNER, $examPoolId, [
			'type' => 'truefalse', 'stem' => 'Exam-only planner statement?', 'payload' => ['correct' => true], 'source_ref' => $token . ':examq',
		]);
		foreach ([$q1, $q2, $inactive, $examQuestion] as $question) {
			$this->ids['question'][] = (int)$question->getId();
		}
		$examModule = $this->modules->create(self::OWNER, $cid, [
			'title' => 'Exam module ' . $token,
			'kind' => 'exam',
			'payload' => ['pool_id' => $examPoolId, 'question_count' => 1, 'duration_minutes' => 10, 'pass_percent' => 80],
			'source_ref' => $token . ':exam-module',
		]);
		$this->ids['module'][] = (int)$examModule->getId();

		$main = $this->objectives->create(self::OWNER, $cid, [
			'title' => 'Main planner objective ' . $token,
			'learner_statement' => 'I can demonstrate the main planner objective.',
			'mastery_threshold' => 80,
		]);
		$mainId = (int)$main['id'];
		$this->ids['objective'][] = $mainId;
		$this->objectives->replaceLinks(self::OWNER, $mainId, [
			'expected_revision' => 1,
			'links' => [['target_type' => 'question', 'target_id' => (int)$q1->getId(), 'weight' => 1]],
		]);
		$prereq = $this->objectives->create(self::OWNER, $cid, [
			'title' => 'Prerequisite planner objective ' . $token,
			'learner_statement' => 'I can demonstrate the prerequisite planner objective.',
			'mastery_threshold' => 80,
		]);
		$prereqId = (int)$prereq['id'];
		$this->ids['objective'][] = $prereqId;
		$this->objectives->replaceLinks(self::OWNER, $prereqId, [
			'expected_revision' => 1,
			'links' => [['target_type' => 'question', 'target_id' => (int)$q2->getId(), 'weight' => 1]],
		]);
		$this->objectives->replacePrereqs(self::OWNER, $mainId, [
			'expected_revision' => 2,
			'prereq_objective_ids' => [$prereqId],
		]);

		return [
			'course' => $cid,
			'pool' => $poolId,
			'exam_pool' => $examPoolId,
			'exam_module' => (int)$examModule->getId(),
			'q1' => (int)$q1->getId(),
			'q2' => (int)$q2->getId(),
			'inactive' => (int)$inactive->getId(),
			'exam_question' => (int)$examQuestion->getId(),
			'main_objective' => $mainId,
			'prereq_objective' => $prereqId,
		];
	}

	private function insertResponse(int $questionId, int $correct, string $respondedAt): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_response')
			->values([
				'attempt_id' => $qb->createNamedParameter(null),
				'question_id' => $qb->createNamedParameter($questionId),
				'user_id' => $qb->createNamedParameter(self::OWNER),
				'payload' => $qb->createNamedParameter('true'),
				'correct' => $qb->createNamedParameter($correct),
				'auto_scored' => $qb->createNamedParameter(1),
				'needs_review' => $qb->createNamedParameter(0),
				'responded_at' => $qb->createNamedParameter($respondedAt),
				'created_at' => $qb->createNamedParameter($respondedAt),
			])->executeStatement();
		$this->ids['response'][] = (int)$this->db->lastInsertId('lrc_response');
	}

	private function insertCardstate(int $questionId, string $dueAt, float $difficulty): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('lrc_cardstate')
			->values([
				'user_id' => $qb->createNamedParameter(self::OWNER),
				'question_id' => $qb->createNamedParameter($questionId),
				'box' => $qb->createNamedParameter(1),
				'due_at' => $qb->createNamedParameter($dueAt),
				'lapses' => $qb->createNamedParameter(0),
				'last_event_at' => $qb->createNamedParameter($dueAt),
				'engine' => $qb->createNamedParameter('leitner'),
				'difficulty' => $qb->createNamedParameter($difficulty),
				'reps' => $qb->createNamedParameter(1),
				'updated_at' => $qb->createNamedParameter($dueAt),
			])->executeStatement();
		$this->ids['cardstate'][] = (int)$this->db->lastInsertId('lrc_cardstate');
	}

	private function countWhere(string $table, string $column, mixed $value): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function testPlannerIntegratesObjectiveMasteryCardstateAndExamExclusionDeterministically(): void
	{
		$f = $this->fixture();
		foreach ([1, 0, 0] as $i => $correct) {
			$this->insertResponse($f['q1'], $correct, '2026-12-01 10:00:0' . $i);
		}
		$this->insertCardstate($f['q2'], '2026-12-04 11:00:00', 8.0);

		$objmastBefore = $this->countWhere('lrc_objmast', 'course_id', $f['course']);
		$cardstateBefore = $this->countWhere('lrc_cardstate', 'question_id', $f['q2']);
		$first = $this->plans->planForUser(self::OWNER, $f['course'], 10, 'normal', null, null, null, false, $this->asOf());
		$second = $this->plans->planForUser(self::OWNER, $f['course'], 10, 'normal', null, null, null, false, $this->asOf());

		self::assertSame($first, $second, 'same evidence/config/as-of replay is byte-identical');
		self::assertSame('lsp1', $first['plan_version']);
		self::assertSame(64, strlen((string)$first['seed']));
		self::assertSame([$f['q2'], $f['q1']], array_column($first['items'], 'question_id'));
		self::assertSame('due', $first['items'][0]['reason']);
		self::assertSame('weak_objective', $first['items'][1]['reason']);
		self::assertSame([$f['prereq_objective']], $first['items'][0]['objective_ids']);
		self::assertSame([$f['main_objective']], $first['items'][1]['objective_ids']);
		self::assertTrue($first['items'][0]['recall_first']);
		self::assertTrue($first['recall_first']);
		self::assertSame(2, array_sum($first['composition']));
		self::assertSame(1, $first['composition']['due']);
		self::assertSame(1, $first['composition']['weak_objective']);
		self::assertSame(0, $first['composition']['transfer']);
		self::assertSame(1, $first['excluded']['exam_pool_questions']);
		self::assertSame(1, $first['excluded']['inactive_questions']);
		self::assertNotContains($f['exam_question'], array_column($first['items'], 'question_id'));
		self::assertNotContains($f['inactive'], array_column($first['items'], 'question_id'));
		self::assertSame($objmastBefore, $this->countWhere('lrc_objmast', 'course_id', $f['course']), 'planner never persists mastery rows');
		self::assertSame($cardstateBefore, $this->countWhere('lrc_cardstate', 'question_id', $f['q2']), 'planner never writes cardstate');
	}

	public function testObjectiveFilterAndTransitivePrerequisiteExpansionNarrowEligibleItems(): void
	{
		$f = $this->fixture('filter');
		$this->insertCardstate($f['q2'], '2026-12-04 11:00:00', 5.0);

		$direct = $this->plans->planForUser(self::OWNER, $f['course'], 10, 'normal', null, null, $f['main_objective'], false, $this->asOf());
		self::assertSame([$f['q1']], array_column($direct['items'], 'question_id'));

		$expanded = $this->plans->planForUser(self::OWNER, $f['course'], 10, 'normal', null, null, $f['main_objective'], true, $this->asOf());
		self::assertSame([$f['q2'], $f['q1']], array_column($expanded['items'], 'question_id'), 'q2 is due and outranks q1; both are eligible through the transitive prerequisite expansion');
	}

	public function testExamPoolAndExamModuleFiltersAreValidationFailures(): void
	{
		$f = $this->fixture('validation');
		try {
			$this->plans->planForUser(self::OWNER, $f['course'], 10, 'normal', null, $f['exam_pool'], null, false, $this->asOf());
			self::fail('exam-referenced pool filter must be rejected');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('pool_id', $e->getFields());
		}
		try {
			$this->plans->planForUser(self::OWNER, $f['course'], 10, 'normal', $f['exam_module'], null, null, false, $this->asOf());
			self::fail('exam module filter must be rejected');
		} catch (ValidationException $e) {
			self::assertArrayHasKey('module_id', $e->getFields());
		}
	}

	public function testAdaptiveOffStillPlansDeterministicallyWithoutWeakObjectiveBias(): void
	{
		$f = $this->fixture('static');
		foreach ([0, 0, 1] as $i => $correct) {
			$this->insertResponse($f['q1'], $correct, '2026-12-01 10:00:0' . $i);
		}
		$this->courses->update(self::OWNER, $f['course'], ['adaptive_practice' => 0]);

		$plan = $this->plans->planForUser(self::OWNER, $f['course'], 10, 'normal', null, null, null, false, $this->asOf());
		self::assertFalse($plan['adaptive']);
		self::assertSame($f['q2'], $plan['items'][0]['question_id'], 'with adaptive personalization disabled, the new-item fact outranks maintenance-only evidence');
		self::assertSame('new', $plan['items'][0]['reason']);
		self::assertSame('maintenance', $plan['items'][1]['reason']);
	}
}
