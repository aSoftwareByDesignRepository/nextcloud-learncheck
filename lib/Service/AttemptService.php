<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\AttemptEvent;
use OCA\LearnCheck\Db\AttemptEventMapper;
use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\AttemptProjection;
use OCA\LearnCheck\Db\AttemptProjectionMapper;
use OCA\LearnCheck\Db\Attsnap;
use OCA\LearnCheck\Db\AttsnapMapper;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\Review;
use OCA\LearnCheck\Db\ReviewMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Support\AdaptivePractice;
use OCA\LearnCheck\Support\RecallMetadata;
use OCA\LearnCheck\Support\TopicInterleaver;
use OCP\IDBConnection;

/**
 * Attempt lifecycle (§10.3): start → snapshot → respond → submit → review.
 * Append-only responses, idempotent start via request_id, frozen snapshots
 * (edits mid-attempt never leak in), exams online-only (NN-05), free-text
 * fallback routes to review — never a silent auto-fail (NN-04).
 */
class AttemptService
{
	public function __construct(
		private readonly AttemptMapper $attempts,
		private readonly AttemptProjectionMapper $projections,
		private readonly AttemptEventMapper $events,
		private readonly AttsnapMapper $snaps,
		private readonly ResponseMapper $responses,
		private readonly ReviewMapper $reviews,
		private readonly QuestionMapper $questions,
		private readonly PoolMapper $pools,
		private readonly ModuleMapper $modules,
		private readonly ScoringService $scoring,
		private readonly CourseService $courses,
		private readonly ModuleService $moduleService,
		private readonly CardStateService $cardStates,
		private readonly IDBConnection $db,
		private readonly ?\OCA\LearnCheck\Support\TfLabels $tfLabels = null,
	) {
	}

	/** Start (or resume/idempotent-replay) an attempt on a quiz/exam module. */
	/**
	 * Ordered question ids referenced by lesson checkpoint segments (FM-11).
	 * @param array<string,mixed> $payload @return list<int>
	 */
	public static function checkpointQuestionIds(array $payload): array
	{
		$out = [];
		foreach (($payload['segments'] ?? []) as $segment) {
			if (is_array($segment) && ($segment['type'] ?? null) === 'checkpoint') {
				foreach ((array)($segment['question_ids'] ?? []) as $qid) {
					if (is_numeric($qid) && (int)$qid > 0) {
						$out[(int)$qid] = true;
					}
				}
			}
		}
		return array_map('intval', array_keys($out));
	}

	public function start(string $uid, int $moduleId, string $requestId, bool $restart = false): Attempt
	{
		$module = $this->moduleService->requireModule($uid, $moduleId);
		$payload = json_decode((string)$module->getPayloadJson(), true) ?: [];
		// FM-11: a lesson module with checkpoint segments is assessable — its
		// attempt is the checkpoint question set in author order, reusing the
		// whole respond/score/snapshot machinery (AS-09).
		$checkpointIds = $module->getKind() === 'lesson' ? self::checkpointQuestionIds($payload) : [];
		if (!in_array($module->getKind(), ['quiz', 'exam'], true) && $checkpointIds === []) {
			throw new DomainException('bad_module_kind', 'Module is not assessable', 422);
		}
		if (!$this->moduleService->isUnlocked($uid, $module)) {
			throw new DomainException('module_locked', 'Finish the previous module first', 423);
		}
		if ($requestId !== '') {
			$existing = $this->attempts->findByRequestId($uid, $requestId);
			if ($existing !== null) {
				// request_id dedupe wins over restart handling — a retried
				// restart replays to the new attempt it already produced.
				return $existing;
			}
		}
		$open = $this->attempts->findInProgress($uid, $moduleId);
		$abandonAttempt = null;
		if ($open !== null && !$restart) {
			return $open; // concurrent tabs must not double-spawn (edge 31)
		}
		if ($open !== null && $restart) {
			if ($module->getKind() === 'exam') {
				// NN-07: resetting a timed exam would farm the deadline.
				throw new DomainException('restart_not_allowed', 'Exams cannot be restarted', 409);
			}
			// Deadline edge: past the grace deadline the attempt expired on its
			// own — record 'expired' (never 'abandoned') via the existing lazy
			// finalize and do not charge the restart cap. Practice attempts
			// carry no expires_at, so this path is defensive only.
			$openDeadline = $this->graceDeadline($open);
			if ($openDeadline !== null && new \DateTime() > $openDeadline) {
				$this->submit($uid, (int)$open->getId());
			} else {
				// Restart cap: max 3 explicit abandons per module per rolling
				// 24h. Un-capped restart re-samples the pool each time — an
				// oracle for checkpoint pools and unbounded row spam (NN-09).
				$since = (new \DateTime())->modify('-24 hours');
				if ($this->events->countKindForUserModuleSince($uid, $moduleId, 'abandoned', $since) >= 3) {
					throw new DomainException('restart_limit', 'Restart limit reached — try again tomorrow', 429);
				}
				$abandonAttempt = (int)$open->getId();
			}
		}

		if ($checkpointIds !== []) {
			$poolId = null;
			$pool = null;
			$examPools = array_fill_keys($this->moduleService->examPoolIds((int)$module->getCourseId()), true);
			$byId = [];
			foreach ($this->questions->findByIds($checkpointIds) as $q) {
				$byId[(int)$q->getId()] = $q;
			}
			$all = [];
			foreach ($checkpointIds as $qid) {
				$q = $byId[$qid] ?? null;
				// Drift guard: a question deleted/inactivated or moved into an
				// exam pool after authoring never reaches a checkpoint attempt.
				if ($q !== null && $q->getActive() === 1 && !isset($examPools[(int)$q->getPoolId()])) {
					$all[] = $q;
				}
			}
			if ($all === []) {
				throw new DomainException('empty_pool', 'Checkpoint has no active questions', 422);
			}
		} else {
			$poolId = $module->getRefPoolId();
			$pool = $poolId !== null ? $this->pools->findById($poolId) : null;
			if ($pool === null || (int)$pool->getCourseId() !== (int)$module->getCourseId()) {
				throw new ValidationException(['pool_id' => 'module pool invalid']);
			}
			if ($module->getKind() !== 'exam' && in_array($poolId, $this->moduleService->examPoolIds((int)$module->getCourseId()), true)) {
				throw new DomainException('exam_pool_practice_forbidden', 'Questions bound to an exam stay out of practice', 422);
			}
			$all = array_values(array_filter(
				$this->questions->findByPool($poolId),
				fn ($q) => $q->getActive() === 1
			));
			if ($all === []) {
				throw new DomainException('empty_pool', 'Pool has no active questions', 422);
			}
		}
		$requestedCount = isset($payload['question_count']) ? max(1, (int)$payload['question_count']) : null;
		$seed = random_int(1, PHP_INT_MAX);
		$sessionCap = null;
		$sessionCapped = false;
		$course = $this->courses->get((int)$module->getCourseId());
		$recallByPool = $pool !== null ? [(int)$poolId => (int)$pool->getRecallFirst() === 1] : [];
		if ($checkpointIds !== []) {
			// Checkpoint attempts replay the referenced questions verbatim in
			// author order — no sampling, interleaving, caps or adaptive draw.
			$sampled = $all;
			foreach ($all as $q) {
				$qPoolId = (int)$q->getPoolId();
				if (!array_key_exists($qPoolId, $recallByPool)) {
					$qPool = $this->pools->findById($qPoolId);
					$recallByPool[$qPoolId] = $qPool !== null && (int)$qPool->getRecallFirst() === 1;
				}
			}
		} elseif ($module->getKind() === 'exam') {
			$count = min($requestedCount ?? count($all), count($all));
			$sampled = $this->sample($all, $count, $seed);
		} else {
			$interleave = $course !== null && $course->getInterleave() === 1;
			$practiceQuestions = $interleave
				? $this->coursePracticeQuestions((int)$module->getCourseId(), $recallByPool)
				: $all;
			if ($practiceQuestions === []) {
				$practiceQuestions = $all;
			}
			$count = min($requestedCount ?? count($practiceQuestions), count($practiceQuestions));
			$uncappedCount = $count;
			$sessionCap = $pool->getSessionCap();
			if ($interleave) {
				$courseCap = $this->coursePracticeSessionCap((int)$module->getCourseId());
				$sessionCap = $sessionCap !== null && $courseCap !== null
					? min((int)$sessionCap, (int)$courseCap)
					: ($sessionCap !== null ? (int)$sessionCap : $courseCap);
			}
			if ($sessionCap !== null) {
				$count = min($count, (int)$sessionCap);
				$sessionCapped = $uncappedCount > $count;
			}
			$sampled = ($course !== null && $course->getAdaptivePractice() === 1)
				? $this->adaptiveSample($uid, $practiceQuestions, $count, $seed)
				: $this->sample($practiceQuestions, $count, $seed);
			if ($interleave) {
				$sampled = TopicInterleaver::order($sampled);
			}
		}

		$questionIds = array_map(fn ($q) => (int)$q->getId(), $sampled);
		$attempt = new Attempt();
		$attempt->setUserId($uid);
		$attempt->setQuizKind($module->getKind() === 'exam' ? 'exam' : 'practice');
		$attempt->setPoolId($poolId);
		$attempt->setModuleId($moduleId);
		$attempt->setRequestId($requestId !== '' ? $requestId : null);
		$attempt->setSeed((string)$seed);
		$attemptConfig = $payload;
		if ($checkpointIds !== []) {
			$attemptConfig['checkpoint'] = true;
		}
		if ($module->getKind() !== 'exam' && $pool !== null) {
			$attemptConfig['recall_first'] = (int)$pool->getRecallFirst() === 1;
			if ($sessionCap !== null) {
				$attemptConfig['session_cap'] = (int)$sessionCap;
				$attemptConfig['session_capped'] = $sessionCapped;
			}
		}
		$attempt->setConfigJson((string)json_encode($attemptConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		$attempt->setQuestionIds(json_encode($questionIds));
		$attempt->setStartedAt(new \DateTime());
		if ($module->getKind() === 'exam') {
			$minutes = max(1, (int)($payload['duration_minutes'] ?? 60));
			$attempt->setExpiresAt((new \DateTime())->modify("+{$minutes} minutes"));
		}
		$this->db->beginTransaction();
		try {
			if ($abandonAttempt !== null) {
				// Restart lifecycle inside the new-attempt transaction: the
				// projection lock serializes against a concurrent submit, and
				// the CAS is the witness — a race loser skips the abandon
				// event. If the fresh insert then collides on the open
				// (user,module) key, the whole transaction — abandon included —
				// rolls back, so a stolen restart never orphans an abandoned
				// attempt that a parallel restart still owns.
				$this->projections->lockForAttempt($abandonAttempt);
				$closedAt = new \DateTime();
				if ($this->projections->abandonIfOpen($abandonAttempt, $closedAt) === 1) {
					$this->insertAttemptEvent($abandonAttempt, 'abandoned', [
						'reason' => 'restart',
						'abandoned_at' => $closedAt->format('c'),
					], $closedAt);
				}
			}
			$attempt = $this->attempts->insert($attempt);
			$pos = 0;
			foreach ($sampled as $q) {
				$snap = new Attsnap();
				$snap->setAttemptId((int)$attempt->getId());
				$snap->setQuestionId((int)$q->getId());
				$snap->setPosition($pos++);
				$snap->setSnapshotJson(json_encode([
					'type' => $q->getType(),
					'stem' => $q->getStem(),
					'payload' => json_decode($q->getPayload(), true),
					'recall_first' => $module->getKind() !== 'exam' && ($recallByPool[(int)$q->getPoolId()] ?? false),
				], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				$snap->setCreatedAt(new \DateTime());
				$this->snaps->insert($snap);
			}
			$projection = new AttemptProjection();
			$projection->setAttemptId((int)$attempt->getId());
			$projection->setState('in_progress');
			$projection->setOpenUserId($uid);
			$projection->setOpenModuleId($moduleId);
			$this->projections->insert($projection);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			if ($this->isUniqueViolation($e)) {
				// Two concurrent starts can race either the request_id fact key or
				// the projection's open (user,module) key. Return the winner instead
				// of double-spawning; the loser transaction is already rolled back.
				if ($requestId !== '') {
					$existing = $this->attempts->findByRequestId($uid, $requestId);
					if ($existing !== null) {
						return $existing;
					}
				}
				$openAfterRace = $this->attempts->findInProgress($uid, $moduleId);
				if ($openAfterRace !== null) {
					return $openAfterRace;
				}
			}
			throw $e;
		}
		// Hydrate the read model in memory; these setters are never flushed back
		// to lrc_attempt because AttemptMapper::insert whitelists fact columns and
		// update()/delete() fail closed.
		$attempt->setState('in_progress');
		return $attempt;
	}

	/** Record an answer; idempotent per (attempt, question). */
	public function respond(string $uid, int $attemptId, int $questionId, mixed $answer, ?string $clientUuid = null, ?int $confidence = null, ?int $elapsedMs = null, ?array $recall = null): Response
	{
		$attempt = $this->requireOwn($uid, $attemptId);
		if ($attempt->getState() !== 'in_progress' || $attempt->getSubmittedAt() !== null) {
			// NN-08: abandoned is dead, not closed-ish — state is the first
			// discriminator; submitted_at stays the backstop for rows whose
			// projection hydration failed closed to a non-open state.
			throw new DomainException('attempt_closed', 'Attempt already submitted', 409);
		}
		if ($confidence !== null && ($confidence < 0 || $confidence > 2)) {
			throw new ValidationException(['confidence' => '0..2 (low, medium, high)']);
		}
		// Edge 12: in-flight answers land inside the submit grace window
		// (default +120s past expires_at) — server downtime must not eat
		// a learner's last answer.
		$deadline = $this->graceDeadline($attempt);
		if ($deadline !== null && new \DateTime() > $deadline) {
			throw new DomainException('deadline_passed', 'Time is up — submit now', 410);
		}
		$snap = $this->snapFor($attemptId, $questionId);
		$existing = $this->responses->findByAttemptQuestion($attemptId, $questionId);
		if ($existing !== null) {
			return $existing;
		}
		$snapshot = json_decode($snap->getSnapshotJson(), true) ?: [];
		$result = $this->scoring->score((string)$snapshot['type'], (array)$snapshot['payload'], $answer);
		$recallMeta = RecallMetadata::normalize($recall, (string)($snapshot['type'] ?? ''), $attempt->getQuizKind() === 'exam');
		if ($recallMeta !== null && ($recallMeta['mode'] ?? null) === 'self_grade') {
			// Objective attempt answers are auto-scored; subjective three-way
			// grading only exists on the flashcard review endpoint.
			throw new ValidationException(['recall.mode' => 'self_grade is only valid for flashcard reviews']);
		}
		$poolRecallCache = [];
		$requiresRecall = $attempt->getQuizKind() === 'practice'
			&& $this->snapshotRecallFirst($snap, $poolRecallCache)
			&& RecallMetadata::supports((string)($snapshot['type'] ?? ''));
		if ($requiresRecall) {
			if ($recallMeta === null) {
				throw new ValidationException(['recall' => 'recall-first commitment is required before answering']);
			}
			$reveal = $this->recallRevealEvent($attemptId, $questionId);
			if ($reveal === null) {
				throw new ValidationException(['recall' => 'recall-first reveal is required before answering']);
			}
			if (($reveal['mode'] ?? null) !== $recallMeta['mode'] || (bool)($reveal['committed'] ?? false) !== $recallMeta['committed']) {
				throw new ValidationException(['recall' => 'submitted recall metadata does not match the reveal']);
			}
		}

		$response = new Response();
		$response->setAttemptId($attemptId);
		$response->setQuestionId($questionId);
		$response->setUserId($uid);
		$response->setPayload(json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		$response->setCorrect($result['correct'] === null ? null : (int)$result['correct']);
		$response->setNeedsReview($result['needs_review'] ? 1 : 0);
		$response->setAutoScored($result['auto_scored'] ? 1 : 0);
		$response->setClientUuid($clientUuid);
		$response->setConfidence($confidence);
		$response->setRecall($recallMeta === null ? null : json_encode($recallMeta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		$response->setElapsedMs($elapsedMs !== null ? max(0, min(3600000, $elapsedMs)) : null);
		$response->setRespondedAt(new \DateTime());
		$response->setCreatedAt(new \DateTime());
		$this->db->beginTransaction();
		try {
			// Serialize the answer against submit on the projection row. A response
			// that wins the lock is included in the score; one that loses after a
			// completed submit receives the same attempt_closed contract as before.
			$this->projections->lockForAttempt($attemptId);
			$projection = $this->projections->findByAttemptId($attemptId);
			if (($projection?->getState() ?? $attempt->getState()) !== 'in_progress'
				|| ($projection?->getSubmittedAt() ?? $attempt->getSubmittedAt()) !== null) {
				throw new DomainException('attempt_closed', 'Attempt already submitted', 409);
			}
			$response = $this->responses->insert($response);
			if ($result['needs_review']) {
				$review = new Review();
				$review->setResponseId((int)$response->getId());
				$this->reviews->insert($review);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			if ($this->isUniqueViolation($e)) {
				// Concurrent double-answer lost the race on
				// lrc_response_uq — return the winner's row.
				$existing = $this->responses->findByAttemptQuestion($attemptId, $questionId);
				if ($existing !== null) {
					return $existing;
				}
			}
			throw $e;
		}
		// Practice quizzes feed Leitner; exams never do (§10.4).
		if ($attempt->getQuizKind() === 'practice' && $result['correct'] !== null) {
			$this->cardStates->applyResult($uid, $questionId, (bool)$result['correct']);
		}
		return $response;
	}

	/** Submit: append the terminal event and project current score/pass state. */
	public function submit(string $uid, int $attemptId): Attempt
	{
		$attempt = $this->requireOwn($uid, $attemptId);
		if ($attempt->getSubmittedAt() !== null) {
			return $attempt;
		}

		$alreadySubmitted = false;
		$raceLost = false;
		$state = 'submitted';
		$percent = 0.0;
		$passed = 0;
		$submittedAt = new \DateTime();
		$this->db->beginTransaction();
		try {
			$this->projections->lockForAttempt($attemptId);
			$projection = $this->projections->findByAttemptId($attemptId);
			if ($projection === null) {
				throw new \RuntimeException('attempt projection missing for attempt ' . $attemptId);
			}
			if ($projection->getSubmittedAt() !== null) {
				$alreadySubmitted = true;
			} else {
				// Calculate after taking the lifecycle lock: every response that won
				// respond()'s lock before this transaction is part of the score.
				$total = count($this->snaps->findByAttempt($attemptId));
				$correct = 0;
				foreach ($this->responses->findByAttempt($attemptId) as $r) {
					if ($r->getCorrect() === 1) {
						$correct++;
					}
				}
				$percent = $total > 0 ? round($correct * 100 / $total, 1) : 0.0;
				$config = json_decode((string)$attempt->getConfigJson(), true) ?: [];
				$pass = (float)($config['pass_percent'] ?? 0);
				$passed = $percent >= $pass ? 1 : 0;
				// Edge 12: submits land inside the grace window; past it the
				// attempt is timed out — score stays visible, but it cannot pass.
				$deadline = $this->graceDeadline($attempt);
				if ($deadline !== null && new \DateTime() > $deadline) {
					$state = 'expired';
					$passed = 0;
				}
				$written = $this->projections->finalizeIfOpen($attemptId, $state, $percent, $passed, $submittedAt);
				if ($written !== 1) {
					$raceLost = true;
				} else {
					$this->insertAttemptEvent($attemptId, $state, [
						'score' => $percent,
						'passed' => $passed,
						'submitted_at' => $submittedAt->format('c'),
					], $submittedAt);
				}
			}
			if ($raceLost) {
				$this->db->rollBack();
			} else {
				$this->db->commit();
			}
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		if ($alreadySubmitted || $raceLost) {
			$fresh = $this->attempts->findById($attemptId);
			if ($fresh !== null && $fresh->getSubmittedAt() !== null) {
				return $fresh;
			}
			if ($raceLost) {
				throw new \RuntimeException('attempt projection compare-and-set failed for attempt ' . $attemptId);
			}
		}

		$attempt->setState($state);
		$attempt->setScore($percent);
		$attempt->setPassed($passed);
		$attempt->setSubmittedAt($submittedAt);
		if ($passed === 1 && $attempt->getModuleId() !== null) {
			$this->moduleService->markDone($uid, (int)$attempt->getModuleId());
		}
		return $attempt;
	}

	/** Author resolves a free-text review; idempotent and race-safe. */
	public function resolveReview(string $uid, int $reviewId, bool $correct): Review
	{
		$review = $this->reviews->findById($reviewId);
		if ($review === null) {
			throw new NotFoundException();
		}
		$response = $this->responses->findById((int)$review->getResponseId());
		$attempt = $response !== null ? $this->attempts->findById((int)$response->getAttemptId()) : null;
		if ($response === null || $attempt === null) {
			throw new NotFoundException();
		}
		$pool = $this->pools->findById((int)$attempt->getPoolId());
		$this->courses->requireEditable($uid, (int)$pool->getCourseId());
		if ($review->getVerdict() !== null && $review->getVerdict() !== '') {
			return $review;
		}

		$verdict = $correct ? 'accepted' : 'rejected';
		$resolvedAt = new \DateTime();
		$claimed = false;
		$this->db->beginTransaction();
		try {
			$claimed = $this->reviews->resolveIfPending($reviewId, $verdict, $uid, $resolvedAt) === 1;
			if ($claimed) {
				// The projection lock serializes concurrent verdict rescoring for
				// one attempt. lrc_response itself is never touched after insert.
				$this->projections->lockForAttempt((int)$attempt->getId());
				$this->rescoreLocked($attempt);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		if (!$claimed) {
			$fresh = $this->reviews->findById($reviewId);
			return $fresh ?? $review;
		}
		$review->setVerdict($verdict);
		$review->setReviewerUid($uid);
		$review->setResolvedAt($resolvedAt);
		if ($attempt->getQuizKind() === 'practice') {
			$this->cardStates->applyResult($attempt->getUserId(), (int)$response->getQuestionId(), $correct);
		}
		return $review;
	}

	/** Learner-facing attempt fetch (uniform-404 ownership). */
	public function requireVisibleAttempt(string $uid, int $attemptId): Attempt
	{
		return $this->requireOwn($uid, $attemptId);
	}

	/**
	 * Release the learner-safe answer surface for one recall-first snapshot.
	 * The first POST appends an immutable recall_revealed attempt fact; replay
	 * returns the same surface without a second fact. respond() requires that
	 * fact, so recall-first cannot be satisfied by forging metadata in the final
	 * answer request.
	 *
	 * @param array<string,mixed>|null $recall
	 * @return array{question_id:int,type:string,payload:array<string,mixed>}
	 */
	public function revealRecall(string $uid, int $attemptId, int $questionId, ?array $recall): array
	{
		$attempt = $this->requireOwn($uid, $attemptId);
		if ($attempt->getSubmittedAt() !== null) {
			throw new DomainException('attempt_closed', 'Attempt already submitted', 409);
		}
		if ($attempt->getQuizKind() === 'exam') {
			throw new ValidationException(['recall' => 'recall-first is practice-only']);
		}
		$snap = $this->snapFor($attemptId, $questionId);
		$snapshot = json_decode($snap->getSnapshotJson(), true) ?: [];
		$type = (string)($snapshot['type'] ?? '');
		$poolRecallCache = [];
		if (!$this->snapshotRecallFirst($snap, $poolRecallCache) || !RecallMetadata::supports($type)) {
			throw new DomainException('recall_not_applicable', 'Recall-first does not apply to this question', 422);
		}
		$meta = RecallMetadata::normalize($recall, $type, false);
		if ($meta === null) {
			throw new ValidationException(['recall' => 'recall commitment or explicit reveal is required']);
		}
		if (($meta['mode'] ?? null) === 'self_grade') {
			throw new ValidationException(['recall.mode' => 'self_grade is only valid for flashcard reviews']);
		}
		// The reveal is an audit fact, not mutable session state. respond() must
		// be able to prove that this explicit action happened; repeating the POST
		// is a replay and does not append a second fact.
		$existingReveal = $this->recallRevealEvent($attemptId, $questionId);
		if ($existingReveal !== null) {
			if (($existingReveal['mode'] ?? null) !== $meta['mode'] || (bool)($existingReveal['committed'] ?? false) !== $meta['committed']) {
				throw new ValidationException(['recall' => 'recall reveal already recorded with different metadata']);
			}
		} else {
			$this->insertAttemptEvent($attemptId, 'recall_revealed', [
				'question_id' => $questionId,
				'mode' => $meta['mode'],
				'committed' => $meta['committed'],
				'options_revealed' => true,
			], new \DateTime());
		}
		$payload = $this->scoring->learnerPayload(
			$type,
			(array)($snapshot['payload'] ?? []),
			(string)$attempt->getSeed() . ':' . (string)$questionId
		);
		return [
			'question_id' => $questionId,
			'type' => $type,
			'payload' => $payload,
		];
	}

	/** Ordered snapshot list with learner-safe payloads (no answers). */
	public function snapshots(Attempt $attempt): array
	{
		$out = [];
		$isPractice = $attempt->getQuizKind() === 'practice';
		$poolRecallCache = [];
		// FM-03 resume position (test-v2 slice): any recorded response row —
		// including a pending-review free-text answer — marks the question as
		// answered. One query per attempt load, no N+1.
		$answered = [];
		foreach ($this->responses->findByAttempt((int)$attempt->getId()) as $response) {
			$answered[(int)$response->getQuestionId()] = true;
		}
		foreach ($this->snaps->findByAttempt((int)$attempt->getId()) as $snap) {
			$data = json_decode($snap->getSnapshotJson(), true) ?: [];
			$type = (string)($data['type'] ?? '');
			$payload = $this->scoring->learnerPayload(
				$type,
				(array)($data['payload'] ?? []),
				(string)$attempt->getSeed() . ':' . (string)$snap->getQuestionId()
			);
			$recallFirst = $isPractice && $this->snapshotRecallFirst($snap, $poolRecallCache) && RecallMetadata::supports($type);
			if ($recallFirst) {
				$payload = $this->scoring->recallHiddenPayload($type, $payload);
			}
			$out[] = [
				'question_id' => $snap->getQuestionId(),
				'position' => $snap->getPosition(),
				'type' => $data['type'] ?? null,
				'stem' => $data['stem'] ?? null,
				'payload' => $payload,
				'recall_first' => $recallFirst,
				'answered' => isset($answered[(int)$snap->getQuestionId()]),
				'tf_labels' => $this->tfLabels?->forPayload($type, (array)($data['payload'] ?? [])),
			];
		}
		return $out;
	}

	private function snapshotRecallFirst(Attsnap $snap, array &$poolRecallCache): bool
	{
		$snapshotData = json_decode($snap->getSnapshotJson(), true) ?: [];
		if (array_key_exists('recall_first', $snapshotData)) {
			return $snapshotData['recall_first'] === true;
		}
		$question = $this->questions->findById((int)$snap->getQuestionId());
		if ($question === null) {
			return false;
		}
		$poolId = (int)$question->getPoolId();
		if (!array_key_exists($poolId, $poolRecallCache)) {
			$pool = $this->pools->findById($poolId);
			$poolRecallCache[$poolId] = $pool !== null && (int)$pool->getRecallFirst() === 1;
		}
		return $poolRecallCache[$poolId];
	}

	/** True only for a practice attempt whose pool opted into recall-first. */
	public function recallFirstFor(Attempt $attempt): bool
	{
		if ($attempt->getQuizKind() !== 'practice' || $attempt->getPoolId() === null) {
			return false;
		}
		$config = json_decode((string)$attempt->getConfigJson(), true) ?: [];
		if (array_key_exists('recall_first', $config)) {
			return $config['recall_first'] === true;
		}
		$pool = $this->pools->findById((int)$attempt->getPoolId());
		return $pool !== null && (int)$pool->getRecallFirst() === 1;
	}

	/** Recall-first eligibility for a question reached outside an attempt (cards). */
	public function recallFirstForQuestion(object $question): bool
	{
		$pool = $this->pools->findById((int)$question->getPoolId());
		return $pool !== null
			&& (int)$pool->getRecallFirst() === 1
			&& RecallMetadata::supports((string)$question->getType());
	}

	/**
	 * Post-submit review snapshots: correct answers and explanations are only
	 * unlocked here, after the immutable submission boundary. In-progress
	 * attempts must never use this method.
	 * @return list<array<string,mixed>>
	 */
	public function reviewSnapshots(Attempt $attempt): array
	{
		// FM-03/NN-10: submitted_at is also the abandon close stamp, so it is
		// not by itself the submission boundary. Only submitted/expired
		// attempts may expose post-submit review data; an abandoned attempt is
		// terminal and unscored.
		if ($attempt->getSubmittedAt() === null || !in_array($attempt->getState(), ['submitted', 'expired'], true)) {
			throw new DomainException('attempt_open', 'Review is available after submission', 409);
		}
		$out = [];
		foreach ($this->snaps->findByAttempt((int)$attempt->getId()) as $snap) {
			$data = json_decode($snap->getSnapshotJson(), true) ?: [];
			$type = (string)($data['type'] ?? '');
			$payload = (array)($data['payload'] ?? []);
			$question = $this->questions->findById((int)$snap->getQuestionId());
			$out[] = [
				'question_id' => $snap->getQuestionId(),
				'position' => $snap->getPosition(),
				'type' => $type,
				'stem' => $data['stem'] ?? null,
				'payload' => $payload,
				'correct_answer' => $this->scoring->correctAnswer($type, $payload),
				'explanation' => $question?->getExplanation(),
				'tf_labels' => $this->tfLabels?->forPayload($type, $payload),
				'response' => null,
			];
		}
		foreach ($this->responses->findByAttempt((int)$attempt->getId()) as $response) {
			foreach ($out as &$row) {
				if ((int)$row['question_id'] === (int)$response->getQuestionId()) {
					$row['response'] = [
						'id' => (int)$response->getId(),
						'payload' => json_decode($response->getPayload(), true),
						// First-run usability FM-02/FM-03 (additive): drives the
						// partial ("Not quite") vs incorrect ("Incorrect")
						// badge on the result screen — server-owned verdict.
						'partial' => $this->scoring->isPartial((string)($row['type'] ?? ''), (array)($row['payload'] ?? []), json_decode($response->getPayload(), true)),
						'correct' => $response->getCorrect(),
						'needs_review' => $response->getNeedsReview() === 1,
						'confidence' => $response->getConfidence(),
						'recall' => $response->getRecall() !== null ? json_decode((string)$response->getRecall(), true) : null,
						'elapsed_ms' => $response->getElapsedMs(),
					];
				}
			}
			unset($row);
		}
		return $out;
	}

	/**
	 * Exam deadline + submit grace (edge 12): `submit_grace_seconds` in the
	 * module config overrides the 120s default; null when no timer exists.
	 */
	private function graceDeadline(Attempt $attempt): ?\DateTime
	{
		$expires = $attempt->getExpiresAt();
		if ($expires === null) {
			return null;
		}
		$config = json_decode((string)$attempt->getConfigJson(), true) ?: [];
		$grace = isset($config['submit_grace_seconds']) ? max(0, (int)$config['submit_grace_seconds']) : 120;
		return (clone $expires)->modify("+{$grace} seconds");
	}

	private function isUniqueViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof \Throwable && $this->isUniqueViolation($previous);
	}

	/**
	 * Reproject a submitted attempt after a review verdict. Caller must hold the
	 * projection row lock inside a transaction. Expired stays terminal-failed.
	 */
	private function rescoreLocked(Attempt $attempt): void
	{
		$attemptId = (int)$attempt->getId();
		$projection = $this->projections->findByAttemptId($attemptId);
		if ($projection === null) {
			throw new \RuntimeException('attempt projection missing for attempt ' . $attemptId);
		}
		if ($projection->getSubmittedAt() === null) {
			return; // submit calculates effective correctness when the attempt closes
		}
		// NN-10: abandoned carries the abandon close stamp in submitted_at,
		// but it is terminal and unscored. A review verdict must never give it
		// a score/pass that a later submit would pay out as XP.
		if (!in_array($projection->getState(), ['submitted', 'expired'], true)) {
			return;
		}
		$total = count($this->snaps->findByAttempt($attemptId));
		$correct = $this->responses->countCorrectByAttempt($attemptId);
		$percent = $total > 0 ? round($correct * 100 / $total, 1) : 0.0;
		$config = json_decode((string)$attempt->getConfigJson(), true) ?: [];
		$passed = $projection->getState() !== 'expired' && $percent >= (float)($config['pass_percent'] ?? 0) ? 1 : 0;
		$this->projections->applyRescore($attemptId, $percent, $passed);
		$this->insertAttemptEvent($attemptId, 'rescored', [
			'score' => $percent,
			'passed' => $passed,
		], new \DateTime());
	}

	/** First recorded recall reveal fact for one snapshot question, if any. */
	private function recallRevealEvent(int $attemptId, int $questionId): ?array
	{
		foreach ($this->events->findByAttempt($attemptId) as $event) {
			if ($event->getKind() !== 'recall_revealed') {
				continue;
			}
			$payload = json_decode((string)$event->getPayloadJson(), true);
			if (is_array($payload) && (int)($payload['question_id'] ?? 0) === $questionId) {
				return $payload;
			}
		}
		return null;
	}

	private function insertAttemptEvent(int $attemptId, string $kind, array $payload, \DateTime $createdAt): void
	{
		$event = new AttemptEvent();
		$event->setAttemptId($attemptId);
		$event->setKind($kind);
		$event->setPayloadJson(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		$event->setCreatedAt($createdAt);
		$this->events->insert($event);
	}

	private function requireOwn(string $uid, int $attemptId): Attempt
	{
		$attempt = $this->attempts->findById($attemptId);
		if ($attempt === null || $attempt->getUserId() !== $uid) {
			throw new NotFoundException();
		}
		return $attempt;
	}

	private function snapFor(int $attemptId, int $questionId): Attsnap
	{
		foreach ($this->snaps->findByAttempt($attemptId) as $snap) {
			if ((int)$snap->getQuestionId() === $questionId) {
				return $snap;
			}
		}
		throw new ValidationException(['question_id' => 'not part of this attempt']);
	}


	/**
	 * Adaptive practice sampling: unseen and low-mastery cards receive higher
	 * weight without becoming deterministic. The deterministic hash input keeps
	 * attempt replay/audit behavior stable while avoiding learner-visible
	 * ordering artifacts.
	 * @param list<\OCA\LearnCheck\Db\Question> $pool
	 * @return list<\OCA\LearnCheck\Db\Question>
	 */
	private function adaptiveSample(string $uid, array $pool, int $count, int $seed): array
	{
		$questionIds = array_map(fn ($q) => (int)$q->getId(), $pool);
		$difficultyStats = $this->responses->correctnessStatsForQuestions($questionIds);
		$weighted = [];
		$maxWeight = 0.0;
		foreach ($pool as $q) {
			$qid = (int)$q->getId();
			$state = $this->cardStates->findForUserQuestion($uid, $qid);
			$stats = $difficultyStats[$qid] ?? ['n' => 0, 'correct_n' => 0];
			$weight = AdaptivePractice::weight($state?->getBox(), (int)$stats['n'], (int)$stats['correct_n']);
			$maxWeight = max($maxWeight, $weight);
			$u = (hexdec(substr(hash('sha256', 'lrc-weight:' . $seed . ':' . $qid), 0, 12)) + 1) / 0x1000000000000;
			$weighted[] = ['key' => $weight > 0.0 ? pow($u, 1.0 / $weight) : 0.0, 'q' => $q];
		}
		if ($maxWeight < 0.000001) {
			return $this->sample($pool, $count, $seed);
		}
		usort($weighted, fn ($a, $b) => $b['key'] <=> $a['key']);
		return array_map(fn ($x) => $x['q'], array_slice($weighted, 0, $count));
	}

	private function coursePracticeSessionCap(int $courseId): ?int
	{
		$examPoolIds = array_flip($this->moduleService->examPoolIds($courseId));
		$cap = null;
		foreach ($this->pools->findByCourse($courseId) as $pool) {
			if (isset($examPoolIds[(int)$pool->getId()]) || $pool->getSessionCap() === null || (int)$pool->getSessionCap() <= 0) {
				continue;
			}
			$cap = $cap === null ? (int)$pool->getSessionCap() : min($cap, (int)$pool->getSessionCap());
		}
		return $cap;
	}

	private function coursePracticeQuestions(int $courseId, ?array &$recallByPool = null): array
	{
		$examPoolIds = array_flip($this->moduleService->examPoolIds($courseId));
		$out = [];
		$seen = [];
		foreach ($this->pools->findByCourse($courseId) as $pool) {
			if (isset($examPoolIds[(int)$pool->getId()])) {
				continue;
			}
			if ($recallByPool !== null) {
				$recallByPool[(int)$pool->getId()] = (int)$pool->getRecallFirst() === 1;
			}
			foreach ($this->questions->findByPool((int)$pool->getId()) as $question) {
				$qid = (int)$question->getId();
				if ($question->getActive() !== 1 || isset($seen[$qid])) {
					continue;
				}
				$seen[$qid] = true;
				$out[] = $question;
			}
		}
		return $out;
	}

	/**
	 * Deterministic seeded sample: Fisher-Yates with a splitmix64 PRNG so
	 * the same seed reproduces the same order for audit replay.
	 * @param list<\OCA\LearnCheck\Db\Question> $pool
	 * @return list<\OCA\LearnCheck\Db\Question>
	 */
	private function sample(array $pool, int $count, int $seed): array
	{
		$items = array_values($pool);
		for ($i = count($items) - 1; $i > 0; $i--) {
			$j = $this->hashIndex($seed, $i, $i + 1);
			[$items[$i], $items[$j]] = [$items[$j], $items[$i]];
		}
		return array_slice($items, 0, $count);
	}

	/**
	 * Deterministic Fisher-Yates shuffle (same splitmix64 PRNG as sample())
	 * for learner-facing ordering items — stable across reloads, never
	 * leaks the stored correct sequence.
	 * @param list<mixed> $items
	 * @return list<mixed>
	 */
	private function shuffledCopy(array $items, int $seed): array
	{
		$items = array_values($items);
		for ($i = count($items) - 1; $i > 0; $i--) {
			$j = $this->hashIndex($seed + 7919, $i, $i + 1);
			[$items[$i], $items[$j]] = [$items[$j], $items[$i]];
		}
		return $items;
	}

	/**
	 * Deterministic hash-based index in [0, $bound): same (seed, step)
	 * always yields the same index — no int64 overflow pitfalls (PHP
	 * promotes overflowing additions to float, which silently broke the
	 * old splitmix64 arithmetic for seeds near PHP_INT_MAX).
	 */
	private function hashIndex(int $seed, int $step, int $bound): int
	{
		$hex = substr(hash('sha256', "lrc:{$seed}:{$step}"), 0, 15);
		return (int)(hexdec($hex) % $bound);
	}
}
