<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Extgate>
 */
class ExtgateMapper extends LrcMapper
{
	public const TABLE = 'lrc_extgate';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Extgate::class);
	}

	public function findById(int $id): ?Extgate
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

	public function findByKey(string $key): ?Extgate
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('kind', $qb->createNamedParameter($key)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** @return list<Extgate> */
	public function findAll(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * All external-gate rows of one kind for one external reference
	 * (e.g. kind=dc_dutytype, extRef=DutyCheck duty-type id). A duty type
	 * can require several courses, so this returns a list.
	 *
	 * @return list<Extgate>
	 */
	public function findByKindRef(string $kind, string $extRef): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
			->andWhere($qb->expr()->eq('ext_ref', $qb->createNamedParameter($extRef)));
		return $this->findEntities($qb);
	}
}
