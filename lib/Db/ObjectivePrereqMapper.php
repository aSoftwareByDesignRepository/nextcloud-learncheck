<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<ObjectivePrereq>
 */
class ObjectivePrereqMapper extends LrcMapper
{
	public const TABLE = 'lrc_objprereq';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, ObjectivePrereq::class);
	}

	/** @return list<ObjectivePrereq> */
	public function findByCourse(int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('objective_id', 'ASC')->addOrderBy('prereq_objective_id', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<ObjectivePrereq> */
	public function findByObjective(int $objectiveId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('objective_id', $qb->createNamedParameter($objectiveId, IQueryBuilder::PARAM_INT)))
			->orderBy('prereq_objective_id', 'ASC');
		return $this->findEntities($qb);
	}

	public function deleteByObjective(int $objectiveId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('objective_id', $qb->createNamedParameter($objectiveId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function countInvolvingObjective(int $objectiveId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->orX(
				$qb->expr()->eq('objective_id', $qb->createNamedParameter($objectiveId, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('prereq_objective_id', $qb->createNamedParameter($objectiveId, IQueryBuilder::PARAM_INT))
			));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
