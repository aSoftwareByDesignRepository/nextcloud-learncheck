<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Anonresp>
 */
class AnonrespMapper extends LrcMapper
{
	public const TABLE = 'lrc_anonresp';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Anonresp::class);
	}

	public function findById(int $id): ?Anonresp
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

	public function findByAttempt(int $anonattemptId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('anonattempt_id', $qb->createNamedParameter($anonattemptId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}
}
