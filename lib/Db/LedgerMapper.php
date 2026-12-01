<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Ledger>
 */
class LedgerMapper extends LrcMapper
{
	public const TABLE = 'lrc_ledger';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Ledger::class);
	}

	public function findById(int $id): ?Ledger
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

	public function findForUser(string $uid, int $limit = 100): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	public function xpSumForUser(string $uid): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('points'))->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		$v = $qb->executeQuery()->fetchOne();
		return $v === false || $v === null ? 0 : (int)$v;
	}

	/** Points earned inside one course — leaderboard per-course XP. */
	public function xpSumForUserCourse(string $uid, int $courseId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('points'))->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)));
		$v = $qb->executeQuery()->fetchOne();
		return $v === false || $v === null ? 0 : (int)$v;
	}

	/** Distinct activity days (user-local 'YYYY-MM-DD') for streaks. */
	public function daysForUser(string $uid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('day')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		return array_map('strval', array_column($qb->executeQuery()->fetchAll(), 'day'));
	}

	public function findByClientUuid(string $uid, string $uuid): ?Ledger
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('client_uuid', $qb->createNamedParameter($uuid)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}
	public function countKindForUser(string $uid, string $kind): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function xpSumForUserDay(string $uid, string $day): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->sum('points'))->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)));
		$v = $qb->executeQuery()->fetchOne();
		return $v === false || $v === null ? 0 : (int)$v;
	}

}
