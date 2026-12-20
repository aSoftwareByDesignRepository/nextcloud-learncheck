<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Insert-only lifecycle event mapper. Events are audit facts, never mutable state.
 *
 * @extends LrcMapper<AttemptEvent>
 */
class AttemptEventMapper extends LrcMapper
{
	public const TABLE = 'lrc_attempt_event';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, AttemptEvent::class);
	}

	/** @return list<AttemptEvent> oldest first */
	public function findByAttempt(int $attemptId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Restart-cap witness (FM-03): abandon events for one user+module inside
	 * the rolling window. Events are the audit truth; counting projections
	 * would let a re-abandon double-charge after projection mutation.
	 */
	public function countKindForUserModuleSince(string $uid, int $moduleId, string $kind, \DateTime $since): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('e.id'))->from($this->getTableName(), 'e')
			->join('e', 'lrc_attempt', 'a', 'a.id = e.attempt_id')
			->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('a.module_id', $qb->createNamedParameter($moduleId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('e.kind', $qb->createNamedParameter($kind)))
			->andWhere($qb->expr()->gte('e.created_at', $qb->createNamedParameter($since, IQueryBuilder::PARAM_DATETIME_MUTABLE)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function update(Entity $entity): Entity
	{
		throw new \LogicException('lrc_attempt_event is append-only (NN-02)');
	}

	public function delete(Entity $entity): Entity
	{
		throw new \LogicException('lrc_attempt_event is append-only (NN-02)');
	}
}
