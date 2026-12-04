<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\Objective;
use OCA\LearnCheck\Db\ObjectiveLink;
use OCA\LearnCheck\Db\ObjectiveLinkMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Db\ObjectivePrereq;
use OCA\LearnCheck\Db\ObjectivePrereqMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;

/**
 * Learnability FM-01: course-local objective backbone.
 *
 * This service is the single writer for lrc_objective, lrc_objlink and
 * lrc_objprereq. Every mutation is guarded by the objective revision token;
 * prerequisite graph edits are additionally serialized per course because a
 * cycle check is inherently multi-row.
 */
class ObjectiveService
{
	private const TARGET_TYPES = ['question', 'module', 'pool'];

	public function __construct(
		private readonly ObjectiveMapper $objectives,
		private readonly ObjectiveLinkMapper $links,
		private readonly ObjectivePrereqMapper $prereqs,
		private readonly CourseService $courses,
		private readonly QuestionMapper $questions,
		private readonly PoolMapper $pools,
		private readonly ModuleMapper $modules,
		private readonly IDBConnection $db,
		private readonly ILockingProvider $locking,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listForUser(string $uid, int $courseId): array
	{
		$course = $this->courses->requireVisible($uid, $courseId);
		$activeOnly = !$this->courses->canEdit($uid, $course);
		$objectives = $this->objectives->findByCourse($courseId, $activeOnly);
		$ids = array_map(static fn (Objective $o): int => (int)$o->getId(), $objectives);
		$linksByObjective = [];
		foreach ($this->links->findByObjectives($ids) as $link) {
			$linksByObjective[(int)$link->getObjectiveId()][] = $this->linkOut($link);
		}
		$prereqRows = $this->prereqs->findByCourse($courseId);
		$prereqMap = [];
		foreach ($prereqRows as $row) {
			$prereqMap[(int)$row->getObjectiveId()][] = (int)$row->getPrereqObjectiveId();
		}
		return array_map(
			fn (Objective $o): array => $this->objectiveOut($o, $linksByObjective[(int)$o->getId()] ?? [], $prereqMap[(int)$o->getId()] ?? []),
			$objectives
		);
	}

	public function getForUser(string $uid, int $objectiveId): array
	{
		$objective = $this->requireVisibleObjective($uid, $objectiveId);
		$links = array_map(fn (ObjectiveLink $l): array => $this->linkOut($l), $this->links->findByObjective($objectiveId));
		$prereqIds = array_map(static fn (ObjectivePrereq $p): int => (int)$p->getPrereqObjectiveId(), $this->prereqs->findByObjective($objectiveId));
		return $this->objectiveOut($objective, $links, $prereqIds);
	}

	public function create(string $uid, int $courseId, array $data): array
	{
		$this->courses->requireEditable($uid, $courseId);
		$title = $this->validTitle($data['title'] ?? null);
		$statement = $this->validLearnerStatement($data['learner_statement'] ?? null);
		$this->assertTitleAvailable($courseId, $title);
		$fields = [
			'description' => array_key_exists('description', $data) && $data['description'] !== null ? trim((string)$data['description']) : null,
			'parent_objective_id' => $this->validParent($courseId, null, $data['parent_objective_id'] ?? null),
			'position' => $this->optionalInt($data, 'position', 0, 0, 100000),
			'mastery_threshold' => $this->optionalInt($data, 'mastery_threshold', 80, 1, 100),
			'blueprint_weight' => $this->optionalNullableInt($data, 'blueprint_weight', 1, 100),
			'source_ref' => array_key_exists('source_ref', $data) && $data['source_ref'] !== null ? substr(trim((string)$data['source_ref']), 0, 191) : null,
		];

		$lockKey = $this->lockKey($courseId);
		$this->locking->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE, 'objective create');
		$this->db->beginTransaction();
		try {
			// Recheck inside the course-scoped mutation serialization; the unique
			// index remains the final authority across crashed/out-of-band writers.
			$this->assertTitleAvailable($courseId, $title);
			if ($fields['parent_objective_id'] !== null) {
				$this->validParent($courseId, null, $fields['parent_objective_id']);
			}
			$objective = new Objective();
			$objective->setCourseId($courseId);
			$objective->setTitle($title);
			$objective->setLearnerStatement($statement);
			$objective->setDescription($fields['description']);
			$objective->setParentObjectiveId($fields['parent_objective_id']);
			$objective->setPosition($fields['position']);
			$objective->setMasteryThreshold($fields['mastery_threshold']);
			$objective->setBlueprintWeight($fields['blueprint_weight']);
			$objective->setActive(1);
			$objective->setRevision(1);
			$objective->setSourceRef($fields['source_ref']);
			$objective = $this->objectives->insert($objective);
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			if ($this->isUniqueViolation($e)) {
				throw new ValidationException(['title' => 'An objective with this title already exists in this course.'], 'objective_title_duplicate');
			}
			throw $e;
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return $this->objectiveOut($objective, [], []);
	}

	public function update(string $uid, int $objectiveId, array $data): array
	{
		$objective = $this->requireEditableObjective($uid, $objectiveId);
		$courseId = (int)$objective->getCourseId();
		$expected = $this->expectedRevision($data);
		$mutable = ['title', 'learner_statement', 'description', 'parent_objective_id', 'position', 'mastery_threshold', 'blueprint_weight', 'active'];
		if (!array_intersect($mutable, array_keys($data))) {
			throw new ValidationException(['expected_revision' => 'at least one mutable field required']);
		}

		$fields = [];
		if (array_key_exists('title', $data)) {
			$fields['title'] = $this->validTitle($data['title']);
			$this->assertTitleAvailable($courseId, $fields['title'], $objectiveId);
		}
		if (array_key_exists('learner_statement', $data)) {
			$fields['learner_statement'] = $this->validLearnerStatement($data['learner_statement']);
		}
		if (array_key_exists('description', $data)) {
			$fields['description'] = $data['description'] === null ? null : trim((string)$data['description']);
		}
		if (array_key_exists('parent_objective_id', $data)) {
			$fields['parent_objective_id'] = $this->validParent($courseId, $objectiveId, $data['parent_objective_id']);
		}
		if (array_key_exists('position', $data)) {
			$fields['position'] = $this->requiredInt($data, 'position', 0, 100000);
		}
		if (array_key_exists('mastery_threshold', $data)) {
			$fields['mastery_threshold'] = $this->requiredInt($data, 'mastery_threshold', 1, 100);
		}
		if (array_key_exists('blueprint_weight', $data)) {
			$fields['blueprint_weight'] = $data['blueprint_weight'] === null || $data['blueprint_weight'] === ''
				? null
				: $this->requiredInt($data, 'blueprint_weight', 1, 100);
		}
		if (array_key_exists('active', $data)) {
			$fields['active'] = $this->boolish($data['active']) ? 1 : 0;
		}

		$lockKey = $this->lockKey($courseId);
		$this->locking->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE, 'objective update');
		try {
			if (array_key_exists('title', $fields)) {
				$this->assertTitleAvailable($courseId, $fields['title'], $objectiveId);
			}
			if (array_key_exists('parent_objective_id', $fields) && $fields['parent_objective_id'] !== null) {
				$this->validParent($courseId, $objectiveId, $fields['parent_objective_id']);
			}
			if (!$this->objectives->applyCas($objectiveId, $expected, $fields)) {
				throw $this->conflict();
			}
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return $this->getForUser($uid, $objectiveId);
	}

	/** @return array{deleted:bool,archived:bool,objective?:array<string,mixed>} */
	public function delete(string $uid, int $objectiveId, array $data): array
	{
		$objective = $this->requireEditableObjective($uid, $objectiveId);
		$courseId = (int)$objective->getCourseId();
		$expected = $this->expectedRevision($data);
		$lockKey = $this->lockKey($courseId);
		$this->locking->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE, 'objective delete');
		$this->db->beginTransaction();
		try {
			// Count dependents only after the course mutation lock is held. A
			// prerequisite edge on another objective can otherwise appear in the
			// acquire gap without changing this objective's revision.
			$linkCount = $this->links->countByObjective($objectiveId);
			$prereqCount = $this->prereqs->countInvolvingObjective($objectiveId);
			$childCount = $this->objectives->countChildren($objectiveId);
			$evidenceCount = $this->evidenceCount($objectiveId);
			$hardDelete = $linkCount === 0 && $prereqCount === 0 && $childCount === 0 && $evidenceCount === 0;
			if ($hardDelete) {
				if (!$this->objectives->deleteCas($objectiveId, $expected)) {
					throw $this->conflict();
				}
				$this->db->commit();
				return ['deleted' => true, 'archived' => false];
			}
			if (!$this->objectives->applyCas($objectiveId, $expected, ['active' => 0])) {
				throw $this->conflict();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return [
			'deleted' => false,
			'archived' => true,
			'objective' => $this->getForUser($uid, $objectiveId),
		];
	}

	/** @return list<array<string,mixed>> */
	public function replaceLinks(string $uid, int $objectiveId, array $data): array
	{
		$objective = $this->requireEditableObjective($uid, $objectiveId);
		$courseId = (int)$objective->getCourseId();
		$expected = $this->expectedRevision($data);
		$rows = $this->normalizedLinks($courseId, $data['links'] ?? null);

		$lockKey = $this->lockKey($courseId);
		$this->locking->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE, 'objective links replace');
		$this->db->beginTransaction();
		try {
			if (!$this->objectives->incrementRevisionCas($objectiveId, $expected)) {
				throw $this->conflict();
			}
			$this->links->deleteByObjective($objectiveId);
			foreach ($rows as $row) {
				$link = new ObjectiveLink();
				$link->setCourseId($courseId);
				$link->setObjectiveId($objectiveId);
				$link->setTargetType($row['target_type']);
				$link->setTargetId($row['target_id']);
				$link->setWeight($row['weight']);
				$this->links->insert($link);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return array_map(fn (ObjectiveLink $l): array => $this->linkOut($l), $this->links->findByObjective($objectiveId));
	}

	/** @return list<int> */
	public function replacePrereqs(string $uid, int $objectiveId, array $data): array
	{
		$objective = $this->requireEditableObjective($uid, $objectiveId);
		$courseId = (int)$objective->getCourseId();
		$expected = $this->expectedRevision($data);
		$ids = $this->normalizedPrereqIds($courseId, $objectiveId, $data['prereq_objective_ids'] ?? null);
		$this->assertNoCycle($courseId, $objectiveId, $ids);

		$lockKey = $this->lockKey($courseId);
		$this->locking->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE, 'objective prerequisites replace');
		$this->db->beginTransaction();
		try {
			// Revalidate under the course mutation lock; prerequisite edits on
			// sibling objectives are serialized by the same key.
			$this->assertNoCycle($courseId, $objectiveId, $ids);
			if (!$this->objectives->incrementRevisionCas($objectiveId, $expected)) {
				throw $this->conflict();
			}
			$this->prereqs->deleteByObjective($objectiveId);
			foreach ($ids as $prereqId) {
				$row = new ObjectivePrereq();
				$row->setCourseId($courseId);
				$row->setObjectiveId($objectiveId);
				$row->setPrereqObjectiveId($prereqId);
				$this->prereqs->insert($row);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
		return $ids;
	}

	/** @param list<array<string,mixed>> $links @param list<int> $prereqIds @return array<string,mixed> */
	public function objectiveOut(Objective $o, array $links = [], array $prereqIds = []): array
	{
		return [
			'id' => (int)$o->getId(),
			'course_id' => (int)$o->getCourseId(),
			'title' => (string)$o->getTitle(),
			'learner_statement' => (string)$o->getLearnerStatement(),
			'description' => $o->getDescription(),
			'parent_objective_id' => $o->getParentObjectiveId(),
			'position' => (int)$o->getPosition(),
			'mastery_threshold' => (int)$o->getMasteryThreshold(),
			'blueprint_weight' => $o->getBlueprintWeight(),
			'active' => (int)$o->getActive() === 1,
			'revision' => (int)$o->getRevision(),
			'created_at' => $o->getCreatedAt()?->format(\DATE_ATOM),
			'updated_at' => $o->getUpdatedAt()?->format(\DATE_ATOM),
			'links' => array_values($links),
			'prereq_objective_ids' => array_values($prereqIds),
		];
	}

	private function linkOut(ObjectiveLink $link): array
	{
		return [
			'target_type' => (string)$link->getTargetType(),
			'target_id' => (int)$link->getTargetId(),
			'weight' => (int)$link->getWeight(),
		];
	}

	private function requireVisibleObjective(string $uid, int $objectiveId): Objective
	{
		$objective = $this->objectives->findById($objectiveId);
		if ($objective === null) {
			throw new NotFoundException();
		}
		$course = $this->courses->requireVisible($uid, (int)$objective->getCourseId());
		if ((int)$objective->getActive() !== 1 && !$this->courses->canEdit($uid, $course)) {
			throw new NotFoundException();
		}
		return $objective;
	}

	private function requireEditableObjective(string $uid, int $objectiveId): Objective
	{
		$objective = $this->objectives->findById($objectiveId);
		if ($objective === null) {
			throw new NotFoundException();
		}
		$this->courses->requireEditable($uid, (int)$objective->getCourseId());
		return $objective;
	}

	private function validTitle(mixed $value): string
	{
		if (!is_scalar($value)) {
			throw new ValidationException(['title' => 'title required']);
		}
		$title = trim((string)$value);
		if ($title === '' || mb_strlen($title) > 191) {
			throw new ValidationException(['title' => 'title length must be 1–191 characters']);
		}
		return $title;
	}

	private function validLearnerStatement(mixed $value): string
	{
		if (!is_scalar($value)) {
			throw new ValidationException(['learner_statement' => 'learner statement required']);
		}
		$statement = trim((string)$value);
		if ($statement === '' || mb_strlen($statement) > 500) {
			throw new ValidationException(['learner_statement' => 'learner statement length must be 1–500 characters']);
		}
		return $statement;
	}

	private function validParent(int $courseId, ?int $objectiveId, mixed $value): ?int
	{
		if ($value === null || $value === '') {
			return null;
		}
		$id = $this->positiveIntValue($value, 'parent_objective_id');
		if ($objectiveId !== null && $id === $objectiveId) {
			throw new ValidationException(['parent_objective_id' => 'objective cannot be its own parent']);
		}
		$parent = $this->objectives->findById($id);
		if ($parent === null || (int)$parent->getCourseId() !== $courseId) {
			throw new ValidationException(['parent_objective_id' => 'parent objective must belong to the same course']);
		}
		return $id;
	}

	private function assertTitleAvailable(int $courseId, string $title, ?int $excludeId = null): void
	{
		$existing = $this->objectives->findByTitle($courseId, $title);
		if ($existing !== null && (int)$existing->getId() !== $excludeId) {
			throw new ValidationException(['title' => 'An objective with this title already exists in this course.'], 'objective_title_duplicate');
		}
	}

	private function expectedRevision(array $data): int
	{
		if (!array_key_exists('expected_revision', $data)) {
			throw new ValidationException(['expected_revision' => 'expected_revision required']);
		}
		return $this->positiveIntValue($data['expected_revision'], 'expected_revision');
	}

	private function positiveIntValue(mixed $value, string $field): int
	{
		if (is_int($value)) {
			$out = $value;
		} elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
			$out = (int)$value;
		} else {
			throw new ValidationException([$field => 'positive integer required']);
		}
		if ($out < 1) {
			throw new ValidationException([$field => 'positive integer required']);
		}
		return $out;
	}

	private function requiredInt(array $data, string $field, int $min, int $max): int
	{
		if (!array_key_exists($field, $data)) {
			throw new ValidationException([$field => 'integer required']);
		}
		$raw = $data[$field];
		if (is_int($raw)) {
			$value = $raw;
		} elseif (is_string($raw) && preg_match('/^-?\d+$/', $raw) === 1) {
			$value = (int)$raw;
		} else {
			throw new ValidationException([$field => 'integer required']);
		}
		if ($value < $min || $value > $max) {
			throw new ValidationException([$field => 'integer outside allowed range']);
		}
		return $value;
	}

	private function optionalInt(array $data, string $field, int $default, int $min, int $max): int
	{
		return array_key_exists($field, $data) ? $this->requiredInt($data, $field, $min, $max) : $default;
	}

	private function optionalNullableInt(array $data, string $field, int $min, int $max): ?int
	{
		if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
			return null;
		}
		return $this->requiredInt($data, $field, $min, $max);
	}

	private function boolish(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return $value !== 0;
		}
		if (is_string($value)) {
			return !in_array(strtolower(trim($value)), ['', '0', 'false', 'no', 'off'], true);
		}
		return (bool)$value;
	}

	/** @return list<array{target_type:string,target_id:int,weight:int}> */
	private function normalizedLinks(int $courseId, mixed $raw): array
	{
		if (!is_array($raw)) {
			throw new ValidationException(['links' => 'links array required']);
		}
		$deduped = [];
		foreach ($raw as $index => $row) {
			if (!is_array($row)) {
				throw new ValidationException(['links' => 'each link must be an object']);
			}
			$type = is_scalar($row['target_type'] ?? null) ? trim((string)$row['target_type']) : '';
			if (!in_array($type, self::TARGET_TYPES, true)) {
				throw new ValidationException(['target_type' => 'question, module or pool required']);
			}
			$targetId = $this->positiveIntValue($row['target_id'] ?? null, 'target_id');
			$weight = array_key_exists('weight', $row)
				? $this->positiveIntValue($row['weight'], 'weight')
				: 1;
			if ($weight > 5) {
				throw new ValidationException(['weight' => 'weight must be 1–5']);
			}
			$this->assertTargetInCourse($courseId, $type, $targetId);
			// Last duplicate wins exactly as specified; insertion order after the
			// deterministic sort is stable and therefore replayable.
			$deduped[$type . ':' . $targetId] = ['target_type' => $type, 'target_id' => $targetId, 'weight' => $weight];
		}
		$rows = array_values($deduped);
		usort($rows, static fn (array $a, array $b): int => [$a['target_type'], $a['target_id']] <=> [$b['target_type'], $b['target_id']]);
		return $rows;
	}

	private function assertTargetInCourse(int $courseId, string $type, int $targetId): void
	{
		if ($type === 'question') {
			$question = $this->questions->findById($targetId);
			$pool = $question === null ? null : $this->pools->findById((int)$question->getPoolId());
			if ($question === null || $pool === null || (int)$pool->getCourseId() !== $courseId) {
				throw new ValidationException(['target_id' => 'target must belong to the same course']);
			}
			return;
		}
		if ($type === 'module') {
			$module = $this->modules->findById($targetId);
			if ($module === null || (int)$module->getCourseId() !== $courseId) {
				throw new ValidationException(['target_id' => 'target must belong to the same course']);
			}
			return;
		}
		$pool = $this->pools->findById($targetId);
		if ($pool === null || (int)$pool->getCourseId() !== $courseId) {
			throw new ValidationException(['target_id' => 'target must belong to the same course']);
		}
	}

	/** @return list<int> */
	private function normalizedPrereqIds(int $courseId, int $objectiveId, mixed $raw): array
	{
		if (!is_array($raw)) {
			throw new ValidationException(['prereq_objective_ids' => 'prerequisite id array required']);
		}
		$ids = [];
		foreach ($raw as $value) {
			$id = $this->positiveIntValue($value, 'prereq_objective_ids');
			if ($id === $objectiveId) {
				throw new ValidationException(['prereq_objective_ids' => 'objective cannot require itself']);
			}
			$prereq = $this->objectives->findById($id);
			if ($prereq === null || (int)$prereq->getCourseId() !== $courseId) {
				throw new ValidationException(['prereq_objective_ids' => 'prerequisites must belong to the same course']);
			}
			$ids[$id] = $id;
		}
		$out = array_values($ids);
		sort($out, SORT_NUMERIC);
		return $out;
	}

	/** @param list<int> $newPrereqIds */
	private function assertNoCycle(int $courseId, int $objectiveId, array $newPrereqIds): void
	{
		$edges = [];
		foreach ($this->prereqs->findByCourse($courseId) as $row) {
			$from = (int)$row->getObjectiveId();
			if ($from !== $objectiveId) {
				$edges[$from][] = (int)$row->getPrereqObjectiveId();
			}
		}
		$edges[$objectiveId] = $newPrereqIds;

		foreach ($newPrereqIds as $start) {
			$stack = [$start];
			$seen = [];
			while ($stack !== []) {
				$current = array_pop($stack);
				if ($current === $objectiveId) {
					throw new DomainException('objective_prereq_cycle', 'objective prerequisite cycle', 422, ['prereq_objective_ids' => 'objective_prereq_cycle']);
				}
				if (isset($seen[$current])) {
					continue;
				}
				$seen[$current] = true;
				foreach ($edges[$current] ?? [] as $next) {
					$stack[] = $next;
				}
			}
		}
	}

	private function evidenceCount(int $objectiveId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from('lrc_objmast')
			->where($qb->expr()->eq('objective_id', $qb->createNamedParameter($objectiveId, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function conflict(): DomainException
	{
		return new DomainException('conflict_stale_objective', 'The objective changed in another session. Reload it and apply your change again.', 409);
	}

	private function lockKey(int $courseId): string
	{
		return 'learncheck-objectives-' . $courseId;
	}

	private function isUniqueViolation(\Throwable $e): bool
	{
		$message = strtolower($e->getMessage());
		return str_contains($message, 'duplicate entry')
			|| str_contains($message, 'duplicate key')
			|| str_contains($message, 'unique constraint');
	}
}
