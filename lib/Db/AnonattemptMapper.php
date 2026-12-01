<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Anonattempt>
 */
class AnonattemptMapper extends LrcMapper
{
	public const TABLE = 'lrc_anonattempt';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Anonattempt::class);
	}

	public function findById(int $id): ?Anonattempt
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

	/**
	 * Session lookup is scoped per share: a client_uuid only dedupes within
	 * the pubshare it was minted for (composite unique key), never globally.
	 */
	public function findByClientUuid(int $pubshareId, string $uuid): ?Anonattempt
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('pubshare_id', $qb->createNamedParameter($pubshareId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('client_uuid', $qb->createNamedParameter($uuid)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Compare-and-swap close: flips in_progress → submitted exactly once.
	 * Returns true when THIS call won the transition (so callers increment
	 * the share submits counter exactly once even under concurrent finals).
	 */
	public function closeCas(int $id, ?float $score, \DateTime $submittedAt): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('state', $qb->createNamedParameter('submitted'))
			->set('submitted_at', $qb->createNamedParameter($submittedAt->format('Y-m-d H:i:s')))
			->set('score', $qb->createNamedParameter($score))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter('in_progress')));
		return $qb->executeStatement() === 1;
	}

	public function countForShare(int $pubshareId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('pubshare_id', $qb->createNamedParameter($pubshareId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function findOlderThan(string $isoDate): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->lt('started_at', $qb->createNamedParameter($isoDate)));
		return $this->findEntities($qb);
	}
}
