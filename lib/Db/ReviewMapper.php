<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Review>
 */
class ReviewMapper extends LrcMapper
{
	public const TABLE = 'lrc_review';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Review::class);
	}

	public function findById(int $id): ?Review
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

	public function findPending(int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('r.*')->from($this->getTableName(), 'r')
			->innerJoin('r', 'lrc_response', 'resp', 'r.response_id = resp.id')
			->innerJoin('resp', 'lrc_attempt', 'a', 'resp.attempt_id = a.id')
			->innerJoin('a', 'lrc_pool', 'p', 'a.pool_id = p.id')
			->where($qb->expr()->eq('p.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('r.verdict'))
			->orderBy('r.id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findByResponse(int $responseId): ?Review
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('response_id', $qb->createNamedParameter($responseId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Atomically claim a still-pending review. The rowcount is the CAS witness;
	 * concurrent resolvers cannot both apply scheduler/scoring side effects.
	 */
	public function resolveIfPending(int $reviewId, string $verdict, string $reviewerUid, \DateTime $resolvedAt): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('verdict', $qb->createNamedParameter($verdict))
			->set('reviewer_uid', $qb->createNamedParameter($reviewerUid))
			->set('resolved_at', $qb->createNamedParameter($resolvedAt, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($reviewId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('verdict'),
				$qb->expr()->eq('verdict', $qb->createNamedParameter(''))
			));
		return $qb->executeStatement();
	}
}
