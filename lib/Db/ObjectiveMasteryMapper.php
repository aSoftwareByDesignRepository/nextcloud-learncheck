<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<ObjectiveMastery>
 */
class ObjectiveMasteryMapper extends LrcMapper
{
	public const TABLE = 'lrc_objmast';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, ObjectiveMastery::class);
	}

	/** @return list<ObjectiveMastery> deterministic objective order */
	public function findForUserCourse(string $uid, int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('objective_id', 'ASC');
		return $this->findEntities($qb);
	}

	public function deleteForUserCourse(string $uid, int $courseId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	public function countForObjective(int $objectiveId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('objective_id', $qb->createNamedParameter($objectiveId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
