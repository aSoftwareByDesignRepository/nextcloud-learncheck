<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\BlueprintCache;
use OCA\LearnCheck\Db\BlueprintCacheMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\Objective;
use OCA\LearnCheck\Db\ObjectiveLinkMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/**
 * Learnability FM-02: read-only objective blueprint validation projection.
 *
 * Blueprint validation is author-facing configuration analysis. The only write
 * is the course-level cached projection row, used solely when a later
 * calculation fails; cached output is explicitly labeled through stale=true.
 */
class BlueprintService
{
	private const SKEW_TOLERANCE_POINTS = 15.0;

	public function __construct(
		private readonly ObjectiveMapper $objectives,
		private readonly ObjectiveLinkMapper $links,
		private readonly ModuleMapper $modules,
		private readonly QuestionMapper $questions,
		private readonly BlueprintCacheMapper $cache,
		private readonly CourseService $courses,
		private readonly ILockingProvider $locking,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Compute the current author blueprint, falling back to the last successful
	 * cached projection when calculation or cache persistence fails.
	 *
	 * @return array<string,mixed> §11.9 output shape plus explicit stale flag
	 */
	public function blueprintForEditor(string $uid, int $courseId, ?\DateTimeImmutable $generatedAt = null): array
	{
		$this->courses->requireEditable($uid, $courseId);
		$asOf = ($generatedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
		try {
			$payload = $this->compute($courseId, $asOf);
		} catch (\Throwable $e) {
			$this->logger->warning('learncheck blueprint calculation failed; attempting cached fallback', [
				'app' => 'learncheck',
				'course_id' => $courseId,
				'exception' => $e,
			]);
			$cached = $this->cachedPayloadSafely($courseId);
			if ($cached !== null) {
				$cached['stale'] = true;
				return $cached;
			}
			return $this->errorPayload($asOf);
		}

		try {
			$this->storeCache($courseId, $payload, $asOf);
		} catch (\Throwable $cacheWriteFailure) {
			// A cache write failure must never downgrade a successfully computed
			// current projection to stale output. It only means a later calculation
			// failure may have no newer fallback.
			$this->logger->warning('learncheck blueprint cache write failed; serving fresh projection', [
				'app' => 'learncheck',
				'course_id' => $courseId,
				'exception' => $cacheWriteFailure,
			]);
		}
		$payload['stale'] = false;
		return $payload;
	}

	/**
	 * Pure current-state calculation, exposed for deterministic unit proof.
	 *
	 * @return array<string,mixed>
	 */
	public function compute(int $courseId, \DateTimeImmutable $generatedAt): array
	{
		$asOf = $generatedAt->setTimezone(new \DateTimeZone('UTC'));
		$objectives = $this->objectives->findByCourse($courseId, true);
		$objectiveIds = array_map(static fn (Objective $o): int => (int)$o->getId(), $objectives);
		$links = $this->links->findRowsByObjectives($objectiveIds);
		$modules = $this->modules->findByCourse($courseId);
		$moduleById = [];
		$examPoolIds = [];
		foreach ($modules as $module) {
			$moduleById[(int)$module->getId()] = $module;
			if ($module->getKind() === 'exam' && $module->getRefPoolId() !== null) {
				$examPoolIds[(int)$module->getRefPoolId()] = true;
			}
		}

		$activeQuestions = [];
		foreach ($this->questions->findRowsByCourse($courseId) as $question) {
			if ($question['active'] === 1) {
				$activeQuestions[$question['id']] = $question;
			}
		}

		[$directQuestionLinks, $poolLinks, $taught] = $this->indexLinks($links, $moduleById);
		$effectiveByQuestion = [];
		$questionObjectives = [];
		foreach ($activeQuestions as $questionId => $question) {
			$effective = $this->effectiveLinksForQuestion($question, $directQuestionLinks, $poolLinks);
			$effectiveByQuestion[$questionId] = $effective;
			foreach ($effective as $link) {
				$questionObjectives[$link['objective_id']][$questionId] = true;
			}
		}

		$practiced = [];
		$assessed = [];
		$examUnits = [];
		$unmappedExamWeight = 0.0;
		foreach ($activeQuestions as $questionId => $question) {
			$isExam = isset($examPoolIds[$question['pool_id']]);
			foreach ($effectiveByQuestion[$questionId] as $link) {
				$oid = $link['objective_id'];
				if ($isExam) {
					$assessed[$oid] = true;
					$examUnits[$oid] = ($examUnits[$oid] ?? 0.0) + (float)$link['weight'];
				} else {
					$practiced[$oid] = true;
				}
			}
			if ($isExam && $effectiveByQuestion[$questionId] === []) {
				$unmappedExamWeight += 1.0;
			}
		}

		$totalExamUnits = $unmappedExamWeight + array_sum($examUnits);
		$intendedTotal = 0;
		foreach ($objectives as $objective) {
			if ($objective->getBlueprintWeight() !== null) {
				$intendedTotal += (int)$objective->getBlueprintWeight();
			}
		}

		$rows = [];
		$skewed = false;
		foreach ($objectives as $objective) {
			$oid = (int)$objective->getId();
			$isTaught = isset($taught[$oid]);
			$isPracticed = isset($practiced[$oid]);
			$isAssessed = isset($assessed[$oid]);
			$intended = $objective->getBlueprintWeight() !== null && $intendedTotal > 0
				? round(((int)$objective->getBlueprintWeight() / $intendedTotal) * 100, 1)
				: null;
			$actual = $totalExamUnits > 0
				? round((($examUnits[$oid] ?? 0.0) / $totalExamUnits) * 100, 1)
				: null;
			$warnings = [];
			if (!$isTaught && !$isPracticed) {
				$warnings[] = 'objective_uncovered';
			}
			if (!$isTaught) {
				$warnings[] = 'not_taught';
			}
			if (!$isPracticed) {
				$warnings[] = 'not_practiced';
			}
			if (!$isAssessed) {
				$warnings[] = 'not_assessed';
			}
			if ($intended !== null && $actual !== null && abs($intended - $actual) > self::SKEW_TOLERANCE_POINTS) {
				$warnings[] = 'exam_coverage_skewed';
				$skewed = true;
			}
			$rows[] = [
				'objective_id' => $oid,
				'title' => (string)$objective->getTitle(),
				'taught' => $isTaught,
				'practiced' => $isPracticed,
				'assessed' => $isAssessed,
				'active_question_count' => count($questionObjectives[$oid] ?? []),
				'intended_exam_percent' => $intended,
				'actual_exam_percent' => $actual,
				'warnings' => array_values(array_unique($warnings)),
			];
		}

		$courseWarnings = [];
		if ($objectives === []) {
			$courseWarnings[] = 'objectives_unmapped';
		}
		if ($this->hasDuplicateActiveStem($activeQuestions)) {
			$courseWarnings[] = 'duplicate_stem_risk';
		}
		$brokenCheckpoints = $this->brokenCheckpoints($modules, $activeQuestions, array_map('intval', array_keys($examPoolIds)));
		if ($brokenCheckpoints !== []) {
			$courseWarnings[] = 'checkpoint_broken';
		}
		$examWarnings = $skewed ? ['exam_coverage_skewed'] : [];

		$hasWarnings = $courseWarnings !== [] || $examWarnings !== [] || $brokenCheckpoints !== [];
		foreach ($rows as $row) {
			if ($row['warnings'] !== []) {
				$hasWarnings = true;
				break;
			}
		}

		return [
			'generated_at' => $asOf->format(\DATE_ATOM),
			'status' => $hasWarnings ? 'warnings' : 'valid',
			'objectives' => $rows,
			'course_warnings' => $courseWarnings,
			'exam_warnings' => $examWarnings,
			'broken_checkpoints' => $brokenCheckpoints,
			'unmapped_exam_weight' => $unmappedExamWeight,
			'unmapped_exam_percent' => $totalExamUnits > 0 ? round(($unmappedExamWeight / $totalExamUnits) * 100, 1) : null,
		];
	}

	/**
	 * @param list<array{objective_id:int,target_type:string,target_id:int,weight:int}> $links
	 * @param array<int,Module> $moduleById
		 * @return array{0:array<int,list<array{objective_id:int,target_type:string,target_id:int,weight:int}>>,1:array<int,list<array{objective_id:int,target_type:string,target_id:int,weight:int}>>,2:array<int,bool>}
	 */
	private function indexLinks(array $links, array $moduleById): array
	{
		$direct = [];
		$pools = [];
		$taught = [];
		foreach ($links as $link) {
			$oid = $link['objective_id'];
			if ($link['target_type'] === 'question') {
				$direct[$link['target_id']][] = $link;
			} elseif ($link['target_type'] === 'pool') {
				$pools[$link['target_id']][] = $link;
			} elseif ($link['target_type'] === 'module') {
				$module = $moduleById[$link['target_id']] ?? null;
				if ($module !== null && $module->getKind() === 'lesson') {
					$taught[$oid] = true;
				}
			}
		}
		return [$direct, $pools, $taught];
	}

	/**
	 * Direct question links replace pool-inherited links. Without direct links,
	 * competing pool links resolve to the highest weight, then lowest objective id.
	 *
	 * @param array{id:int,pool_id:int,active:int,stem:?string} $question
	 * @param array<int,list<array{objective_id:int,target_type:string,target_id:int,weight:int}>> $direct
	 * @param array<int,list<array{objective_id:int,target_type:string,target_id:int,weight:int}>> $poolLinks
	 * @return list<array{objective_id:int,target_type:string,target_id:int,weight:int}>
	 */
	private function effectiveLinksForQuestion(array $question, array $direct, array $poolLinks): array
	{
		$questionId = $question['id'];
		if (($direct[$questionId] ?? []) !== []) {
			$rows = $direct[$questionId];
			usort($rows, static fn (array $a, array $b): int => [$a['objective_id'], $a['target_id']] <=> [$b['objective_id'], $b['target_id']]);
			return $rows;
		}
		$candidates = $poolLinks[$question['pool_id']] ?? [];
		if ($candidates === []) {
			return [];
		}
		usort($candidates, static fn (array $a, array $b): int => [$b['weight'], $a['objective_id']] <=> [$a['weight'], $b['objective_id']]);
		return [$candidates[0]];
	}

	/** @param array<int,array{id:int,pool_id:int,active:int,stem:?string}> $activeQuestions */
	private function hasDuplicateActiveStem(array $activeQuestions): bool
	{
		$seen = [];
		foreach ($activeQuestions as $question) {
			$normalized = $this->normalizeStem((string)$question['stem']);
			if ($normalized === '') {
				continue;
			}
			if (isset($seen[$normalized])) {
				return true;
			}
			$seen[$normalized] = true;
		}
		return false;
	}

	private function normalizeStem(string $stem): string
	{
		if (class_exists(\Normalizer::class)) {
			$normalized = \Normalizer::normalize($stem, \Normalizer::FORM_KC);
			if (is_string($normalized)) {
				$stem = $normalized;
			}
		}
		$stem = mb_strtolower($stem, 'UTF-8');
		return trim((string)preg_replace('/\s+/u', ' ', $stem));
	}

	/**
	 * @param list<Module> $modules
	 * @param array<int,array{id:int,pool_id:int,active:int,stem:string}> $activeQuestions
	 * @param list<int> $examPoolIds
	 * @return list<array<string,mixed>>
	 */
	private function brokenCheckpoints(array $modules, array $activeQuestions, array $examPoolIds): array
	{
		$activeById = $activeQuestions;
		$examPools = array_fill_keys($examPoolIds, true);
		$out = [];
		foreach ($modules as $module) {
			if ($module->getKind() !== 'lesson') {
				continue;
			}
			$payload = json_decode((string)$module->getPayloadJson(), true);
			$segments = is_array($payload['segments'] ?? null) ? $payload['segments'] : [];
			foreach ($segments as $index => $segment) {
				if (!is_array($segment) || ($segment['type'] ?? null) !== 'checkpoint') {
					continue;
				}
				$questionIds = is_array($segment['question_ids'] ?? null) ? $segment['question_ids'] : [];
				foreach ($questionIds as $questionId) {
					$qid = (int)$questionId;
					$question = $activeById[$qid] ?? null;
					if ($question === null) {
						$reason = 'missing_or_inactive';
					} elseif (isset($examPools[$question['pool_id']])) {
						$reason = 'exam_pool_question';
					} else {
						continue;
					}
					$out[] = [
						'module_id' => (int)$module->getId(),
						'module_title' => (string)$module->getTitle(),
						'segment_index' => (int)$index,
						'question_id' => $qid,
						'reason' => $reason,
						'warning' => 'checkpoint_broken',
					];
				}
			}
		}
		return $out;
	}

	private function storeCache(int $courseId, array $payload, \DateTimeImmutable $generatedAt): void
	{
		$lockKey = 'learncheck-blueprint-' . $courseId;
		$this->locking->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE, 'blueprint projection cache write');
		try {
			$row = $this->cache->findByCourse($courseId) ?? new BlueprintCache();
			if ($row->getId() === null) {
				$row->setCourseId($courseId);
			}
			$row->setPayloadJson(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			$row->setGeneratedAt(\DateTime::createFromImmutable($generatedAt));
			if ($row->getId() === null) {
				$this->cache->insert($row);
			} else {
				$this->cache->update($row);
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/** @return array<string,mixed> */
	private function errorPayload(\DateTimeImmutable $generatedAt): array
	{
		return [
			'generated_at' => $generatedAt->format(\DATE_ATOM),
			'status' => 'error',
			'objectives' => [],
			'course_warnings' => [],
			'exam_warnings' => [],
			'broken_checkpoints' => [],
			'unmapped_exam_weight' => 0.0,
			'unmapped_exam_percent' => null,
			'stale' => false,
			'error_code' => 'blueprint_calculation_failed',
		];
	}

	/** @return array<string,mixed>|null */
	private function cachedPayloadSafely(int $courseId): ?array
	{
		try {
			return $this->cachedPayload($courseId);
		} catch (\Throwable $cacheReadFailure) {
			$this->logger->warning('learncheck blueprint cached fallback unreadable', [
				'app' => 'learncheck',
				'course_id' => $courseId,
				'exception' => $cacheReadFailure,
			]);
			return null;
		}
	}

	/** @return array<string,mixed>|null */
	private function cachedPayload(int $courseId): ?array
	{
		$row = $this->cache->findByCourse($courseId);
		if ($row === null) {
			return null;
		}
		$payload = json_decode((string)$row->getPayloadJson(), true);
		return is_array($payload) ? $payload : null;
	}
}
