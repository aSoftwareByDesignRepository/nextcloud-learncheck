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

	public function update(Entity $entity): Entity
	{
		throw new \LogicException('lrc_attempt_event is append-only (NN-02)');
	}

	public function delete(Entity $entity): Entity
	{
		throw new \LogicException('lrc_attempt_event is append-only (NN-02)');
	}
}
