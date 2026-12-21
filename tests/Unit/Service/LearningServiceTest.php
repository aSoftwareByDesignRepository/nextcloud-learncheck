<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\Daily;
use OCA\LearnCheck\Db\DailyMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\Studyplan;
use OCA\LearnCheck\Db\StudyplanMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\GamificationService;
use OCA\LearnCheck\Service\LearningService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\ScoringService;
use OCA\LearnCheck\Service\StudyPlannerService;
use OCA\LearnCheck\Service\UserClock;
use OCA\LearnCheck\Support\TfLabels;
use OCP\IConfig;
use OCP\IL10N;
use OCP\L10N\IFactory;
use Test\TestCase;

final class LearningServiceTest extends TestCase
{
	private CourseService $courses;
	private ModuleService $moduleService;
	private QuestionMapper $questions;
	private PoolMapper $pools;
	private ResponseMapper $responses;
	private StudyplanMapper $plans;
	private DailyMapper $dailies;
	private CardStateService $cards;
	private GamificationService $gamification;
	private StudyPlannerService $studyPlanner;
	private LearningService $s;
	private IConfig $config;
	/** @var list<int> */
	private array $examPoolIds = [];

	private const COURSE = 7;

	protected function setUp(): void
	{
		$this->courses = $this->createMock(CourseService::class);
		$this->moduleService = $this->createMock(ModuleService::class);
		$this->moduleService->method('examPoolIds')->willReturnCallback(fn (): array => $this->examPoolIds);
		$this->questions = $this->createMock(QuestionMapper::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->responses = $this->createMock(ResponseMapper::class);
		$this->plans = $this->createMock(StudyplanMapper::class);
		$this->dailies = $this->createMock(DailyMapper::class);
		$this->cards = $this->createMock(CardStateService::class);
		$this->gamification = $this->createMock(GamificationService::class);
		$this->studyPlanner = $this->createMock(StudyPlannerService::class);
		$this->studyPlanner->method('applyComputedTarget')->willReturnCallback(static function (Studyplan $plan): int {
			$plan->setDailyTarget(7);
			return 7;
		});
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('');
		$this->config = $config;
		$this->s = $this->makeService();
	}

	private function makeService(?TfLabels $tfLabels = null): LearningService
	{
		return new LearningService(
			$this->courses,
			$this->moduleService,
			$this->createMock(QuestionService::class),
			$this->questions,
			$this->pools,
			$this->responses,
			$this->plans,
			$this->dailies,
			new ScoringService(),
			$this->cards,
			$this->gamification,
			$this->studyPlanner,
			new UserClock($this->config),
			$tfLabels,
		);
	}

	/** Catalog-backed labels, mirroring TfLabelsTest: rendered label == shipped l10n source. */
	private function tfLabelsFromCatalogs(): TfLabels
	{
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturnCallback(function (string $app, ?string $lang = null): IL10N {
			$catalog = json_decode(
				(string)file_get_contents(dirname(__DIR__, 3) . '/l10n/' . $lang . '.json'),
				true
			);
			$l10n = $this->createMock(IL10N::class);
			$l10n->method('t')->willReturnCallback(
				static fn (string $text, array $parameters = []): string => $catalog['translations'][$text] ?? $text
			);
			return $l10n;
		});
		return new TfLabels($factory);
	}

	// ── helpers ───────────────────────────────────────────────────

	private function question(int $id, string $type = 'single', int $active = 1, ?string $payload = null): Question
	{
		$q = new Question();
		$q->setId($id);
		$q->setPoolId(1);
		$q->setType($type);
		$q->setStem('stem-' . $id);
		$q->setActive($active);
		$q->setPayload($payload ?? json_encode(['options' => [['id' => 'a', 'correct' => true], ['id' => 'b']]]));
		return $q;
	}

	private function cardstate(int $qid): Cardstate
	{
		$cs = new Cardstate();
		$cs->setQuestionId($qid);
		return $cs;
	}

	private function response(int $qid, ?int $correct, ?int $confidence = null, ?int $elapsedMs = null): Response
	{
		$r = new Response();
		$r->setQuestionId($qid);
		$r->setCorrect($correct);
		$r->setConfidence($confidence);
		$r->setElapsedMs($elapsedMs);
		return $r;
	}

	/** Register one pool holding the given questions for the course. */
	private function seedPool(array $questions): void
	{
		$pool = new Pool();
		$pool->setId(1);
		$this->pools->method('findByCourse')->with(self::COURSE)->willReturn([$pool]);
		$this->questions->method('findByPool')->with(1)->willReturn($questions);
	}

	private function uniqueViolation(): \OCP\DB\Exception
	{
		return new class extends \OCP\DB\Exception {
			public function getReason(): ?int
			{
				return self::REASON_UNIQUE_CONSTRAINT_VIOLATION;
			}
		};
	}

	// ── weakSpots ─────────────────────────────────────────────────

	public function testWeakSpotsExcludesExamPoolQuestions(): void
	{
		$this->examPoolIds = [2];
		$practicePool = new Pool();
		$practicePool->setId(1);
		$examPool = new Pool();
		$examPool->setId(2);
		$practiceQuestion = $this->question(1);
		$examQuestion = $this->question(2);
		$examQuestion->setPoolId(2);
		$this->pools->method('findByCourse')->with(self::COURSE)->willReturn([$practicePool, $examPool]);
		$this->questions->method('findByPool')->willReturnCallback(fn (int $poolId) => $poolId === 1 ? [$practiceQuestion] : [$examQuestion]);
		$this->responses->method('findForUser')->willReturn([
			$this->response(1, 0),
			$this->response(2, 0),
			$this->response(2, 0),
		]);

		$this->assertSame([1], array_column($this->s->weakSpots('u1', self::COURSE), 'question_id'));
	}

	public function testWeakSpotsReturnsEvidenceBackedLearnerSafeRows(): void
	{
		$this->seedPool([$this->question(1), $this->question(2)]);
		$this->responses->method('findForUser')->willReturn([
			$this->response(1, 0, 2),
			$this->response(1, 0, 1),
			$this->response(1, 1, null),
			$this->response(1, 1, null),
			// q2 is always answered correctly → never a weak spot.
			$this->response(2, 1),
			$this->response(2, 1),
		]);
		$rows = $this->s->weakSpots('u1', self::COURSE);
		$this->assertCount(1, $rows);
		$row = $rows[0];
		$this->assertSame(1, $row['question_id']);
		$this->assertSame('single', $row['type']);
		$this->assertSame('stem-1', $row['stem']);
		$this->assertSame(4, $row['answers']);
		$this->assertSame(0.5, $row['accuracy']);
		// confidence average ignores null rows: (2+1)/2 = 1.5
		$this->assertSame(1.5, $row['avg_confidence']);
		// learner-safe: scoring secrets must be stripped from options.
		foreach ($row['payload']['options'] as $opt) {
			$this->assertArrayNotHasKey('correct', $opt);
		}
	}

	public function testWeakSpotsSkipsForeignAndUnscoredResponses(): void
	{
		$this->seedPool([$this->question(1)]);
		$this->responses->method('findForUser')->willReturn([
			$this->response(99, 0), // not part of this course
			$this->response(1, null), // pending review — not evidence
		]);
		$this->assertSame([], $this->s->weakSpots('u1', self::COURSE));
	}

	public function testWeakSpotsAccuracyBoundaryAt08(): void
	{
		$this->seedPool([$this->question(1), $this->question(2)]);
		$rows = [];
		// q1: exactly 0.8 accuracy (8/10) → NOT weak, the >= boundary.
		for ($i = 0; $i < 8; $i++) {
			$rows[] = $this->response(1, 1);
		}
		$rows[] = $this->response(1, 0);
		$rows[] = $this->response(1, 0);
		// q2: 0.7 accuracy → weak.
		for ($i = 0; $i < 7; $i++) {
			$rows[] = $this->response(2, 1);
		}
		for ($i = 0; $i < 3; $i++) {
			$rows[] = $this->response(2, 0);
		}
		$this->responses->method('findForUser')->willReturn($rows);
		$result = $this->s->weakSpots('u1', self::COURSE);
		$this->assertCount(1, $result);
		$this->assertSame(2, $result[0]['question_id']);
	}

	public function testConfidentWrongDoublesWeakSpotResponseWeight(): void
	{
		$this->seedPool([$this->question(1), $this->question(2)]);
		$this->responses->method('findForUser')->willReturn([
			// Same raw accuracy for both questions; only q2 was missed while
			// the learner marked high confidence, so E2 must rank it first.
			$this->response(1, 1),
			$this->response(1, 0, 0),
			$this->response(2, 1),
			$this->response(2, 0, 2),
		]);

		$rows = $this->s->weakSpots('u1', self::COURSE);

		$this->assertSame([2, 1], array_column($rows, 'question_id'));
		$this->assertSame(1, $rows[0]['confident_wrong']);
		$this->assertSame(1.0, $rows[0]['weakness_weight']);
		$this->assertSame(0.5, $rows[1]['weakness_weight']);
	}

	public function testWeakSpotsSortsByAccuracyAscThenAnswerCountDesc(): void
	{
		$this->seedPool([$this->question(1), $this->question(2), $this->question(3)]);
		$rows = [];
		// q1: accuracy 0.5 with 2 answers; q2: accuracy 0.5 with 6 answers;
		// q3: accuracy 0.0 with 1 answer → order q3, q2, q1.
		$rows[] = $this->response(1, 1);
		$rows[] = $this->response(1, 0);
		for ($i = 0; $i < 3; $i++) {
			$rows[] = $this->response(2, 1);
		}
		for ($i = 0; $i < 3; $i++) {
			$rows[] = $this->response(2, 0);
		}
		$rows[] = $this->response(3, 0);
		$this->responses->method('findForUser')->willReturn($rows);
		$result = $this->s->weakSpots('u1', self::COURSE);
		$this->assertSame([3, 2, 1], array_column($result, 'question_id'));
	}

	public function testWeakSpotsIgnoresInactiveQuestions(): void
	{
		$this->seedPool([$this->question(1, 'single', 0)]);
		$this->responses->method('findForUser')->willReturn([$this->response(1, 0)]);
		$this->assertSame([], $this->s->weakSpots('u1', self::COURSE));
	}

	public function testWeakSpotsLimitIsClampedToAtLeastOne(): void
	{
		$this->seedPool([$this->question(1), $this->question(2), $this->question(3)]);
		$this->responses->method('findForUser')->willReturn([
			$this->response(1, 0),
			$this->response(2, 0),
			$this->response(3, 0),
		]);
		// limit 0 must not slice everything away — max(1, …) floor.
		$this->assertCount(1, $this->s->weakSpots('u1', self::COURSE, 0));
	}

	public function testWeakSpotsLimitIsCappedAtHundred(): void
	{
		$questions = [];
		$responses = [];
		for ($i = 1; $i <= 150; $i++) {
			$questions[] = $this->question($i);
			$responses[] = $this->response($i, 0);
		}
		$this->seedPool($questions);
		$this->responses->method('findForUser')->willReturn($responses);
		$this->assertCount(100, $this->s->weakSpots('u1', self::COURSE, 500));
	}

	// ── calibration ───────────────────────────────────────────────

	public function testCalibrationBucketsAccuracyGapAndTiming(): void
	{
		$this->seedPool([$this->question(1)]);
		$this->responses->method('findForUser')->willReturn([
			// low confidence: 1/2 correct → accuracy 0.5, expected 1/3
			$this->response(1, 1, 0, 1000),
			$this->response(1, 0, 0, 3000),
			// medium confidence: 1/1 correct → accuracy 1.0, expected 2/3
			$this->response(1, 1, 1, null),
			// high confidence bucket stays empty → nulls, not zeros
		]);
		$result = $this->s->calibration('u1', self::COURSE);
		$buckets = $result['buckets'];
		$this->assertCount(3, $buckets);

		$this->assertSame(0, $buckets[0]['confidence']);
		$this->assertSame('low', $buckets[0]['label']);
		$this->assertSame(2, $buckets[0]['answers']);
		$this->assertSame(0.5, $buckets[0]['accuracy']);
		$this->assertSame(round(0.5 - 1 / 3, 4), $buckets[0]['calibration_gap']);

		$this->assertSame(1, $buckets[1]['answers']);
		$this->assertSame(1.0, $buckets[1]['accuracy']);
		$this->assertSame(round(1.0 - 2 / 3, 4), $buckets[1]['calibration_gap']);

		$this->assertSame(2, $buckets[2]['confidence']);
		$this->assertSame(0, $buckets[2]['answers']);
		$this->assertNull($buckets[2]['accuracy']);
		$this->assertNull($buckets[2]['calibration_gap']);

		// (1000 + 3000) ms over 2 timed answers → 2.0 s; null elapsed ignored.
		$this->assertSame(2.0, $result['avg_answer_seconds']);
	}

	public function testCalibrationSkipsForeignNullAndOutOfRangeData(): void
	{
		$this->seedPool([$this->question(1)]);
		$this->responses->method('findForUser')->willReturn([
			$this->response(99, 1, 2, 5000), // foreign question — fully ignored
			$this->response(1, 1, null, null), // no confidence → not bucketed
			$this->response(1, null, 2, null), // unscored → not bucketed
			$this->response(1, 1, 5, null), // out-of-range confidence → not bucketed
		]);
		$result = $this->s->calibration('u1', self::COURSE);
		foreach ($result['buckets'] as $b) {
			$this->assertSame(0, $b['answers']);
			$this->assertNull($b['accuracy']);
		}
		$this->assertNull($result['avg_answer_seconds']);
	}

	public function testCalibrationExposesOverconfidentTagsOnlyAtEvidenceThreshold(): void
	{
		$question = $this->question(1);
		$question->setTags(json_encode(['safety', 'fire']));
		$this->seedPool([$question]);
		$rows = [];
		for ($i = 0; $i < 28; $i++) {
			$rows[] = $this->response(1, 1, 1);
		}
		$rows[] = $this->response(1, 0, 2);
		$rows[] = $this->response(1, 0, 2);
		$this->responses->method('findForUser')->willReturn($rows);

		$result = $this->s->calibration('u1', self::COURSE);
		$this->assertSame(30, $result['confidence_answers']);
		$this->assertSame(30, $result['required_confidence_answers']);
		$this->assertTrue($result['sufficient_data']);
		$this->assertSame(['fire', 'safety'], array_column($result['overconfident_tags'], 'tag'));
		$this->assertSame(2, $result['overconfident_tags'][0]['confident_wrong']);
		$this->assertSame(0.0, $result['overconfident_tags'][0]['high_confidence_accuracy']);
	}

		// ── saveStudyPlan / deleteStudyPlan ───────────────────────────

	private function todayPlus(string $modify): string
	{
		return (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify($modify)->format('Y-m-d');
	}

	public function testSaveStudyPlanInsertsNewPlan(): void
	{
		$this->plans->method('findForUserCourse')->willReturn(null);
		$inserted = null;
		$this->plans->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Studyplan $p) use (&$inserted) {
				$inserted = $p;
				return $p;
			});
		$this->plans->expects($this->never())->method('update');
		$target = $this->todayPlus('+30 days');
		$this->s->saveStudyPlan('u1', self::COURSE, $target);
		$this->assertSame(self::COURSE, $inserted->getCourseId());
		$this->assertSame('u1', $inserted->getUserId());
		$this->assertSame($target, $inserted->getTargetDate());
		$this->assertSame(7, $inserted->getDailyTarget());
		$this->assertSame(1, $inserted->getActive());
		$this->assertNotNull($inserted->getCreatedAt());
	}

	public function testSaveStudyPlanUpdatesExistingPlan(): void
	{
		$existing = new Studyplan();
		$existing->setId(5);
		$this->plans->method('findForUserCourse')->willReturn($existing);
		$this->plans->expects($this->never())->method('insert');
		$this->plans->expects($this->once())
			->method('update')
			->with($this->identicalTo($existing))
			->willReturnArgument(0);
		$this->s->saveStudyPlan('u1', self::COURSE, $this->todayPlus('+10 days'));
	}

	public function testSaveStudyPlanRejectsGarbageDate(): void
	{
		try {
			$this->s->saveStudyPlan('u1', self::COURSE, 'not-a-date');
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('target_date', $e->getFields());
		}
	}

	public function testSaveStudyPlanRejectsNonIsoOrImpossibleDate(): void
	{
		foreach (['2026-1-01', '2026-01-1', '2026-02-31'] as $bad) {
			try {
				$this->s->saveStudyPlan('u1', self::COURSE, $bad);
				$this->fail('expected validation for '.$bad);
			} catch (ValidationException $e) {
				$this->assertArrayHasKey('target_date', $e->getFields());
			}
		}
	}

	public function testSaveStudyPlanRejectsPastDate(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->saveStudyPlan('u1', self::COURSE, $this->todayPlus('-1 day'));
	}

	public function testSaveStudyPlanAcceptsTodayAsBoundary(): void
	{
		// `$dt < $today` is strict — today itself is a valid target.
		$this->plans->method('findForUserCourse')->willReturn(null);
		$this->plans->method('insert')->willReturnArgument(0);
		$plan = $this->s->saveStudyPlan('u1', self::COURSE, $this->todayPlus('+0 days'));
		$this->assertInstanceOf(Studyplan::class, $plan);
	}

	public function testSaveStudyPlanRejectsBeyondTwoYears(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->saveStudyPlan('u1', self::COURSE, $this->todayPlus('+2 years +1 day'));
	}

	public function testSaveStudyPlanAcceptsExactlyTwoYears(): void
	{
		// `$dt > today+2y` is strict — exactly +2y is still valid.
		$this->plans->method('findForUserCourse')->willReturn(null);
		$this->plans->method('insert')->willReturnArgument(0);
		$plan = $this->s->saveStudyPlan('u1', self::COURSE, $this->todayPlus('+2 years'));
		$this->assertInstanceOf(Studyplan::class, $plan);
	}

	public function testSaveStudyPlanUniqueRaceFallsBackToWinnerRow(): void
	{
		// Concurrent writers: insert hits the unique index, the winner's row
		// is re-read and updated instead of erroring out (upsert semantics).
		$winner = new Studyplan();
		$winner->setId(9);
		$this->plans->method('findForUserCourse')
			->willReturnOnConsecutiveCalls(null, $winner);
		$this->plans->method('insert')->willThrowException($this->uniqueViolation());
		$winner->setTargetDate($this->todayPlus('+9 days'));
		$winner->setDailyTarget(3);
		$this->plans->expects($this->never())->method('update');
		$result = $this->s->saveStudyPlan('u1', self::COURSE, $this->todayPlus('+5 days'));
		// The winner already committed concurrent user-visible values; the loser
		// receives that row but must not overwrite it after losing the race.
		$this->assertSame($winner, $result);
		$this->assertSame($this->todayPlus('+9 days'), $winner->getTargetDate());
		$this->assertSame(3, $winner->getDailyTarget());
	}

	public function testSaveStudyPlanRethrowsUniqueViolationWhenNoWinnerFound(): void
	{
		$this->plans->method('findForUserCourse')->willReturn(null);
		$this->plans->method('insert')->willThrowException($this->uniqueViolation());
		$this->expectException(\OCP\DB\Exception::class);
		$this->s->saveStudyPlan('u1', self::COURSE, $this->todayPlus('+5 days'));
	}

	public function testSaveStudyPlanRethrowsNonUniqueInsertErrors(): void
	{
		$this->plans->method('findForUserCourse')->willReturn(null);
		$this->plans->method('insert')->willThrowException(new \RuntimeException('db down'));
		$this->expectException(\RuntimeException::class);
		$this->s->saveStudyPlan('u1', self::COURSE, $this->todayPlus('+5 days'));
	}

	public function testDeleteStudyPlanDeactivatesExistingPlan(): void
	{
		$plan = new Studyplan();
		$plan->setActive(1);
		$this->plans->method('findForUserCourse')->willReturn($plan);
		$this->plans->expects($this->once())->method('update')->with($this->identicalTo($plan))->willReturnArgument(0);
		$this->s->deleteStudyPlan('u1', self::COURSE);
		$this->assertSame(0, $plan->getActive());
	}

	public function testDeleteStudyPlanWithoutPlanIsNoop(): void
	{
		$this->plans->method('findForUserCourse')->willReturn(null);
		$this->plans->expects($this->never())->method('update');
		$this->s->deleteStudyPlan('u1', self::COURSE);
	}

	// ── dailyChallenge ────────────────────────────────────────────

	private function seedActiveQuestions(int $count): array
	{
		$questions = [];
		for ($i = 1; $i <= $count; $i++) {
			$questions[] = $this->question($i);
		}
		$this->seedPool($questions);
		$byId = [];
		foreach ($questions as $q) {
			$byId[$q->getId()] = $q;
		}
		$this->questions->method('findByIds')->willReturnCallback(fn (array $ids) => array_values(array_intersect_key($byId, array_flip($ids))));
		$this->questions->method('findById')->willReturnCallback(fn (int $id) => $byId[$id] ?? null);
		return $questions;
	}

	public function testDailyChallengeAvailabilityMirrorsGenerationFloor(): void
	{
		$this->seedActiveQuestions(4);
		$this->assertFalse($this->s->dailyChallengeAvailable('u1', self::COURSE));
	}

	public function testDailyChallengeAvailabilityIgnoresFreetext(): void
	{
		$questions = $this->seedActiveQuestions(5);
		$questions[0]->setType('freetext');
		$this->assertFalse($this->s->dailyChallengeAvailable('u1', self::COURSE));
	}

	public function testDailyChallengeAvailabilityTrueAtFloor(): void
	{
		$this->seedActiveQuestions(5);
		$this->assertTrue($this->s->dailyChallengeAvailable('u1', self::COURSE));
	}

	public function testDailyChallengeRequiresFiveActiveQuestions(): void
	{
		$this->seedActiveQuestions(4);
		$this->dailies->method('findForCourseDay')->willReturn(null);
		try {
			$this->s->dailyChallenge('u1', self::COURSE);
			$this->fail('expected DomainException');
		} catch (DomainException $e) {
			$this->assertSame('daily_unavailable', $e->getErrorCode());
			$this->assertSame(409, $e->getHttpStatus());
		}
	}

	public function testDailyChallengeGeneratesPersistsAndReturnsFiveLearnerSafeQuestions(): void
	{
		$this->seedActiveQuestions(7);
		$this->dailies->method('findForCourseDay')->willReturn(null);
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$inserted = null;
		$this->dailies->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Daily $d) use (&$inserted) {
				$inserted = $d;
				return $d;
			});
		$result = $this->s->dailyChallenge('u1', self::COURSE);
		$today = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->format('Y-m-d');
		$this->assertSame($today, $result['day']);
		$this->assertFalse($result['completed']);
		$this->assertCount(5, $result['questions']);

		$this->assertSame(self::COURSE, $inserted->getCourseId());
		$this->assertSame($today, $inserted->getDay());
		$this->assertSame(hash('sha256', 'lrc-daily:' . self::COURSE . ':' . $today), $inserted->getSeed());
		$ids = json_decode($inserted->getQuestionIds(), true);
		$this->assertCount(5, $ids);
		$this->assertSame($ids, array_unique($ids));
		foreach ($ids as $id) {
			$this->assertGreaterThanOrEqual(1, $id);
			$this->assertLessThanOrEqual(7, $id);
		}
		foreach ($result['questions'] as $row) {
			foreach ($row['payload']['options'] as $opt) {
				$this->assertArrayNotHasKey('correct', $opt);
			}
		}
	}

	public function testDailyChallengeGenerationExcludesManualReviewFreetext(): void
	{
		$questions = $this->seedActiveQuestions(6);
		$questions[5]->setType('freetext');
		$this->dailies->method('findForCourseDay')->willReturn(null);
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$inserted = null;
		$this->dailies->method('insert')->willReturnCallback(function (Daily $d) use (&$inserted) {
			$inserted = $d;
			return $d;
		});
		$this->s->dailyChallenge('u1', self::COURSE);
		$ids = json_decode($inserted->getQuestionIds(), true);
		$this->assertCount(5, $ids);
		$this->assertNotContains(6, $ids, 'freetext requires review and cannot be auto-scored by the daily endpoint');
	}

	public function testDailyChallengeExcludesExamPoolQuestions(): void
	{
		$this->examPoolIds = [2];
		$practicePool = new Pool();
		$practicePool->setId(1);
		$examPool = new Pool();
		$examPool->setId(2);
		$practice = [];
		$exam = [];
		for ($i = 1; $i <= 5; $i++) {
			$practice[] = $this->question($i);
			$eq = $this->question($i + 10);
			$eq->setPoolId(2);
			$exam[] = $eq;
		}
		$this->pools->method('findByCourse')->with(self::COURSE)->willReturn([$practicePool, $examPool]);
		$this->questions->method('findByPool')->willReturnCallback(fn (int $poolId) => $poolId === 1 ? $practice : $exam);
		$byId = [];
		foreach (array_merge($practice, $exam) as $q) {
			$byId[$q->getId()] = $q;
		}
		$this->questions->method('findByIds')->willReturnCallback(fn (array $ids) => array_values(array_intersect_key($byId, array_flip($ids))));
		$this->dailies->method('findForCourseDay')->willReturn(null);
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$inserted = null;
		$this->dailies->method('insert')->willReturnCallback(function (Daily $d) use (&$inserted) {
			$inserted = $d;
			return $d;
		});

		$result = $this->s->dailyChallenge('u1', self::COURSE);

		$this->assertCount(5, $result['questions']);
		foreach (json_decode($inserted->getQuestionIds(), true) as $id) {
			$this->assertLessThanOrEqual(5, $id, 'exam-pool question leaked into daily challenge');
		}
	}

	public function testDailyChallengeGenerationIsDeterministic(): void
	{
		// Same course+day must always pick the same ordered five — the seed
		// is a pure function of course and day, not of insert timing.
		$this->seedActiveQuestions(8);
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$picks = [];
		$this->dailies->method('findForCourseDay')->willReturn(null);
		$this->dailies->method('insert')->willReturnCallback(function (Daily $d) use (&$picks) {
			$picks[] = $d->getQuestionIds();
			return $d;
		});
		$this->s->dailyChallenge('u1', self::COURSE);
		$this->s->dailyChallenge('u1', self::COURSE);
		$this->assertCount(2, $picks);
		$this->assertSame($picks[0], $picks[1]);
	}

	public function testDailyChallengeReusesExistingRow(): void
	{
		$this->seedActiveQuestions(5);
		$today = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->format('Y-m-d');
		$daily = new Daily();
		$daily->setCourseId(self::COURSE);
		$daily->setDay($today);
		$daily->setQuestionIds(json_encode([1, 2, 3]));
		$daily->setSeed('seed-x');
		$this->dailies->method('findForCourseDay')->willReturn($daily);
		$this->dailies->expects($this->never())->method('insert');
		$this->gamification->method('hasClientEntry')->willReturn(true);
		$result = $this->s->dailyChallenge('u1', self::COURSE);
		$this->assertSame($today, $result['day']);
		$this->assertCount(3, $result['questions']);
		$this->assertTrue($result['completed']);
	}

	public function testDailyChallengeFiltersInactiveQuestionsFromOutput(): void
	{
		$questions = [];
		for ($i = 1; $i <= 5; $i++) {
			$questions[] = $this->question($i, 'single', $i === 3 ? 0 : 1);
		}
		$this->seedPool($questions);
		$byId = [];
		foreach ($questions as $q) {
			$byId[$q->getId()] = $q;
		}
		$this->questions->method('findByIds')->willReturnCallback(fn (array $ids) => array_values(array_intersect_key($byId, array_flip($ids))));
		$daily = new Daily();
		$daily->setCourseId(self::COURSE);
		$daily->setDay('2026-01-05');
		$daily->setQuestionIds(json_encode([1, 2, 3, 4, 5]));
		$daily->setSeed('seed-x');
		$this->dailies->method('findForCourseDay')->willReturn($daily);
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$result = $this->s->dailyChallenge('u1', self::COURSE);
		$this->assertSame([1, 2, 4, 5], array_column($result['questions'], 'question_id'));
	}

	public function testDailyChallengeUniqueRaceUsesWinnerRow(): void
	{
		$this->seedActiveQuestions(6);
		$today = (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->format('Y-m-d');
		$winner = new Daily();
		$winner->setCourseId(self::COURSE);
		$winner->setDay($today);
		$winner->setQuestionIds(json_encode([1, 2, 3, 4, 5]));
		$winner->setSeed('winner-seed');
		$this->dailies->method('findForCourseDay')
			->willReturnOnConsecutiveCalls(null, $winner);
		$this->dailies->method('insert')->willThrowException($this->uniqueViolation());
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$result = $this->s->dailyChallenge('u1', self::COURSE);
		$this->assertSame($today, $result['day']);
		$this->assertCount(5, $result['questions']);
	}

	public function testDailyChallengeRethrowsUniqueViolationWhenNoWinner(): void
	{
		$this->seedActiveQuestions(6);
		$this->dailies->method('findForCourseDay')->willReturn(null);
		$this->dailies->method('insert')->willThrowException($this->uniqueViolation());
		$this->expectException(\OCP\DB\Exception::class);
		$this->s->dailyChallenge('u1', self::COURSE);
	}

	public function testDailyChallengeRethrowsNonUniqueInsertErrors(): void
	{
		$this->seedActiveQuestions(6);
		$this->dailies->method('findForCourseDay')->willReturn(null);
		$this->dailies->method('insert')->willThrowException(new \RuntimeException('db down'));
		$this->expectException(\RuntimeException::class);
		$this->s->dailyChallenge('u1', self::COURSE);
	}

	// ── submitDailyChallenge ──────────────────────────────────────

	/** Existing daily with single-type questions 1..5 (correct option 'a'). */
	private function seedSubmittedChallenge(): void
	{
		$this->seedActiveQuestions(5);
		$daily = new Daily();
		$daily->setCourseId(self::COURSE);
		$daily->setDay((new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->format('Y-m-d'));
		$daily->setQuestionIds(json_encode([1, 2, 3, 4, 5]));
		$daily->setSeed('seed-x');
		$this->dailies->method('findForCourseDay')->willReturn($daily);
	}

	/** @param list<string> $pattern 'a' = correct answer, anything else wrong */
	private function answersFor(array $ids, array $pattern): array
	{
		$out = [];
		foreach ($ids as $i => $qid) {
			$out[$qid] = $pattern[$i] ?? 'a';
		}
		return $out;
	}

	public function testSubmitShortCircuitsWhenAlreadyCompleted(): void
	{
		$this->seedSubmittedChallenge();
		$this->gamification->method('hasClientEntry')->willReturn(true);
		$this->gamification->expects($this->never())->method('awardClaimed');
		$this->cards->expects($this->never())->method('applyResult');
		$result = $this->s->submitDailyChallenge('u1', self::COURSE, []);
		$this->assertSame(['completed' => true, 'deduplicated' => true, 'correct' => null, 'total' => 5], $result);
	}

	public function testSubmitRequiresAnswerForEveryQuestion(): void
	{
		$this->seedSubmittedChallenge();
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$answers = $this->answersFor([1, 2, 3, 4, 5], ['a', 'a', 'a', 'a', 'a']);
		unset($answers[5], $answers['5']);
		try {
			$this->s->submitDailyChallenge('u1', self::COURSE, $answers);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('answers', $e->getFields());
		}
	}

	public function testSubmitAcceptsStringKeyedAnswers(): void
	{
		// JSON objects decode to string keys — both int and string addressing
		// must satisfy the every-question-answered requirement.
		$this->seedSubmittedChallenge();
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$this->gamification->method('awardClaimed')->willReturn(true);
		$this->cards->method('applyResult')->willReturn(new \OCA\LearnCheck\Db\Cardstate());
		$answers = ['1' => 'a', '2' => 'a', '3' => 'a', '4' => 'a', '5' => 'a'];
		$result = $this->s->submitDailyChallenge('u1', self::COURSE, $answers);
		$this->assertSame(5, $result['correct']);
	}

	public function testSubmitDailyCarriesPerQuestionVerdicts(): void
	{
		// First-run usability FM-04: results[] must carry correct_answer +
		// partial per question so both clients render right/wrong feedback,
		// not only the daily count.
		$this->seedSubmittedChallenge();
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$this->gamification->method('awardClaimed')->willReturn(true);
		$this->cards->method('applyResult')->willReturn(new \OCA\LearnCheck\Db\Cardstate());
		$answers = $this->answersFor([1, 2, 3, 4, 5], ['a', 'b', 'a', 'b', 'a']);
		$result = $this->s->submitDailyChallenge('u1', self::COURSE, $answers);
		$this->assertCount(5, $result['results']);
		$byId = [];
		foreach ($result['results'] as $row) {
			$byId[(int)$row['question_id']] = $row;
		}
		$this->assertTrue($byId[1]['correct']);
		$this->assertSame('a', $byId[1]['correct_answer']);
		$this->assertFalse($byId[1]['partial']);
		$this->assertFalse($byId[2]['correct']);
		$this->assertSame('a', $byId[2]['correct_answer']);
		$this->assertFalse($byId[2]['partial']);
	}

	public function testSubmitDailyMultiPartialSelectionIsFlagged(): void
	{
		$payload = json_encode(['options' => [
			['id' => 'a', 'correct' => true],
			['id' => 'b'],
			['id' => 'c', 'correct' => true],
		]]);
		$questions = [];
		for ($i = 1; $i <= 5; $i++) {
			$questions[] = $this->question($i, 'multi', 1, $payload);
		}
		$this->seedPool($questions);
		$byId = [];
		foreach ($questions as $q) {
			$byId[$q->getId()] = $q;
		}
		$this->questions->method('findByIds')->willReturnCallback(fn (array $ids) => array_values(array_intersect_key($byId, array_flip($ids))));
		$this->questions->method('findById')->willReturnCallback(fn (int $id) => $byId[$id] ?? null);
		$daily = new Daily();
		$daily->setCourseId(self::COURSE);
		$daily->setDay((new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->format('Y-m-d'));
		$daily->setQuestionIds(json_encode([1, 2, 3, 4, 5]));
		$daily->setSeed('seed-x');
		$this->dailies->method('findForCourseDay')->willReturn($daily);
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$this->gamification->method('awardClaimed')->willReturn(true);
		$this->cards->method('applyResult')->willReturn(new \OCA\LearnCheck\Db\Cardstate());

		$answers = [1 => ['a'], 2 => ['a', 'c'], 3 => ['b'], 4 => ['c', 'a'], 5 => ['a', 'b', 'c']];
		$result = $this->s->submitDailyChallenge('u1', self::COURSE, $answers);
		$byIdResult = [];
		foreach ($result['results'] as $row) {
			$byIdResult[(int)$row['question_id']] = $row;
		}
		$this->assertTrue($byIdResult[1]['partial']);
		$this->assertSame(['a', 'c'], $byIdResult[1]['correct_answer']);
		$this->assertTrue($byIdResult[2]['correct']);
		$this->assertFalse($byIdResult[2]['partial']);
		$this->assertFalse($byIdResult[3]['partial']);
		$this->assertFalse($byIdResult[4]['partial']);
		$this->assertTrue($byIdResult[5]['partial']);
	}

	public function testSubmitRejectsNonScoreableQuestions(): void
	{
		// freetext without a matching accepted answer → correct null → the
		// challenge cannot score it and must refuse, never silently zero it.
		$questions = [];
		for ($i = 1; $i <= 5; $i++) {
			$questions[] = $this->question($i, 'freetext', 1, json_encode(['accepted' => ['paris']]));
		}
		$this->seedPool($questions);
		$byId = [];
		foreach ($questions as $q) {
			$byId[$q->getId()] = $q;
		}
		$this->questions->method('findByIds')->willReturnCallback(fn (array $ids) => array_values(array_intersect_key($byId, array_flip($ids))));
		$this->questions->method('findById')->willReturnCallback(fn (int $id) => $byId[$id] ?? null);
		$daily = new Daily();
		$daily->setCourseId(self::COURSE);
		$daily->setDay('2026-01-05');
		$daily->setQuestionIds(json_encode([1, 2, 3, 4, 5]));
		$daily->setSeed('seed-x');
		$this->dailies->method('findForCourseDay')->willReturn($daily);
		$this->gamification->method('hasClientEntry')->willReturn(false);
		try {
			$this->s->submitDailyChallenge('u1', self::COURSE, [1 => 'london', 2 => 'london', 3 => 'london', 4 => 'london', 5 => 'london']);
			$this->fail('expected DomainException');
		} catch (DomainException $e) {
			$this->assertSame('review_not_supported', $e->getErrorCode());
			$this->assertSame(409, $e->getHttpStatus());
		}
	}

	public function testSubmitPerfectScoreAwardsFifteenPoints(): void
	{
		$this->seedSubmittedChallenge();
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$this->cards->method('applyResult')->willReturn(new \OCA\LearnCheck\Db\Cardstate());
		$claimArgs = null;
		$this->gamification->expects($this->once())
			->method('awardClaimed')
			->willReturnCallback(function (...$args) use (&$claimArgs) {
				$claimArgs = $args;
				return true;
			});
		$this->s->submitDailyChallenge('u1', self::COURSE, $this->answersFor([1, 2, 3, 4, 5], ['a', 'a', 'a', 'a', 'a']));
		$this->assertSame('u1', $claimArgs[0]);
		$this->assertSame('daily_challenge', $claimArgs[1]);
		$this->assertSame(15, $claimArgs[2]);
		$this->assertSame(self::COURSE, $claimArgs[3]);
		$this->assertStringStartsWith('dc_', $claimArgs[4]);
	}

	public function testSubmitExactlyFourCorrectStillAwardsFifteen(): void
	{
		// `correct >= 4` boundary: 4/5 is still the high reward.
		$this->seedSubmittedChallenge();
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$this->cards->method('applyResult')->willReturn(new \OCA\LearnCheck\Db\Cardstate());
		$this->gamification->method('awardClaimed')->willReturnCallback(function ($uid, $kind, $points) {
			$this->assertSame(15, $points);
			return true;
		});
		$result = $this->s->submitDailyChallenge('u1', self::COURSE, $this->answersFor([1, 2, 3, 4, 5], ['a', 'a', 'a', 'a', 'b']));
		$this->assertSame(4, $result['correct']);
	}

	public function testSubmitThreeCorrectAwardsOnlyFive(): void
	{
		$this->seedSubmittedChallenge();
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$this->cards->method('applyResult')->willReturn(new \OCA\LearnCheck\Db\Cardstate());
		$this->gamification->method('awardClaimed')->willReturnCallback(function ($uid, $kind, $points) {
			$this->assertSame(5, $points);
			return true;
		});
		$result = $this->s->submitDailyChallenge('u1', self::COURSE, $this->answersFor([1, 2, 3, 4, 5], ['a', 'a', 'a', 'b', 'b']));
		$this->assertSame(3, $result['correct']);
		$this->assertSame(5, $result['total']);
	}

	public function testSubmitWinnerAppliesCardResultsPerQuestion(): void
	{
		$this->seedSubmittedChallenge();
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$this->gamification->method('awardClaimed')->willReturn(true);
		$applied = [];
		$this->cards->expects($this->exactly(5))
			->method('applyResult')
			->willReturnCallback(function ($uid, $qid, $correct) use (&$applied) {
				$applied[] = [$qid, $correct];
				return new \OCA\LearnCheck\Db\Cardstate();
			});
		$result = $this->s->submitDailyChallenge('u1', self::COURSE, $this->answersFor([1, 2, 3, 4, 5], ['a', 'b', 'a', 'b', 'a']));
		$this->assertSame([[1, true], [2, false], [3, true], [4, false], [5, true]], $applied);
		$this->assertTrue($result['completed']);
		$this->assertSame(3, $result['correct']);
		$this->assertCount(5, $result['results']);
		$this->assertFalse($result['results'][1]['correct']);
	}

	public function testSubmitLostClaimIsCompleteNoop(): void
	{
		// Concurrent double-submit: both score locally, exactly one wins the
		// ledger claim. The loser must not touch SRS state or report a score.
		$this->seedSubmittedChallenge();
		$this->gamification->method('hasClientEntry')->willReturn(false);
		$this->gamification->method('awardClaimed')->willReturn(false);
		$this->cards->expects($this->never())->method('applyResult');
		$result = $this->s->submitDailyChallenge('u1', self::COURSE, $this->answersFor([1, 2, 3, 4, 5], ['a', 'a', 'a', 'a', 'a']));
		$this->assertSame(['completed' => true, 'deduplicated' => true, 'correct' => null, 'total' => 5], $result);
	}

	// ── studyPlanOut / planFor ────────────────────────────────────

	public function testStudyPlanOutDelegatesToServerPlanner(): void
	{
		$plan = new Studyplan();
		$expected = ['daily_target' => 7, 'band' => 'on_track'];
		$this->studyPlanner->expects($this->once())
			->method('projection')
			->with($this->identicalTo($plan), 'u1')
			->willReturn($expected);
		$this->assertSame($expected, $this->s->studyPlanOut($plan, 'u1'));
	}

	public function testPlanForPassesThroughMapperResult(): void
	{
		$plan = new Studyplan();
		$this->plans->method('findForUserCourse')->with('u1', self::COURSE)->willReturn($plan);
		$this->assertSame($plan, $this->s->planFor('u1', self::COURSE));
	}

	// ── FM-04 tf_labels at the remaining emitters ────────────────

	public function testWeakSpotsEmitsTfLabelsForContentLanguage(): void
	{
		$this->seedPool([$this->question(1, 'truefalse', 1, json_encode(['correct' => true, 'lang' => 'de']))]);
		$this->responses->method('findForUser')->willReturn([
			$this->response(1, 0),
			$this->response(1, 0),
		]);
		$rows = $this->makeService($this->tfLabelsFromCatalogs())->weakSpots('u1', self::COURSE);
		$this->assertCount(1, $rows);
		$this->assertSame('Wahr', $rows[0]['tf_labels']['true']);
		$this->assertSame('Falsch', $rows[0]['tf_labels']['false']);
	}

	public function testDailyChallengeEmitsTfLabelsForContentLanguage(): void
	{
		$tfQuestion = $this->question(99, 'truefalse', 1, json_encode(['correct' => true, 'lang' => 'en']));
		$daily = new Daily();
		$daily->setCourseId(self::COURSE);
		$daily->setDay('2026-12-21');
		$daily->setQuestionIds(json_encode([99]));
		$daily->setSeed('seed-1');
		$this->dailies->method('findForCourseDay')->willReturn($daily);
		$this->questions->method('findByIds')->with([99])->willReturn([$tfQuestion]);

		$result = $this->makeService($this->tfLabelsFromCatalogs())->dailyChallenge('u1', self::COURSE);
		$this->assertCount(1, $result['questions']);
		$this->assertSame('True', $result['questions'][0]['tf_labels']['true']);
		$this->assertSame('False', $result['questions'][0]['tf_labels']['false']);
	}
}
