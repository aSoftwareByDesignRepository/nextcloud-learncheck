<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\QuestionImportService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\AccessControlService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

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
	) {
		parent::__construct($request, $userSession, $access);
	}

	// ── Courses ────────────────────────────────────────────────────

	#[NoAdminRequired]
	public function listCourses(): JSONResponse
	{
		$author = $this->boolParam('author');
		$out = [];
		foreach ($this->courses->listFor($this->uid(), $author) as $c) {
			$out[] = $this->courseOut($c);
		}
		return $this->json(['courses' => $out]);
	}

	#[NoAdminRequired]
	public function getCourse(int $courseId): JSONResponse
	{
		$c = $this->courses->requireVisible($this->uid(), $courseId);
		return $this->json(['course' => $this->courseOut($c)]);
	}

	#[NoAdminRequired]
	public function createCourse(): JSONResponse
	{
		$c = $this->courses->create($this->uid(), $this->request->getParams());
		return $this->json(['course' => $this->courseOut($c)], 201);
	}

	#[NoAdminRequired]
	public function updateCourse(int $courseId): JSONResponse
	{
		$c = $this->courses->update($this->uid(), $courseId, $this->request->getParams());
		return $this->json(['course' => $this->courseOut($c)]);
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
			$out[] = ['id' => $p->getId(), 'title' => $p->getTitle(), 'feedback' => $p->getFeedback()];
		}
		return $this->json(['pools' => $out]);
	}

	#[NoAdminRequired]
	public function createPool(int $courseId): JSONResponse
	{
		$p = $this->questions->createPool($this->uid(), $courseId, $this->request->getParams());
		return $this->json(['pool' => ['id' => $p->getId(), 'title' => $p->getTitle(), 'feedback' => $p->getFeedback()]], 201);
	}

	#[NoAdminRequired]
	public function listQuestions(int $poolId): JSONResponse
	{
		$out = array_map(fn ($q) => $this->questionOut($q), $this->questions->listQuestions($this->uid(), $poolId));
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
		$report = $this->questionImports->import($this->uid(), $poolId, $content, $dryRun);
		$record = new \OCA\LearnCheck\Db\Import();
		$record->setAdminUid($this->uid());
		$record->setSource('csv-questions');
		$record->setSourceHash(hash('sha256', $content));
		$record->setDryRun($dryRun ? 1 : 0);
		$record->setReportJson(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		$record->setCreatedAt(new \DateTime());
		$this->imports->insert($record);
		return $this->json(['report' => $report, 'import_id' => (int)$record->getId()], $dryRun ? 200 : 201);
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
		$out = [];
		foreach ($modules as $m) {
			$p = $progress[(int)$m->getId()] ?? null;
			$out[] = $this->moduleOut($m, $p, $this->modules->isUnlocked($this->uid(), $m));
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
		if ($m->getKind() !== 'content') {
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
		$p = $this->modules->recordDwell($this->uid(), $moduleId, $this->intParam('seconds', 0) ?? 0);
		return $this->json(['progress' => ['status' => $p->getStatus(), 'dwell_seconds' => $p->getDwellSeconds()]]);
	}

	// ── Serializers ────────────────────────────────────────────────

	private function courseOut($c): array
	{
		return [
			'id' => $c->getId(),
			'title' => $c->getTitle(),
			'description' => $c->getDescription(),
			'owner_uid' => $c->getOwnerUid(),
			'visibility' => $c->getVisibility(),
			'path_mode' => $c->getPathMode(),
			'cert_track' => $c->getCertTrack() === 1,
			'cert_validity_months' => $c->getCertValidityMonths(),
			'published' => $c->getPublished() === 1,
			'adaptive_practice' => $c->getAdaptivePractice() === 1,
			'gamification_off' => $c->getGamificationOff() === 1,
			'leaderboard_on' => $c->getLeaderboardOn() === 1,
		];
	}

	private function questionOut($q): array
	{
		return [
			'id' => $q->getId(),
			'pool_id' => $q->getPoolId(),
			'type' => $q->getType(),
			'stem' => $q->getStem(),
			'payload' => json_decode($q->getPayload(), true),
			'explanation' => $q->getExplanation(),
			'tags' => json_decode($q->getTags() ?: '[]', true) ?: [],
			'active' => $q->getActive() === 1,
		];
	}

	private function moduleOut($m, $p, bool $unlocked): array
	{
		return [
			'id' => $m->getId(),
			'course_id' => $m->getCourseId(),
			'kind' => $m->getKind(),
			'title' => $m->getTitle(),
			'position' => $m->getPosition(),
			'required' => $m->getRequired() === 1,
			'min_dwell_seconds' => $m->getMinDwellSeconds(),
			'ref_pool_id' => $m->getRefPoolId(),
			'payload' => json_decode($m->getPayloadJson() ?: '{}', true),
			'unlocked' => $unlocked,
			'progress' => $p === null ? null : [
				'status' => $p->getStatus(),
				'dwell_seconds' => $p->getDwellSeconds(),
			],
		];
	}
}
