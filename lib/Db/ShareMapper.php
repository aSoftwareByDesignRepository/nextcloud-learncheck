<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Share>
 */
class ShareMapper extends LrcMapper
{
	public const TABLE = 'lrc_share';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Share::class);
	}

	public function findById(int $id): ?Share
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
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	/** Shares targeting this user directly or via their groups. */
	public function findForUser(string $uid, array $groupIds): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->orX(
				$qb->expr()->andX(
					$qb->expr()->eq('target_type', $qb->createNamedParameter('user')),
					$qb->expr()->eq('target_id', $qb->createNamedParameter($uid))
				),
				$groupIds === []
					? $qb->expr()->eq('id', $qb->createNamedParameter(-1, IQueryBuilder::PARAM_INT))
					: $qb->expr()->andX(
						$qb->expr()->eq('target_type', $qb->createNamedParameter('group')),
						$qb->expr()->in('target_id', $qb->createNamedParameter($groupIds, IQueryBuilder::PARAM_STR_ARRAY))
					)
			));
		return $this->findEntities($qb);
	}
}
