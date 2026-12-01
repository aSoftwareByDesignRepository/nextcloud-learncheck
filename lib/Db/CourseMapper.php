<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Course>
 */
class CourseMapper extends LrcMapper
{
	public const TABLE = 'lrc_course';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Course::class);
	}

	public function findById(int $id): ?Course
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

	public function findByOwner(string $uid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($uid)))
			->orderBy('updated_at', 'DESC');
		return $this->findEntities($qb);
	}

	public function findBySourceRef(string $ref): ?Course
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

	public function findAll(): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->orderBy('title', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Unified-search backing query: courses the user may open that match
	 * a title fragment. Visibility rules (§3.2): own courses (any state)
	 * plus published instance-wide courses. `shared` visibility rows are
	 * only included for the owner here — share-grant resolution stays with
	 * CourseService and is a deliberate exclusion of this lightweight query.
	 *
	 * @return list<Course>
	 */
	public function searchVisibleFor(string $uid, string $term, int $limit = 10): array
	{
		$qb = $this->db->getQueryBuilder();
		$pattern = '%' . $this->db->escapeLikeParameter($term) . '%';
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->iLike('title', $qb->createNamedParameter($pattern)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('owner_uid', $qb->createNamedParameter($uid)),
				$qb->expr()->andX(
					$qb->expr()->eq('visibility', $qb->createNamedParameter('instance')),
					$qb->expr()->eq('published', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
				)
			))
			->orderBy('title', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}
}
