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
}
