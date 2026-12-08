<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Db\StudyplanMapper;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\LearningService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\UserClock;
use OCP\IDBConnection;
use Test\TestCase;

/** Real-DB §10.9e proof: server pace is derived, persisted and event-refreshed. */
final class StudyPlannerIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private CourseService $courses;
	private QuestionService $questions;
	private LearningService $learning;
	private CardStateService $cards;
	private StudyplanMapper $plans;
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		if (!$this->db->tableExists('lrc_studyplan') || !$this->db->tableExists('lrc_cardstate')) {
			$this->markTestSkipped('learncheck schema not present; run schema repair first.');
		}
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->learning = \OCP\Server::get(LearningService::class);
		$this->cards = \OCP\Server::get(CardStateService::class);
		$this->plans = \OCP\Server::get(StudyplanMapper::class);
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['question'] as $qid) {
			foreach ([['lrc_cardstate', 'question_id'], ['lrc_question', 'id']] as [$table, $column]) {
				try {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($qid)))->executeStatement();
				} catch (\Throwable) {
				}
			}
		}
		foreach ($this->ids['course'] as $cid) {
			foreach ([['lrc_studyplan', 'course_id']] as [$table, $column]) {
				try {
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($cid)))->executeStatement();
				} catch (\Throwable) {
				}
			}
		}
		foreach (['pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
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

	public function testMasteryBoundaryEventsRecomputeDurableServerOwnedTarget(): void
	{
		$token = 'planint-' . bin2hex(random_bytes(8));
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Planner integration ' . $token,
			'visibility' => 'private',
			'source_ref' => $token,
		]);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;
		$pool = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Pool ' . $token, 'source_ref' => $token . ':pool']);
		$poolId = (int)$pool->getId();
		$this->ids['pool'][] = $poolId;
		$questionIds = [];
		for ($i = 1; $i <= 11; $i++) {
			$q = $this->questions->createQuestion(self::OWNER, $poolId, [
				'type' => 'truefalse',
				'stem' => 'Statement ' . $i . '?',
				'payload' => ['correct' => true],
				'source_ref' => $token . ':q' . $i,
			]);
			$questionIds[] = (int)$q->getId();
			$this->ids['question'][] = (int)$q->getId();
		}

		$targetDate = (new \DateTimeImmutable('today', \OCP\Server::get(UserClock::class)->timezoneFor(self::OWNER)))->modify('+10 days')->format('Y-m-d');
		$this->learning->saveStudyPlan(self::OWNER, $cid, $targetDate);
		$plan = $this->plans->findForUserCourse(self::OWNER, $cid);
		self::assertNotNull($plan);
		self::assertSame(2, $plan->getDailyTarget(), 'ceil(11 unmastered / 10 days) is server-derived');

		// Five correct Leitner outcomes promote the first card through the box-5
		// mastery boundary. The registered card-state listener must recompute the
		// durable plan row without any client-supplied pace.
		for ($i = 0; $i < 5; $i++) {
			$this->cards->applyResult(self::OWNER, $questionIds[0], true);
		}
		$plan = $this->plans->findForUserCourse(self::OWNER, $cid);
		self::assertSame(1, $plan?->getDailyTarget(), '10 remaining unmastered / 10 days');

		// A wrong answer crosses the boundary backwards and restores the required pace.
		$this->cards->applyResult(self::OWNER, $questionIds[0], false);
		$plan = $this->plans->findForUserCourse(self::OWNER, $cid);
		self::assertSame(2, $plan?->getDailyTarget());

		$out = $this->learning->studyPlanOut($plan, self::OWNER);
		self::assertSame(11, $out['unmastered_questions']);
		self::assertSame(11, $out['total_questions']);
		self::assertContains($out['band'], ['on_track', 'behind', 'at_risk', 'ready']);
		self::assertArrayHasKey('readiness', $out);
	}
}
