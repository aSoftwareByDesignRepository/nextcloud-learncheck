<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\Syncevent;
use OCA\LearnCheck\Db\SynceventMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CardStateService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\GamificationService;
use OCA\LearnCheck\Service\LicenseService;
use OCA\LearnCheck\Service\MasteryProjectionService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\ObligationService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\SessionPlanService;
use OCA\LearnCheck\Service\SettingsService;
use OCA\LearnCheck\Exception\CompanionUnauthorizedException;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Support\RecallMetadata;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Companion app surface (/companion/api/v1/*): Basic app-password auth via
 * ClientLicenseMiddleware (non-ambient), role report on bootstrap, pack
 * download + offline review sync. Exams are NEVER served offline (NN-05).
 * Zero AI surface (NN-11) — no AI routes exist here at all.
 */
class CompanionApiController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly AccessControlService $access,
		private readonly CourseService $courses,
		private readonly QuestionService $questions,
		private readonly CardStateService $cards,
		private readonly AttemptService $attempts,
		private readonly GamificationService $gamification,
		private readonly ObligationService $obligations,
		private readonly ModuleService $modules,
		private readonly LicenseService $license,
		private readonly SettingsService $settings,
		private readonly SynceventMapper $syncevents,
		private readonly ResponseMapper $responses,
		private readonly PreferenceService $preferences,
		private readonly IDBConnection $db,
		private readonly MediaMapper $media,
		private readonly ObjectiveService $objectiveService,
		private readonly MasteryProjectionService $masteryProjection,
		private readonly SessionPlanService $sessionPlans,
		private readonly ?\OCA\LearnCheck\Support\TfLabels $tfLabels = null,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Bootstrap: role + capabilities snapshot the client gates its UI on.
	 * Exempt from the seat gate (per middleware) so a locked-out seat can
	 * still learn its state — never blocks sign-in diagnosis.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function bootstrap(): JSONResponse
	{
		$uid = $this->uid();
		return new JSONResponse([
			'role' => $this->access->roleOf($uid),
			'license' => $this->license->state(),
			'toggles' => array_merge($this->settings->allToggles(), [
				// Companion contract key (mobile licensing resolver); the internal
				// admin setting keeps its explicit *_allowed name.
				'offline_sync' => $this->settings->isOfflineSyncAllowed(),
			]),
			'capabilities' => [
				'exams_offline' => false,
				'leaderboards_offline' => false,
				'confidence' => $this->preferences->confidenceCaptureEnabled($uid),
				'low_load' => $this->preferences->lowLoadEnabled($uid),
				'fsrs' => true,
				'srs_engine' => $this->preferences->get($uid, 'srs_engine') === 'fsrs' ? 'fsrs' : 'leitner',
				'daily_challenge' => true,
				'study_plans' => true,
				'pack_max_questions' => $this->settings->getPackMaxQuestions(),
				'editor' => [
					'default' => $this->settings->getEditorDefault(),
					'mode' => $this->preferences->get($uid, 'editor_mode'),
					'authoring' => false,
				],
			],
		]);
	}

	/**
	 * Practice pack: course + modules + due/new questions with learner-safe
	 * payloads. Offline sync gated on the instance toggle.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function pack(int $courseId): JSONResponse
	{
		$this->requireOfflinePackAccess();
		return new JSONResponse($this->packPayload($this->uid(), $courseId));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function packVersion(int $courseId): JSONResponse
	{
		$this->requireOfflinePackAccess();
		$payload = $this->packPayload($this->uid(), $courseId);
		return new JSONResponse([
			'course_id' => $courseId,
			'pack_version' => $payload['pack_version'],
			'generated_at' => $payload['generated_at'],
		]);
	}

	private function requireOfflinePackAccess(): void
	{
		if (!$this->settings->isOfflineSyncAllowed()) {
			throw new DomainException('offline_disabled', 'Offline sync disabled on this instance', 403);
		}
	}

	private function packPayload(string $uid, int $courseId): array
	{
		$course = $this->courses->requireVisible($uid, $courseId);
		$limit = $this->settings->getPackMaxQuestions();
		$outQuestions = [];
		// Exam-module pools never leave the server (NN-05): collect their
		// ref_pool_ids and exclude them from the pack.
		$examPoolIds = [];
		foreach ($this->modules->listFor($uid, $courseId) as $m) {
			if ($m->getKind() === 'exam' && $m->getRefPoolId() !== null) {
				$examPoolIds[(int)$m->getRefPoolId()] = true;
			}
		}
		// §11.11 objective map: per-question objective_ids come from
		// question-targeted objective links.
		$outObjectives = [];
		$outObjectiveLinks = [];
		$questionObjectiveIds = [];
		foreach ($this->objectiveService->listForUser($uid, $courseId) as $o) {
			$outObjectives[] = [
				'objective_id' => $o['id'],
				'title' => $o['title'],
				'learner_statement' => $o['learner_statement'],
				'position' => $o['position'],
				'active' => $o['active'],
				'prereq_objective_ids' => $o['prereq_objective_ids'],
			];
			foreach ($o['links'] as $link) {
				$outObjectiveLinks[] = ['objective_id' => $o['id']] + $link;
				if ($link['target_type'] === 'question') {
					$questionObjectiveIds[(int)$link['target_id']][] = (int)$o['id'];
				}
			}
		}
		$truncated = false;
		foreach ($this->questions->poolsForCourse($uid, $courseId) as $pool) {
			if (isset($examPoolIds[(int)$pool->getId()])) {
				continue;
			}
			foreach ($this->questions->listQuestions($uid, (int)$pool->getId()) as $q) {
				if ($q->getActive() !== 1) {
					continue;
				}
				if (count($outQuestions) >= $limit) {
					$truncated = true;
					break 2;
				}
				$payload = json_decode($q->getPayload(), true) ?: [];
				// Offline scoring needs the answers embedded — the pack is
				// private to the learner's device, so payloads stay full.
				$outQuestions[] = [
					'id' => $q->getId(),
					'pool_id' => $q->getPoolId(),
					'type' => $q->getType(),
					'stem' => $q->getStem(),
					'payload' => $payload,
					'explanation' => $q->getExplanation(),
					'mnemonic' => $q->getMnemonic() ?? ($payload['mnemonic'] ?? null),
					'feedback' => (string)($pool->getFeedback() ?: 'immediate'),
					'session_cap' => $pool->getSessionCap(),
					'recall_first' => (int)$pool->getRecallFirst() === 1 && RecallMetadata::supports((string)$q->getType()),
					'tags' => json_decode($q->getTags() ?: '[]', true) ?: [],
					'objective_ids' => array_values($questionObjectiveIds[(int)$q->getId()] ?? []),
					// FM-04: pack questions carry content-language labels so
					// offline sessions render true/false in the stem language.
					'tf_labels' => $this->tfLabels?->forPayload($q->getType(), $payload),
				];
			}
		}
		$packQuestionIds = array_fill_keys(array_map('intval', array_column($outQuestions, 'id')), true);
		$due = [];
		foreach ($this->cards->dueQueue($uid, $courseId, $limit) as $cs) {
			if (!isset($packQuestionIds[(int)$cs->getQuestionId()])) {
				// Legacy/forged exam card state must not reach the companion even
				// though the question itself is correctly absent from the pack.
				continue;
			}
			$due[] = [
				'question_id' => $cs->getQuestionId(),
				'box' => $cs->getBox(),
				'due_at' => $cs->getDueAt()->format('c'),
				'engine' => $cs->getEngine(),
				'stability' => $cs->getStability(),
				'difficulty' => $cs->getDifficulty(),
			];
		}
		$outModules = [];
		$versionParts = [(string)$course->getId(), (string)$course->getUpdatedAt()?->format('U')];
		foreach ($this->modules->listFor($uid, $courseId) as $m) {
			$payload = json_decode((string)$m->getPayloadJson(), true) ?: [];
			$versionParts[] = $m->getId() . ':' . md5((string)$m->getTitle()) . ':' . $m->getKind() . ':' . $m->getPosition() . ':' . $m->getRequired() . ':' . $m->getPretest() . ':' . $m->getMinDwellSeconds() . ':' . md5((string)$m->getPayloadJson());
			$outModules[] = [
				'id' => $m->getId(),
				'kind' => $m->getKind(),
				'title' => $m->getTitle(),
				'position' => $m->getPosition(),
				'required' => $m->getRequired() === 1,
				'pretest' => $m->getPretest() === 1,
				'min_dwell_seconds' => $m->getMinDwellSeconds(),
				'last_edited_mode' => $m->getKind() === 'lesson' ? $m->getLastEditedMode() : null,
				'content_markdown' => $m->getKind() === 'lesson' ? (string)($payload['body_markdown'] ?? '') : null,
				'payload' => $m->getKind() === 'exam' ? ['online_only' => true] : $payload,
				'online_only' => $m->getKind() === 'exam',
			];
		}
		foreach ($outQuestions as $q) {
			// Pacing/feedback/explanation fields shape learner behavior just as
			// much as the scoring payload; all of them must invalidate stale packs.
			$versionParts[] = 'q' . $q['id'] . ':' . md5((string)json_encode($q));
		}

		// Lesson media manifest: companions need alt text/transcripts and the
		// exact file ids while offline. Files themselves are fetched through the
		// authenticated media endpoint and cached on-device at pack-download time.
		$mediaOut = [];
		foreach ($outModules as $module) {
			$markdown = (string)($module['content_markdown'] ?? '');
			if ($markdown === '') {
				continue;
			}
			preg_match_all('/!\[[^\]]*\]\(nc:file\/(\d+)\)/i', $markdown, $imageMatches);
			preg_match_all('/\[(?:video|audio)(?::\s*[^\]]*)?\]\(nc:file\/(\d+)\)/i', $markdown, $avMatches);
			foreach (array_merge($imageMatches[1], $avMatches[1]) as $fileIdRaw) {
				$fileId = (int)$fileIdRaw;
				if ($fileId <= 0 || isset($mediaOut[$fileId])) {
					continue;
				}
				$media = $this->media->findByFileId($fileId);
				if ($media === null) {
					continue;
				}
				$mediaOut[$fileId] = [
					'file_id' => $fileId,
					'alt_text' => $media->getAltText(),
					'transcript' => $media->getTranscript(),
					'mime' => $media->getMime(),
				];
			}
		}
		$mediaOut = array_values($mediaOut);
		foreach ($mediaOut as $media) {
			$versionParts[] = 'm' . $media['file_id'] . ':' . md5((string)json_encode($media));
		}
		// Objective backbone is course content: it participates in pack_version.
		// session_plan/objective_mastery are per-learner volatile snapshots and
		// deliberately stay out — hashing them would bust the cache on every
		// fetch without any content change.
		foreach ($outObjectives as $o) {
			$versionParts[] = 'o' . $o['objective_id'] . ':' . md5((string)json_encode($o));
		}
		foreach ($outObjectiveLinks as $l) {
			$versionParts[] = 'l' . $l['objective_id'] . ':' . md5((string)json_encode($l));
		}
		$packVersion = substr(hash('sha256', implode('|', $versionParts)), 0, 32);
		// lsp1 snapshot: best-effort. A planner failure must not kill pack
		// download — the mobile parser degrades on absent fields (AC-108-4).
		$sessionPlan = null;
		try {
			$sessionPlan = $this->sessionPlans->planForUser($uid, $courseId, $limit, 'normal');
		} catch (\Throwable) {
			$sessionPlan = null;
		}
		$objectiveMastery = null;
		try {
			$objectiveMastery = $this->masteryProjection->learnerMastery($uid, $courseId);
		} catch (\Throwable) {
			$objectiveMastery = null;
		}
		return [
			'pack_version' => $packVersion,
			'generated_at' => (new \DateTime())->format('c'),
			'course' => [
				'id' => $course->getId(),
				'title' => $course->getTitle(),
				'description' => $course->getDescription(),
				'path_mode' => $course->getPathMode(),
				'adaptive_practice' => $course->getAdaptivePractice() === 1,
				'interleave' => $course->getInterleave() === 1,
			],
			'modules' => $outModules,
			'media' => $mediaOut,
			'questions' => $outQuestions,
			'due' => $due,
			'objectives' => $outObjectives,
			'objective_links' => $outObjectiveLinks,
			'objective_mastery' => $objectiveMastery,
			'session_plan' => $sessionPlan,
			'pack_policy' => [
				'exams_offline' => false,
				'exam_pool_questions_excluded' => true,
				'max_questions' => $limit,
				'truncated' => $truncated,
			],
			'capabilities' => [
				'exams_offline' => false,
				'leaderboards_offline' => false,
				'confidence' => $this->preferences->confidenceCaptureEnabled($uid),
				'fsrs' => true,
				'daily_challenge' => true,
				'study_plans' => true,
			],
		];
	}

	/**
	 * Offline review sync: client reports (question_id, correct, client_uuid)
	 * events; server applies each to cardstate + ledger. client_uuid makes
	 * every event idempotent — replays are no-ops (edge 38).
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function sync(): JSONResponse
	{
		$this->requireOfflinePackAccess();
		$uid = $this->uid();
		$events = $this->request->getParam('events', []);
		if (!is_array($events) || count($events) > 500) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['events' => 'list of up to 500 events']);
		}
		usort($events, function ($a, $b) {
			$ta = is_array($a) && !empty($a['occurred_at']) ? strtotime((string)$a['occurred_at']) : false;
			$tb = is_array($b) && !empty($b['occurred_at']) ? strtotime((string)$b['occurred_at']) : false;
			return ($ta === false ? PHP_INT_MAX : $ta) <=> ($tb === false ? PHP_INT_MAX : $tb);
		});
		$applied = 0;
		$deduped = 0;
		$skipped = 0;
		$consumed = [];
		$rejected = [];
		$consumeEvent = function (?string $uuid) use (&$consumed): void {
			if (is_string($uuid) && $uuid !== '' && !in_array($uuid, $consumed, true)) {
				$consumed[] = $uuid;
			}
		};
		$rejectEvent = function (string $reason, ?string $uuid) use (&$skipped, &$rejected, $consumeEvent): void {
			$skipped++;
			$rejected[] = [
				'client_uuid' => $uuid !== '' ? $uuid : null,
				'reason' => $reason,
				// Sync events are immutable facts. Every validation/policy branch
				// below is terminal for that exact payload; transient storage/API
				// failures throw before any acknowledgement instead of being skipped.
				'retryable' => false,
			];
			$consumeEvent($uuid);
		};
		foreach ($events as $ev) {
			if (!is_array($ev)) {
				$rejectEvent('invalid_event', null);
				continue;
			}
			$qid = isset($ev['question_id']) ? (int)$ev['question_id'] : 0;
			$uuid = (string)($ev['client_uuid'] ?? '');
			$correct = !empty($ev['correct']);
			$confidence = array_key_exists('confidence', $ev) ? (int)$ev['confidence'] : null;
			if ($confidence !== null && ($confidence < 0 || $confidence > 2)) {
				$rejectEvent('invalid_confidence', $uuid);
				continue;
			}
			$answer = array_key_exists('answer', $ev) ? $ev['answer'] : null;
			$answerJson = json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			if ($answerJson === false || strlen($answerJson) > 16000) {
				$rejectEvent('invalid_answer', $uuid);
				continue;
			}
			$occurredAt = null;
			if (!empty($ev['occurred_at'])) {
				try {
					$occurredAt = new \DateTimeImmutable((string)$ev['occurred_at']);
					if ($occurredAt > (new \DateTimeImmutable())->modify('+10 minutes')) {
						$rejectEvent('invalid_occurred_at', $uuid);
						continue;
					}
				} catch (\Throwable) {
					$rejectEvent('invalid_occurred_at', $uuid);
					continue;
				}
			}
			if ($qid < 1 || $uuid === '') {
				$rejectEvent('invalid_identity', $uuid);
				continue;
			}
			// Every well-formed event is consumed exactly once — applied,
			// deduped, or permanently rejected below. The client drops only
			// consumed uuids from its outbox; nothing retries silently.
			$consumeEvent($uuid);
			$question = null;
			try {
				$question = $this->questions->requireQuestion($uid, $qid);
			} catch (\Throwable) {
				$rejectEvent('question_unavailable', $uuid);
				continue; // course no longer visible — event dies here, once
			}
			$pool = $this->questions->requirePool($uid, (int)$question->getPoolId());
			if (in_array((int)$pool->getId(), $this->modules->examPoolIds((int)$pool->getCourseId()), true)) {
				// Historical or forged packs must not turn exam-bound questions into
				// offline practice state. The event is consumed permanently: retrying
				// it cannot make the prohibited mutation safe later.
				$rejectEvent('exam_bound', $uuid);
				continue;
			}
			$recallRaw = array_key_exists('recall', $ev) ? $ev['recall'] : null;
			try {
				$recall = RecallMetadata::normalize($recallRaw, (string)$question->getType(), false);
				RecallMetadata::assertSelfGradeConsistency($recall, $correct);
				if ((int)$pool->getRecallFirst() === 1 && RecallMetadata::supports((string)$question->getType()) && $recall === null) {
					throw new \OCA\LearnCheck\Exception\ValidationException(['recall' => 'recall-first metadata is required']);
				}
			} catch (\OCA\LearnCheck\Exception\ValidationException) {
				$rejectEvent('invalid_recall', $uuid);
				continue;
			}
			// Idempotency: lrc_syncevent is the dedicated append-only claim and
			// synchronized response fact. Claim + all side effects share one DB
			// transaction, so a failure rolls the claim back and the client retry
			// can apply later; a committed replay is a full no-op (edge 38, NN-08).
			$eventPayload = array_filter([
				'answer' => $answer,
				'confidence' => $confidence,
				'recall' => $recall,
				'occurred_at' => $occurredAt?->format('c'),
			], fn ($v) => $v !== null);
			$eventJson = json_encode($eventPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			if ($eventJson === false) {
				$rejectEvent('invalid_payload', $uuid);
				continue;
			}
			$this->db->beginTransaction();
			try {
				$claim = new Syncevent();
				$claim->setUserId($uid);
				$claim->setQuestionId($qid);
				$claim->setCorrect($correct ? 1 : 0);
				$claim->setConfidence($confidence);
				$claim->setRecall($recall === null ? null : json_encode($recall, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
				$claim->setPayload($eventJson);
				$claim->setOccurredAt($occurredAt !== null ? new \DateTime($occurredAt->format('c')) : new \DateTime());
				$claim->setClientUuid($uuid);
				if (!$this->syncevents->claim($claim)) {
					$this->db->rollBack();
					$deduped++;
					continue;
				}

				$response = new Response();
				$response->setAttemptId(null);
				$response->setQuestionId($qid);
				$response->setUserId($uid);
				$response->setPayload($eventJson);
				$response->setCorrect($correct ? 1 : 0);
				$response->setAutoScored(0);
				$response->setNeedsReview(0);
				$response->setRespondedAt($occurredAt !== null ? new \DateTime($occurredAt->format('c')) : new \DateTime());
				$response->setClientUuid($uuid);
				$response->setConfidence($confidence);
				$response->setRecall($recall === null ? null : json_encode($recall, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
				$this->responses->insert($response);

				// The ledger remains a gamification effect, not the sync claim. Its
				// unique client_uuid is a second backstop for events written by older
				// servers before lrc_syncevent existed.
				if (!$this->gamification->recordReviewClaimed($uid, $qid, $correct, null, $uuid, array_filter(['confidence' => $confidence, 'occurred_at' => $occurredAt?->format('c')], fn ($v) => $v !== null), $occurredAt)) {
					// A legacy pre-syncevent ledger row means the older server already
					// applied this client event. Do not commit a second response fact.
					if ($this->db->inTransaction()) {
						$this->db->rollBack();
					}
					$deduped++;
					continue;
				}
				$selfGradeOutcome = RecallMetadata::selfGradeOutcome($recall);
				if ($selfGradeOutcome !== null) {
					$this->cards->applySelfGrade($uid, $qid, $selfGradeOutcome, $occurredAt);
				} else {
					$this->cards->applyResult($uid, $qid, $correct, $occurredAt);
				}
				$this->db->commit();
				$applied++;
			} catch (\Throwable $e) {
				if ($this->db->inTransaction()) {
					$this->db->rollBack();
				}
				throw $e;
			}
		}
		return new JSONResponse([
			'applied' => $applied,
			'deduped' => $deduped,
			'skipped' => $skipped,
			'consumed' => $consumed,
			'rejected' => $rejected,
		]);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function stats(): JSONResponse
	{
		$uid = $this->uid();
		return new JSONResponse([
			'xp' => $this->gamification->xpFor($uid),
			'streak' => $this->gamification->streak($uid),
			'freezes' => $this->gamification->freezeStatus($uid),
			'profile' => $this->gamification->profile($uid),
			'obligations' => array_map(fn ($o) => [
				'assignment_id' => $o->getAssignmentId(),
				'status' => $o->getStatus(),
				'window_due' => $o->getWindowDue()?->format('c'),
			], $this->obligations->openFor($uid)),
		]);
	}

	private function uid(): string
	{
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new CompanionUnauthorizedException();
		}
		$uid = $user->getUID();
		// The companion authenticates with an app password, which must not
		// bypass an instance access restriction: same door as every web route.
		$this->access->assertAccess($uid);
		return $uid;
	}
}
