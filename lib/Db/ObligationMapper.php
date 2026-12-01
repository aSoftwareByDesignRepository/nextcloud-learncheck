<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Obligation>
 */
class ObligationMapper extends LrcMapper
{
	public const TABLE = 'lrc_obligation';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Obligation::class);
	}

	public function findById(int $id): ?Obligation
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

	/** Latest obligation row for this user in this assignment (renewals keep history). */
	public function findForUser(string $uid, int $assignmentId): ?Obligation
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('assignment_id', $qb->createNamedParameter($assignmentId, IQueryBuilder::PARAM_INT)))
			->orderBy('cycle', 'DESC')
			->addOrderBy('id', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findForUserWindow(string $uid, int $assignmentId, \DateTimeInterface $windowStart): ?Obligation
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('assignment_id', $qb->createNamedParameter($assignmentId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('window_start', $qb->createNamedParameter($windowStart->format('Y-m-d H:i:s'))));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findByAssignment(int $assignmentId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('assignment_id', $qb->createNamedParameter($assignmentId, IQueryBuilder::PARAM_INT)));
		return $this->findEntities($qb);
	}

	public function findOpenForUser(string $uid): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter(['scheduled', 'open', 'in_progress', 'overdue', 'expired_renewal'], IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('window_due', 'ASC');
		return $this->findEntities($qb);
	}

	/** Rows whose window has opened but whose state was not advanced yet. */
	public function findScheduledReady(string $isoDate): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter('scheduled')))
			->andWhere($qb->expr()->lte('window_start', $qb->createNamedParameter($isoDate)));
		return $this->findEntities($qb);
	}

	/** Open work past its due instant. Classification happens in ObligationService. */
	public function findDueBefore(string $isoDate): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('status', $qb->createNamedParameter(['open', 'in_progress'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->isNotNull('window_due'))
			->andWhere($qb->expr()->lt('window_due', $qb->createNamedParameter($isoDate)));
		return $this->findEntities($qb);
	}

	public function save(Obligation $o): Obligation
	{
		return $o->getId() === null ? $this->insert($o) : $this->update($o);
	}
}
