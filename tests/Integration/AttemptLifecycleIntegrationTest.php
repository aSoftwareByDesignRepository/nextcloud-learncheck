<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Db\AttemptEventMapper;
use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\AttemptProjectionMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\ReportingService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUserManager;
use Test\TestCase;

/**
 * FM-02/FM-03 (test-v2 slice) against the real schema: the open-attempt
 * projection matrix (open/submitted/expired/abandoned/other-user/other-course)
 * and the restart lifecycle (abandon + event + fresh attempt, request_id
 * dedupe, exam refusal, rolling cap, dead abandoned attempt for respond()).
 *
 * Unit tests mock the mappers; this one proves the SQL predicates and the
 * transaction-visible state transitions on the actual database.
 */
final class AttemptLifecycleIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private CourseService $courses;
	private QuestionService $questions;
	private ModuleService $modules;
	private AttemptService $attempts;
	private AttemptProjectionMapper $projections;
	private AttemptEventMapper $events;
	private AttemptMapper $attemptsMapper;
	private IUserManager $users;

	private string $memberUid = '';
	/** @var array<string,list<int>> */
	private array $ids = ['course' => [], 'pool' => [], 'question' => [], 'module' => [], 'attempt' => []];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		foreach ([
			'lrc_course', 'lrc_pool', 'lrc_question', 'lrc_module', 'lrc_attempt',
			'lrc_attempt_proj', 'lrc_attempt_event', 'lrc_attsnap', 'lrc_response',
		] as $table) {
			if (!$this->db->tableExists($table)) {
				$this->markTestSkipped($table . ' not present; run schema repair first.');
			}
		}
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->questions = \OCP\Server::get(QuestionService::class);
		$this->modules = \OCP\Server::get(ModuleService::class);
		$this->attempts = \OCP\Server::get(AttemptService::class);
		$this->projections = \OCP\Server::get(AttemptProjectionMapper::class);
		$this->events = \OCP\Server::get(AttemptEventMapper::class);
		$this->attemptsMapper = \OCP\Server::get(AttemptMapper::class);
		$this->users = \OCP\Server::get(IUserManager::class);
		$this->memberUid = 'lrcmem' . bin2hex(random_bytes(6));
		$this->users->createUser($this->memberUid, 'Lrc-member-' . bin2hex(random_bytes(8)));
	}

	protected function tearDown(): void
	{
		foreach ($this->ids['attempt'] as $attemptId) {
			foreach ([
				['lrc_attempt_event', 'attempt_id'],
				['lrc_attempt_proj', 'attempt_id'],
				['lrc_attsnap', 'attempt_id'],
				['lrc_response', 'attempt_id'],
			] as [$table, $column]) {
				$this->deleteWhere($table, $column, $attemptId);
			}
			$this->deleteWhere('lrc_attempt', 'id', $attemptId);
		}
		foreach (['module' => 'lrc_module', 'question' => 'lrc_question', 'pool' => 'lrc_pool', 'course' => 'lrc_course'] as $kind => $table) {
			foreach ($this->ids[$kind] as $id) {
				$this->deleteWhere($table, 'id', $id);
			}
		}
		if ($this->memberUid !== '') {
			try {
				$this->users->get($this->memberUid)?->delete();
			} catch (\Throwable) {
			}
		}
		parent::tearDown();
	}

	private function deleteWhere(string $table, string $column, int|string $id): void
	{
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($id)))->executeStatement();
		} catch (\Throwable) {
		}
	}

	/**
	 * One instance-visible course: practice pool + 3 quiz modules (independent
	 * open-attempt slots) and an exam module on its own pool (exam pools are
	 * forbidden for practice).
	 *
	 * @return array{course:int,pool:int,questions:list<int>,exam_pool:int,quiz1:int,quiz2:int,quiz3:int,exam:int}
	 */
	private function fixture(): array
	{
		$token = 'lifecycle-int-' . bin2hex(random_bytes(6));
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Lifecycle integration ' . $token,
			'visibility' => 'instance',
			'published' => 1,
			'source_ref' => $token,
		]);
		$cid = (int)$course->getId();
		$this->ids['course'][] = $cid;

		$pool = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Practice ' . $token, 'source_ref' => $token . ':p']);
		$examPool = $this->questions->createPool(self::OWNER, $cid, ['title' => 'Exam ' . $token, 'source_ref' => $token . ':ep']);
		$this->ids['pool'][] = (int)$pool->getId();
		$this->ids['pool'][] = (int)$examPool->getId();

		$questionIds = [];
		for ($i = 0; $i < 3; $i++) {
			$q = $this->questions->createQuestion(self::OWNER, (int)$pool->getId(), [
				'type' => 'truefalse',
				'stem' => 'Practice ' . $i . ' ' . $token,
				'payload' => ['correct' => true],
				'source_ref' => $token . ':q' . $i,
			]);
			$questionIds[] = (int)$q->getId();
			$this->ids['question'][] = (int)$q->getId();
		}
		$examQuestion = $this->questions->createQuestion(self::OWNER, (int)$examPool->getId(), [
			'type' => 'truefalse',
			'stem' => 'Exam ' . $token,
			'payload' => ['correct' => true],
			'source_ref' => $token . ':eq',
		]);
		$this->ids['question'][] = (int)$examQuestion->getId();

		$quizIds = [];
		foreach ([1, 2, 3] as $n) {
			$module = $this->modules->create(self::OWNER, $cid, [
				'title' => 'Quiz ' . $n . ' ' . $token,
				'kind' => 'quiz',
				'payload' => ['pool_id' => (int)$pool->getId(), 'question_count' => 3, 'pass_percent' => 0],
				'source_ref' => $token . ':quiz' . $n,
			]);
			$quizIds[] = (int)$module->getId();
			$this->ids['module'][] = (int)$module->getId();
		}
		$exam = $this->modules->create(self::OWNER, $cid, [
			'title' => 'Exam ' . $token,
			'kind' => 'exam',
			'payload' => ['pool_id' => (int)$examPool->getId(), 'question_count' => 1, 'duration_minutes' => 10, 'pass_percent' => 80],
			'source_ref' => $token . ':exam',
		]);
		$this->ids['module'][] = (int)$exam->getId();

		return [
			'course' => $cid,
			'pool' => (int)$pool->getId(),
			'questions' => $questionIds,
			'exam_pool' => (int)$examPool->getId(),
			'quiz1' => $quizIds[0],
			'quiz2' => $quizIds[1],
			'quiz3' => $quizIds[2],
			'exam' => (int)$exam->getId(),
		];
	}

	private function start(string $uid, int $moduleId, string $requestId, bool $restart = false): int
	{
		$attempt = $this->attempts->start($uid, $moduleId, $requestId, $restart);
		$id = (int)$attempt->getId();
		if (!in_array($id, $this->ids['attempt'], true)) {
			$this->ids['attempt'][] = $id;
		}
		return $id;
	}

	private function expectDomain(string $code, callable $fn): DomainException
	{
		try {
			$fn();
		} catch (DomainException $e) {
			self::assertSame($code, $e->getErrorCode());
			return $e;
		}
		self::fail('Expected DomainException ' . $code);
	}

	public function testFindOpenForCourseMatrix(): void
	{
		$f = $this->fixture();

		// open
		$openId = $this->start(self::OWNER, $f['quiz1'], 'mx-open-' . bin2hex(random_bytes(4)));
		// submitted
		$submittedId = $this->start(self::OWNER, $f['quiz2'], 'mx-submit-' . bin2hex(random_bytes(4)));
		$this->attempts->submit(self::OWNER, $submittedId);
		// abandoned (restart), then the replacement is submitted too
		$abandonedSeed = $this->start(self::OWNER, $f['quiz3'], 'mx-abandon-' . bin2hex(random_bytes(4)));
		$replacementId = $this->start(self::OWNER, $f['quiz3'], 'mx-replacement-' . bin2hex(random_bytes(4)), true);
		self::assertNotSame($abandonedSeed, $replacementId);
		$this->attempts->submit(self::OWNER, $replacementId);
		// expired: exam attempt forced past its deadline, then submitted
		$expiredId = $this->start(self::OWNER, $f['exam'], 'mx-expired-' . bin2hex(random_bytes(4)));
		$qb = $this->db->getQueryBuilder();
		$qb->update('lrc_attempt')
			->set('expires_at', $qb->createNamedParameter(new \DateTime('-2 hours'), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($expiredId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->attempts->submit(self::OWNER, $expiredId);
		self::assertSame('expired', $this->projections->findByAttemptId($expiredId)?->getState());
		// other user keeps their own open attempt on the same module
		$memberId = $this->start($this->memberUid, $f['quiz1'], 'mx-member-' . bin2hex(random_bytes(4)));

		$moduleIds = [$f['quiz1'], $f['quiz2'], $f['quiz3'], $f['exam']];
		$map = $this->projections->findOpenForCourse(self::OWNER, $moduleIds);

		self::assertSame([$f['quiz1'] => $openId], $map, 'only the open attempt of this user and these modules is returned');
		self::assertArrayNotHasKey($f['quiz2'], $map, 'submitted attempt is not open');
		self::assertArrayNotHasKey($f['quiz3'], $map, 'abandoned + submitted pair is not open');
		self::assertArrayNotHasKey($f['exam'], $map, 'expired attempt is not open');
		self::assertNotContains($memberId, array_values($map), "another user's open attempt is filtered out");

		// other course: an open attempt outside the requested module set never leaks in
		$other = $this->fixture();
		$otherOpen = $this->start(self::OWNER, $other['quiz1'], 'mx-other-' . bin2hex(random_bytes(4)));
		$mapAgain = $this->projections->findOpenForCourse(self::OWNER, $moduleIds);
		self::assertSame([$f['quiz1'] => $openId], $mapAgain);
		self::assertNotContains($otherOpen, array_values($mapAgain), 'open attempt of another course is excluded by module ids');
	}

	public function testRestartLifecycleDedupeCapAndDeadAttempt(): void
	{
		$f = $this->fixture();

		// Resume evidence: answer one question, snapshots flag exactly that one.
		$a1 = $this->start(self::OWNER, $f['quiz1'], 'lc-a1-' . bin2hex(random_bytes(4)));
		$questionIds = array_map('intval', json_decode((string)$this->attemptsMapper->findById($a1)?->getQuestionIds(), true));
		$this->attempts->respond(self::OWNER, $a1, $questionIds[0], true);
		$snaps = $this->attempts->snapshots($this->attemptsMapper->findById($a1));
		self::assertTrue($snaps[0]['answered']);
		self::assertFalse($snaps[1]['answered']);
		self::assertSame(1, count(array_filter($snaps, static fn (array $s): bool => $s['answered'] === true)));

		// Restart: old attempt abandoned + event, fresh attempt with a new sample seed.
		$requestId = 'lc-restart-' . bin2hex(random_bytes(4));
		$a2 = $this->start(self::OWNER, $f['quiz1'], $requestId, true);
		self::assertNotSame($a1, $a2);
		$old = $this->projections->findByAttemptId($a1);
		self::assertSame('abandoned', $old?->getState());
		self::assertNull($old?->getOpenUserId());
		self::assertNull($old?->getOpenModuleId());
		self::assertNotNull($old?->getSubmittedAt());
		$kinds = array_map(static fn ($e): string => $e->getKind(), $this->events->findByAttempt($a1));
		self::assertContains('abandoned', $kinds);

		// Double-tap: same request_id replays to the same attempt, no second abandon.
		$a2bis = $this->start(self::OWNER, $f['quiz1'], $requestId, true);
		self::assertSame($a2, $a2bis);

		// Abandoned is dead, not closed-ish (NN-08).
		$this->expectDomain('attempt_closed', function () use ($a1, $questionIds): void {
			$this->attempts->respond(self::OWNER, $a1, $questionIds[1], true);
		});

		// Exam restart is refused and leaves the open exam untouched (NN-07).
		$examId = $this->start(self::OWNER, $f['exam'], 'lc-exam-' . bin2hex(random_bytes(4)));
		$e = $this->expectDomain('restart_not_allowed', function () use ($f, $examId): void {
			$this->start(self::OWNER, $f['exam'], 'lc-exam-restart-' . bin2hex(random_bytes(4)), true);
		});
		self::assertSame(409, $e->getHttpStatus());
		self::assertSame('in_progress', $this->projections->findByAttemptId($examId)?->getState());

		// Rolling cap: three abandons in 24h (a1 + a2 + a3) → the fourth restart is 429.
		$this->start(self::OWNER, $f['quiz1'], 'lc-r3-' . bin2hex(random_bytes(4)), true);
		$this->start(self::OWNER, $f['quiz1'], 'lc-r4-' . bin2hex(random_bytes(4)), true);
		$this->expectDomain('restart_limit', function () use ($f): void {
			$this->start(self::OWNER, $f['quiz1'], 'lc-r5-' . bin2hex(random_bytes(4)), true);
		});

		// Window math: events older than 24h stop counting, restart works again.
		$qb = $this->db->getQueryBuilder();
		$qb->update('lrc_attempt_event')
			->set('created_at', $qb->createNamedParameter(new \DateTime('-25 hours'), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('kind', $qb->createNamedParameter('abandoned')))
			->andWhere($qb->expr()->in('attempt_id', $qb->createNamedParameter($this->ids['attempt'], IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
		$this->start(self::OWNER, $f['quiz1'], 'lc-r6-' . bin2hex(random_bytes(4)), true);

		// Aggregates: abandoned attempts are never counted as submitted (NN-10).
		self::assertSame(0, $this->attemptsMapper->countForCourse($f['course']));
		$transcript = \OCP\Server::get(ReportingService::class)->transcript(self::OWNER);
		$transcriptIds = array_map(static fn (array $row): int => (int)$row['id'], $transcript['attempts']);
		self::assertNotContains($a1, $transcriptIds, 'abandoned attempt is absent from the transcript');
		$openNow = $this->attemptsMapper->findInProgress(self::OWNER, $f['quiz1']);
		self::assertNotNull($openNow);
		$this->attempts->submit(self::OWNER, (int)$openNow->getId());
		self::assertSame(1, $this->attemptsMapper->countForCourse($f['course']));
	}
}
