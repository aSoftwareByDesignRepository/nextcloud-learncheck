<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\CardstateMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Studyplan;
use OCA\LearnCheck\Db\StudyplanMapper;

/**
 * Server-owned study-plan projection (§10.9e). The stored daily target is a
 * derived value: unmastered practice questions divided by the user-local
 * days left until the learner's target date. Clients submit the target date only;
 * they never choose or tamper with the workload. Recomputed on save, when a
 * review crosses the box-5 mastery boundary, and by the nightly background job.
 */
class StudyPlannerService
{
	public function __construct(
		private readonly StudyplanMapper $plans,
		private readonly PoolMapper $pools,
		private readonly QuestionMapper $questions,
		private readonly ModuleService $moduleService,
		private readonly CardstateMapper $cardstates,
		private readonly CardStateService $cards,
		private readonly UserClock $clock,
	) {
	}

	/** Apply the current formula result to a plan entity without persisting it. */
	public function applyComputedTarget(Studyplan $plan): int
	{
		$target = $this->computedDailyTarget((string)$plan->getUserId(), (int)$plan->getCourseId(), (string)$plan->getTargetDate());
		$plan->setDailyTarget($target);
		return $target;
	}

	/** Recompute and persist one active plan when its derived target drifted. */
	public function recomputePlan(Studyplan $plan): Studyplan
	{
		if ($plan->getActive() !== 1) {
			return $plan;
		}
		$target = $this->computedDailyTarget((string)$plan->getUserId(), (int)$plan->getCourseId(), (string)$plan->getTargetDate());
		if ($plan->getDailyTarget() !== $target) {
			$plan->setDailyTarget($target);
			return $this->plans->update($plan);
		}
		return $plan;
	}

	/** Recompute the active plan affected by a learner/course write, if any. */
	public function recomputeForUserCourse(string $uid, int $courseId): void
	{
		$plan = $this->plans->findForUserCourse($uid, $courseId);
		if ($plan !== null && $plan->getActive() === 1) {
			$this->recomputePlan($plan);
		}
	}

	/**
	 * Nightly sweep. Rows are fetched in bounded id-cursor batches so memory stays
	 * bounded while still guaranteeing every active plan is reached each night.
	 * @return array{seen:int,updated:int}
	 */
	public function recomputeAllActive(int $batchSize = 500): array
	{
		$batchSize = max(1, $batchSize);
		$seen = 0;
		$updated = 0;
		$afterId = 0;
		while (true) {
			$batch = $this->plans->findActive($batchSize, $afterId);
			if ($batch === []) {
				break;
			}
			foreach ($batch as $plan) {
				$seen++;
				$before = $plan->getDailyTarget();
				$saved = $this->recomputePlan($plan);
				if ($saved->getDailyTarget() !== $before) {
					$updated++;
				}
				$afterId = max($afterId, (int)$plan->getId());
			}
			if (count($batch) < $batchSize) {
				break;
			}
		}
		return ['seen' => $seen, 'updated' => $updated];
	}

	/**
	 * Fresh learner-facing projection. This intentionally derives every volatile
	 * field at read time; the stored daily target is the durable schedule value,
	 * not the only source of truth for display.
	 * @return array<string,mixed>|null
	 */
	public function projection(?Studyplan $plan, ?string $uid = null): ?array
	{
		if ($plan === null || $plan->getActive() !== 1) {
			return null;
		}
		$daysLeft = $this->daysLeft($uid ?? (string)$plan->getUserId(), (string)$plan->getTargetDate());
		$totalQuestions = null;
		$unmastered = null;
		$remainingDue = null;
		$onTrack = null;
		$band = null;
		$targetMissed = null;
		$readiness = null;
		$planCompleteEarly = null;
		$computedTarget = null;
		if ($uid !== null && $plan->getCourseId() !== null) {
			$courseId = (int)$plan->getCourseId();
			$snapshot = $this->masterySnapshot($uid, $courseId);
			$totalQuestions = $snapshot['total'];
			$unmastered = $snapshot['unmastered'];
			$computedTarget = $this->targetFor($unmastered, $daysLeft);
			$unmasteredIds = array_flip($snapshot['unmastered_ids']);
			$remainingDue = count(array_filter(
				$this->cards->dueQueue($uid, $courseId, 1000),
				static fn ($cs) => isset($unmasteredIds[(int)$cs->getQuestionId()])
			));
			// Due unmastered backlog is the durable lower bound for missed planned
			// work: today's unattended target plus every earlier unattended review.
			$targetMissed = $remainingDue;
			$unmasteredRatio = $totalQuestions > 0 ? $unmastered / $totalQuestions : 0.0;
			$readiness = $this->cards->readiness($uid, $courseId);
			if (($readiness['band'] ?? null) === 'ready' || ($unmastered === 0 && $totalQuestions > 0)) {
				$band = 'ready';
			} elseif ($daysLeft < 7 && $unmasteredRatio > 0.5) {
				$band = 'at_risk';
			} elseif ($computedTarget > 0 && $targetMissed > (int)floor($computedTarget * 1.5)) {
				$band = 'behind';
			} else {
				$band = 'on_track';
			}
			$onTrack = in_array($band, ['on_track', 'ready'], true);
			$planCompleteEarly = $totalQuestions > 0 && ($unmastered === 0 || ($readiness['band'] ?? null) === 'ready');
		}
		return [
			'target_date' => $plan->getTargetDate(),
			'daily_target' => $computedTarget ?? $plan->getDailyTarget(),
			'days_left' => $daysLeft,
			'remaining_due' => $remainingDue,
			'on_track' => $onTrack,
			'band' => $band,
			'unmastered_questions' => $unmastered,
			'total_questions' => $totalQuestions,
			'target_missed' => $targetMissed,
			'readiness' => $readiness,
			'plan_complete_early' => $planCompleteEarly,
		];
	}

	private function computedDailyTarget(string $uid, int $courseId, string $targetDate): int
	{
		$snapshot = $this->masterySnapshot($uid, $courseId);
		return $this->targetFor($snapshot['unmastered'], $this->daysLeft($uid, $targetDate));
	}

	private function targetFor(int $unmastered, int $daysLeft): int
	{
		if ($unmastered <= 0) {
			return 0;
		}
		return (int)ceil($unmastered / max(1, $daysLeft));
	}

	/** User-local countdown; past dates clamp to zero. */
	private function daysLeft(string $uid, string $targetDate): int
	{
		$target = \DateTimeImmutable::createFromFormat('!Y-m-d', $targetDate, $this->clock->timezoneFor($uid));
		if ($target === false) {
			return 0;
		}
		$today = new \DateTimeImmutable('today', $this->clock->timezoneFor($uid));
		return max(0, (int)$today->diff($target)->format('%r%a'));
	}

	/**
	 * Active, non-exam practice questions are the planner universe. A question
	 * counts as mastered only when its Leitner/FSRS projection reached box 5;
	 * unseen cards are box 0 and therefore unmastered.
	 * @return array{total:int,unmastered:int,unmastered_ids:list<int>}
	 */
	private function masterySnapshot(string $uid, int $courseId): array
	{
		$active = $this->activeQuestions($courseId);
		$states = [];
		foreach ($this->cardstates->findForUser($uid) as $state) {
			$states[(int)$state->getQuestionId()] = $state;
		}
		$unmasteredIds = [];
		foreach ($active as $qid => $question) {
			$box = isset($states[$qid]) ? (int)$states[$qid]->getBox() : 0;
			if ($box < LeitnerScheduler::MAX_BOX) {
				$unmasteredIds[] = $qid;
			}
		}
		return [
			'total' => count($active),
			'unmastered' => count($unmasteredIds),
			'unmastered_ids' => $unmasteredIds,
		];
	}

	/** @return array<int,Question> active non-exam questions keyed by id */
	private function activeQuestions(int $courseId): array
	{
		$out = [];
		$examPoolIds = array_flip($this->moduleService->examPoolIds($courseId));
		foreach ($this->pools->findByCourse($courseId) as $pool) {
			if (isset($examPoolIds[(int)$pool->getId()])) {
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
}
