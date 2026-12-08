<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Question>
 */
class QuestionMapper extends LrcMapper
{
	public const TABLE = 'lrc_question';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Question::class);
	}

	public function findById(int $id): ?Question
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

	public function findByPool(int $poolId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Lean row projection for read-heavy blueprint scans. Avoids hydrating one
	 * entity per question at course scale; ordered by question id.
	 *
	 * @return list<array{id:int,pool_id:int,active:int,stem:?string}>
	 */
	public function findRowsByCourse(int $courseId): array
	{
		$rows = $this->db->executeQuery(
			'SELECT q.id, q.pool_id, q.active, q.stem FROM *PREFIX*' . $this->getTableName() . ' q'
			. ' JOIN *PREFIX*lrc_pool p ON p.id = q.pool_id WHERE p.course_id = ? ORDER BY q.id ASC',
			[$courseId]
		)->fetchAll();
		return array_map(static fn (array $row): array => [
			'id' => (int)$row['id'],
			'pool_id' => (int)$row['pool_id'],
			'active' => (int)$row['active'],
			'stem' => $row['stem'] === null ? null : (string)$row['stem'],
		], $rows);
	}

	public function findBySourceRef(string $ref): ?Question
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

	/** @param list<int> $ids */
	public function findByIds(array $ids): array
	{
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter(array_map('intval', $ids), IQueryBuilder::PARAM_INT_ARRAY)));
		return $this->findEntities($qb);
	}
}
