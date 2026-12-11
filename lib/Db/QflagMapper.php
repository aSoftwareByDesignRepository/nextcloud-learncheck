<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Qflag>
 */
class QflagMapper extends LrcMapper
{
	public const TABLE = 'lrc_qflag';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Qflag::class);
	}

	public function findById(int $id): ?Qflag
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

	public function findForUserQuestion(string $uid, int $questionId): ?Qflag
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function countRecentByUser(string $uid, \DateTimeInterface $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->gt('created_at', $qb->createNamedParameter($since->format('Y-m-d H:i:s'))));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function countByPool(int $poolId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('f.id'))->from($this->getTableName(), 'f')
			->innerJoin('f', 'lrc_question', 'q', 'f.question_id = q.id')
			->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function findOpenByCourse(int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('f.*')->from($this->getTableName(), 'f')
			->innerJoin('f', 'lrc_question', 'q', 'f.question_id = q.id')
			->innerJoin('q', 'lrc_pool', 'p', 'q.pool_id = p.id')
			->where($qb->expr()->eq('p.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('f.status', $qb->createNamedParameter('open')));
		return $this->findEntities($qb);
	}
}
