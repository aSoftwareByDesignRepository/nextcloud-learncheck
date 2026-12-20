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

	/**
	 * Open attempt ids for a module set, one indexed query. The
	 * lrc_attproj_open_uq unique index (prefix open_user_id) serves this
	 * lookup; NULL open markers (closed attempts) are excluded by the
	 * predicate itself.
	 *
	 * @param list<int> $moduleIds
	 * @return array<int,int> module_id => attempt_id
	 */
	public function findOpenForCourse(string $uid, array $moduleIds): array
	{
		if ($moduleIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('open_module_id', 'attempt_id')->from($this->getTableName())
			->where($qb->expr()->eq('open_user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->in('open_module_id', $qb->createNamedParameter(array_map('intval', $moduleIds), IQueryBuilder::PARAM_INT_ARRAY)));
		$out = [];
		$res = $qb->executeQuery();
		while ($row = $res->fetch()) {
			$out[(int)$row['open_module_id']] = (int)$row['attempt_id'];
		}
		$res->closeCursor();
		return $out;
	}

	/**
	 * Abandon an open attempt (explicit learner restart). Same CAS witness as
	 * finalizeIfOpen: zero rowcount means a concurrent submit/abandon won.
	 * submitted_at doubles as the close timestamp so the submitted_at guards
	 * in respond()/revealRecall() reject late writes for free — every
	 * submitted_at-based aggregate consumer must therefore filter by state,
	 * never by submitted_at alone (NN-10).
	 */
	public function abandonIfOpen(int $attemptId, \DateTime $closedAt): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('state', $qb->createNamedParameter('abandoned'))
			->set('submitted_at', $qb->createNamedParameter($closedAt, IQueryBuilder::PARAM_DATETIME_MUTABLE))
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
