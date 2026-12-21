<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\QuestionImportService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\DemoSeedService;
use OCA\LearnCheck\Service\AccessControlService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\IDBConnection;

/**
 * Content API: courses, shares, pools, questions, modules.
 * All mutations gated on author role; reads via uniform-404 visibility.
 */
class CourseApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly CourseService $courses,
		private readonly QuestionService $questions,
		private readonly QuestionImportService $questionImports,
		private readonly \OCA\LearnCheck\Db\ImportMapper $imports,
		private readonly ModuleService $modules,
		private readonly \OCA\LearnCheck\Service\MarkdownRenderer $markdown,
		private readonly \OCA\LearnCheck\Service\SettingsService $settings,
		private readonly \OCA\LearnCheck\Service\PoolMaintenanceService $poolMaintenance,
		private readonly IDBConnection $db,
		private readonly MediaMapper $media,
		private readonly ObjectiveService $objectiveService,
		private readonly ResponseMapper $responseMapper,
		private readonly QuestionMapper $questionMapper,
		private readonly \OCA\LearnCheck\Db\AttemptProjectionMapper $attemptProjections,
		private readonly ?\OCA\LearnCheck\Service\PreferenceService $preferences = null,
		private readonly ?\OCA\LearnCheck\Service\ObligationService $obligations = null,
	) {
		parent::__construct($request, $userSession, $access);
	}

	/** Per-request caches — courseOut runs per course in list payloads. */
	private array $hiddenCourseCache = [];
	private array $obligatedCourseCache = [];

	private function hiddenCourseIdsFor(string $uid): array
	{
		if (!array_key_exists($uid, $this->hiddenCourseCache)) {
			$this->hiddenCourseCache[$uid] = $this->preferences !== null
				? array_fill_keys($this->preferences->hiddenCourseIds($uid), true)
				: [];
		}
		return $this->hiddenCourseCache[$uid];
	}

	private function obligatedCourseIdsFor(string $uid): array
	{
		if (!array_key_exists($uid, $this->obligatedCourseCache)) {
			$this->obligatedCourseCache[$uid] = $this->obligations !== null
				? array_fill_keys($this->obligations->obligatedCourseIds($uid), true)
				: [];
		}
		return $this->obligatedCourseCache[$uid];
	}

	// ── Courses ────────────────────────────────────────────────────

	#[NoAdminRequired]
	public function listCourses(): JSONResponse
	{
		$author = $this->boolParam('author');
		$out = [];
		foreach ($this->courses->listFor($this->uid(), $author) as $c) {
			$out[] = $this->courseOut($c, $this->uid());
		}
		return $this->json(['courses' => $out]);
	}

	#[NoAdminRequired]
	public function getCourse(int $courseId): JSONResponse
	{
		$c = $this->courses->requireVisible($this->uid(), $courseId);
		return $this->json(['course' => $this->courseOut($c, $this->uid())]);
	}

	#[NoAdminRequired]
	public function createCourse(): JSONResponse
	{
		$c = $this->courses->create($this->uid(), $this->request->getParams());
		return $this->json(['course' => $this->courseOut($c, $this->uid())], 201);
	}

	#[NoAdminRequired]
	public function updateCourse(int $courseId): JSONResponse
	{
		$c = $this->courses->update($this->uid(), $courseId, $this->request->getParams());
		return $this->json(['course' => $this->courseOut($c, $this->uid())]);
	}

	#[NoAdminRequired]
	public function deleteCourse(int $courseId): JSONResponse
	{
		$this->courses->delete($this->uid(), $courseId);
		return $this->json(['ok' => true]);
	}

	// ── Shares ─────────────────────────────────────────────────────

	#[NoAdminRequired]
	public function listShares(int $courseId): JSONResponse
	{
		$this->courses->requireEditable($this->uid(), $courseId);
		$out = [];
		foreach ($this->courses->listShares($courseId) as $s) {
			$out[] = [
				'id' => $s->getId(),
				'target_type' => $s->getTargetType(),
				'target_id' => $s->getTargetId(),
				'role' => $s->getRole(),
			];
		}
		return $this->json(['shares' => $out]);
	}

	#[NoAdminRequired]
	public function addShare(int $courseId): JSONResponse
	{
		$s = $this->courses->addShare(
			$this->uid(), $courseId,
			$this->strParam('target_type'), $this->strParam('target_id'),
			$this->strParam('role', 'view')
		);
		return $this->json(['share' => ['id' => $s->getId()]], 201);
	}

	#[NoAdminRequired]
	public function removeShare(int $courseId, int $shareId): JSONResponse
	{
		$this->courses->removeShare($this->uid(), $courseId, $shareId);
		return $this->json(['ok' => true]);
	}

	// ── Pools + questions ──────────────────────────────────────────

	#[NoAdminRequired]
	public function listPools(int $courseId): JSONResponse
	{
		$this->courses->requireVisible($this->uid(), $courseId);
		$out = [];
		foreach ($this->questions->poolsForCourse($this->uid(), $courseId) as $p) {
			$out[] = $this->poolOut($p);
		}
		return $this->json(['pools' => $out]);
	}

	#[NoAdminRequired]
	public function getPool(int $poolId): JSONResponse
	{
		$p = $this->questions->requirePool($this->uid(), $poolId);
		return $this->json(['pool' => $this->poolOut($p)]);
	}

	#[NoAdminRequired]
	public function createPool(int $courseId): JSONResponse
	{
		$p = $this->questions->createPool($this->uid(), $courseId, $this->request->getParams());
		return $this->json(['pool' => $this->poolOut($p)], 201);
	}

	#[NoAdminRequired]
	public function updatePool(int $poolId): JSONResponse
	{
		$p = $this->questions->updatePool($this->uid(), $poolId, $this->request->getParams());
		return $this->json(['pool' => $this->poolOut($p)]);
	}

	#[NoAdminRequired]
	public function deletePool(int $poolId): JSONResponse
	{
		$this->poolMaintenance->deletePool($this->uid(), $poolId);
		return $this->json(['ok' => true]);
	}

	#[NoAdminRequired]
	public function listQuestions(int $poolId): JSONResponse
	{
		$out = array_map(fn ($q) => $this->questionOut($q), $this->questions->listQuestions($this->uid(), $poolId, true));
		return $this->json(['questions' => $out]);
	}

	#[NoAdminRequired]
	public function createQuestion(int $poolId): JSONResponse
	{
		$q = $this->questions->createQuestion($this->uid(), $poolId, $this->request->getParams());
		return $this->json(['question' => $this->questionOut($q)], 201);
	}

	#[NoAdminRequired]
	public function importQuestions(int $poolId): JSONResponse
	{
		// Editing rights are enforced inside the create path for real rows. For
		// dry-run there is no write, but the same edit gate applies explicitly.
		$this->questions->requirePool($this->uid(), $poolId, true);
		$content = (string)$this->request->getParam('content', '');
		$upload = $this->request->getUploadedFile('file');
		if ($content === '' && is_array($upload) && isset($upload['tmp_name']) && is_string($upload['tmp_name'])) {
			$content = (string)file_get_contents($upload['tmp_name']);
		}
		$dryRun = (bool)$this->request->getParam('dry_run', false);
		if ($dryRun) {
			$report = $this->questionImports->import($this->uid(), $poolId, $content, true);
			return $this->json(['report' => $report], 200);
		}

		$sourceHash = $this->imports->fingerprint($this->uid(), $content);
		$existing = $this->imports->findBySourceHash($sourceHash);
		if ($existing !== null && $existing->getSource() === 'csv-questions' && $existing->getDryRun() === 0) {
			$decoded = json_decode((string)$existing->getReportJson(), true);
			if (is_array($decoded)) {
				return $this->json(['report' => $decoded, 'import_id' => (int)$existing->getId(), 'deduplicated' => true], 200);
			}
		}

		$this->db->beginTransaction();
		try {
			$record = new \OCA\LearnCheck\Db\Import();
			$record->setAdminUid($this->uid());
			$record->setSource('csv-questions');
			$record->setSourceHash($sourceHash);
			$record->setDryRun(0);
			$record->setCreatedAt(new \DateTime());
			$record = $this->imports->insert($record);
			$report = $this->questionImports->import($this->uid(), $poolId, $content, false);
			$record->setReportJson(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			$this->imports->update($record);
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			$existing = $this->imports->findBySourceHash($sourceHash);
			$decoded = $existing !== null ? json_decode((string)$existing->getReportJson(), true) : null;
			if ($existing !== null && $existing->getSource() === 'csv-questions' && $existing->getDryRun() === 0 && is_array($decoded)) {
				return $this->json(['report' => $decoded, 'import_id' => (int)$existing->getId(), 'deduplicated' => true], 200);
			}
			throw $e;
		}
		return $this->json(['report' => $report, 'import_id' => (int)$record->getId()], 201);
	}

	#[NoAdminRequired]
	public function updateQuestion(int $questionId): JSONResponse
	{
		$q = $this->questions->updateQuestion($this->uid(), $questionId, $this->request->getParams());
		return $this->json(['question' => $this->questionOut($q)]);
	}

	#[NoAdminRequired]
	public function deleteQuestion(int $questionId): JSONResponse
	{
		$this->questions->deleteQuestion($this->uid(), $questionId);
		return $this->json(['ok' => true]);
	}

	// ── Modules ────────────────────────────────────────────────────

	#[NoAdminRequired]
	public function listModules(int $courseId): JSONResponse
	{
		$edit = $this->boolParam('author');
		$modules = $this->modules->listFor($this->uid(), $courseId, $edit);
		$progress = $this->modules->progressMap($this->uid(), $courseId);
		// FM-02: one projection-indexed query for the whole module set — never
		// a per-module findInProgress loop (NFR: p95 delta <10ms).
		$openAttempts = $this->attemptProjections->findOpenForCourse(
			$this->uid(),
			array_map(fn ($m) => (int)$m->getId(), $modules)
		);
		// FM-08: preview affordance is course-author state — one resolution
		// per request, not per module.
		$course = $this->courses->get($courseId);
		$previewable = $course !== null && $this->courses->canEdit($this->uid(), $course);
		$out = [];
		foreach ($modules as $m) {
			$p = $progress[(int)$m->getId()] ?? null;
			$out[] = $this->moduleOut($m, $p, $this->modules->isUnlocked($this->uid(), $m), $openAttempts[(int)$m->getId()] ?? null, $previewable);
		}
		return $this->json(['modules' => $out]);
	}

	/**
	 * Lesson body — markdown rendered to sanitized HTML server-side
	 * (§10.9e, NN-10). Locked modules return 403-unlock (no content leak).
	 */
	#[NoAdminRequired]
	public function moduleBody(int $moduleId): JSONResponse
	{
		$m = $this->modules->requireModule($this->uid(), $moduleId);
		if ($this->boolParam('preview')) {
			// FM-08: author/admin preview of locked modules. Author rights on
			// the course are required — non-authors get the same uniform-404
			// as an invisible module, so preview widens no oracle (NN-06).
			$course = $this->courses->get((int)$m->getCourseId());
			if ($course === null || !$this->courses->canEdit($this->uid(), $course)) {
				throw new \OCA\LearnCheck\Exception\NotFoundException();
			}
			return $this->json($this->modulePreviewOut($m));
		}
		if ($m->getKind() !== 'lesson') {
			throw new \OCA\LearnCheck\Exception\NotFoundException();
		}
		if (!$this->modules->isUnlocked($this->uid(), $m)) {
			throw new \OCA\LearnCheck\Exception\DomainException('module_locked', 'Complete earlier modules first', 403);
		}
		$payload = json_decode($m->getPayloadJson() ?: '{}', true) ?: [];
		$md = (string)($payload['body_markdown'] ?? '');
		$allowMedia = $this->settings->isExternalMediaAllowed();
		return $this->json([
			'html' => $this->markdown->render($md, $allowMedia),
			'min_dwell_seconds' => $m->getMinDwellSeconds(),
			'media' => $this->mediaManifest($md),
			'objective_statements' => $this->moduleObjectiveStatements($m),
			'segments' => $this->lessonSegmentsOut($m, $payload, $allowMedia),
		]);
	}

	/**
	 * FM-08 (test-v2 slice): read-only preview body for authors/admins.
	 * Lessons render the same sanitized body learners see; ack modules show
	 * the statement; quiz/exam emit metadata only — question stems/options
	 * never leave the authoring surface outside an attempt (NN-06).
	 */
	private function modulePreviewOut(\OCA\LearnCheck\Db\Module $m): array
	{
		$payload = json_decode($m->getPayloadJson() ?: '{}', true) ?: [];
		$out = [
			'preview' => true,
			'kind' => $m->getKind(),
			'title' => $m->getTitle(),
			'required' => $m->getRequired() === 1,
			'pretest' => $m->getPretest() === 1,
			'min_dwell_seconds' => $m->getMinDwellSeconds(),
		];
		switch ($m->getKind()) {
			case 'lesson':
				$md = (string)($payload['body_markdown'] ?? '');
				$allowMedia = $this->settings->isExternalMediaAllowed();
				$out += [
					'html' => $this->markdown->render($md, $allowMedia),
					'media' => $this->mediaManifest($md),
					'objective_statements' => $this->moduleObjectiveStatements($m),
					'segments' => $this->lessonSegmentsOut($m, $payload, $allowMedia),
				];
				break;
			case 'ack':
				$out['statement'] = (string)($payload['statement'] ?? '');
				break;
			case 'quiz':
			case 'exam':
				$poolId = (int)($payload['pool_id'] ?? $m->getRefPoolId() ?? 0);
				$pool = null;
				if ($poolId > 0) {
					try {
						$pool = $this->questions->requirePool($this->uid(), $poolId);
					} catch (\OCA\LearnCheck\Exception\NotFoundException) {
						$pool = null; // stale pool ref — metadata degrades, body still previews
					}
				}
				$active = 0;
				if ($pool !== null) {
					foreach ($this->questionMapper->findByPool((int)$pool->getId()) as $q) {
						if ($q->getActive() === 1) {
							$active++;
						}
					}
				}
				$out += [
					'pool_title' => $pool?->getTitle(),
					'question_count' => $active,
					'configured_question_count' => isset($payload['question_count']) ? (int)$payload['question_count'] : null,
					'pass_percent' => isset($payload['pass_percent']) ? (int)$payload['pass_percent'] : null,
				];
				break;
		}
		return $out;
	}

	/** FM-11 AC-111-1: objective statements linked to this lesson module. */
	private function moduleObjectiveStatements(\OCA\LearnCheck\Db\Module $m): array
	{
		$out = [];
		foreach ($this->objectiveService->listForUser($this->uid(), (int)$m->getCourseId()) as $o) {
			foreach ($o['links'] as $link) {
				if ($link['target_type'] === 'module' && $link['target_id'] === (int)$m->getId()) {
					$out[] = [
						'objective_id' => $o['id'],
						'title' => $o['title'],
						'learner_statement' => $o['learner_statement'],
					];
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * FM-11 AC-111-4/6: author-ordered segments for the learner view. Text
	 * segments carry rendered HTML; checkpoint segments carry resolvable
	 * question ids plus per-user answered evidence — orphaned or exam-drifted
	 * references surface as `broken` so the learner gets fallback content
	 * while the blueprint reports checkpoint_broken to the author.
	 */
	private function lessonSegmentsOut(\OCA\LearnCheck\Db\Module $m, array $payload, bool $allowMedia): array
	{
		$segments = $payload['segments'] ?? null;
		if (!is_array($segments)) {
			return [];
		}
		$examPools = array_fill_keys($this->modules->examPoolIds((int)$m->getCourseId()), true);
		$out = [];
		foreach ($segments as $segment) {
			if (!is_array($segment)) {
				continue;
			}
			$type = (string)($segment['type'] ?? '');
			if ($type === 'checkpoint') {
				$qids = array_values(array_filter(array_map('intval', (array)($segment['question_ids'] ?? [])), fn (int $id): bool => $id > 0));
				$live = [];
				$broken = [];
				foreach ($this->questionMapper->findByIds($qids) as $q) {
					if ($q->getActive() === 1 && !isset($examPools[(int)$q->getPoolId()])) {
						$live[] = (int)$q->getId();
					}
				}
				foreach ($qids as $qid) {
					if (!in_array($qid, $live, true)) {
						$broken[] = $qid;
					}
				}
				$answered = $this->responseMapper->answeredQuestionIdsForUser($this->uid(), $live);
				$out[] = [
					'type' => 'checkpoint',
					'question_ids' => $live,
					'broken_ids' => $broken,
					'answered_ids' => $answered,
					'pending' => count(array_diff($live, $answered)),
				];
			} else {
				$out[] = [
					'type' => $type,
					'title' => (string)($segment['title'] ?? ''),
					'html' => $this->markdown->render((string)($segment['markdown'] ?? ''), $allowMedia),
				];
			}
		}
		return $out;
	}

	/** Accessibility metadata for every registered Nextcloud media embed in lesson markdown. */
	private function mediaManifest(string $markdown): array
	{
		if ($markdown === '') {
			return [];
		}
		preg_match_all('/!\[[^\]]*\]\(nc:file\/(\d+)\)/i', $markdown, $imageMatches);
		preg_match_all('/\[(?:video|audio)(?::\s*[^\]]*)?\]\(nc:file\/(\d+)\)/i', $markdown, $avMatches);
		$out = [];
		foreach (array_merge($imageMatches[1], $avMatches[1]) as $fileIdRaw) {
			$fileId = (int)$fileIdRaw;
			if ($fileId <= 0 || isset($out[$fileId])) {
				continue;
			}
			$media = $this->media->findByFileId($fileId);
			if ($media === null) {
				continue;
			}
			$out[$fileId] = [
				'file_id' => $fileId,
				'alt_text' => $media->getAltText(),
				'transcript' => $media->getTranscript(),
				'mime' => $media->getMime(),
			];
		}
		return array_values($out);
	}

	#[NoAdminRequired]
	public function lessonPreview(): JSONResponse
	{
		$markdown = $this->strParam('markdown');
		if (strlen($markdown) > 1024 * 1024) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['markdown' => 'Lesson markdown must be at most 1 MB.']);
		}
		return $this->json([
			'html' => $this->markdown->render($markdown, $this->settings->isExternalMediaAllowed()),
		]);
	}

	#[NoAdminRequired]
	public function createModule(int $courseId): JSONResponse
	{
		$m = $this->modules->create($this->uid(), $courseId, $this->request->getParams());
		return $this->json(['module' => $this->moduleOut($m, null, true)], 201);
	}

	#[NoAdminRequired]
	public function updateModule(int $moduleId): JSONResponse
	{
		$m = $this->modules->update($this->uid(), $moduleId, $this->request->getParams());
		return $this->json(['module' => $this->moduleOut($m, null, true)]);
	}

	#[NoAdminRequired]
	public function deleteModule(int $moduleId): JSONResponse
	{
		$this->modules->delete($this->uid(), $moduleId);
		return $this->json(['ok' => true]);
	}

	#[NoAdminRequired]
	public function reorderModules(int $courseId): JSONResponse
	{
		$this->modules->reorder($this->uid(), $courseId, array_map('intval', $this->arrayParam('order')));
		return $this->json(['ok' => true]);
	}

	#[NoAdminRequired]
	public function recordDwell(int $moduleId): JSONResponse
	{
		if ($this->boolParam('preview')) {
			throw new \OCA\LearnCheck\Exception\DomainException('preview_readonly', 'Preview is read-only', 403);
		}
		$p = $this->modules->recordDwell($this->uid(), $moduleId, $this->intParam('seconds', 0) ?? 0);
		return $this->json(['progress' => ['status' => $p->getStatus(), 'dwell_seconds' => $p->getDwellSeconds()]]);
	}

	// ── Serializers ────────────────────────────────────────────────

	private function courseOut($c, ?string $actorUid = null): array
	{
		$out = [
			'id' => $c->getId(),
			'title' => $c->getTitle(),
			'description' => $c->getDescription(),
			'owner_uid' => $c->getOwnerUid(),
			'updated_at' => $c->getUpdatedAt()?->format(\DateTime::ATOM),
			'visibility' => $c->getVisibility(),
			'path_mode' => $c->getPathMode(),
			'cert_track' => $c->getCertTrack() === 1,
			'cert_validity_months' => $c->getCertValidityMonths(),
			'published' => $c->getPublished() === 1,
			'adaptive_practice' => $c->getAdaptivePractice() === 1,
			'interleave' => $c->getInterleave() === 1,
			'gamification_off' => $c->getGamificationOff() === 1,
			'leaderboard_on' => $c->getLeaderboardOn() === 1,
			'team_configured' => trim((string)($c->getTeamCircleId() ?? '')) !== '',
			'is_demo' => $c->getSourceRef() === DemoSeedService::SOURCE_REF,
		];
		// FM-07 (test-v2 slice): enrollment-lite flags. `obligated` lets every
		// client render the disabled toggle with its reason instead of
		// re-deriving compliance state (ui-api-client-contract); the server
		// validator independently drops obligated ids, so this is UI honesty,
		// not enforcement.
		if ($actorUid !== null && $actorUid !== '') {
			$obligated = isset($this->obligatedCourseIdsFor($actorUid)[(int)$c->getId()]);
			// AS-06/FM-07: assigned mandatory courses ignore the hidden
			// preference. The write validator already drops obligated ids,
			// but a course can become obligated AFTER it was hidden — the
			// read path must exempt it too, or compliance training vanishes
			// from every client's default list.
			$out['hidden'] = !$obligated && isset($this->hiddenCourseIdsFor($actorUid)[(int)$c->getId()]);
			$out['obligated'] = $obligated;
		}
		// Circle ids are configuration/secrets-adjacent identifiers: only
		// course editors receive the raw value. Learners use the member-gated
		// study-team endpoint and never need the identifier for rendering.
		if ($actorUid !== null && $this->courses->canEdit($actorUid, $c)) {
			$out['team_circle_id'] = $c->getTeamCircleId();
		}
		return $out;
	}

	private function poolOut($p): array
	{
		return [
			'id' => $p->getId(),
			'course_id' => $p->getCourseId(),
			'title' => $p->getTitle(),
			'description' => $p->getDescription(),
			'recall_first' => $p->getRecallFirst() === 1,
			'feedback' => $p->getFeedback(),
			'session_cap' => $p->getSessionCap(),
		];
	}

	private function questionOut($q): array
	{
		$payload = json_decode($q->getPayload(), true) ?: [];
		return [
			'id' => $q->getId(),
			'pool_id' => $q->getPoolId(),
			'type' => $q->getType(),
			'stem' => $q->getStem(),
			'payload' => $payload,
			'explanation' => $q->getExplanation(),
			'mnemonic' => $q->getMnemonic() ?? ($payload['mnemonic'] ?? null),
			'tags' => json_decode($q->getTags() ?: '[]', true) ?: [],
			'active' => $q->getActive() === 1,
		];
	}

	private function moduleOut($m, $p, bool $unlocked, ?int $openAttemptId = null, bool $previewable = false): array
	{
		$payload = json_decode($m->getPayloadJson() ?: '{}', true) ?: [];
		// Locked content never leaves the server for a learner: the module
		// body endpoint already gates on unlock, and the list must not be the
		// bypass. Authors keep the payload for authoring/preview.
		$includeContent = $unlocked || $previewable;
		$ackStatement = $includeContent ? (string)($payload['statement'] ?? '') : '';
		return [
			'id' => $m->getId(),
			'course_id' => $m->getCourseId(),
			'kind' => $m->getKind(),
			'title' => $m->getTitle(),
			'position' => $m->getPosition(),
			'required' => $m->getRequired() === 1,
			'pretest' => $m->getPretest() === 1,
			'min_dwell_seconds' => $m->getMinDwellSeconds(),
			'ref_pool_id' => $includeContent ? $m->getRefPoolId() : null,
			'last_edited_mode' => $m->getLastEditedMode(),
			'payload' => $includeContent ? $payload : [],
			'ack_text_version' => $m->getKind() === 'ack' && trim($ackStatement) !== ''
				? \OCA\LearnCheck\Service\CompletionService::ackTextVersion($ackStatement)
				: null,
			'unlocked' => $unlocked,
			'previewable' => $previewable,
			'open_attempt_id' => $openAttemptId,
			'progress' => $p === null ? null : [
				'status' => $p->getStatus(),
				'dwell_seconds' => $p->getDwellSeconds(),
			],
		];
	}
}
