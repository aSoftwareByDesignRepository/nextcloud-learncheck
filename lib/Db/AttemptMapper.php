<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Attempt>
 */
class AttemptMapper extends LrcMapper
{
	public const TABLE = 'lrc_attempt';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Attempt::class);
	}

	public function findById(int $id): ?Attempt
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

	public function findInProgress(string $uid, int $moduleId): ?Attempt
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('module_id', $qb->createNamedParameter($moduleId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter('in_progress')))
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findByRequestId(string $uid, string $requestId): ?Attempt
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('request_id', $qb->createNamedParameter($requestId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findForUserCourse(string $uid, int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('a.*')->from($this->getTableName(), 'a')
			->leftJoin('a', 'lrc_module', 'm', 'a.module_id = m.id')
			->leftJoin('a', 'lrc_pool', 'p', 'a.pool_id = p.id')
			->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('m.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('p.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT))
			))
			->orderBy('a.id', 'DESC');
		return $this->findEntities($qb);
	}

	public function countForCourse(int $courseId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('a.id'))->from($this->getTableName(), 'a')
			->leftJoin('a', 'lrc_module', 'm', 'a.module_id = m.id')
			->leftJoin('a', 'lrc_pool', 'p', 'a.pool_id = p.id')
			->where($qb->expr()->orX(
				$qb->expr()->eq('m.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('p.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT))
			))
			->andWhere($qb->expr()->isNotNull('a.submitted_at'));
		return (int)$qb->executeQuery()->fetchOne();
	}
	/** @return list<Attempt> newest first */
	public function findForUser(string $uid, int $limit = 200): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('id', 'DESC')
			->setMaxResults(max(1, min(1000, $limit)));
		return $this->findEntities($qb);
	}

}
