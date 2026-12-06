<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Assignment>
 */
class AssignmentMapper extends LrcMapper
{
	public const TABLE = 'lrc_assignment';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Assignment::class);
	}

	public function findById(int $id): ?Assignment
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findByCourse(int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	public function findActive(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}
	/**
	 * Bulk manager collection for the assignments surface. The join is only
	 * needed for targeted-group subadmins; creator/app-admin rows stay deduped
	 * through DISTINCT over the assignment projection.
	 *
	 * @param list<string> $subAdminGroupIds
	 * @return list<Assignment>
	 */
	public function findManageable(string $uid, array $subAdminGroupIds, bool $all, bool $activeOnly): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('a.*')->from($this->getTableName(), 'a');
		if (!$all) {
			$conditions = [$qb->expr()->eq('a.creator_uid', $qb->createNamedParameter($uid))];
			if ($subAdminGroupIds !== []) {
				$qb->leftJoin('a', AssigneeMapper::TABLE, 'ae', $qb->expr()->eq('ae.assignment_id', 'a.id'));
				$conditions[] = $qb->expr()->andX(
					$qb->expr()->eq('ae.target_type', $qb->createNamedParameter('group')),
					$qb->expr()->in('ae.target_id', $qb->createNamedParameter($subAdminGroupIds, IQueryBuilder::PARAM_STR_ARRAY)),
				);
			}
			$qb->where($qb->expr()->orX(...$conditions));
		}
		if ($activeOnly) {
			$qb->andWhere($qb->expr()->eq('a.active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		}
		$qb->orderBy('a.id', 'DESC');
		return $this->findEntities($qb);
	}

}
