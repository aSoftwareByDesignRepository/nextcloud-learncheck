<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Cardstate>
 */
class CardstateMapper extends LrcMapper
{
	public const TABLE = 'lrc_cardstate';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Cardstate::class);
	}

	public function findById(int $id): ?Cardstate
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

	public function findForUserQuestion(string $uid, int $questionId, bool $forUpdate = false): ?Cardstate
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)));
		if ($forUpdate) {
			$qb->forUpdate();
		}
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function countByPool(int $poolId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('c.id'))->from($this->getTableName(), 'c')
			->innerJoin('c', 'lrc_question', 'q', 'c.question_id = q.id')
			->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Due cards for a user, optionally scoped to one course, oldest first. */
	public function findDue(string $uid, string $dayStartIso, ?int $courseId = null, int $limit = 100): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('c.*')->from($this->getTableName(), 'c');
		if ($courseId !== null) {
			$qb->innerJoin('c', 'lrc_question', 'q', 'c.question_id = q.id')
				->innerJoin('q', 'lrc_pool', 'p', 'q.pool_id = p.id')
				->andWhere($qb->expr()->eq('p.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		}
		$qb->where($qb->expr()->eq('c.user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->lte('c.due_at', $qb->createNamedParameter($dayStartIso)))
			->orderBy('c.due_at', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findForUser(string $uid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		return $this->findEntities($qb);
	}

	public function save(Cardstate $s): Cardstate
	{
		return $s->getId() === null ? $this->insert($s) : $this->update($s);
	}
}
