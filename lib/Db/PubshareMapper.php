<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Pubshare>
 */
class PubshareMapper extends LrcMapper
{
	public const TABLE = 'lrc_pubshare';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Pubshare::class);
	}

	public function findById(int $id): ?Pubshare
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

	public function findByTokenHash(string $hash): ?Pubshare
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter($hash)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function incrementStarts(int $id): void
	{
		$this->db->executeStatement(
			'UPDATE *PREFIX*' . self::TABLE . ' SET starts_count = starts_count + 1 WHERE id = ?',
			[$id]
		);
	}

	public function incrementSubmits(int $id): void
	{
		$this->db->executeStatement(
			'UPDATE *PREFIX*' . self::TABLE . ' SET submits_count = submits_count + 1 WHERE id = ?',
			[$id]
		);
	}

	public function countByPool(int $poolId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function findByPool(int $poolId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC');
		return $this->findEntities($qb);
	}
}
