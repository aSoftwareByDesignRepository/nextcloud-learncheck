<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Import>
 */
class ImportMapper extends LrcMapper
{
	public const TABLE = 'lrc_import';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Import::class);
	}

	public function findById(int $id): ?Import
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
	 * Per-user dedupe fingerprint for CSV question imports. The same CSV
	 * imported by a second author must not replay the first author's stored
	 * report (cross-user leak) nor be refused by the global hash index.
	 */
	public function fingerprint(string $uid, string $content): string
	{
		return hash('sha256', 'csv:' . $uid . ':' . $content);
	}

	public function findBySourceHash(string $hash): ?Import
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('source_hash', $qb->createNamedParameter($hash)))
			->orderBy('id', 'DESC');
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findForUser(string $uid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('admin_uid', $qb->createNamedParameter($uid)))
			->orderBy('id', 'DESC');
		return $this->findEntities($qb);
	}
}
