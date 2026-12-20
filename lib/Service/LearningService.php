<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Daily;
use OCA\LearnCheck\Db\DailyMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\Studyplan;
use OCA\LearnCheck\Db\StudyplanMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Support\CalibrationInsight;

/**
 * v1.1 learning-science surface: weak-spot analytics, calibration,
 * study plans and deterministic daily challenges. All generation and rewards
 * are idempotent; question payloads returned here are always learner-safe.
 */
class LearningService
{
	public function __construct(
		private readonly CourseService $courses,
		private readonly ModuleService $moduleService,
		private readonly QuestionService $questionService,
		private readonly QuestionMapper $questions,
		private readonly PoolMapper $pools,
		private readonly ResponseMapper $responses,
		private readonly StudyplanMapper $plans,
		private readonly DailyMapper $dailies,
		private readonly ScoringService $scoring,
		private readonly CardStateService $cards,
		private readonly GamificationService $gamification,
		private readonly StudyPlannerService $studyPlanner,
		private readonly UserClock $clock,
		private readonly ?\OCA\LearnCheck\Support\TfLabels $tfLabels = null,
	) {
	}

	/** @return list<array<string,mixed>> weakest active questions, evidence-backed */
	public function weakSpots(string $uid, int $courseId, int $limit = 20): array
	{
		$this->courses->requireVisible($uid, $courseId);
		$courseQuestions = $this->activeQuestions($courseId);
		$stats = [];
		foreach ($this->responses->findForUser($uid, 2000) as $r) {
			$qid = (int)$r->getQuestionId();
			if (!isset($courseQuestions[$qid]) || $r->getCorrect() === null) {
				continue;
			}
			$stats[$qid] ??= ['answers' => 0, 'wrong' => 0, 'confident_wrong' => 0, 'confidence_sum' => 0, 'confidence_n' => 0];
			$stats[$qid]['answers']++;
			if ($r->getCorrect() === 0) {
				$stats[$qid]['wrong']++;
				if ($r->getConfidence() === 2) {
					$stats[$qid]['confident_wrong']++;
				}
			}
			if ($r->getConfidence() !== null) {
				$stats[$qid]['confidence_sum'] += $r->getConfidence();
				$stats[$qid]['confidence_n']++;
			}
		}
		$rows = [];
		foreach ($stats as $qid => $s) {
			$accuracy = 1.0 - ($s['wrong'] / max(1, $s['answers']));
			if ($accuracy >= 0.8) {
				continue;
			}
			$q = $courseQuestions[$qid];
			$weakPayload = json_decode($q->getPayload(), true) ?: [];
			$rows[] = [
				'question_id' => $qid,
				'type' => $q->getType(),
				'stem' => $q->getStem(),
				'payload' => $this->scoring->learnerPayload($q->getType(), $weakPayload, 'weak:' . $uid . ':' . $qid),
				'tf_labels' => $this->tfLabels?->forPayload($q->getType(), $weakPayload),
				'answers' => $s['answers'],
				'accuracy' => round($accuracy, 4),
				'confident_wrong' => $s['confident_wrong'],
				'weakness_weight' => round(($s['wrong'] + $s['confident_wrong']) / max(1, $s['answers']), 4),
				'avg_confidence' => $s['confidence_n'] > 0 ? round($s['confidence_sum'] / $s['confidence_n'], 3) : null,
			];
		}
		usort($rows, static function (array $a, array $b): int {
			if ($a['weakness_weight'] !== $b['weakness_weight']) {
				return $b['weakness_weight'] <=> $a['weakness_weight'];
			}
			if ($a['answers'] !== $b['answers']) {
				return $b['answers'] <=> $a['answers'];
			}
			return $a['accuracy'] <=> $b['accuracy'];
		});
		return array_slice($rows, 0, max(1, min(100, $limit)));
	}

	/** Calibration by confidence bucket plus L4 tag-level overconfidence insight. */
	public function calibration(string $uid, int $courseId): array
	{
		$this->courses->requireVisible($uid, $courseId);
		$courseQuestions = $this->activeQuestions($courseId);
		$state = CalibrationInsight::init();
		$elapsed = ['sum' => 0, 'n' => 0];
		foreach ($this->responses->findForUser($uid, 2000) as $r) {
			$qid = (int)$r->getQuestionId();
			if (!isset($courseQuestions[$qid])) {
				continue;
			}
			CalibrationInsight::add(
				$state,
				$r->getConfidence(),
				$r->getCorrect(),
				CalibrationInsight::tagsFromJson($courseQuestions[$qid]->getTags())
			);
			if ($r->getElapsedMs() !== null) {
				$elapsed['sum'] += $r->getElapsedMs();
				$elapsed['n']++;
			}
		}
		$out = CalibrationInsight::finish($state);
		$out['avg_answer_seconds'] = $elapsed['n'] > 0 ? round($elapsed['sum'] / $elapsed['n'] / 1000, 2) : null;
		return $out;
	}

	/** Upsert the one active study plan per user+course; the server owns pace. */
	public function saveStudyPlan(string $uid, int $courseId, string $targetDate): Studyplan
	{
		$this->courses->requireVisible($uid, $courseId);
		$tz = $this->clock->timezoneFor($uid);
		$dt = preg_match('/^\d{4}-\d{2}-\d{2}$/', $targetDate) === 1
			? \DateTimeImmutable::createFromFormat('!Y-m-d', $targetDate, $tz)
			: false;
		$today = new \DateTimeImmutable('today', $tz);
		if (!$dt || $dt->format('Y-m-d') !== $targetDate || $dt < $today || $dt > $today->modify('+2 years')) {
			throw new ValidationException(['target_date' => 'YYYY-MM-DD, today through +2 years']);
		}
		$plan = $this->plans->findForUserCourse($uid, $courseId) ?? new Studyplan();
		$plan->setCourseId($courseId);
		$plan->setUserId($uid);
		$plan->setTargetDate($dt->format('Y-m-d'));
		$plan->setActive(1);
		$this->studyPlanner->applyComputedTarget($plan);
		if ($plan->getId() === null) {
			$plan->setCreatedAt(new \DateTime());
			try {
				return $this->plans->insert($plan);
			} catch (\Throwable $e) {
				$existing = $this->plans->findForUserCourse($uid, $courseId);
				if ($existing === null || !$this->isUniqueViolation($e)) {
					throw $e;
				}
				// The concurrent winner already committed its user-visible values.
				// Return it unchanged rather than overwriting it with this losing
				// request after the unique-index race has been decided.
				return $existing;
			}
		}
		return $this->plans->update($plan);
	}

	public function deleteStudyPlan(string $uid, int $courseId): void
	{
		$this->courses->requireVisible($uid, $courseId);
		$plan = $this->plans->findForUserCourse($uid, $courseId);
		if ($plan !== null) {
			$plan->setActive(0);
			$this->plans->update($plan);
		}
	}

	/** Deterministic, unique-key-backed lazy daily challenge generation. */
	public function dailyChallengeAvailable(string $uid, int $courseId): bool
	{
		$this->courses->requireVisible($uid, $courseId);
		return count(array_filter(
			$this->activeQuestions($courseId),
			fn ($q) => $q->getType() !== 'freetext'
		)) >= 5;
	}

	public function dailyChallenge(string $uid, int $courseId): array
	{
		$this->courses->requireVisible($uid, $courseId);
		$day = $this->clock->dayFor($uid);
		$daily = $this->dailies->findForCourseDay($courseId, $day);
		if ($daily === null) {
			$all = array_values(array_filter(
				$this->activeQuestions($courseId),
				fn ($q) => $q->getType() !== 'freetext'
			));
			if (count($all) < 5) {
				throw new DomainException('daily_unavailable', 'At least five active questions are required', 409);
			}
			$seed = hash('sha256', 'lrc-daily:' . $courseId . ':' . $day);
			usort($all, fn ($a, $b) => hash('sha256', $seed . ':' . $a->getId()) <=> hash('sha256', $seed . ':' . $b->getId()));
			$daily = new Daily();
			$daily->setCourseId($courseId);
			$daily->setDay($day);
			$daily->setQuestionIds(json_encode(array_map(fn ($q) => (int)$q->getId(), array_slice($all, 0, 5))));
			$daily->setSeed($seed);
			$daily->setCreatedAt(new \DateTime());
			try {
				$daily = $this->dailies->insert($daily);
			} catch (\Throwable $e) {
				$winner = $this->dailies->findForCourseDay($courseId, $day);
				if ($winner === null || !$this->isUniqueViolation($e)) {
					throw $e;
				}
				$daily = $winner;
			}
		}
		$ids = array_map('intval', json_decode($daily->getQuestionIds(), true) ?: []);
		$questions = [];
		foreach ($this->questions->findByIds($ids) as $q) {
			if ($q->getActive() !== 1) {
				continue;
			}
			$dailyPayload = json_decode($q->getPayload(), true) ?: [];
			$questions[] = [
				'question_id' => $q->getId(),
				'type' => $q->getType(),
				'stem' => $q->getStem(),
				'payload' => $this->scoring->learnerPayload($q->getType(), $dailyPayload, $daily->getSeed() . ':' . $q->getId()),
				'tf_labels' => $this->tfLabels?->forPayload($q->getType(), $dailyPayload),
			];
		}
		$claim = $this->dailyClaimKey($uid, $courseId, $day);
		return [
			'day' => $day,
			'questions' => $questions,
			'completed' => $this->gamification->hasClientEntry($uid, $claim),
		];
	}

	/** Score daily challenge answers server-side; exactly one reward per user/day/course. */
	public function submitDailyChallenge(string $uid, int $courseId, array $answers): array
	{
		$challenge = $this->dailyChallenge($uid, $courseId);
		if ($challenge['completed']) {
			return ['completed' => true, 'deduplicated' => true, 'correct' => null, 'total' => count($challenge['questions'])];
		}
		$correct = 0;
		$total = 0;
		$results = [];
		foreach ($challenge['questions'] as $row) {
			$qid = (int)$row['question_id'];
			if (!array_key_exists((string)$qid, $answers) && !array_key_exists($qid, $answers)) {
				throw new ValidationException(['answers' => 'every daily-challenge question requires an answer']);
			}
			$q = $this->questions->findById($qid);
			if ($q === null) {
				throw new ValidationException(['answers' => 'unknown question']);
			}
			$answer = $answers[$qid] ?? $answers[(string)$qid];
			$dailyPayload = json_decode($q->getPayload(), true) ?: [];
			$result = $this->scoring->score($q->getType(), $dailyPayload, $answer);
			if ($result['correct'] === null) {
				throw new DomainException('review_not_supported', 'Daily challenge questions must be auto-scoreable', 409);
			}
			$total++;
			$correct += $result['correct'] ? 1 : 0;
			// First-run usability FM-04 (additive): per-question verdicts so
			// both clients can show right/wrong + the correct answer instead
			// of only the daily count. Post-submit only — same NN-01 rule as
			// the session immediate-feedback branch.
			$results[] = [
				'question_id' => $qid,
				'correct' => (bool)$result['correct'],
				'partial' => $this->scoring->isPartial($q->getType(), $dailyPayload, $answer),
				'correct_answer' => $this->scoring->correctAnswer($q->getType(), $dailyPayload),
			];
		}
		$day = $this->clock->dayFor($uid);
		$claim = $this->dailyClaimKey($uid, $courseId, $day);
		$payload = json_encode(['correct' => $correct, 'total' => $total]);
		// Claim before mutating card state: concurrent submissions can both
		// score locally, but exactly one wins the unique ledger row and applies
		// SRS/XP side effects. The loser is a complete no-op.
		if (!$this->gamification->awardClaimed($uid, 'daily_challenge', $correct >= 4 ? 15 : 5, $courseId, $claim, $payload, $day)) {
			return ['completed' => true, 'deduplicated' => true, 'correct' => null, 'total' => $total];
		}
		foreach ($results as $row) {
			$this->cards->applyResult($uid, (int)$row['question_id'], (bool)$row['correct']);
		}
		return ['completed' => true, 'correct' => $correct, 'total' => $total, 'results' => $results];
	}

	public function studyPlanOut(?Studyplan $plan, ?string $uid = null): ?array
	{
		return $this->studyPlanner->projection($plan, $uid);
	}

	public function planFor(string $uid, int $courseId): ?Studyplan
	{
		$this->courses->requireVisible($uid, $courseId);
		return $this->plans->findForUserCourse($uid, $courseId);
	}

	/** @return array<int,Question> active questions keyed by id */
	private function activeQuestions(int $courseId): array
	{
		$out = [];
		$examPoolIds = array_flip($this->moduleService->examPoolIds($courseId));
		foreach ($this->pools->findByCourse($courseId) as $pool) {
			if (isset($examPoolIds[(int)$pool->getId()])) {
				// Assessment-bound questions never enter practice/remediation
				// surfaces (NN-LMX-02), even when the same pool also has a quiz.
				continue;
			}
			foreach ($this->questions->findByPool((int)$pool->getId()) as $q) {
				if ($q->getActive() === 1) {
					$out[(int)$q->getId()] = $q;
				}
			}
		}
		return $out;
	}

	private function dailyClaimKey(string $uid, int $courseId, string $day): string
	{
		return 'dc_' . substr(hash('sha256', $uid . '|' . $courseId . '|' . $day), 0, 48);
	}

	private function isUniqueViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof \Throwable && $this->isUniqueViolation($previous);
	}
}
