<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Current-state projection for attempts. This table is intentionally mutable;
 * the immutable lrc_attempt fact table is not.
 *
 * @extends LrcMapper<AttemptProjection>
 */
class AttemptProjectionMapper extends LrcMapper
{
	public const TABLE = 'lrc_attempt_proj';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, AttemptProjection::class);
	}

	public function findByAttemptId(int $attemptId): ?AttemptProjection
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Serialize lifecycle transitions for one attempt. Meaningful inside the
	 * caller's transaction on MySQL/PostgreSQL; SQLite treats it as a no-op.
	 */
	public function lockForAttempt(int $attemptId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($this->getTableName())
			->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->forUpdate();
		$qb->executeQuery()->closeCursor();
	}

	/**
	 * Atomically close exactly one still-open projection. The rowcount is the
	 * compare-and-set witness: zero means another submit won or state is missing.
	 */
	public function finalizeIfOpen(
		int $attemptId,
		string $state,
		float $score,
		int $passed,
		\DateTime $submittedAt,
	): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('state', $qb->createNamedParameter($state))
			->set('score', $qb->createNamedParameter($score))
			->set('passed', $qb->createNamedParameter($passed, IQueryBuilder::PARAM_INT))
			->set('submitted_at', $qb->createNamedParameter($submittedAt, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->set('open_user_id', $qb->createNamedParameter(null))
			->set('open_module_id', $qb->createNamedParameter(null))
			->set('updated_at', $qb->createNamedParameter(new \DateTime(), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('submitted_at'));
		return $qb->executeStatement();
	}

	/** Apply a post-submit review verdict to the mutable score projection. */
	public function applyRescore(int $attemptId, float $score, int $passed): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('score', $qb->createNamedParameter($score))
			->set('passed', $qb->createNamedParameter($passed, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter(new \DateTime(), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
