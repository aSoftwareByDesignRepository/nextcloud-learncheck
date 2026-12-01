<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Atomic fixed-day AI usage counters.
 *
 * The hot path is one conditional UPDATE (`used_count < limit`), so the
 * database itself serializes concurrent claims on MariaDB and PostgreSQL.
 * Counter rows are created with insertIgnoreConflict/ON CONFLICT-style SQL;
 * no check-then-insert race exists even when two requests arrive together.
 *
 * @extends LrcMapper<AiUsage>
 */
class AiUsageMapper extends LrcMapper
{
	public const TABLE = 'lrc_aiusage';
	public const SCOPE_USER = 'user';
	public const SCOPE_INSTANCE = 'instance';
	public const INSTANCE_OWNER = '__instance__';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, AiUsage::class);
	}

	/** Current count for one scope/owner/day bucket; missing row means zero. */
	public function used(string $scope, string $ownerUid, string $day): int
	{
		$this->assertScope($scope);
		$qb = $this->db->getQueryBuilder();
		$qb->select('used_count')->from($this->getTableName())
			->where($qb->expr()->eq('scope', $qb->createNamedParameter($scope)))
			->andWhere($qb->expr()->eq('owner_uid', $qb->createNamedParameter($ownerUid)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$value = $result->fetchOne();
		$result->closeCursor();
		return $value === false ? 0 : (int)$value;
	}

	/**
	 * Atomically consume one slot iff the bucket is still below $limit.
	 * Returns false without incrementing when the cap is already reached.
	 */
	public function incrementIfBelow(string $scope, string $ownerUid, string $day, int $limit): bool
	{
		$this->assertScope($scope);
		$limit = max(1, $limit);
		$this->ensureRow($scope, $ownerUid, $day);

		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('used_count', $qb->createFunction('used_count + 1'))
			->set('updated_at', $qb->createNamedParameter((new \DateTime())->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('scope', $qb->createNamedParameter($scope)))
			->andWhere($qb->expr()->eq('owner_uid', $qb->createNamedParameter($ownerUid)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)))
			->andWhere($qb->expr()->lt('used_count', $qb->createNamedParameter($limit, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() === 1;
	}

	/** Create the bucket row if absent; concurrent duplicates are ignored. */
	private function ensureRow(string $scope, string $ownerUid, string $day): void
	{
		$this->db->insertIgnoreConflict($this->getTableName(), [
			'scope' => $scope,
			'owner_uid' => $ownerUid,
			'day' => $day,
			'used_count' => 0,
			'updated_at' => (new \DateTime())->format('Y-m-d H:i:s'),
		]);
	}

	/** Retention helper: only the current day can authorize new submissions. */
	public function deleteBeforeDay(string $day): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('day', $qb->createNamedParameter($day)));
		return $qb->executeStatement();
	}

	private function assertScope(string $scope): void
	{
		if (!in_array($scope, [self::SCOPE_USER, self::SCOPE_INSTANCE], true)) {
			throw new \InvalidArgumentException('unknown AI usage scope');
		}
	}
}
