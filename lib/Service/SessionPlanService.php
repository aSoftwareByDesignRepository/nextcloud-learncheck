<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\Objective;
use OCA\LearnCheck\Db\ObjectiveLinkMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Db\ObjectivePrereqMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Support\SessionPlanner;
use OCP\IDBConnection;

/**
 * Learnability FM-04: transparent adaptive session planner.
 *
 * The endpoint is deliberately read-only. It composes a deterministic snapshot
 * from immutable response facts, current cardstate, objective configuration and
 * the current mastery projection; it never mutates attempts, cardstate,
 * mastery, obligations, or any other learner state.
 */
class SessionPlanService
{
	private const MODES = ['guided', 'normal', 'challenge'];

	public function __construct(
		private readonly CourseService $courses,
		private readonly ModuleService $moduleService,
		private readonly PoolMapper $pools,
		private readonly ObjectiveMapper $objectives,
		private readonly ObjectiveLinkMapper $links,
		private readonly ObjectivePrereqMapper $prereqs,
		private readonly MasteryProjectionService $mastery,
		private readonly UserClock $clock,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * @return array<string,mixed> §11.4 session_plan wire object
	 */
	public function planForUser(
		string $uid,
		int $courseId,
		int $size = 10,
		string $mode = 'normal',
		?int $moduleId = null,
		?int $poolId = null,
		?int $objectiveId = null,
		bool $includePrereqs = false,
		?\DateTimeImmutable $generatedAt = null,
	): array {
		$course = $this->courses->requireVisible($uid, $courseId);
		if ($size < 1 || $size > 100) {
			throw new ValidationException(['size' => 'integer 1..100']);
		}
		if (!in_array($mode, self::MODES, true)) {
			throw new ValidationException(['mode' => 'guided|normal|challenge']);
		}
		foreach (['module_id' => $moduleId, 'pool_id' => $poolId, 'objective_id' => $objectiveId] as $field => $value) {
			if ($value !== null && $value < 1) {
				throw new ValidationException([$field => 'positive integer expected']);
			}
		}

		$generatedAt = ($generatedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
			->setTimezone(new \DateTimeZone('UTC'));
		$generatedUnix = $generatedAt->getTimestamp();
		$examPoolIds = array_fill_keys($this->moduleService->examPoolIds($courseId), true);

		$modulePoolId = null;
		if ($moduleId !== null) {
			$module = $this->moduleService->requireModule($uid, $moduleId);
			if ((int)$module->getCourseId() !== $courseId) {
				throw new ValidationException(['module_id' => 'quiz module in this course expected']);
			}
			if ($module->getKind() !== 'quiz' || $module->getRefPoolId() === null) {
				// Exams are called out by the contract; lessons/acks are equally
				// invalid because they do not define a practice pool scope.
				throw new ValidationException(['module_id' => 'quiz module in this course expected']);
			}
			$modulePoolId = (int)$module->getRefPoolId();
		}

		$scopedPool = null;
		if ($poolId !== null) {
			$scopedPool = $this->pools->findById($poolId);
			if ($scopedPool === null || (int)$scopedPool->getCourseId() !== $courseId || isset($examPoolIds[$poolId])) {
				throw new ValidationException(['pool_id' => 'practice pool in this course expected']);
			}
		}
		if ($modulePoolId !== null && isset($examPoolIds[$modulePoolId])) {
			throw new ValidationException(['module_id' => 'exam modules cannot seed practice plans']);
		}

		$objectiveRows = $this->objectives->findByCourse($courseId, false);
		$objectiveById = [];
		foreach ($objectiveRows as $objective) {
			$objectiveById[(int)$objective->getId()] = $objective;
		}
		if ($objectiveId !== null && !isset($objectiveById[$objectiveId])) {
			throw new ValidationException(['objective_id' => 'objective in this course expected']);
		}

		$questionRows = $this->questionRows($courseId);
		$structuralRows = [];
		foreach ($questionRows as $row) {
			if ($modulePoolId !== null && (int)$row['pool_id'] !== $modulePoolId) {
				continue;
			}
			if ($poolId !== null && (int)$row['pool_id'] !== $poolId) {
				continue;
			}
			$structuralRows[] = $row;
		}

		$excludedExam = 0;
		$excludedInactive = 0;
		$eligibleRows = [];
		foreach ($structuralRows as $row) {
			if (isset($examPoolIds[(int)$row['pool_id']])) {
				$excludedExam++;
				continue;
			}
			if ((int)$row['active'] !== 1) {
				$excludedInactive++;
				continue;
			}
			$eligibleRows[] = $row;
		}

		$objectiveMap = $this->questionObjectiveMap($courseId, $questionRows, $objectiveRows);
		if ($objectiveId !== null) {
			$wantedObjectives = $this->expandedObjectiveFilter($objectiveId, $includePrereqs, $courseId);
			$eligibleRows = array_values(array_filter($eligibleRows, static function (array $row) use ($objectiveMap, $wantedObjectives): bool {
				$linked = $objectiveMap[(int)$row['id']] ?? [];
				return array_intersect($wantedObjectives, $linked) !== [];
			}));
		}

		$responseFacts = $this->responseFacts($uid, $courseId);
		$cardstates = $this->cardstates($uid, $courseId);
		$objectiveStates = $this->objectiveStates($uid, $courseId, $objectiveRows, $generatedAt);

		$candidates = [];
		foreach ($eligibleRows as $row) {
			$qid = (int)$row['id'];
			$state = $cardstates[$qid] ?? null;
			$candidates[] = [
				'question_id' => $qid,
				'pool_id' => (int)$row['pool_id'],
				'objective_ids' => $objectiveMap[$qid] ?? [],
				'recall_first' => (int)$row['recall_first'] === 1,
				'has_response' => isset($responseFacts[$qid]),
				'due_at_unix' => $state['due_at_unix'] ?? null,
				'difficulty' => $state['difficulty'] ?? null,
			];
		}

		$cap = null;
		$capPoolId = $poolId ?? $modulePoolId;
		if ($capPoolId !== null) {
			$pool = $this->pools->findById($capPoolId);
			if ($pool !== null && $pool->getSessionCap() !== null) {
				$cap = max(1, (int)$pool->getSessionCap());
			}
		}
		$effectiveSize = $cap === null ? $size : min($size, $cap);
		$availableAtRequested = min(count($candidates), $size);
		$availableAtEffective = min(count($candidates), $effectiveSize);
		$capTruncated = max(0, $availableAtRequested - $availableAtEffective);

		return SessionPlanner::compose([
			'user_id' => $uid,
			'course_id' => $courseId,
			'user_local_day' => $this->clock->dayFor($uid, $generatedAt),
			'requested_size' => $size,
			'effective_size' => $effectiveSize,
			'mode' => $mode,
			'module_id' => $moduleId,
			'pool_id' => $poolId,
			'objective_id' => $objectiveId,
			'include_prereqs' => $includePrereqs,
			'generated_at_unix' => $generatedUnix,
			'adaptive' => (int)$course->getAdaptivePractice() === 1,
			'interleave' => (int)$course->getInterleave() === 1,
			'scope_recall_first' => $scopedPool !== null && (int)$scopedPool->getRecallFirst() === 1,
			'candidates' => $candidates,
			'objective_states' => $objectiveStates,
			'cap_truncated' => $capTruncated,
			'excluded' => [
				'exam_pool_questions' => $excludedExam,
				'inactive_questions' => $excludedInactive,
			],
		]);
	}

	/** @return list<array{id:int,pool_id:int,active:int,recall_first:int}> deterministic id order */
	private function questionRows(int $courseId): array
	{
		$rows = $this->db->executeQuery(
			'SELECT q.id, q.pool_id, q.active, p.recall_first'
			. ' FROM *PREFIX*lrc_question q JOIN *PREFIX*lrc_pool p ON p.id = q.pool_id'
			. ' WHERE p.course_id = ? ORDER BY q.id ASC',
			[$courseId]
		)->fetchAll();
		return array_map(static fn (array $row): array => [
			'id' => (int)$row['id'],
			'pool_id' => (int)$row['pool_id'],
			'active' => (int)$row['active'],
			'recall_first' => (int)$row['recall_first'],
		], $rows);
	}

	/**
	 * Expand direct question, pool and module objective links to question ids.
	 * Module links mean the module's referenced pool for practice evidence;
	 * lesson links remain instructional metadata and do not create practice
	 * evidence by themselves.
	 *
	 * @param list<array{id:int,pool_id:int,active:int,recall_first:int}> $questionRows
	 * @param list<Objective> $objectives
	 * @return array<int,list<int>> question id → sorted objective ids
	 */
	private function questionObjectiveMap(int $courseId, array $questionRows, array $objectives): array
	{
		$objectiveIds = array_map(static fn (Objective $objective): int => (int)$objective->getId(), $objectives);
		$out = [];
		if ($objectiveIds === []) {
			return $out;
		}
		$modulePool = [];
		foreach ($this->moduleService->listForCourseInternal($courseId) as $module) {
			if ($module instanceof Module && $module->getRefPoolId() !== null) {
				$modulePool[(int)$module->getId()] = (int)$module->getRefPoolId();
			}
		}
		foreach ($this->links->findByObjectives($objectiveIds) as $link) {
			$objectiveId = (int)$link->getObjectiveId();
			$targetType = (string)$link->getTargetType();
			$targetId = (int)$link->getTargetId();
			foreach ($questionRows as $row) {
				$matches = match ($targetType) {
					'question' => (int)$row['id'] === $targetId,
					'pool' => (int)$row['pool_id'] === $targetId,
					'module' => isset($modulePool[$targetId]) && (int)$row['pool_id'] === $modulePool[$targetId],
					default => false,
				};
				if ($matches) {
					$out[(int)$row['id']][$objectiveId] = true;
				}
			}
		}
		foreach ($out as $questionId => $set) {
			$ids = array_map('intval', array_keys($set));
			sort($ids, SORT_NUMERIC);
			$out[$questionId] = $ids;
		}
		return $out;
	}

	/** @return list<int> objective plus transitive prerequisites */
	private function expandedObjectiveFilter(int $objectiveId, bool $includePrereqs, int $courseId): array
	{
		$wanted = [$objectiveId => true];
		if (!$includePrereqs) {
			return [$objectiveId];
		}
		$prereqMap = [];
		foreach ($this->prereqs->findByCourse($courseId) as $row) {
			$prereqMap[(int)$row->getObjectiveId()][] = (int)$row->getPrereqObjectiveId();
		}
		$stack = [$objectiveId];
		while ($stack !== []) {
			$current = array_pop($stack);
			foreach ($prereqMap[$current] ?? [] as $prereqId) {
				if (!isset($wanted[$prereqId])) {
					$wanted[$prereqId] = true;
					$stack[] = $prereqId;
				}
			}
		}
		$ids = array_map('intval', array_keys($wanted));
		sort($ids, SORT_NUMERIC);
		return $ids;
	}

	/** @return array<int,bool> question id → at least one response fact exists */
	private function responseFacts(string $uid, int $courseId): array
	{
		$rows = $this->db->executeQuery(
			'SELECT DISTINCT r.question_id FROM *PREFIX*lrc_response r'
			. ' JOIN *PREFIX*lrc_question q ON q.id = r.question_id'
			. ' JOIN *PREFIX*lrc_pool p ON p.id = q.pool_id'
			. ' WHERE r.user_id = ? AND p.course_id = ?',
			[$uid, $courseId]
		)->fetchAll();
		$out = [];
		foreach ($rows as $row) {
			$out[(int)$row['question_id']] = true;
		}
		return $out;
	}

	/** @return array<int,array{due_at_unix:?int,difficulty:?float}> */
	private function cardstates(string $uid, int $courseId): array
	{
		$rows = $this->db->executeQuery(
			'SELECT c.question_id, c.due_at, c.difficulty FROM *PREFIX*lrc_cardstate c'
			. ' JOIN *PREFIX*lrc_question q ON q.id = c.question_id'
			. ' JOIN *PREFIX*lrc_pool p ON p.id = q.pool_id'
			. ' WHERE c.user_id = ? AND p.course_id = ?',
			[$uid, $courseId]
		)->fetchAll();
		$out = [];
		foreach ($rows as $row) {
			$out[(int)$row['question_id']] = [
				'due_at_unix' => $this->unixOrNull($row['due_at']),
				'difficulty' => $row['difficulty'] === null ? null : (float)$row['difficulty'],
			];
		}
		return $out;
	}

	/**
	 * Current pure mastery projection keyed by objective. `project` is the
	 * non-persisting calculation path; this planner must stay side-effect-free.
	 *
	 * @param list<Objective> $objectives
	 * @return array<int,array{state:string,mastery_score:?float,threshold:int,archived:bool}>
	 */
	private function objectiveStates(string $uid, int $courseId, array $objectives, \DateTimeImmutable $asOf): array
	{
		$projectionRows = [];
		foreach ($this->mastery->project($uid, $courseId, $asOf)['output']['objectives'] as $row) {
			$projectionRows[(int)$row['objective_id']] = $row;
		}
		$out = [];
		foreach ($objectives as $objective) {
			$objectiveId = (int)$objective->getId();
			$projection = $projectionRows[$objectiveId] ?? [];
			$out[$objectiveId] = [
				'state' => (string)($projection['state'] ?? 'not_started'),
				'mastery_score' => array_key_exists('mastery_score', $projection) ? $projection['mastery_score'] : null,
				'threshold' => (int)$objective->getMasteryThreshold(),
				'archived' => (int)$objective->getActive() !== 1,
			];
		}
		return $out;
	}

	private function unixOrNull(mixed $value): ?int
	{
		if ($value === null || $value === '') {
			return null;
		}
		if ($value instanceof \DateTimeInterface) {
			return $value->getTimestamp();
		}
		return (new \DateTimeImmutable((string)$value))->getTimestamp();
	}
}
