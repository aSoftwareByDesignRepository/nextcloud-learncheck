<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Db\CardstateMapper;
use OCA\LearnCheck\Db\Cardtransition;
use OCA\LearnCheck\Db\CardtransitionMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\PrefMapper;
use OCA\LearnCheck\Event\CardStateChangedEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Per-learner card state — the single write path for Leitner updates
 * (quiz responses, flashcard sessions, review resolutions).
 */
class CardStateService
{
	public function __construct(
		private readonly CardstateMapper $states,
		private readonly QuestionMapper $questions,
		private readonly PoolMapper $pools,
		private readonly ModuleService $moduleService,
		private readonly LeitnerScheduler $scheduler,
		private readonly UserClock $clock,
		private readonly IEventDispatcher $events,
		private readonly LoggerInterface $logger,
		private readonly ?FsrsLiteScheduler $fsrs = null,
		private readonly ?PrefMapper $prefs = null,
		private readonly ?AttemptMapper $attempts = null,
		private readonly ?IDBConnection $db = null,
		private readonly ?CardtransitionMapper $transitions = null,
	) {
	}

	/** Apply a correctness signal; creates state on first exposure. */
	public function applyResult(string $uid, int $questionId, bool $correct, ?\DateTimeInterface $occurredAt = null): Cardstate
	{
		return $this->applyOutcome($uid, $questionId, $correct, $occurredAt, null);
	}

	/**
	 * Apply a three-way recall-first self-grade (wrong/close/right). The binary
	 * correctness fact remains strict (only right is correct); the grade selects
	 * the scheduler spacing outcome.
	 */
	public function applySelfGrade(string $uid, int $questionId, string $grade, ?\DateTimeInterface $occurredAt = null): Cardstate
	{
		if (!in_array($grade, ['wrong', 'close', 'right'], true)) {
			throw new \InvalidArgumentException('unknown recall self-grade');
		}
		return $this->applyOutcome($uid, $questionId, $grade === 'right', $occurredAt, $grade);
	}

	private function applyOutcome(string $uid, int $questionId, bool $correct, ?\DateTimeInterface $occurredAt, ?string $selfGrade): Cardstate
	{
		// lrc_cs_uq (user_id, question_id) backstops the create race; the row
		// lock below serializes updates of an existing card, so the later
		// writer schedules from the earlier one's committed state instead of
		// overwriting it (a lost SRS transition). Bounded retries; a real DB
		// error still surfaces on the last pass.
		for ($try = 0; $try < 3; $try++) {
			$ownTransaction = $this->db !== null && !$this->db->inTransaction();
			if ($ownTransaction) {
				$this->db->beginTransaction();
			}
			$previousBox = 0;
			try {
				$engine = $this->engineFor($uid);
				// FOR UPDATE: effective because a transaction is open here (own
				// or the caller's) whenever a connection is available.
				$state = $this->states->findForUserQuestion($uid, $questionId, true);
				if ($state === null) {
					$state = new Cardstate();
					$state->setUserId($uid);
					$state->setQuestionId($questionId);
					$state->setBox(0);
					$state->setLapses(0);
					$state->setEngine($engine);
				}
				$now = $occurredAt !== null
					? \DateTimeImmutable::createFromInterface($occurredAt)
					: new \DateTimeImmutable();
				if ($occurredAt !== null && $state->getLastEventAt() !== null && $state->getLastEventAt() > new \DateTime($occurredAt->format('c'))) {
					// Offline/web events are append-only history, but card state is
					// last-event-wins: a delayed older sync event must not rewind a
					// newer web review (US-050 AC-2).
					if ($ownTransaction) {
						$this->db->commit();
					}
					return $state;
				}
				$previousBox = (int)$state->getBox();
				$tz = $this->clock->timezoneFor($uid);
				$scheduler = $engine === FsrsLiteScheduler::ENGINE_NAME && $this->fsrs !== null ? $this->fsrs : $this->scheduler;
				$sched = $selfGrade !== null
					? $scheduler->scheduleSelfGrade($state, $selfGrade, $now, $tz)
					: $scheduler->schedule($state, $correct, $now, $tz);
				$state->setEngine($engine === FsrsLiteScheduler::ENGINE_NAME && $this->fsrs !== null ? FsrsLiteScheduler::ENGINE_NAME : CardScheduler::ENGINE);
				$state->setBox($sched['box']);
				$state->setDueAt(\DateTime::createFromImmutable($sched['due_at']));
				if (isset($sched['stability'])) {
					$state->setStability((float)$sched['stability']);
				}
				if (isset($sched['difficulty'])) {
					$state->setDifficulty((float)$sched['difficulty']);
				}
				if (isset($sched['reps'])) {
					$state->setReps((int)$sched['reps']);
				}
				$state->setLastEventAt(new \DateTime($now->format('c')));
				$state->setUpdatedAt(new \DateTime());
				if (!$correct) {
					$state->setLapses($state->getLapses() + 1);
				}
				$saved = $this->states->save($state);
				$this->recordTransition($saved, $correct, $now);
				if ($ownTransaction) {
					$this->db->commit();
				}
			} catch (\Throwable $e) {
				if ($ownTransaction && $this->db !== null && $this->db->inTransaction()) {
					$this->db->rollBack();
				}
				// Retry only when we own the transaction: inside a caller's
				// transaction a retry would run in an aborted transaction on
				// PostgreSQL, so the caller recovers instead.
				if ($this->isUniqueViolation($e) && $ownTransaction && $try < 2) {
					continue;
				}
				throw $e;
			}
			try {
				$this->events->dispatchTyped(new CardStateChangedEvent($uid, $questionId, $previousBox, (int)$saved->getBox()));
			} catch (\Throwable $e) {
				// Derived recompute listeners are post-commit side effects. They must
				// never turn a durable review write into a failed learner response.
				$this->logger->warning('LearnCheck card-state listener dispatch failed', ['exception' => $e]);
			}
			return $saved;
		}
		throw new \LogicException('unreachable');
	}

	private function recordTransition(Cardstate $state, bool $correct, \DateTimeInterface $occurredAt): void
	{
		if ($this->transitions === null) {
			return;
		}
		$transition = new Cardtransition();
		$transition->setUserId((string)$state->getUserId());
		$transition->setQuestionId((int)$state->getQuestionId());
		$transition->setEngine((string)$state->getEngine());
		$transition->setCorrect($correct ? 1 : 0);
		$transition->setBox((int)$state->getBox());
		$transition->setDueAt($state->getDueAt());
		$transition->setLapses((int)$state->getLapses());
		$transition->setStability($state->getStability());
		$transition->setDifficulty($state->getDifficulty());
		$transition->setReps((int)$state->getReps());
		$transition->setOccurredAt(new \DateTime($occurredAt->format('c')));
		$this->transitions->insert($transition);
	}

	private function isUniqueViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof \Throwable && $this->isUniqueViolation($previous);
	}

	public function findForUserQuestion(string $uid, int $questionId): ?Cardstate
	{
		return $this->states->findForUserQuestion($uid, $questionId);
	}

	/** Due queue for the learner, oldest-due first. @return list<Cardstate> */
	public function dueQueue(string $uid, ?int $courseId = null, int $limit = 50): array
	{
		$tz = $this->clock->timezoneFor($uid);
		// findDue() uses an inclusive `lte` comparison. Cards are scheduled on
		// local day boundaries, so the cutoff must be the final second of today;
		// passing tomorrow's midnight would immediately requeue every card that
		// became due tomorrow (box-1 correct answers included).
		$boundary = (new \DateTimeImmutable('now', $tz))->setTime(0, 0)->modify('+1 day')->modify('-1 second');
		return $this->states->findDue($uid, $boundary->format('Y-m-d H:i:s'), $courseId, $limit);
	}

	/**
	 * Readiness (§10.9b): 0.5 × card mastery + 0.4 × mean of the last
	 * three exam scores + 0.1 × coverage. The score is intentionally hidden
	 * until both evidence floors are met (≥50 seen cards and ≥1 exam); a
	 * low-information percentage is more misleading than no percentage.
	 */
	public function readiness(string $uid, int $courseId): array
	{
		$byQuestion = [];
		foreach ($this->states->findForUser($uid) as $s) {
			$byQuestion[(int)$s->getQuestionId()] = $s;
		}
		$total = 0;
		$sumBoxes = 0;
		$seen = 0;
		$examPoolIds = array_flip($this->moduleService->examPoolIds($courseId));
		foreach ($this->pools->findByCourse($courseId) as $pool) {
			if (isset($examPoolIds[(int)$pool->getId()])) {
				// Certification items are evidence through exam scores only; they
				// must not permanently depress card coverage/mastery.
				continue;
			}
			foreach ($this->questions->findByPool((int)$pool->getId()) as $q) {
				if ($q->getActive() !== 1) {
					continue;
				}
				$total++;
				$s = $byQuestion[(int)$q->getId()] ?? null;
				if ($s !== null) {
					$seen++;
					$sumBoxes += $s->getBox();
				}
			}
		}
		$mastery = $total > 0 ? $sumBoxes / ($total * LeitnerScheduler::MAX_BOX) : 0.0;
		$coverage = $total > 0 ? $seen / $total : 0.0;

		$examScores = [];
		if ($this->attempts !== null) {
			foreach ($this->attempts->findForUserCourse($uid, $courseId) as $attempt) {
				if ($attempt->getQuizKind() !== 'exam' || $attempt->getScore() === null) {
					continue;
				}
				$examScores[] = max(0.0, min(1.0, $attempt->getScore() / 100.0));
				if (count($examScores) === 3) {
					break;
				}
			}
		}
		$exam = $examScores === [] ? null : array_sum($examScores) / count($examScores);

		$enoughData = $seen >= 50 && $exam !== null;
		$score = null;
		$band = 'insufficient_data';
		if ($enoughData) {
			$score = (int)round((0.5 * $mastery + 0.4 * $exam + 0.1 * $coverage) * 100);
			$band = $score >= 85 ? 'ready' : ($score >= 60 ? 'building' : 'low');
		}
		return [
			'score' => $score,
			'band' => $band,
			'state' => $band,
			'seen' => $seen,
			'total' => $total,
			'components' => [
				'mastery' => round($mastery, 4),
				'coverage' => round($coverage, 4),
				'exam' => $exam === null ? null : round($exam, 4),
			],
		];
	}

	private function engineFor(string $uid): string
	{
		if ($this->prefs === null) {
			return CardScheduler::ENGINE;
		}
		$row = $this->prefs->findForUserKey($uid, 'srs_engine');
		return $row !== null && $row->getValue() === FsrsLiteScheduler::ENGINE_NAME
			? FsrsLiteScheduler::ENGINE_NAME
			: CardScheduler::ENGINE;
	}

}
