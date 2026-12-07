<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Module>
 */
class ModuleMapper extends LrcMapper
{
	public const TABLE = 'lrc_module';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Module::class);
	}

	public function findById(int $id): ?Module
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

	public function findByCourse(int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('position', 'ASC');
		return $this->findEntities($qb);
	}

	public function findBySourceRef(string $ref): ?Module
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('source_ref', $qb->createNamedParameter($ref)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Broad payload candidates for media authorization. Exact token matching
	 * happens in PHP so nc:file/12 cannot authorize nc:file/123.
	 *
	 * @return list<Module>
	 */
	public function findByPayloadNeedle(string $needle): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->like('payload_json', $qb->createNamedParameter('%' . $needle . '%')));
		return $this->findEntities($qb);
	}

	public function countByRefPool(int $poolId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('ref_pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Required modules earlier in the sequence — for the sequential gate. */
	public function findRequiredBefore(int $courseId, int $position): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('position', $qb->createNamedParameter($position, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('required', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('pretest', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('position', 'ASC');
		return $this->findEntities($qb);
	}
}
