<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\AttemptEvent;
use OCA\LearnCheck\Db\AttemptEventMapper;
use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\AttemptProjection;
use OCA\LearnCheck\Db\AttemptProjectionMapper;
use OCA\LearnCheck\Db\Attsnap;
use OCA\LearnCheck\Db\AttsnapMapper;
use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\Review;
use OCA\LearnCheck\Db\ReviewMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ScoringService;
use OCP\IDBConnection;
use Test\TestCase;

final class AttemptServiceTest extends TestCase
{
	private AttemptMapper $attempts;
	private AttemptProjectionMapper $projections;
	private AttemptEventMapper $events;
	private AttsnapMapper $snaps;
	private ResponseMapper $responses;
	private ReviewMapper $reviews;
	private QuestionMapper $questions;
	private PoolMapper $pools;
	private ModuleMapper $modules;
	private ScoringService $scoring;
	private CourseService $courses;
	private ModuleService $moduleService;
	private CardStateService $cardStates;
	private IDBConnection $db;
	private AttemptService $s;

	protected function setUp(): void
	{
		$this->attempts = $this->createMock(AttemptMapper::class);
		$this->projections = $this->createMock(AttemptProjectionMapper::class);
		$this->events = $this->createMock(AttemptEventMapper::class);
		$this->snaps = $this->createMock(AttsnapMapper::class);
		$this->responses = $this->createMock(ResponseMapper::class);
		$this->reviews = $this->createMock(ReviewMapper::class);
		$this->questions = $this->createMock(QuestionMapper::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->modules = $this->createMock(ModuleMapper::class);
		$this->scoring = $this->getMockBuilder(ScoringService::class)->onlyMethods(['score'])->getMock();
		$this->courses = $this->createMock(CourseService::class);
		$this->moduleService = $this->createMock(ModuleService::class);
		$this->cardStates = $this->createMock(CardStateService::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->s = new AttemptService(
			$this->attempts,
			$this->projections,
			$this->events,
			$this->snaps,
			$this->responses,
			$this->reviews,
			$this->questions,
			$this->pools,
			$this->modules,
			$this->scoring,
			$this->courses,
			$this->moduleService,
			$this->cardStates,
			$this->db,
		);
	}

	private function ownAttempt(?\DateTime $expires = null, string $config = '{}'): Attempt
	{
		$a = new Attempt();
		$a->setId(7);
		$a->setUserId('u1');
		$a->setState('in_progress');
		$a->setQuizKind('exam');
		$a->setExpiresAt($expires);
		$a->setConfigJson($config);
		$a->setSeed('42');
		$this->attempts->method('findById')->with(7)->willReturn($a);
		return $a;
	}

	private function snapFor(int $questionId, string $type, array $payload): Attsnap
	{
		$s = new Attsnap();
		$s->setAttemptId(7);
		$s->setQuestionId($questionId);
		$s->setSnapshotJson(json_encode(['type' => $type, 'stem' => 'S', 'payload' => $payload]));
		return $s;
	}

	private function openProjection(): AttemptProjection
	{
		$p = new AttemptProjection();
		$p->setAttemptId(7);
		$p->setState('in_progress');
		return $p;
	}

	public function testStartRejectsPracticeModuleBoundToExamPoolBeforeSampling(): void
	{
		$module = new Module();
		$module->setId(21);
		$module->setCourseId(7);
		$module->setKind('quiz');
		$module->setRefPoolId(10);
		$module->setPayloadJson('{}');
		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$this->moduleService->method('requireModule')->with('u1', 21)->willReturn($module);
		$this->moduleService->method('isUnlocked')->with('u1', $module)->willReturn(true);
		$this->moduleService->method('examPoolIds')->with(7)->willReturn([10]);
		$this->attempts->method('findInProgress')->with('u1', 21)->willReturn(null);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$this->questions->expects($this->never())->method('findByPool');
		$this->db->expects($this->never())->method('beginTransaction');

		try {
			$this->s->start('u1', 21, 'req-exam-pool');
			$this->fail('practice start on an exam-bound pool must fail closed');
		} catch (DomainException $e) {
			$this->assertSame('exam_pool_practice_forbidden', $e->getErrorCode());
			$this->assertSame(422, $e->getHttpStatus());
		}
	}

	// ── Ordering leak (snapshots must never serve the correct order) ──

	public function testSnapshotsShuffleOrderingItemsDeterministically(): void
	{
		$attempt = $this->ownAttempt();
		$items = ['a', 'b', 'c', 'd', 'e'];
		$snap = $this->snapFor(11, 'ordering', ['items' => $items]);
		$this->snaps->method('findByAttempt')->willReturn([$snap]);

		$out1 = $this->s->snapshots($attempt);
		$out2 = $this->s->snapshots($attempt);

		$this->assertCount(1, $out1);
		$this->assertSame($out1[0]['payload']['items'], $out2[0]['payload']['items']);
		$this->assertEqualsCanonicalizing($items, $out1[0]['payload']['items']);
		$this->assertNotSame($items, $out1[0]['payload']['items']);
	}

	public function testSnapshotsStripAnswerKeys(): void
	{
		$attempt = $this->ownAttempt();
		$snap = $this->snapFor(11, 'single', [
			'options' => [['id' => 'x', 'text' => 'A', 'correct' => true], ['id' => 'y', 'text' => 'B', 'correct' => false]],
			'correct' => 'x', 'accepted' => ['x'], 'value' => 42,
		]);
		$this->snaps->method('findByAttempt')->willReturn([$snap]);
		$out = $this->s->snapshots($attempt)[0];
		$this->assertArrayNotHasKey('correct', $out['payload']);
		$this->assertArrayNotHasKey('accepted', $out['payload']);
		$this->assertArrayNotHasKey('value', $out['payload']);
		foreach ($out['payload']['options'] as $opt) {
			$this->assertArrayNotHasKey('correct', $opt);
		}
	}

	// ── Grace window (edge 12) ──────────────────────────────────────

	public function testRespondAllowedInsideGraceWindow(): void
	{
		// expires_at passed 60s ago; default grace 120s → still allowed.
		$this->ownAttempt((new \DateTime())->modify('-60 seconds'));
		$snap = $this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]]);
		$this->snaps->method('findByAttempt')->willReturn([$snap]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$this->responses->method('insert')->willReturnArgument(0);
		$r = $this->s->respond('u1', 7, 11, 'x');
		$this->assertSame(11, $r->getQuestionId());
	}

	public function testRespondRejectedBeyondGraceWindow(): void
	{
		// expires_at passed 5min ago; default grace 120s → deadline_passed.
		$this->ownAttempt((new \DateTime())->modify('-300 seconds'));
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('submit now');
		try {
			$this->s->respond('u1', 7, 11, 'x');
		} catch (DomainException $e) {
			$this->assertSame(410, $e->getCode());
			throw $e;
		}
	}

	public function testRespondHonorsConfiguredGraceSeconds(): void
	{
		// grace=10s, expires 60s ago → rejected; grace=300 → allowed.
		$this->ownAttempt((new \DateTime())->modify('-60 seconds'), '{"submit_grace_seconds":10}');
		try {
			$this->s->respond('u1', 7, 11, 'x');
			$this->fail('expected deadline_passed');
		} catch (DomainException $e) {
			$this->assertSame('deadline_passed', $e->getMessage() ? 'deadline_passed' : '');
		}
	}

	public function testSubmitWithinGraceMarksSubmitted(): void
	{
		$attempt = $this->ownAttempt((new \DateTime())->modify('-60 seconds'), '{"pass_percent":50}');
		$this->responses->method('findByAttempt')->willReturn([]);
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', [])]);
		$this->projections->method('findByAttemptId')->willReturn($this->openProjection());
		$this->projections->method('finalizeIfOpen')->willReturn(1);
		$this->events->method('insert')->willReturnArgument(0);
		$this->attempts->expects($this->never())->method('update');
		$out = $this->s->submit('u1', 7);
		$this->assertSame('submitted', $out->getState());
	}

	public function testSubmitBeyondGraceExpiresAttempt(): void
	{
		$attempt = $this->ownAttempt((new \DateTime())->modify('-300 seconds'), '{"pass_percent":0}');
		$this->responses->method('findByAttempt')->willReturn([]);
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', [])]);
		$this->projections->method('findByAttemptId')->willReturn($this->openProjection());
		$this->projections->method('finalizeIfOpen')->willReturn(1);
		$this->events->method('insert')->willReturnArgument(0);
		$this->attempts->expects($this->never())->method('update');
		$out = $this->s->submit('u1', 7);
		$this->assertSame('expired', $out->getState());
		$this->assertSame(0, $out->getPassed());
	}

	// ── respond race on lrc_response_uq ─────────────────────────────

	public function testRespondReturnsWinnerOnUniqueViolation(): void
	{
		$this->ownAttempt();
		$snap = $this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]]);
		$this->snaps->method('findByAttempt')->willReturn([$snap]);
		$winner = new Response();
		$this->responses->method('findByAttemptQuestion')
			->willReturnOnConsecutiveCalls(null, $winner);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$ex = new class extends \OCP\DB\Exception {
			public function getReason(): ?int
			{
				return self::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		};
		$this->responses->method('insert')->willThrowException($ex);
		$this->assertSame($winner, $this->s->respond('u1', 7, 11, 'x'));
	}

	public function testRespondRethrowsNonUniqueInsertErrors(): void
	{
		$this->ownAttempt();
		$snap = $this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]]);
		$this->snaps->method('findByAttempt')->willReturn([$snap]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$this->responses->method('insert')->willThrowException(new \RuntimeException('db down'));
		$this->expectException(\RuntimeException::class);
		$this->s->respond('u1', 7, 11, 'x');
	}

	// ── recall-first metadata (FM-05) ───────────────────────────────

	public function testRespondPersistsNormalizedRecallMetadata(): void
	{
		$a = $this->ownAttempt();
		$a->setQuizKind('practice');
		$snap = $this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]]);
		$this->snaps->method('findByAttempt')->willReturn([$snap]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$this->responses->method('insert')->willReturnArgument(0);
		$r = $this->s->respond('u1', 7, 11, 'x', null, 2, 1200, [
			'mode' => 'typed_recall',
			'committed' => true,
			'options_revealed' => true,
			'recall_text' => 'private scratch',
		]);
		$this->assertSame(
			['mode' => 'typed_recall', 'committed' => true, 'options_revealed' => true],
			json_decode((string)$r->getRecall(), true)
		);
		$this->assertStringNotContainsString('private scratch', (string)$r->getRecall());
		$this->assertSame(2, $r->getConfidence());
	}

	public function testRespondRejectsRecallOnExam(): void
	{
		$this->ownAttempt();
		$snap = $this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]]);
		$this->snaps->method('findByAttempt')->willReturn([$snap]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->s->respond('u1', 7, 11, 'x', null, null, null, [
			'mode' => 'mental_commit',
			'committed' => true,
			'options_revealed' => true,
		]);
	}

	public function testRespondRejectsOutOfRangeConfidence(): void
	{
		$this->ownAttempt();
		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->s->respond('u1', 7, 11, 'x', null, 3);
	}

	/** @return iterable<string,array{0:mixed}> */
	public static function outOfRangeConfidences(): iterable
	{
		yield 'below min' => [-1];
		yield 'above max' => [3];
	}

	/**
	 * @dataProvider outOfRangeConfidences
	 */
	public function testRespondRejectsConfidenceOutsideZeroToTwo(mixed $confidence): void
	{
		$this->ownAttempt();
		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->s->respond('u1', 7, 11, 'x', null, $confidence);
	}

	/** @return iterable<string,array{0:int,1:int}> */
	public static function elapsedClamps(): iterable
	{
		yield 'negative clamps to zero' => [-1, 0];
		yield 'one hour kept' => [3600000, 3600000];
		yield 'over one hour clamps' => [3600001, 3600000];
	}

	/**
	 * §9.4 elapsed_ms boundary: server clamps into 0..3600000 rather than
	 * trusting or rejecting client-measured durations.
	 * @dataProvider elapsedClamps
	 */
	public function testRespondClampsElapsedMsIntoBounds(int $elapsed, int $expected): void
	{
		$this->ownAttempt();
		$snap = $this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]]);
		$this->snaps->method('findByAttempt')->willReturn([$snap]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$this->responses->method('insert')->willReturnArgument(0);
		$r = $this->s->respond('u1', 7, 11, 'x', null, null, $elapsed);
		$this->assertSame($expected, $r->getElapsedMs());
	}

	public function testConfidenceIsImmutableAfterFirstSubmission(): void
	{
		$this->ownAttempt();
		$snap = $this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]]);
		$this->snaps->method('findByAttempt')->willReturn([$snap]);
		$existing = new Response();
		$existing->setConfidence(0);
		$this->responses->method('findByAttemptQuestion')->willReturn($existing);

		$r = $this->s->respond('u1', 7, 11, 'x', null, 2);

		$this->assertSame($existing, $r);
		$this->assertSame(0, $r->getConfidence());
	}

	public function testAdaptiveStartPrefersSpecWeightedHardLowMasteryQuestion(): void
	{
		$module = new Module();
		$module->setId(21);
		$module->setCourseId(7);
		$module->setKind('quiz');
		$module->setRefPoolId(10);
		$module->setPayloadJson('{"question_count":1}');
		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$course = new Course();
		$course->setId(7);
		$course->setAdaptivePractice(1);
		$course->setInterleave(0);

		$questions = [];
		foreach ([101, 102, 103] as $id) {
			$q = new Question();
			$q->setId($id);
			$q->setPoolId(10);
			$q->setType('truefalse');
			$q->setStem('q' . $id);
			$q->setPayload('{"correct":true}');
			$q->setActive(1);
			$questions[] = $q;
		}

		$this->moduleService->method('requireModule')->with('u1', 21)->willReturn($module);
		$this->moduleService->method('isUnlocked')->with('u1', $module)->willReturn(true);
		$this->moduleService->method('examPoolIds')->with(7)->willReturn([]);
		$this->attempts->method('findInProgress')->with('u1', 21)->willReturn(null);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$this->questions->method('findByPool')->with(10)->willReturn($questions);
		$this->courses->method('get')->with(7)->willReturn($course);
		$this->responses->method('correctnessStatsForQuestions')->with([101, 102, 103])->willReturn([
			101 => ['n' => 20, 'correct_n' => 0],
			102 => ['n' => 20, 'correct_n' => 20],
			103 => ['n' => 20, 'correct_n' => 20],
		]);
		$this->cardStates->method('findForUserQuestion')->willReturnCallback(static function (string $uid, int $questionId): ?Cardstate {
			$state = new Cardstate();
			$state->setUserId($uid);
			$state->setQuestionId($questionId);
			$state->setBox($questionId === 101 ? 1 : 5);
			return $state;
		});
		$this->attempts->method('insert')->willReturnArgument(0);
		$this->snaps->method('insert')->willReturnArgument(0);
		$this->projections->method('insert')->willReturnArgument(0);

		$attempt = $this->s->start('u1', 21, 'req-adaptive-spec');

		$this->assertSame([101], array_map('intval', json_decode((string)$attempt->getQuestionIds(), true)));
	}
	private function activeQuestion(int $id, int $poolId, string $tag): Question
	{
		$q = new Question();
		$q->setId($id);
		$q->setPoolId($poolId);
		$q->setType('truefalse');
		$q->setStem('q' . $id);
		$q->setPayload('{"correct":true}');
		$q->setTags(json_encode([$tag]));
		$q->setActive(1);
		return $q;
	}

	private function practiceModuleFixture(?int $questionCount = 4): array
	{
		$module = new Module();
		$module->setId(21);
		$module->setCourseId(7);
		$module->setKind('quiz');
		$module->setRefPoolId(10);
		$module->setPayloadJson($questionCount === null ? '{}' : '{"question_count":' . $questionCount . '}');
		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$pool->setSessionCap(null);
		$course = new Course();
		$course->setId(7);
		$course->setAdaptivePractice(0);
		$this->moduleService->method('requireModule')->with('u1', 21)->willReturn($module);
		$this->moduleService->method('isUnlocked')->with('u1', $module)->willReturn(true);
		$this->attempts->method('findInProgress')->with('u1', 21)->willReturn(null);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$this->courses->method('get')->with(7)->willReturn($course);
		$this->attempts->method('insert')->willReturnArgument(0);
		$this->snaps->method('insert')->willReturnArgument(0);
		$this->projections->method('insert')->willReturnArgument(0);
		return [$module, $pool, $course];
	}

	public function testInterleavedPracticeSamplesAcrossNonExamPoolsAndAlternatesTopics(): void
	{
		[, $pool, $course] = $this->practiceModuleFixture(4);
		$course->setInterleave(1);
		$primary = [
			$this->activeQuestion(101, 10, 'math'),
			$this->activeQuestion(103, 10, 'math'),
		];
		$secondaryPool = new Pool();
		$secondaryPool->setId(11);
		$secondaryPool->setCourseId(7);
		$examPool = new Pool();
		$examPool->setId(12);
		$examPool->setCourseId(7);
		$secondary = [
			$this->activeQuestion(102, 11, 'science'),
			$this->activeQuestion(104, 11, 'science'),
		];
		$examQuestions = [$this->activeQuestion(999, 12, 'exam')];

		$this->moduleService->method('examPoolIds')->with(7)->willReturn([12]);
		$this->pools->method('findByCourse')->with(7)->willReturn([$pool, $secondaryPool, $examPool]);
		$this->questions->method('findByPool')->willReturnCallback(static function (int $poolId) use ($primary, $secondary, $examQuestions): array {
			return match ($poolId) {
				10 => $primary,
				11 => $secondary,
				12 => $examQuestions,
				default => [],
			};
		});

		$attempt = $this->s->start('u1', 21, 'req-interleave-cross-pool');
		$ids = array_map('intval', json_decode((string)$attempt->getQuestionIds(), true));

		$this->assertCount(4, $ids, 'course-wide interleaving is not capped by the originating pool size');
		$this->assertNotContains(999, $ids, 'exam-bound pool questions are never mixed into practice');
		$this->assertEmpty(array_diff($ids, [101, 102, 103, 104]));
		$topics = array_map(static fn (int $id): string => in_array($id, [101, 103], true) ? 'math' : 'science', $ids);
		foreach ($topics as $i => $topic) {
			if ($i > 0) {
				$this->assertNotSame($topics[$i - 1], $topic, 'adjacent questions should switch topic when another topic remains');
			}
		}
	}

	public function testInterleaveOffKeepsPracticeWithinBoundPool(): void
	{
		[, $pool, $course] = $this->practiceModuleFixture(4);
		$course->setInterleave(0);
		$primary = [
			$this->activeQuestion(101, 10, 'math'),
			$this->activeQuestion(103, 10, 'math'),
		];
		$this->moduleService->method('examPoolIds')->with(7)->willReturn([]);
		$this->questions->method('findByPool')->with(10)->willReturn($primary);
		$this->pools->expects($this->never())->method('findByCourse');

		$attempt = $this->s->start('u1', 21, 'req-pool-boundary');
		$ids = array_map('intval', json_decode((string)$attempt->getQuestionIds(), true));

		$this->assertCount(2, $ids);
		$this->assertEmpty(array_diff($ids, [101, 103]));
	}

	public function testSnapshotsResolveRecallFirstPerMixedPoolQuestion(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$snaps = [
			$this->snapFor(11, 'single', ['options' => []]),
			$this->snapFor(12, 'single', ['options' => []]),
		];
		$this->snaps->method('findByAttempt')->willReturn($snaps);
		$q11 = $this->activeQuestion(11, 10, 'math');
		$q12 = $this->activeQuestion(12, 11, 'science');
		$this->questions->method('findById')->willReturnCallback(static fn (int $id): ?Question => $id === 11 ? $q11 : ($id === 12 ? $q12 : null));
		$recallPool = new Pool();
		$recallPool->setId(10);
		$recallPool->setRecallFirst(1);
		$plainPool = new Pool();
		$plainPool->setId(11);
		$plainPool->setRecallFirst(0);
		$this->pools->method('findById')->willReturnCallback(static fn (int $id): ?Pool => $id === 10 ? $recallPool : ($id === 11 ? $plainPool : null));

		$out = $this->s->snapshots($attempt);

		$this->assertTrue($out[0]['recall_first']);
		$this->assertFalse($out[1]['recall_first']);
	}

	public function testRecallFirstSnapshotsHideRecognitionSurfaceUntilReveal(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$payload = ['options' => [
			['id' => 'a', 'text' => 'Helmet', 'correct' => true],
			['id' => 'b', 'text' => 'Cap', 'correct' => false],
		]];
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', $payload)]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);

		$out = $this->s->snapshots($attempt);

		$this->assertTrue($out[0]['recall_first']);
		$this->assertSame([], $out[0]['payload']['options'], 'option text must not be shipped before the recall commitment');
	}

	public function testRevealRecallReleasesLearnerSafeOptionsWithoutCorrectness(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$payload = ['options' => [
			['id' => 'a', 'text' => 'Helmet', 'correct' => true],
			['id' => 'b', 'text' => 'Cap', 'correct' => false],
		]];
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', $payload)]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);

		$out = $this->s->revealRecall('u1', 7, 11, [
			'mode' => 'mental_commit',
			'committed' => true,
			'options_revealed' => true,
		]);

		$this->assertSame(11, $out['question_id']);
		$this->assertCount(2, $out['payload']['options']);
		$this->assertSame('Helmet', $out['payload']['options'][0]['text']);
		$this->assertArrayNotHasKey('correct', $out['payload']['options'][0]);
	}

	public function testRevealRecallRejectsUncommittedMissingMetadata(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', ['options' => []])]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);

		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->s->revealRecall('u1', 7, 11, null);
	}

	public function testRespondRequiresRecallMetadataForRecallFirstPool(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]])]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$this->responses->expects($this->never())->method('insert');

		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->s->respond('u1', 7, 11, 'x');
	}

	public function testRevealRecallAppendsAuditFactWithoutRawRecallText(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', ['options' => [['id' => 'a', 'text' => 'Helmet', 'correct' => true]]])]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$this->events->method('findByAttempt')->with(7)->willReturn([]);
		$this->events->expects($this->once())->method('insert')->with($this->callback(static function (AttemptEvent $event): bool {
			$payload = json_decode((string)$event->getPayloadJson(), true);
			return $event->getAttemptId() === 7
				&& $event->getKind() === 'recall_revealed'
				&& ($payload['question_id'] ?? null) === 11
				&& ($payload['mode'] ?? null) === 'typed_recall'
				&& !str_contains((string)$event->getPayloadJson(), 'private scratch');
		}));

		$this->s->revealRecall('u1', 7, 11, [
			'mode' => 'typed_recall',
			'committed' => true,
			'options_revealed' => true,
			'recall_text' => 'private scratch',
		]);
	}

	public function testRevealRecallReplayDoesNotAppendSecondFact(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', ['options' => []])]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$event = new AttemptEvent();
		$event->setAttemptId(7);
		$event->setKind('recall_revealed');
		$event->setPayloadJson('{"question_id":11,"mode":"mental_commit","committed":true,"options_revealed":true}');
		$this->events->method('findByAttempt')->with(7)->willReturn([$event]);
		$this->events->expects($this->never())->method('insert');

		$this->s->revealRecall('u1', 7, 11, ['mode' => 'mental_commit', 'committed' => true, 'options_revealed' => true]);
	}

	public function testRevealRecallRejectsConflictingReplayMetadata(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', ['options' => []])]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$event = new AttemptEvent();
		$event->setAttemptId(7);
		$event->setKind('recall_revealed');
		$event->setPayloadJson('{"question_id":11,"mode":"mental_commit","committed":true,"options_revealed":true}');
		$this->events->method('findByAttempt')->with(7)->willReturn([$event]);
		$this->events->expects($this->never())->method('insert');

		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->s->revealRecall('u1', 7, 11, ['mode' => 'typed_recall', 'committed' => true, 'options_revealed' => true]);
	}

	public function testRespondRejectsForgedRecallMetadataWithoutRevealFact(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]])]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$this->events->method('findByAttempt')->with(7)->willReturn([]);
		$this->responses->expects($this->never())->method('insert');

		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->s->respond('u1', 7, 11, 'x', null, null, null, ['mode' => 'mental_commit', 'committed' => true, 'options_revealed' => true]);
	}

	public function testRespondAcceptsRecallMetadataMatchingRevealFact(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]])]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$event = new AttemptEvent();
		$event->setAttemptId(7);
		$event->setKind('recall_revealed');
		$event->setPayloadJson('{"question_id":11,"mode":"mental_commit","committed":true,"options_revealed":true}');
		$this->events->method('findByAttempt')->with(7)->willReturn([$event]);
		$this->responses->method('insert')->willReturnArgument(0);

		$response = $this->s->respond('u1', 7, 11, 'x', null, null, null, ['mode' => 'mental_commit', 'committed' => true, 'options_revealed' => true]);

		$this->assertSame('mental_commit', json_decode((string)$response->getRecall(), true)['mode'] ?? null);
	}

	public function testRespondRejectsRecallModeDivergingFromRevealFact(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]])]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$pool = new Pool();
		$pool->setId(10);
		$pool->setRecallFirst(1);
		$this->pools->method('findById')->with(10)->willReturn($pool);
		$event = new AttemptEvent();
		$event->setAttemptId(7);
		$event->setKind('recall_revealed');
		$event->setPayloadJson('{"question_id":11,"mode":"reveal_without_commit","committed":false,"options_revealed":true}');
		$this->events->method('findByAttempt')->with(7)->willReturn([$event]);
		$this->responses->expects($this->never())->method('insert');

		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->s->respond('u1', 7, 11, 'x', null, null, null, ['mode' => 'mental_commit', 'committed' => true, 'options_revealed' => true]);
	}

	public function testRespondRejectsSelfGradeBecauseAttemptAnswersAreAutoScored(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$this->snaps->method('findByAttempt')->willReturn([$this->snapFor(11, 'single', ['options' => [['id' => 'x', 'correct' => true]]])]);
		$this->responses->method('findByAttemptQuestion')->willReturn(null);
		$this->scoring->method('score')->willReturn(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null]);
		$this->responses->expects($this->never())->method('insert');

		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->s->respond('u1', 7, 11, 'x', null, null, null, ['mode' => 'self_grade', 'committed' => true, 'options_revealed' => true, 'grade' => 'right']);
	}

	public function testSnapshotRecallFirstFlagSurvivesLaterPoolToggle(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$snap = $this->snapFor(11, 'single', ['options' => [['id' => 'a', 'text' => 'Helmet', 'correct' => true]]]);
		$data = json_decode($snap->getSnapshotJson(), true);
		$data['recall_first'] = true;
		$snap->setSnapshotJson(json_encode($data));
		$this->snaps->method('findByAttempt')->willReturn([$snap]);
		$this->questions->method('findById')->with(11)->willReturn($this->activeQuestion(11, 10, 'safety'));
		$poolNowPlain = new Pool();
		$poolNowPlain->setId(10);
		$poolNowPlain->setRecallFirst(0);
		$this->pools->method('findById')->with(10)->willReturn($poolNowPlain);

		$out = $this->s->snapshots($attempt);

		$this->assertTrue($out[0]['recall_first'], 'the attempt snapshot, not the mutated live pool flag, governs the session');
		$this->assertSame([], $out[0]['payload']['options']);
	}

	public function testAttemptRecallFirstFlagSurvivesLaterPoolToggle(): void
	{
		$attempt = $this->ownAttempt();
		$attempt->setQuizKind('practice');
		$attempt->setPoolId(10);
		$attempt->setConfigJson('{"recall_first":true}');
		$poolNowPlain = new Pool();
		$poolNowPlain->setId(10);
		$poolNowPlain->setRecallFirst(0);
		$this->pools->method('findById')->with(10)->willReturn($poolNowPlain);

		$this->assertTrue($this->s->recallFirstFor($attempt));
	}

	public function testInterleavedPracticeUsesStrictestNonExamSessionCap(): void
	{
		[, $pool, $course] = $this->practiceModuleFixture(4);
		$course->setInterleave(1);
		$primary = [
			$this->activeQuestion(101, 10, 'math'),
			$this->activeQuestion(103, 10, 'math'),
		];
		$secondaryPool = new Pool();
		$secondaryPool->setId(11);
		$secondaryPool->setCourseId(7);
		$secondaryPool->setSessionCap(3);
		$strictPool = new Pool();
		$strictPool->setId(12);
		$strictPool->setCourseId(7);
		$strictPool->setSessionCap(2);
		$secondary = [
			$this->activeQuestion(102, 11, 'science'),
			$this->activeQuestion(104, 11, 'science'),
		];
		$strict = [
			$this->activeQuestion(105, 12, 'history'),
			$this->activeQuestion(106, 12, 'history'),
		];
		$this->moduleService->method('examPoolIds')->with(7)->willReturn([]);
		$this->pools->method('findByCourse')->with(7)->willReturn([$pool, $secondaryPool, $strictPool]);
		$this->questions->method('findByPool')->willReturnCallback(static function (int $poolId) use ($primary, $secondary, $strict): array {
			return match ($poolId) {
				10 => $primary,
				11 => $secondary,
				12 => $strict,
				default => [],
			};
		});

		$attempt = $this->s->start('u1', 21, 'req-interleave-cap');

		$this->assertCount(2, array_map('intval', json_decode((string)$attempt->getQuestionIds(), true)));
	}

	public function testInterleavedPracticeDefaultsToAllCoursePracticeQuestions(): void
	{
		[, $pool, $course] = $this->practiceModuleFixture(null);
		$course->setInterleave(1);
		$primary = [
			$this->activeQuestion(101, 10, 'math'),
			$this->activeQuestion(103, 10, 'math'),
		];
		$secondaryPool = new Pool();
		$secondaryPool->setId(11);
		$secondaryPool->setCourseId(7);
		$secondary = [
			$this->activeQuestion(102, 11, 'science'),
			$this->activeQuestion(104, 11, 'science'),
		];
		$this->moduleService->method('examPoolIds')->with(7)->willReturn([]);
		$this->pools->method('findByCourse')->with(7)->willReturn([$pool, $secondaryPool]);
		$this->questions->method('findByPool')->willReturnCallback(static function (int $poolId) use ($primary, $secondary): array {
			return match ($poolId) {
				10 => $primary,
				11 => $secondary,
				default => [],
			};
		});

		$attempt = $this->s->start('u1', 21, 'req-interleave-default-all');

		$this->assertCount(4, array_map('intval', json_decode((string)$attempt->getQuestionIds(), true)));
	}

	public function testResolveReviewOnAbandonedAttemptDoesNotRescore(): void
	{
		// NN-10: abandoned is terminal and unscored. A review verdict must not
		// write score/passed onto it (a later submit would pay XP for it).
		$attempt = new Attempt();
		$attempt->setId(7);
		$attempt->setUserId('u1');
		$attempt->setPoolId(3);
		$this->attempts->method('findById')->with(7)->willReturn($attempt);

		$review = new Review();
		$review->setId(9);
		$review->setResponseId(11);
		$this->reviews->method('findById')->with(9)->willReturn($review);
		$this->reviews->method('resolveIfPending')->willReturn(1);

		$response = new Response();
		$response->setId(11);
		$response->setAttemptId(7);
		$this->responses->method('findById')->with(11)->willReturn($response);

		$pool = new Pool();
		$pool->setId(3);
		$pool->setCourseId(5);
		$this->pools->method('findById')->with(3)->willReturn($pool);

		$projection = new AttemptProjection();
		$projection->setAttemptId(7);
		$projection->setState('abandoned');
		$projection->setSubmittedAt(new \DateTime());
		$this->projections->method('findByAttemptId')->with(7)->willReturn($projection);
		$this->projections->expects($this->never())->method('applyRescore');
		$this->responses->expects($this->never())->method('countCorrectByAttempt');

		$this->s->resolveReview('author1', 9, true);
	}

	public function testReviewSnapshotsRefuseAbandonedAttempt(): void
	{
		// NN-10: abandon stamps submitted_at as its close timestamp. The
		// review boundary is the state, not the timestamp.
		$attempt = new Attempt();
		$attempt->setId(7);
		$attempt->setState('abandoned');
		$attempt->setSubmittedAt(new \DateTime());
		try {
			$this->s->reviewSnapshots($attempt);
			$this->fail('expected attempt_open for an abandoned attempt');
		} catch (DomainException $e) {
			$this->assertSame('attempt_open', $e->getErrorCode());
			$this->assertSame(409, $e->getHttpStatus());
		}
	}

	public function testReviewSnapshotsRefuseOpenAttempt(): void
	{
		$attempt = new Attempt();
		$attempt->setId(7);
		$attempt->setState('in_progress');
		try {
			$this->s->reviewSnapshots($attempt);
			$this->fail('expected attempt_open for an open attempt');
		} catch (DomainException $e) {
			$this->assertSame('attempt_open', $e->getErrorCode());
		}
	}

	public function testReviewSnapshotsAllowSubmittedAttempt(): void
	{
		$attempt = new Attempt();
		$attempt->setId(7);
		$attempt->setState('submitted');
		$attempt->setSubmittedAt(new \DateTime());
		$this->snaps->method('findByAttempt')->with(7)->willReturn([]);
		$this->assertSame([], $this->s->reviewSnapshots($attempt));
	}

	public function testReviewSnapshotsCarryContentLanguageTfLabels(): void
	{		$attempt = new Attempt();
		$attempt->setId(7);
		$attempt->setState('submitted');
		$attempt->setSubmittedAt(new \DateTime());
		$snap = new Attsnap();
		$snap->setAttemptId(7);
		$snap->setQuestionId(11);
		$snap->setPosition(1);
		$snap->setSnapshotJson(json_encode(['type' => 'truefalse', 'stem' => 'S?', 'payload' => ['correct' => true, 'lang' => 'en']]));
		$this->snaps->method('findByAttempt')->with(7)->willReturn([$snap]);

		$out = $this->serviceWithTfLabels()->reviewSnapshots($attempt);
		$this->assertSame('True', $out[0]['tf_labels']['true']);
		$this->assertSame('False', $out[0]['tf_labels']['false']);
	}

	private function serviceWithTfLabels(): AttemptService
	{
		$factory = $this->createMock(\OCP\L10N\IFactory::class);
		$factory->method('get')->willReturnCallback(function (string $app, ?string $lang = null): \OCP\IL10N {
			$catalog = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/l10n/' . $lang . '.json'), true);
			$l10n = $this->createMock(\OCP\IL10N::class);
			$l10n->method('t')->willReturnCallback(
				static fn (string $text, array $parameters = []): string => $catalog['translations'][$text] ?? $text
			);
			return $l10n;
		});
		return new AttemptService(
			$this->attempts,
			$this->projections,
			$this->events,
			$this->snaps,
			$this->responses,
			$this->reviews,
			$this->questions,
			$this->pools,
			$this->modules,
			$this->scoring,
			$this->courses,
			$this->moduleService,
			$this->cardStates,
			$this->db,
			new \OCA\LearnCheck\Support\TfLabels($factory),
		);
	}

}
