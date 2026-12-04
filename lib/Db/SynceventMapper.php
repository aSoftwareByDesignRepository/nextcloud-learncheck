<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Syncevent>
 */
class SynceventMapper extends LrcMapper
{
	public const TABLE = 'lrc_syncevent';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Syncevent::class);
	}

	public function update(Entity $entity): Entity
	{
		throw new \LogicException('lrc_syncevent is append-only (NN-02/NN-08)');
	}

	public function delete(Entity $entity): Entity
	{
		throw new \LogicException('lrc_syncevent is append-only (NN-02/NN-08)');
	}

	/**
	 * Atomically claim a client event. True means this request won the unique
	 * claim and must apply side effects; false means an identical replay.
	 */
	public function claim(Syncevent $event): bool
	{
		try {
			$this->insert($event);
			return true;
		} catch (\Throwable $e) {
			if ($this->isUniqueViolation($e)) {
				return false;
			}
			throw $e;
		}
	}

	public function findByClientUuid(string $uid, string $clientUuid): ?Syncevent
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('client_uuid', $qb->createNamedParameter($clientUuid)))
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function countByPool(int $poolId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('e.id'))->from($this->getTableName(), 'e')
			->innerJoin('e', 'lrc_question', 'q', 'e.question_id = q.id')
			->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** @return list<Syncevent> newest first */
	public function findForUser(string $uid, int $limit = 1000): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('id', 'DESC')
			->setMaxResults(max(1, min(5000, $limit)));
		return $this->findEntities($qb);
	}

	/**
	 * Narrow classifier: duplicate-key semantics only. Bare "constraint" must
	 * never match — NOT NULL or type violations are malformed writes, not
	 * dedupes, and hiding them would silently destroy learner progress.
	 */
	private function isUniqueViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$message = strtolower($e->getMessage());
		if (str_contains($message, 'duplicate entry') || str_contains($message, 'duplicate key') || str_contains($message, 'unique constraint')) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof \Throwable && $this->isUniqueViolation($previous);
	}
}
