<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Response>
 */
class ResponseMapper extends LrcMapper
{
	public const TABLE = 'lrc_response';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Response::class);
	}

	public function findById(int $id): ?Response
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

	public function findByAttempt(int $attemptId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findByAttemptQuestion(int $attemptId, int $questionId): ?Response
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function countCorrectByAttempt(int $attemptId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('correct', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function findPendingReview(int $attemptId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('needs_review', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}
	/** @return list<Response> newest first */
	public function findForUser(string $uid, int $limit = 1000): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('id', 'DESC')
			->setMaxResults(max(1, min(5000, $limit)));
		return $this->findEntities($qb);
	}

}
