<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\AttemptMapper;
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
	) {
	}

	/** Start (or resume/idempotent-replay) an attempt on a quiz/exam module. */
	public function start(string $uid, int $moduleId, string $requestId): Attempt
	{
		$module = $this->moduleService->requireModule($uid, $moduleId);
		if (!in_array($module->getKind(), ['quiz', 'exam'], true)) {
			throw new DomainException('bad_module_kind', 'Module is not assessable', 422);
		}
		if (!$this->moduleService->isUnlocked($uid, $module)) {
			throw new DomainException('module_locked', 'Finish the previous module first', 423);
		}
		if ($requestId !== '') {
			$existing = $this->attempts->findByRequestId($uid, $requestId);
			if ($existing !== null) {
				return $existing;
			}
		}
		$open = $this->attempts->findInProgress($uid, $moduleId);
		if ($open !== null) {
			return $open; // concurrent tabs must not double-spawn (edge 31)
		}

		$poolId = $module->getRefPoolId();
		$pool = $poolId !== null ? $this->pools->findById($poolId) : null;
		if ($pool === null || (int)$pool->getCourseId() !== (int)$module->getCourseId()) {
			throw new ValidationException(['pool_id' => 'module pool invalid']);
		}
		$payload = json_decode((string)$module->getPayloadJson(), true) ?: [];
		$all = array_values(array_filter(
			$this->questions->findByPool($poolId),
			fn ($q) => $q->getActive() === 1
		));
		if ($all === []) {
			throw new DomainException('empty_pool', 'Pool has no active questions', 422);
		}
		$count = isset($payload['question_count']) ? (int)$payload['question_count'] : count($all);
		$count = max(1, min($count, count($all)));
		if ($module->getKind() !== 'exam' && $pool->getSessionCap() !== null) {
			$count = min($count, (int)$pool->getSessionCap());
		}
		$seed = random_int(1, PHP_INT_MAX);
		$course = $this->courses->get((int)$module->getCourseId());
		$sampled = ($module->getKind() !== 'exam' && $course !== null && $course->getAdaptivePractice() === 1)
			? $this->adaptiveSample($uid, $all, $count, $seed)
			: $this->sample($all, $count, $seed);
		if ($module->getKind() !== 'exam' && $course !== null && $course->getInterleave() === 1) {
			$sampled = $this->interleaveDue($uid, (int)$module->getCourseId(), (int)$poolId, $sampled, $count, $seed);
		}

		$attempt = new Attempt();
		$attempt->setUserId($uid);
		$attempt->setQuizKind($module->getKind() === 'exam' ? 'exam' : 'practice');
		$attempt->setPoolId($poolId);
		$attempt->setModuleId($moduleId);
		$attempt->setRequestId($requestId !== '' ? $requestId : null);
		$attempt->setSeed((string)$seed);
		$attempt->setState('in_progress');
		$attempt->setConfigJson((string)$module->getPayloadJson());
		$attempt->setStartedAt(new \DateTime());
		if ($module->getKind() === 'exam') {
			$minutes = max(1, (int)($payload['duration_minutes'] ?? 60));
			$attempt->setExpiresAt((new \DateTime())->modify("+{$minutes} minutes"));
		}
		$this->db->beginTransaction();
		try {
			$attempt = $this->attempts->insert($attempt);
			$questionIds = [];
			$pos = 0;
			foreach ($sampled as $q) {
				$questionIds[] = (int)$q->getId();
				$snap = new Attsnap();
				$snap->setAttemptId((int)$attempt->getId());
				$snap->setQuestionId((int)$q->getId());
				$snap->setPosition($pos++);
				$snap->setSnapshotJson(json_encode([
					'type' => $q->getType(),
					'stem' => $q->getStem(),
					'payload' => json_decode($q->getPayload(), true),
				], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				$snap->setCreatedAt(new \DateTime());
				$this->snaps->insert($snap);
			}
			$attempt->setQuestionIds(json_encode($questionIds));
			$attempt = $this->attempts->update($attempt);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		return $attempt;
	}

	/** Record an answer; idempotent per (attempt, question). */
	public function respond(string $uid, int $attemptId, int $questionId, mixed $answer, ?string $clientUuid = null, ?int $confidence = null, ?int $elapsedMs = null): Response
	{
		$attempt = $this->requireOwn($uid, $attemptId);
		if ($attempt->getSubmittedAt() !== null) {
			throw new DomainException('attempt_closed', 'Attempt already submitted', 409);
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
		$response->setElapsedMs($elapsedMs !== null ? max(0, min(3600000, $elapsedMs)) : null);
		$response->setRespondedAt(new \DateTime());
		$response->setCreatedAt(new \DateTime());
		$this->db->beginTransaction();
		try {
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

	/** Submit: finalize score + pass/fail against the module config. */
	public function submit(string $uid, int $attemptId): Attempt
	{
		$attempt = $this->requireOwn($uid, $attemptId);
		if ($attempt->getSubmittedAt() !== null) {
			return $attempt;
		}
		$responses = $this->responses->findByAttempt($attemptId);
		$total = count($this->snaps->findByAttempt($attemptId));
		$correct = 0;
		foreach ($responses as $r) {
			if ($r->getCorrect() === 1) {
				$correct++;
			}
		}
		$percent = $total > 0 ? round($correct * 100 / $total, 1) : 0.0;
		$attempt->setScore($percent);
		$config = json_decode((string)$attempt->getConfigJson(), true) ?: [];
		$pass = (float)($config['pass_percent'] ?? 0);
		$attempt->setPassed($percent >= $pass ? 1 : 0);
		// Edge 12: submits land inside the grace window; past it the
		// attempt is timed out — score stays visible, but it cannot pass.
		$deadline = $this->graceDeadline($attempt);
		if ($deadline !== null && new \DateTime() > $deadline) {
			$attempt->setState('expired');
			$attempt->setPassed(0);
		} else {
			$attempt->setState('submitted');
		}
		$attempt->setSubmittedAt(new \DateTime());
		$attempt = $this->attempts->update($attempt);
		if ($attempt->getPassed() === 1 && $attempt->getModuleId() !== null) {
			$this->moduleService->markDone($uid, (int)$attempt->getModuleId());
		}
		return $attempt;
	}

	/** Author resolves a free-text review; idempotent. */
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
		if ($review->getVerdict() === null || $review->getVerdict() === '') {
			$review->setVerdict($correct ? 'accepted' : 'rejected');
			$review->setReviewerUid($uid);
			$review->setResolvedAt(new \DateTime());
			$review = $this->reviews->update($review);
			$response->setCorrect($correct ? 1 : 0);
			$response->setNeedsReview(0);
			$this->responses->update($response);
			$this->rescore((int)$attempt->getId());
			if ($attempt->getQuizKind() === 'practice') {
				$this->cardStates->applyResult($attempt->getUserId(), (int)$response->getQuestionId(), $correct);
			}
		}
		return $review;
	}

	/** Learner-facing attempt fetch (uniform-404 ownership). */
	public function requireVisibleAttempt(string $uid, int $attemptId): Attempt
	{
		return $this->requireOwn($uid, $attemptId);
	}

	/** Ordered snapshot list with learner-safe payloads (no answers). */
	public function snapshots(Attempt $attempt): array
	{
		$out = [];
		foreach ($this->snaps->findByAttempt((int)$attempt->getId()) as $snap) {
			$data = json_decode($snap->getSnapshotJson(), true) ?: [];
			$type = (string)($data['type'] ?? '');
			$payload = $this->scoring->learnerPayload(
				$type,
				(array)($data['payload'] ?? []),
				(string)$attempt->getSeed() . ':' . (string)$snap->getQuestionId()
			);
			$out[] = [
				'question_id' => $snap->getQuestionId(),
				'position' => $snap->getPosition(),
				'type' => $data['type'] ?? null,
				'stem' => $data['stem'] ?? null,
				'payload' => $payload,
			];
		}
		return $out;
	}

	/**
	 * Post-submit review snapshots: correct answers and explanations are only
	 * unlocked here, after the immutable submission boundary. In-progress
	 * attempts must never use this method.
	 * @return list<array<string,mixed>>
	 */
	public function reviewSnapshots(Attempt $attempt): array
	{
		if ($attempt->getSubmittedAt() === null) {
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
				'response' => null,
			];
		}
		foreach ($this->responses->findByAttempt((int)$attempt->getId()) as $response) {
			foreach ($out as &$row) {
				if ((int)$row['question_id'] === (int)$response->getQuestionId()) {
					$row['response'] = [
						'payload' => json_decode($response->getPayload(), true),
						'correct' => $response->getCorrect(),
						'needs_review' => $response->getNeedsReview() === 1,
						'confidence' => $response->getConfidence(),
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

	private function rescore(int $attemptId): void
	{
		$attempt = $this->attempts->findById($attemptId);
		if ($attempt === null || $attempt->getSubmittedAt() === null) {
			return;
		}
		$total = count($this->snaps->findByAttempt($attemptId));
		$correct = $this->responses->countCorrectByAttempt($attemptId);
		$percent = $total > 0 ? round($correct * 100 / $total, 1) : 0.0;
		$attempt->setScore($percent);
		$config = json_decode((string)$attempt->getConfigJson(), true) ?: [];
		// An expired attempt stays failed even when a late review verdict
		// would push it over the pass mark — timeouts are terminal.
		$attempt->setPassed(
			$attempt->getState() !== 'expired' && $percent >= (float)($config['pass_percent'] ?? 0) ? 1 : 0
		);
		$this->attempts->update($attempt);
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
		$weighted = [];
		foreach ($pool as $q) {
			$state = $this->cardStates->findForUserQuestion($uid, (int)$q->getId());
			$box = $state?->getBox() ?? 0;
			$difficulty = $state?->getDifficulty() ?? 5.0;
			$weight = 1.0 + max(0, LeitnerScheduler::MAX_BOX - $box) * 1.35 + max(0.0, $difficulty - 5.0) * 0.2;
			$u = (hexdec(substr(hash('sha256', 'lrc-weight:' . $seed . ':' . $q->getId()), 0, 12)) + 1) / 0x1000000000000;
			$weighted[] = ['key' => pow($u, 1.0 / $weight), 'q' => $q];
		}
		usort($weighted, fn ($a, $b) => $b['key'] <=> $a['key']);
		return array_map(fn ($x) => $x['q'], array_slice($weighted, 0, $count));
	}

	/**
	 * Interleaving: replace up to one quarter of a practice sample with due
	 * cards from other pools in the same course. Exam composition remains
	 * strictly pool-bound; practice gets spaced cross-topic retrieval.
	 * @param list<\OCA\LearnCheck\Db\Question> $sampled
	 * @return list<\OCA\LearnCheck\Db\Question>
	 */
	private function interleaveDue(string $uid, int $courseId, int $poolId, array $sampled, int $count, int $seed): array
	{
		$replacementCount = min(count($sampled) - 1, intdiv(count($sampled), 4));
		if ($replacementCount < 1) {
			return $sampled;
		}
		$candidates = [];
		foreach ($this->pools->findByCourse($courseId) as $otherPool) {
			if ((int)$otherPool->getId() === $poolId) {
				continue;
			}
			foreach ($this->questions->findByPool((int)$otherPool->getId()) as $q) {
				if ($q->getActive() !== 1) {
					continue;
				}
				$state = $this->cardStates->findForUserQuestion($uid, (int)$q->getId());
				if ($state !== null && $state->getDueAt() !== null && $state->getDueAt() <= new \DateTime()) {
					$candidates[] = $q;
				}
			}
		}
		if ($candidates === []) {
			return $sampled;
		}
		$extras = $this->sample($candidates, $replacementCount, $seed + 104729);
		return array_merge(array_slice($sampled, 0, max(1, $count - count($extras))), $extras);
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
