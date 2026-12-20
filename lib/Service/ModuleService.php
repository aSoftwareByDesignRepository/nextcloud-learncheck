<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\Modprog;
use OCA\LearnCheck\Db\ModprogMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;

/**
 * Course modules (§10.1 module/modprog): lesson pages, quizzes, exams as
 * ordered units with sequential-path gating (MH-19 ack gate lives in the
 * exam module payload).
 */
class ModuleService
{
	public const KINDS = ['lesson', 'quiz', 'exam', 'ack'];

	public function __construct(
		private readonly ModuleMapper $modules,
		private readonly ModprogMapper $progress,
		private readonly CourseService $courses,
		private readonly PoolMapper $pools,
		private readonly QuestionMapper $questionMapper,
		private readonly SettingsService $settings,
		private readonly MediaMapper $media,
	) {
	}

	public function create(string $uid, int $courseId, array $data): Module
	{
		$this->courses->requireEditable($uid, $courseId);
		$kind = (string)($data['kind'] ?? 'lesson');
		if ($kind === 'content') {
			$kind = 'lesson'; // narrow 1.0.0 compatibility shim; canonical storage is lesson
		}
		if (!in_array($kind, self::KINDS, true)) {
			throw new ValidationException(['kind' => 'lesson, quiz, exam or ack']);
		}
		$title = trim((string)($data['title'] ?? ''));
		if ($title === '') {
			throw new ValidationException(['title' => 'title required']);
		}
		$module = new Module();
		$module->setCourseId($courseId);
		$module->setKind($kind);
		$module->setTitle($title);
		$module->setPosition($this->nextPosition($courseId));
		$required = array_key_exists('required', $data) ? $this->boolParam($data['required'], 'required') : true;
		$pretest = array_key_exists('pretest', $data) ? $this->boolParam($data['pretest'], 'pretest') : false;
		if ($pretest && $kind !== 'quiz') {
			throw new ValidationException(['pretest' => 'diagnostic pretests are quiz modules']);
		}
		if ($pretest && array_key_exists('required', $data) && $required) {
			throw new ValidationException(['required' => 'diagnostic pretests are excluded from completion requirements']);
		}
		$module->setRequired($pretest ? 0 : ($required ? 1 : 0));
		$module->setPretest($pretest ? 1 : 0);
		$module->setMinDwellSeconds(isset($data['min_dwell_seconds']) ? max(0, (int)$data['min_dwell_seconds']) : 0);
		$payload = (array)($data['payload'] ?? []);
		$this->validatePayload($kind, $payload, $uid, $courseId);
		$module->setPayloadJson(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		$this->bindPool($module, $courseId, $payload);
		$module->setSourceRef(isset($data['source_ref']) ? (string)$data['source_ref'] : null);
		$module->setLastEditedMode($kind === 'lesson' && array_key_exists('last_edited_mode', $data) ? $this->editorModeParam($data['last_edited_mode']) : null);
		$module->setCreatedAt(new \DateTime());
		return $this->modules->insert($module);
	}

	public function update(string $uid, int $moduleId, array $data): Module
	{
		$module = $this->requireModule($uid, $moduleId, true);
		if (array_key_exists('title', $data)) {
			$title = trim((string)$data['title']);
			if ($title === '') {
				throw new ValidationException(['title' => 'title required']);
			}
			$module->setTitle($title);
		}
		if (array_key_exists('required', $data)) {
			$module->setRequired($this->boolParam($data['required'], 'required') ? 1 : 0);
		}
		if (array_key_exists('min_dwell_seconds', $data)) {
			$module->setMinDwellSeconds(max(0, (int)$data['min_dwell_seconds']));
		}
		if (array_key_exists('pretest', $data)) {
			$pretest = $this->boolParam($data['pretest'], 'pretest');
			if ($pretest && $module->getKind() !== 'quiz') {
				throw new ValidationException(['pretest' => 'diagnostic pretests are quiz modules']);
			}
			$module->setPretest($pretest ? 1 : 0);
		}
		if ($module->getPretest() === 1) {
			if (array_key_exists('required', $data) && $module->getRequired() === 1) {
				throw new ValidationException(['required' => 'diagnostic pretests are excluded from completion requirements']);
			}
			$module->setRequired(0);
		}
		if (array_key_exists('last_edited_mode', $data)) {
			if ($module->getKind() !== 'lesson') {
				throw new ValidationException(['last_edited_mode' => 'only lesson modules carry an editor mode']);
			}
			$module->setLastEditedMode($this->editorModeParam($data['last_edited_mode']));
		}
		if (array_key_exists('payload', $data)) {
			$payload = (array)$data['payload'];
			$this->validatePayload($module->getKind(), $payload, $uid, (int)$module->getCourseId());
			$module->setPayloadJson(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			$this->bindPool($module, (int)$module->getCourseId(), $payload);
		}
		return $this->modules->update($module);
	}

	public function delete(string $uid, int $moduleId): void
	{
		$module = $this->requireModule($uid, $moduleId, true);
		$courseId = (int)$module->getCourseId();
		$this->modules->delete($module);
		// Recompute positions so no gap remains (edge: mid-list delete).
		$this->resequence($courseId);
	}

	/**
	 * Reorder: positions array is the module id list in new order.
	 * Partial lists are rejected — ambiguity is a data-corruption risk.
	 * @param list<int> $orderedIds
	 */
	public function reorder(string $uid, int $courseId, array $orderedIds): void
	{
		$this->courses->requireEditable($uid, $courseId);
		$existing = array_map(fn ($m) => (int)$m->getId(), $this->modules->findByCourse($courseId));
		sort($existing);
		$given = array_map('intval', $orderedIds);
		$sorted = $given;
		sort($sorted);
		if ($sorted !== $existing) {
			throw new ValidationException(['order' => 'must contain every module id exactly once']);
		}
		$pos = 0;
		foreach ($given as $id) {
			$module = $this->modules->findById($id);
			if ($module !== null) {
				$module->setPosition($pos++);
				$this->modules->update($module);
			}
		}
	}

	/** JSON boolean coercion: form-style string "false" must not become true. */
	private function boolParam(mixed $value, string $field): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			if ($value === 0) {
				return false;
			}
			if ($value === 1) {
				return true;
			}
		}
		if (is_string($value)) {
			$parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			if ($parsed !== null) {
				return $parsed;
			}
		}
		throw new ValidationException([$field => 'boolean expected']);
	}

	/** @return list<Module> */
	public function listFor(string $uid, int $courseId, bool $edit = false): array
	{
		if ($edit) {
			$this->courses->requireEditable($uid, $courseId);
		} else {
			$this->courses->requireVisible($uid, $courseId);
		}
		return $this->modules->findByCourse($courseId);
	}

	public function requireModule(string $uid, int $moduleId, bool $edit = false): Module
	{
		$module = $this->modules->findById($moduleId);
		if ($module === null) {
			throw new NotFoundException();
		}
		if ($edit) {
			$this->courses->requireEditable($uid, (int)$module->getCourseId());
		} else {
			$this->courses->requireVisible($uid, (int)$module->getCourseId());
		}
		return $module;
	}

	/** Internal, permission-free module list for cryptographic content proofs.
	 * Never expose through a controller; authorization belongs to the caller. */
	public function listForCourseInternal(int $courseId): array
	{
		return $this->modules->findByCourse($courseId);
	}

	/**
	 * Pool ids backing exam modules in a course. Authorization belongs to the
	 * caller; this is a composition invariant, not a read surface. A pool used
	 * by any exam is assessment-bound even when another module references it.
	 * @return list<int>
	 */
	public function examPoolIds(int $courseId): array
	{
		$out = [];
		foreach ($this->modules->findByCourse($courseId) as $module) {
			if ($module->getKind() === 'exam' && $module->getRefPoolId() !== null) {
				$out[(int)$module->getRefPoolId()] = true;
			}
		}
		return array_map('intval', array_keys($out));
	}

	/**
	 * Sequential-path gate (§10.5): module N is unlocked iff every earlier
	 * required module is completed. Free path: always unlocked.
	 */
	public function isUnlocked(string $uid, Module $module): bool
	{
		$course = $this->courses->get((int)$module->getCourseId());
		if ($course === null || $course->getPathMode() !== 'sequential') {
			return true;
		}
		$earlier = $this->modules->findRequiredBefore((int)$module->getCourseId(), (int)$module->getPosition());
		foreach ($earlier as $prev) {
			$prog = $this->progress->findForUserModule($uid, (int)$prev->getId());
			if ($prog === null || $prog->getStatus() !== 'done') {
				return false;
			}
		}
		return true;
	}

	/**
	 * Record dwell seconds on a lesson module — capped per call to defeat
	 * counter inflation, accumulated server-side (§10.5 MH-19).
	 */
	public function recordDwell(string $uid, int $moduleId, int $seconds): Modprog
	{
		$module = $this->requireModule($uid, $moduleId);
		if ($module->getKind() !== 'lesson') {
			throw new ValidationException(['module' => 'dwell is only valid for lesson modules']);
		}
		if (!$this->isUnlocked($uid, $module)) {
			throw new \OCA\LearnCheck\Exception\DomainException('module_locked', 'Complete earlier modules first', 403);
		}
		if ($seconds < 0 || $seconds > 15) {
			throw new ValidationException(['seconds' => '0..15 per heartbeat']);
		}
		// Heartbeats are server-capped so a forged client cannot inflate dwell.
		// Total dwell is capped at min(2h, 4×required dwell); zero-required
		// lessons still cap at 2h. Completion itself requires the explicit
		// learner confirmation in CompletionService::acknowledge().
		$threshold = max(0, (int)$module->getMinDwellSeconds());
		$cap = $threshold > 0 ? min(7200, $threshold * 4) : 7200;
		// CAS loop: a heartbeat must never overwrite a concurrent `done`.
		for ($try = 0; $try < 3; $try++) {
			$prog = $this->progress->findForUserModule($uid, $moduleId);
			if ($prog === null) {
				$fresh = $this->newProgress($uid, $moduleId);
				$fresh->setDwellSeconds(min($cap, $seconds));
				$fresh->setStatus('in_progress');
				$fresh->setUpdatedAt(new \DateTime());
				try {
					return $this->progress->insert($fresh);
				} catch (\Throwable $e) {
					if ($try === 2) {
						throw $e;
					}
					continue; // another writer created the row; re-read and CAS
				}
			}
			$oldDwell = (int)$prog->getDwellSeconds();
			$oldStatus = (string)$prog->getStatus();
			$newDwell = min($cap, $oldDwell + $seconds);
			$newStatus = in_array($oldStatus, ['locked', 'open'], true) ? 'in_progress' : $oldStatus;
			if ($this->progress->updateDwellCas((int)$prog->getId(), $oldDwell, $oldStatus, $newDwell, $newStatus) === 1) {
				$prog->setDwellSeconds($newDwell);
				$prog->setStatus($newStatus);
				$prog->setUpdatedAt(new \DateTime());
				return $prog;
			}
		}
		throw new \RuntimeException('module progress dwell update kept losing the race');
	}

	/**
	 * Mark a non-content module done after its backing artifact passes
	 * (quiz attempt pass / exam pass / ack). Called by AttemptService and
	 * the ack handler — single write path keeps status consistent.
	 */
	public function markDone(string $uid, int $moduleId): Modprog
	{
		$prog = $this->progress->findForUserModule($uid, $moduleId);
		if ($prog === null) {
			$fresh = $this->newProgress($uid, $moduleId);
			$fresh->setStatus('done');
			$fresh->setCompletedAt(new \DateTime());
			$fresh->setUpdatedAt(new \DateTime());
			try {
				return $this->progress->insert($fresh);
			} catch (\Throwable $e) {
				$prog = $this->progress->findForUserModule($uid, $moduleId);
				if ($prog === null) {
					throw $e;
				}
			}
		}
		if ($prog->getStatus() !== 'done') {
			// CAS: a concurrent done is a no-op, never a duplicate stamp.
			$this->progress->markDoneCas((int)$prog->getId());
		}
		return $this->progress->findForUserModule($uid, $moduleId) ?? $prog;
	}

	/** @return array<int,Modprog> modprog by module id */
	public function progressMap(string $uid, int $courseId): array
	{
		$out = [];
		foreach ($this->progress->findForUserCourse($uid, $courseId) as $p) {
			$out[(int)$p->getModuleId()] = $p;
		}
		return $out;
	}

	private function newProgress(string $uid, int $moduleId): Modprog
	{
		$p = new Modprog();
		$p->setUserId($uid);
		$p->setModuleId($moduleId);
		$p->setStatus('locked');
		$p->setDwellSeconds(0);
		return $p;
	}

	private function bindPool(Module $module, int $courseId, array $payload): void
	{
		if (!isset($payload['pool_id'])) {
			return;
		}
		$poolId = (int)$payload['pool_id'];
		$pool = $this->pools->findById($poolId);
		if ($pool === null || (int)$pool->getCourseId() !== $courseId) {
			throw new ValidationException(['payload.pool_id' => 'pool must belong to this course']);
		}
		$isExamModule = $module->getKind() === 'exam';
		foreach ($this->modules->findByCourse($courseId) as $existing) {
			if ($module->getId() !== null && (int)$existing->getId() === (int)$module->getId()) {
				continue;
			}
			if ((int)$existing->getRefPoolId() !== $poolId) {
				continue;
			}
			if (($existing->getKind() === 'exam') !== $isExamModule) {
				throw new ValidationException(['payload.pool_id' => 'exam and practice modules may not share a question pool']);
			}
		}
		$module->setRefPoolId($poolId);
	}

	private function nextPosition(int $courseId): int
	{
		$max = -1;
		foreach ($this->modules->findByCourse($courseId) as $m) {
			$max = max($max, (int)$m->getPosition());
		}
		return $max + 1;
	}

	private function resequence(int $courseId): void
	{
		$pos = 0;
		foreach ($this->modules->findByCourse($courseId) as $m) {
			if ((int)$m->getPosition() !== $pos) {
				$m->setPosition($pos);
				$this->modules->update($m);
			}
			$pos++;
		}
	}

	private function editorModeParam(mixed $value): string
	{
		$mode = trim((string)$value);
		if (!in_array($mode, ['rich', 'markdown'], true)) {
			throw new ValidationException(['last_edited_mode' => 'rich or markdown']);
		}
		return $mode;
	}

	/**
	 * §10.9e lesson write guardrails. Canonical storage remains markdown;
	 * embedded media must come from Nextcloud Files unless the admin explicitly
	 * enables external media. Invalid input is rejected before persistence.
	 */
	private function validateLessonMarkdown(string $markdown, string $uid): void
	{
		$errors = [];
		if (strlen($markdown) > 1024 * 1024) {
			$errors['payload.body_markdown'] = 'lesson markdown must be at most 1 MB';
		}
		preg_match_all('/!\[[^\]]*\]\(([^)\s]+)\)/i', $markdown, $images);
		$mediaEmbeds = 0;
		$externalImages = 0;
		$badImageScheme = false;
		foreach ($images[1] as $target) {
			$target = trim(html_entity_decode((string)$target, ENT_QUOTES, 'UTF-8'));
			if (preg_match('/^nc:file\/(\d+)$/i', $target, $m)) {
				$mediaEmbeds++;
				$media = $this->media->findByFileId((int)$m[1]);
				if ($media === null || $media->getOwnerUid() !== $uid) {
					$errors['payload.body_markdown'] = 'Nextcloud media must be registered through the file picker before saving';
				}
			} elseif (preg_match('/^https?:\/\//i', $target)) {
				$externalImages++;
				$mediaEmbeds++;
			} else {
				$badImageScheme = true;
			}
		}
		preg_match_all('/\[(video|audio)(?::\s*[^\]]*)?\]\(([^)\s]+)\)/i', $markdown, $av);
		$videoEmbeds = 0;
		foreach ($av[2] as $target) {
			$target = trim((string)$target);
			if (preg_match('/^nc:file\/(\d+)$/i', $target, $m)) {
				$mediaEmbeds++;
				$media = $this->media->findByFileId((int)$m[1]);
				if ($media === null || $media->getOwnerUid() !== $uid) {
					$errors['payload.body_markdown'] = 'Nextcloud media must be registered through the file picker before saving';
				}
				if (str_starts_with((string)$media?->getMime(), 'video/')) {
					$videoEmbeds++;
				}
			} else {
				$errors['payload.body_markdown'] = 'audio and video must be embedded from Nextcloud Files';
			}
		}
		if ($mediaEmbeds > 50) {
			$errors['payload.body_markdown'] = 'lesson may contain at most 50 media embeds';
		}
		if ($videoEmbeds > 10) {
			$errors['payload.body_markdown'] = 'lesson may contain at most 10 video embeds';
		}
		if (!$this->settings->isExternalMediaAllowed() && $externalImages > 0) {
			$errors['payload.body_markdown'] = 'external media is disabled; use the Nextcloud file picker';
		}
		if ($badImageScheme) {
			$errors['payload.body_markdown'] = 'images must use https URLs or Nextcloud file embeds';
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
	}

	/**
	 * FM-11 lesson segments (§5.0 FM-11 / US-111): typed optional array;
	 * checkpoint segments reference 1..20 non-exam questions. Exam-pool
	 * questions are a hard security rejection — the spec error code is
	 * checkpoint_exam_pool_forbidden (AC-111-5).
	 */
	private const LESSON_SEGMENT_TYPES = ['worked_example', 'guided_example', 'common_mistake', 'reflection', 'checkpoint'];

	private function validateLessonSegments(array $payload, int $courseId): void
	{
		$segments = $payload['segments'] ?? null;
		if ($segments === null) {
			return;
		}
		if (!is_array($segments)) {
			throw new ValidationException(['payload.segments' => 'array of segments expected']);
		}
		$checkpointIds = [];
		foreach ($segments as $segment) {
			if (!is_array($segment) || !in_array($segment['type'] ?? null, self::LESSON_SEGMENT_TYPES, true)) {
				throw new ValidationException(['payload.segments' => 'segment type must be worked_example, guided_example, common_mistake, reflection or checkpoint']);
			}
			if (($segment['type'] ?? null) === 'checkpoint') {
				$qids = $segment['question_ids'] ?? null;
				if (!is_array($qids) || $qids === [] || count($qids) > 20) {
					throw new ValidationException(['payload.segments' => 'checkpoint segment needs 1..20 question_ids']);
				}
				foreach ($qids as $qid) {
					if (!is_numeric($qid) || (int)$qid < 1 || (int)$qid != $qid) {
						throw new ValidationException(['payload.segments' => 'question_ids must be positive integers']);
					}
					$checkpointIds[(int)$qid] = true;
				}
			}
		}
		if ($checkpointIds === []) {
			return;
		}
		$examPools = array_fill_keys($this->examPoolIds($courseId), true);
		foreach ($this->questionMapper->findByIds(array_map('intval', array_keys($checkpointIds))) as $q) {
			if (isset($examPools[(int)$q->getPoolId()])) {
				throw new ValidationException(['payload.segments' => 'checkpoint_exam_pool_forbidden']);
			}
		}
	}

	private function validatePayload(string $kind, array $payload, string $uid, int $courseId): void
	{
		switch ($kind) {
			case 'lesson':
				// Canonical storage is markdown. Raw markup is escape-rendered,
				// while size/media-policy violations are rejected before storage.
				$this->validateLessonMarkdown((string)($payload['body_markdown'] ?? ''), $uid);
				$this->validateLessonSegments($payload, $courseId);
				break;
			case 'quiz':
				// pool binding via ref_pool_id column; payload.pool_id is
				// accepted on create and mirrored onto the column.
				if (empty($payload['pool_id'])) {
					throw new ValidationException(['payload.pool_id' => 'quiz module needs a pool']);
				}
				if (isset($payload['question_count']) && (int)$payload['question_count'] < 1) {
					throw new ValidationException(['payload.question_count' => '>= 1']);
				}
				if (isset($payload['pass_percent']) && ($payload['pass_percent'] < 0 || $payload['pass_percent'] > 100)) {
					throw new ValidationException(['payload.pass_percent' => '0..100']);
				}
				break;
			case 'exam':
				if (empty($payload['pool_id'])) {
					throw new ValidationException(['payload.pool_id' => 'exam module needs a pool']);
				}
				if (!isset($payload['pass_percent']) || $payload['pass_percent'] < 0 || $payload['pass_percent'] > 100) {
					throw new ValidationException(['payload.pass_percent' => '0..100 required']);
				}
				if (!isset($payload['duration_minutes']) || (int)$payload['duration_minutes'] < 1) {
					throw new ValidationException(['payload.duration_minutes' => '>= 1']);
				}
				break;
			case 'ack':
				if (trim((string)($payload['statement'] ?? '')) === '') {
					throw new ValidationException(['payload.statement' => 'acknowledgement text required']);
				}
				break;
		}
	}
}
