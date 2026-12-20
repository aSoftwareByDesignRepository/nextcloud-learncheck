<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CompletionService;
use OCA\LearnCheck\Service\FlashcardReviewService;
use OCA\LearnCheck\Service\GamificationService;
use OCA\LearnCheck\Service\MisconceptionFeedbackService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ObligationService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\ScoringService;
use OCA\LearnCheck\Support\RecallMetadata;
use OCA\LearnCheck\Support\TopicInterleaver;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Learner surface: attempts, card queue, readiness, completion, ack.
 */
class LearnApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly AttemptService $attempts,
		private readonly CardStateService $cards,
		private readonly CompletionService $completions,
		private readonly GamificationService $gamification,
		private readonly ModuleService $modules,
		private readonly CourseService $courses,
		private readonly ObligationService $obligations,
		private readonly QuestionService $questions,
		private readonly ScoringService $scoring,
		private readonly PreferenceService $preferences,
		private readonly MisconceptionFeedbackService $misconceptionFeedback,
		private readonly AssignmentMapper $assignmentMapper,
		private readonly FlashcardReviewService $flashcardReviews,
		private readonly ?\OCA\LearnCheck\Support\TfLabels $tfLabels = null,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function startAttempt(int $moduleId): JSONResponse
	{
		// FM-08: preview mode never mutates — a write flagged as preview is a
		// client bug, refused loudly rather than silently recorded.
		if ($this->boolParam('preview')) {
			throw new \OCA\LearnCheck\Exception\DomainException('preview_readonly', 'Preview is read-only', 403);
		}
		$a = $this->attempts->start($this->uid(), $moduleId, $this->strParam('request_id'), $this->boolParam('restart'));
		return $this->json(['attempt' => $this->attemptOut($a)], 201);
	}

	#[NoAdminRequired]
	public function getAttempt(int $attemptId): JSONResponse
	{
		$a = $this->attempts->requireVisibleAttempt($this->uid(), $attemptId);
		return $this->json(['attempt' => $this->attemptOut($a, true)]);
	}

	#[NoAdminRequired]
	public function reviewAttempt(int $attemptId): JSONResponse
	{
		return $this->getAttempt($attemptId);
	}

	#[NoAdminRequired]
	public function revealRecall(int $attemptId): JSONResponse
	{
		$questionId = $this->intParam('question_id') ?? 0;
		$recall = $this->request->getParam('recall');
		if ($recall !== null && !is_array($recall)) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['recall' => 'recall must be an object']);
		}
		return $this->json([
			'question' => $this->attempts->revealRecall($this->uid(), $attemptId, $questionId, is_array($recall) ? $recall : null),
		]);
	}

	#[NoAdminRequired]
	public function respond(int $attemptId): JSONResponse
	{
		$confidence = $this->intParam('confidence');
		if ($confidence !== null && ($confidence < 0 || $confidence > 2)) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['confidence' => '0..2 (low, medium, high)']);
		}
		$elapsedMs = $this->intParam('elapsed_ms');
		if ($elapsedMs !== null && ($elapsedMs < 0 || $elapsedMs > 3600000)) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['elapsed_ms' => '0..3600000']);
		}
		$questionId = $this->intParam('question_id') ?? 0;
		$recall = $this->request->getParam('recall');
		if ($recall !== null && !is_array($recall)) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['recall' => 'recall must be an object']);
		}
		$answer = $this->request->getParam('answer');
		$r = $this->attempts->respond(
			$this->uid(), $attemptId,
			$questionId,
			$answer,
			($uuid = (string)$this->request->getParam('client_uuid', '')) !== '' ? $uuid : null,
			$confidence,
			$elapsedMs,
			is_array($recall) ? $recall : null
		);
		$attempt = $this->attempts->requireVisibleAttempt($this->uid(), $attemptId);
		$question = $this->questions->requireQuestion($this->uid(), $questionId);
		$pool = $this->questions->requirePool($this->uid(), (int)$question->getPoolId());
		$immediate = $attempt->getQuizKind() === 'practice' && $pool->getFeedback() === 'immediate';
		$out = [
			'response_id' => (int)$r->getId(),
			'correct' => $immediate && $r->getCorrect() !== null ? $r->getCorrect() === 1 : null,
			'needs_review' => $r->getNeedsReview() === 1,
			'feedback_deferred' => !$immediate,
		];
		if ($immediate) {
			$out['explanation'] = $question->getExplanation();
			$snapshot = $this->misconceptionFeedback->snapshotPayload($attemptId, $questionId);
			$payload = is_array($snapshot['payload'] ?? null) ? $snapshot['payload'] : (json_decode($question->getPayload(), true) ?: []);
			$out['mnemonic'] = $question->getMnemonic() ?? ($payload['mnemonic'] ?? null);
			$feedback = $this->misconceptionFeedback->feedbackForResponse($attempt, $r, (string)($snapshot['type'] ?? $question->getType()), $payload);
			$out['option_feedback'] = $feedback['option_feedback'];
			$out['remediation'] = $feedback['remediation'];
			// First-run usability FM-02 (additive, immediate/practice only —
			// the deferred branch above carries neither field, NN-01): the
			// learner sees the correct answer after answering, and the
			// client can distinguish "Not quite" (partial) from "Incorrect".
			$out['correct_answer'] = $this->scoring->correctAnswer((string)$question->getType(), $payload);
			// Partial is computed from the stored response, not the just-posted
			// answer: respond() returns the existing row on resume/replay, so
			// `correct` and `partial` must describe the same answer.
			$storedAnswer = json_decode((string)$r->getPayload(), true);
			$out['partial'] = $this->scoring->isPartial((string)$question->getType(), $payload, $storedAnswer);
		}
		return $this->json($out);
	}

	#[NoAdminRequired]
	public function submit(int $attemptId): JSONResponse
	{
		$a = $this->attempts->submit($this->uid(), $attemptId);
		$course = $a->getModuleId() !== null ? $this->courses->get($this->moduleCourseId((int)$a->getModuleId()) ?? 0) : null;
		$this->gamification->awardAttempt($a, $course);
		if ($course !== null) {
			$completion = $this->completions->evaluate($this->uid(), (int)$course->getId());
			$this->obligations->onCourseCompleted($this->uid(), (int)$course->getId(), $completion?->getId());
		}
		$out = ['attempt' => $this->attemptOut($a, true)];
		$debrief = $this->misconceptionFeedback->debriefForAttempt($a);
		if ($debrief !== null) {
			$out['learning_debrief'] = $debrief;
		}
		return $this->json($out);
	}

	#[NoAdminRequired]
	public function learningHelp(int $responseId): JSONResponse
	{
		$source = $this->strParam('source');
		return $this->json($this->misconceptionFeedback->recordLearningHelp($this->uid(), $responseId, $source !== '' ? $source : null), 201);
	}

	#[NoAdminRequired]
	public function cardQueue(int $courseId): JSONResponse
	{
		$course = $this->courses->requireVisible($this->uid(), $courseId);
		$entries = [];
		$examPoolIds = array_flip($this->modules->examPoolIds($courseId));
		foreach ($this->cards->dueQueue($this->uid(), $courseId) as $cs) {
			try {
				$q = $this->questions->requireQuestion($this->uid(), (int)$cs->getQuestionId());
			} catch (\Throwable) {
				continue; // course no longer visible — drop from queue
			}
			if ($q->getActive() !== 1 || isset($examPoolIds[(int)$q->getPoolId()])) {
				continue;
			}
			$rawPayload = json_decode($q->getPayload(), true) ?: [];
			$pool = $this->questions->requirePool($this->uid(), (int)$q->getPoolId());
			$entries[] = ['question' => $q, 'row' => [
				'question_id' => $q->getId(),
				'pool_id' => $q->getPoolId(),
				'type' => $q->getType(),
				'stem' => $q->getStem(),
				'payload' => $this->scoring->learnerPayload($q->getType(), $rawPayload, 'card:' . $this->uid() . ':' . $q->getId()),
				'explanation' => $q->getExplanation(),
				'mnemonic' => $q->getMnemonic() ?? ($rawPayload['mnemonic'] ?? null),
				'feedback' => (string)($pool->getFeedback() ?: 'immediate'),
				'session_cap' => $pool->getSessionCap(),
				'box' => $cs->getBox(),
				'due_at' => $cs->getDueAt()->format('c'),
				'recall_first' => $this->attempts->recallFirstForQuestion($q),
				'tf_labels' => $this->tfLabels?->forPayload($q->getType(), $rawPayload),
			]];
		}
		if ($course->getInterleave() === 1) {
			$rowsByQuestionId = [];
			foreach ($entries as $entry) {
				$rowsByQuestionId[(int)$entry['question']->getId()] = $entry['row'];
			}
			$queue = [];
			foreach (TopicInterleaver::order(array_map(static fn (array $entry) => $entry['question'], $entries)) as $question) {
				$queue[] = $rowsByQuestionId[(int)$question->getId()];
			}
		} else {
			$queue = array_map(static fn (array $entry) => $entry['row'], $entries);
		}
		return $this->json([
			'queue' => $queue,
			'count' => count($queue),
			'interleave' => $course->getInterleave() === 1,
			'confidence_enabled' => $this->preferences->confidenceCaptureEnabled($this->uid()),
		]);
	}

	#[NoAdminRequired]
	public function myCardQueue(): JSONResponse
	{
		$examPoolIdsByCourse = [];
		$queue = [];
		foreach ($this->cards->dueQueue($this->uid()) as $cs) {
			try {
				$q = $this->questions->requireQuestion($this->uid(), (int)$cs->getQuestionId());
				$pool = $this->questions->requirePool($this->uid(), (int)$q->getPoolId());
			} catch (\Throwable) {
				continue;
			}
			$courseId = (int)$pool->getCourseId();
			if (!array_key_exists($courseId, $examPoolIdsByCourse)) {
				$examPoolIdsByCourse[$courseId] = array_flip($this->modules->examPoolIds($courseId));
			}
			if ($q->getActive() !== 1 || isset($examPoolIdsByCourse[$courseId][(int)$q->getPoolId()])) {
				continue;
			}
			$rawPayload = json_decode($q->getPayload(), true) ?: [];
			$queue[] = [
				'question_id' => $q->getId(),
				'pool_id' => $q->getPoolId(),
				'course_id' => $courseId,
				'type' => $q->getType(),
				'stem' => $q->getStem(),
				'payload' => $this->scoring->learnerPayload($q->getType(), $rawPayload, 'card:' . $this->uid() . ':' . $q->getId()),
				'explanation' => $q->getExplanation(),
				'mnemonic' => $q->getMnemonic() ?? ($rawPayload['mnemonic'] ?? null),
				'feedback' => (string)($pool->getFeedback() ?: 'immediate'),
				'session_cap' => $pool->getSessionCap(),
				'box' => $cs->getBox(),
				'due_at' => $cs->getDueAt()->format('c'),
				'recall_first' => $this->attempts->recallFirstForQuestion($q),
				'tf_labels' => $this->tfLabels?->forPayload($q->getType(), $rawPayload),
			];
		}
		return $this->json([
			'queue' => $queue,
			'count' => count($queue),
			'interleave' => false,
			'confidence_enabled' => $this->preferences->confidenceCaptureEnabled($this->uid()),
		]);
	}

	#[NoAdminRequired]
	public function reviewCard(int $questionId): JSONResponse
	{
		// Flashcard/self-review path — the learner reports the outcome; the
		// scheduler advances the card. Honest self-reporting is the Leitner
		// contract for practice sessions.
		$correct = $this->boolParam('correct');
		$uuid = (string)$this->request->getParam('client_uuid', '');
		if ($uuid !== '' && !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $uuid)) {
			throw new \OCA\LearnCheck\Exception\DomainException('bad_client_uuid', 'client_uuid must be 8-64 chars', 422);
		}
		$confidence = $this->intParam('confidence');
		if ($confidence !== null && ($confidence < 0 || $confidence > 2)) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['confidence' => '0..2 (low, medium, high)']);
		}
		$recallRaw = $this->request->getParam('recall');
		if ($recallRaw !== null && !is_array($recallRaw)) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['recall' => 'recall must be an object']);
		}
		$q = $this->questions->requireQuestion($this->uid(), $questionId);
		$recall = RecallMetadata::normalize(is_array($recallRaw) ? $recallRaw : null, (string)$q->getType(), false);
		$pool = $this->questions->requirePool($this->uid(), (int)$q->getPoolId());
		if ((int)$pool->getRecallFirst() === 1 && RecallMetadata::supports((string)$q->getType()) && $recall === null) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['recall' => 'recall-first self-grade is required before reviewing']);
		}
		if (in_array((int)$pool->getId(), $this->modules->examPoolIds((int)$pool->getCourseId()), true)) {
			throw new \OCA\LearnCheck\Exception\DomainException('exam_pool_practice_forbidden', 'Questions bound to an exam stay out of practice', 422);
		}
		// The review service owns the atomic ledger claim + immutable response
		// fact + card transition. client_uuid dedupes the WHOLE operation, so a
		// concurrent retry can never move the card twice, re-award XP, or write
		// duplicate calibration evidence (edge 14, NN-02).
		$result = $this->flashcardReviews->record(
			$this->uid(),
			$questionId,
			$correct,
			(int)$pool->getCourseId(),
			$uuid !== '' ? $uuid : null,
			$confidence,
			$recall,
		);
		$cs = $result['state'];
		$out = ['box' => $cs?->getBox(), 'due_at' => $cs?->getDueAt()?->format('c')];
		if ($result['deduplicated']) {
			$out['deduplicated'] = true;
		}
		return $this->json($out);
	}

	#[NoAdminRequired]
	public function readiness(int $courseId): JSONResponse
	{
		$this->courses->requireVisible($this->uid(), $courseId);
		return $this->json(['readiness' => $this->cards->readiness($this->uid(), $courseId)]);
	}

	#[NoAdminRequired]
	public function acknowledge(int $moduleId): JSONResponse
	{
		if ($this->boolParam('preview')) {
			throw new \OCA\LearnCheck\Exception\DomainException('preview_readonly', 'Preview is read-only', 403);
		}
		$version = $this->strParam('ack_text_version', '');
		$p = $this->completions->acknowledge($this->uid(), $moduleId, $version !== '' ? $version : null);
		$module = $this->modules->requireModule($this->uid(), $moduleId);
		$this->completions->evaluate($this->uid(), (int)$module->getCourseId());
		return $this->json(['status' => $p->getStatus()]);
	}

	#[NoAdminRequired]
	public function moduleProgress(int $moduleId): JSONResponse
	{
		$module = $this->modules->requireModule($this->uid(), $moduleId);
		$progressMap = $this->modules->progressMap($this->uid(), (int)$module->getCourseId());
		$progress = $progressMap[$moduleId] ?? null;
		$unlocked = $this->modules->isUnlocked($this->uid(), $module);
		$storedStatus = $progress?->getStatus();
		$status = in_array($storedStatus, ['in_progress', 'done'], true)
			? $storedStatus
			: ($unlocked ? 'open' : 'locked');
		return $this->json(['progress' => [
			'module_id' => $moduleId,
			'course_id' => (int)$module->getCourseId(),
			'status' => $status,
			'unlocked' => $unlocked,
			'required' => $module->getRequired() === 1,
			'dwell_seconds' => (int)($progress?->getDwellSeconds() ?? 0),
			'min_dwell_seconds' => (int)($module->getMinDwellSeconds() ?? 0),
			'completed_at' => $progress?->getCompletedAt()?->format('c'),
		]]);
	}

	#[NoAdminRequired]
	public function completion(int $courseId): JSONResponse
	{
		$this->courses->requireVisible($this->uid(), $courseId);
		$c = $this->completions->evaluate($this->uid(), $courseId);
		if ($c !== null) {
			$this->obligations->onCourseCompleted($this->uid(), $courseId, (int)$c->getId());
		}
		return $this->json([
			'completed' => $c !== null,
			'cert_id' => $c?->getCertId(),
			'issued_at' => $c?->getIssuedAt()?->format('c'),
			'valid_until' => $c?->getValidUntil()?->format('c'),
		]);
	}

	#[NoAdminRequired]
	public function myStats(): JSONResponse
	{
		$uid = $this->uid();
		return $this->json([
			'xp' => $this->gamification->xpFor($uid),
			'streak' => $this->gamification->streak($uid),
			'freezes' => $this->gamification->freezeStatus($uid),
			'ledger' => array_map(fn ($e) => [
				'kind' => $e->getKind(),
				'points' => $e->getPoints(),
				'at' => $e->getCreatedAt()->format('c'),
			], $this->gamification->history($uid, 30)),
			'obligations' => array_map(fn ($o) => $this->obligationOut($o), $this->obligations->openFor($uid)),
		]);
	}

	#[NoAdminRequired]
	public function myLedger(): JSONResponse
	{
		return $this->json(['ledger' => array_map(fn ($e) => [
			'kind' => $e->getKind(),
			'points' => $e->getPoints(),
			'day' => $e->getDay(),
			'course_id' => $e->getCourseId(),
			'at' => $e->getCreatedAt()?->format('c'),
		], $this->gamification->history($this->uid(), 100))]);
	}

	private function obligationOut(Obligation $o): array
	{
		$assignment = $this->assignmentMapper->findById((int)$o->getAssignmentId());
		$course = $assignment !== null ? $this->courses->get((int)$assignment->getCourseId()) : null;
		$courseVisible = $course !== null && $this->courses->canView($this->uid(), $course);
		return [
			'assignment_id' => $o->getAssignmentId(),
			'assignment_title' => $assignment?->getTitle(),
			'course_id' => $courseVisible ? $assignment?->getCourseId() : null,
			'course_title' => $courseVisible ? $course?->getTitle() : null,
			'status' => $o->getStatus(),
			'window_due' => $o->getWindowDue()?->format('c'),
		];
	}

	private function attemptOut($a, bool $withQuestions = false): array
	{
		// submitted_at is now also the abandon close timestamp (FM-03): only
		// scored terminal states count as "submitted" for clients and for the
		// review gate — an abandoned attempt must neither claim submission nor
		// unlock correct answers (NN-10).
		$closed = in_array($a->getState(), ['submitted', 'expired'], true);
		$out = [
			'id' => $a->getId(),
			'kind' => $a->getQuizKind(),
			'module_id' => $a->getModuleId(),
			'pool_id' => $a->getPoolId(),
			'state' => $a->getState(),
			'score_percent' => $a->getScore(),
			'passed' => $a->getPassed() === null ? null : $a->getPassed() === 1,
			'submitted' => $closed,
			'submitted_at' => $a->getSubmittedAt()?->format('c'),
			'deadline_at' => $a->getExpiresAt()?->format('c'),
			'recall_first' => $a->getQuizKind() === 'practice' && $this->attempts->recallFirstFor($a),
			'confidence_enabled' => $a->getQuizKind() === 'practice'
				&& $this->preferences->confidenceCaptureEnabled($this->uid()),
		];
		$config = json_decode((string)$a->getConfigJson(), true) ?: [];
		// First-run usability FM-01/FM-03 (additive): clients need the pass
		// threshold beside every verdict and the course identity for
		// orientation (intro card, exit-to-course). Null means "no pass
		// mark configured" — never fabricate a number the attempt did not
		// carry. course_id comes via requireModule (visibility-checked);
		// course_title is null when the module/course is not resolvable.
		$out['pass_percent'] = array_key_exists('pass_percent', $config) ? (float)$config['pass_percent'] : null;
		$out['course_id'] = null;
		$out['course_title'] = null;
		if ($a->getModuleId() !== null) {
			$courseId = $this->moduleCourseId((int)$a->getModuleId());
			if ($courseId !== null) {
				$out['course_id'] = $courseId;
				$course = $this->courses->get($courseId);
				$out['course_title'] = $course?->getTitle();
			}
		}
		if ($a->getQuizKind() === 'practice' && array_key_exists('session_cap', $config)) {
			$out['session_cap'] = (int)$config['session_cap'];
			$out['session_capped'] = (bool)($config['session_capped'] ?? false);
		}
		if ($withQuestions) {
			$questions = $closed ? $this->attempts->reviewSnapshots($a) : $this->attempts->snapshots($a);
			$out['questions'] = $questions;
			$out['review_mode'] = $closed;
			$out['answered_count'] = 0;
			foreach ($questions as $row) {
				if (!empty($row['answered']) || (is_array($row['response'] ?? null))) {
					$out['answered_count']++;
				}
			}
		}
		return $out;
	}

	private function moduleCourseId(int $moduleId): ?int
	{
		try {
			return (int)$this->modules->requireModule($this->uid(), $moduleId)->getCourseId();
		} catch (\Throwable) {
			return null;
		}
	}

}
