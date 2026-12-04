<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Objective>
 */
class ObjectiveMapper extends LrcMapper
{
	public const TABLE = 'lrc_objective';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Objective::class);
	}

	public function findById(int $id): ?Objective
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

	/** @return list<Objective> */
	public function findByCourse(int $courseId, bool $activeOnly = false): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		if ($activeOnly) {
			$qb->andWhere($qb->expr()->eq('active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		}
		$qb->orderBy('position', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findByTitle(int $courseId, string $title): ?Objective
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('title', $qb->createNamedParameter($title)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Apply mutable columns and increment revision in one atomic compare-and-set
	 * statement. False means the expected revision no longer matches.
	 *
	 * @param array<string,mixed> $fields column => value
	 */
	public function applyCas(int $id, int $expectedRevision, array $fields): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('revision', $qb->createFunction('revision + 1'))
			->set('updated_at', $qb->createNamedParameter(new \DateTime(), IQueryBuilder::PARAM_DATETIME_MUTABLE))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('revision', $qb->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
		foreach ($fields as $column => $value) {
			$type = is_int($value) ? IQueryBuilder::PARAM_INT : null;
			$qb->set($column, $qb->createNamedParameter($value, $type));
		}
		return $qb->executeStatement() === 1;
	}

	/** Increment only the optimistic-lock token; used by link/prereq replacement. */
	public function incrementRevisionCas(int $id, int $expectedRevision): bool
	{
		return $this->applyCas($id, $expectedRevision, []);
	}

	public function countChildren(int $objectiveId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('parent_objective_id', $qb->createNamedParameter($objectiveId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Hard-delete only when the caller's revision is still current. */
	public function deleteCas(int $id, int $expectedRevision): bool
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('revision', $qb->createNamedParameter($expectedRevision, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() === 1;
	}
}
