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

	/** Distinct activity days (user-local 'YYYY-MM-DD') for legacy reads. */
	public function daysForUser(string $uid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('day')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
		return array_map('strval', array_column($qb->executeQuery()->fetchAll(), 'day'));
	}

	/**
	 * Days that qualify for a streak: enough card reviews to meet the daily
	 * goal, a completed daily challenge, or a consumed freeze filling a missed
	 * day. A persisted daily_goal row is itself durable evidence that the goal
	 * was met on that day (including rows written before the count-based
	 * trigger), so it qualifies as well; badge/attempt/XP side-effect rows
	 * never qualify by themselves.
	 *
	 * @return list<string>
	 */
	public function streakQualifyingDaysForUser(string $uid, int $reviewGoal): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('day', 'kind')
			->selectAlias($qb->func()->count('id'), 'n')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->in('kind', $qb->createNamedParameter(['review', 'daily_challenge', 'freeze_used', 'daily_goal'], IQueryBuilder::PARAM_STR_ARRAY)))
			->groupBy('day')
			->addGroupBy('kind');
		$reviewCounts = [];
		$qualified = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$day = (string)$row['day'];
			$kind = (string)$row['kind'];
			$n = (int)$row['n'];
			if ($kind === 'review') {
				$reviewCounts[$day] = $n;
				continue;
			}
			if ($n > 0) {
				$qualified[$day] = true;
			}
		}
		foreach ($reviewCounts as $day => $n) {
			if ($n >= max(1, $reviewGoal)) {
				$qualified[$day] = true;
			}
		}
		return array_keys($qualified);
	}

	/** Count rows of one ledger kind on one user-local day. */
	public function countKindForUserDay(string $uid, string $kind, string $day): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter($kind)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Count card-review events on one user-local day. */
	public function reviewCountForUserDay(string $uid, string $day): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)))
			->andWhere($qb->expr()->eq('kind', $qb->createNamedParameter('review')));
		return (int)$qb->executeQuery()->fetchOne();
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
