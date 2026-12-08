<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<ObjectiveLink>
 */
class ObjectiveLinkMapper extends LrcMapper
{
	public const TABLE = 'lrc_objlink';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, ObjectiveLink::class);
	}

	/** @return list<ObjectiveLink> */
	public function findByObjective(int $objectiveId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('objective_id', $qb->createNamedParameter($objectiveId, IQueryBuilder::PARAM_INT)))
			->orderBy('target_type', 'ASC')->addOrderBy('target_id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @param list<int> $objectiveIds @return list<ObjectiveLink> */
	public function findByObjectives(array $objectiveIds): array
	{
		if ($objectiveIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('objective_id', $qb->createNamedParameter(array_map('intval', $objectiveIds), IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('objective_id', 'ASC')->addOrderBy('target_type', 'ASC')->addOrderBy('target_id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Lean row projection for read-heavy expansion paths (mastery projection,
	 * session-plan objective map). Avoids hydrating one entity per link at
	 * course scale; same ordering contract as findByObjectives.
	 *
	 * @param list<int> $objectiveIds
	 * @return list<array{objective_id:int,target_type:string,target_id:int,weight:int}>
	 */
	public function findRowsByObjectives(array $objectiveIds): array
	{
		if ($objectiveIds === []) {
			return [];
		}
		$rows = $this->db->executeQuery(
			'SELECT objective_id, target_type, target_id, weight FROM *PREFIX*' . $this->getTableName()
			. ' WHERE objective_id IN (' . implode(',', array_map('intval', $objectiveIds)) . ')'
			. ' ORDER BY objective_id ASC, target_type ASC, target_id ASC'
		)->fetchAll();
		return array_map(static fn (array $row): array => [
			'objective_id' => (int)$row['objective_id'],
			'target_type' => (string)$row['target_type'],
			'target_id' => (int)$row['target_id'],
			'weight' => (int)$row['weight'],
		], $rows);
	}

	public function deleteByObjective(int $objectiveId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('objective_id', $qb->createNamedParameter($objectiveId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function countByObjective(int $objectiveId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('objective_id', $qb->createNamedParameter($objectiveId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** @return list<ObjectiveLink> */
	public function findByTarget(int $courseId, string $targetType, int $targetId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('target_type', $qb->createNamedParameter($targetType)))
			->andWhere($qb->expr()->eq('target_id', $qb->createNamedParameter($targetId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}
}
