<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Completion>
 */
class CompletionMapper extends LrcMapper
{
	public const TABLE = 'lrc_completion';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Completion::class);
	}

	public function findById(int $id): ?Completion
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

	public function findForUserCourse(string $uid, int $courseId): ?Completion
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** Latest chain head, or null for the genesis row. */
	public function findLatest(bool $forUpdate = false): ?Completion
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->orderBy('id', 'DESC')
			->setMaxResults(1);
		if ($forUpdate) {
			$qb->forUpdate();
		}
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Insert a hash-chained completion while holding the current chain head
	 * row locked. The callback must stamp prev_hash/signature/entry_hash.
	 */
	public function insertChained(Completion $completion, callable $prepare): Completion
	{
		$this->db->beginTransaction();
		try {
			$latest = $this->findLatest(true);
			$prepare($completion, $latest);
			$inserted = $this->insert($completion);
			$this->db->commit();
			return $inserted;
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	public function findByCertId(string $certId): ?Completion
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('cert_id', $qb->createNamedParameter($certId)));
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
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/** @return list<Completion> every completion for a course (audit pack) */
	public function findByCourse(int $courseId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
}
