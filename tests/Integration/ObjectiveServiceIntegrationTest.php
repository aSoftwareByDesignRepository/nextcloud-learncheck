<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB FM-01 proof: schema, CAS, graph validation, atomic replacement, and cleanup. */
final class ObjectiveServiceIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private ObjectiveService $objectives;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'objective' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		foreach (['lrc_objective', 'lrc_objlink', 'lrc_objprereq'] as $table) {
			if (!$this->db->tableExists($table)) {
				$this->markTestSkipped($table . ' not present; run app upgrade first.');
			}
		}
		$this->objectives = \OCP\Server::get(ObjectiveService::class);
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
	}

	protected function tearDown(): void
	{
		foreach ([['lrc_objlink', 'objective_id'], ['lrc_objprereq', 'objective_id'], ['lrc_objprereq', 'prereq_objective_id']] as [$table, $column]) {
			foreach ($this->ids['objective'] ?? [] as $id) {
				try {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($id)));
					$qb->executeStatement();
				} catch (\Throwable) {
				}
			}
		}
		foreach (['objective' => 'lrc_objective', 'module' => 'lrc_module', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
			foreach ($this->ids[$kind] ?? [] as $id) {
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

	private function fixture(): array
	{
		$token = 'objint-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Objective integration ' . $token,
			'visibility' => 'private',
			'source_ref' => $token,
		]);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;
		$pool = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Pool ' . $token, 'source_ref' => $token . ':pool']);
		$this->ids['pool'][] = (int)$pool->getId();
		$question = $this->questions->createQuestion(self::OWNER, (int)$pool->getId(), [
			'type' => 'truefalse',
			'stem' => 'Integration statement?',
			'payload' => ['correct' => true],
			'source_ref' => $token . ':question',
		]);
		$this->ids['question'][] = (int)$question->getId();
		$module = $this->modules->create(self::OWNER, $cid, [
			'title' => 'Lesson ' . $token,
			'kind' => 'lesson',
			'payload' => ['body_markdown' => 'Integration lesson'],
			'source_ref' => $token . ':module',
		]);
		$this->ids['module'][] = (int)$module->getId();
		return [$cid, (int)$pool->getId(), (int)$question->getId(), (int)$module->getId()];
	}

	public function testLifecycleCasLinksPrereqsAndArchiveDelete(): void
	{
		[$cid, $poolId, $questionId, $moduleId] = $this->fixture();

		$created = $this->objectives->create(self::OWNER, $cid, [
			'title' => 'Understand integration',
			'learner_statement' => 'I can explain the objective lifecycle.',
			'mastery_threshold' => 80,
			'blueprint_weight' => 40,
		]) ;
		$oid = (int)$created['id'];
		$this->ids['objective'][] = $oid;
		self::assertSame(1, $created['revision']);
		self::assertTrue($created['active']);

		try {
			$this->objectives->create(self::OWNER, $cid, [
				'title' => 'Understand integration',
				'learner_statement' => 'Duplicate title probe.',
			]);
			self::fail('duplicate title must fail');
		} catch (ValidationException $e) {
			self::assertSame('objective_title_duplicate', $e->getErrorCode());
		}

		$updated = $this->objectives->update(self::OWNER, $oid, [
			'expected_revision' => 1,
			'title' => 'Understand objective integration',
			'mastery_threshold' => 90,
		]);
		self::assertSame(2, $updated['revision']);
		try {
			$this->objectives->update(self::OWNER, $oid, ['expected_revision' => 1, 'title' => 'Stale write']);
			self::fail('stale revision must fail');
		} catch (DomainException $e) {
			self::assertSame('conflict_stale_objective', $e->getErrorCode());
		}

		$links = $this->objectives->replaceLinks(self::OWNER, $oid, [
			'expected_revision' => 2,
			'links' => [
				['target_type' => 'module', 'target_id' => $moduleId, 'weight' => 2],
				['target_type' => 'pool', 'target_id' => $poolId, 'weight' => 1],
				['target_type' => 'question', 'target_id' => $questionId, 'weight' => 4],
				['target_type' => 'question', 'target_id' => $questionId, 'weight' => 5],
			],
		]);
		self::assertCount(3, $links, 'duplicate target rows are deduped');
		$questionLinks = array_values(array_filter($links, static fn ($row) => $row['target_type'] === 'question'));
		self::assertSame(5, $questionLinks[0]['weight'], 'latest duplicate weight wins');

		$second = $this->objectives->create(self::OWNER, $cid, [
			'title' => 'Apply integration',
			'learner_statement' => 'I can apply objective prerequisites.',
		]);
		$secondId = (int)$second['id'];
		$this->ids['objective'][] = $secondId;
		$prereqs = $this->objectives->replacePrereqs(self::OWNER, $secondId, [
			'expected_revision' => 1,
			'prereq_objective_ids' => [$oid],
		]);
		self::assertSame([$oid], $prereqs);
		try {
			$this->objectives->replacePrereqs(self::OWNER, $oid, [
				'expected_revision' => 3,
				'prereq_objective_ids' => [$secondId],
			]);
			self::fail('cycle must fail');
		} catch (DomainException $e) {
			self::assertSame('objective_prereq_cycle', $e->getErrorCode());
		}

		$archived = $this->objectives->delete(self::OWNER, $oid, ['expected_revision' => 3]);
		self::assertFalse($archived['deleted']);
		self::assertTrue($archived['archived']);
		self::assertFalse($archived['objective']['active']);

		$isolated = $this->objectives->create(self::OWNER, $cid, [
			'title' => 'Temporary isolated objective',
			'learner_statement' => 'I can be removed completely.',
		]);
		$isolatedId = (int)$isolated['id'];
		$this->ids['objective'][] = $isolatedId;
		$deleted = $this->objectives->delete(self::OWNER, $isolatedId, ['expected_revision' => 1]);
		self::assertTrue($deleted['deleted']);
		$qb = $this->db->getQueryBuilder();
		$remaining = $qb->select($qb->func()->count('id'))->from('lrc_objective')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($isolatedId)))
			->executeQuery()->fetchOne();
		self::assertSame(0, (int)$remaining, 'unused objective row is durably removed');
	}

	public function testForeignEditorAndUnknownObjectiveUseUniformNotFound(): void
	{
		[$cid] = $this->fixture();
		$this->expectException(NotFoundException::class);
		$this->objectives->create('definitely-not-the-owner', $cid, [
			'title' => 'Forbidden write probe',
			'learner_statement' => 'Must not persist.',
		]);
	}
}
