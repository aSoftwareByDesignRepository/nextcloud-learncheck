<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Modprog>
 */
class ModprogMapper extends LrcMapper
{
	public const TABLE = 'lrc_modprog';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Modprog::class);
	}

	public function findById(int $id): ?Modprog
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

	public function findForUserModule(string $uid, int $moduleId): ?Modprog
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('module_id', $qb->createNamedParameter($moduleId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findForUserCourse(string $uid, int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.*')
			->from($this->getTableName(), 'p')
			->innerJoin('p', 'lrc_module', 'm', 'p.module_id = m.id')
			->where($qb->expr()->eq('p.user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('m.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	public function save(Modprog $p): Modprog
	{
		return $p->getId() === null ? $this->insert($p) : $this->update($p);
	}

	/**
	 * CAS on the dwell heartbeat: only the writer that saw the same dwell and
	 * status it is replacing wins. A concurrent `done` therefore can never be
	 * overwritten back to `in_progress`.
	 */
	public function updateDwellCas(int $id, int $expectedDwell, string $expectedStatus, int $newDwell, string $newStatus): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('dwell_seconds', $qb->createNamedParameter($newDwell, IQueryBuilder::PARAM_INT))
			->set('status', $qb->createNamedParameter($newStatus))
			->set('updated_at', $qb->createNamedParameter(new \DateTime(), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('dwell_seconds', $qb->createNamedParameter($expectedDwell, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($expectedStatus)));
		return $qb->executeStatement();
	}

	/** Mark done once; a second writer (or a retry) is a no-op. */
	public function markDoneCas(int $id): int
	{
		$now = new \DateTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('done'))
			->set('completed_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->set('updated_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->neq('status', $qb->createNamedParameter('done')));
		return $qb->executeStatement();
	}
}
