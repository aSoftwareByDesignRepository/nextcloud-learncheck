<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Aijob>
 */
class AijobMapper extends LrcMapper
{
	public const TABLE = 'lrc_aijob';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Aijob::class);
	}

	public function findById(int $id): ?Aijob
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

	public function findForUser(string $uid, int $limit = 20): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('requester_uid', $qb->createNamedParameter($uid)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function findOlderThan(string $isoDate): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->lt('created_at', $qb->createNamedParameter($isoDate)));
		return $this->findEntities($qb);
	}
}
