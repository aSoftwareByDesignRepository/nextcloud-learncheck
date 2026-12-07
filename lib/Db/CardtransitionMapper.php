<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @extends LrcMapper<Cardtransition>
 */
class CardtransitionMapper extends LrcMapper
{
	public const TABLE = 'lrc_cardtrans';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Cardtransition::class);
	}

	public function update(Entity $entity): Entity
	{
		throw new \LogicException('lrc_cardtrans is append-only scheduler history (§10.9g L1)');
	}

	public function delete(Entity $entity): Entity
	{
		throw new \LogicException('lrc_cardtrans is append-only scheduler history (§10.9g L1)');
	}

	/** @return list<Cardtransition> newest first */
	public function findRecentForUser(string $uid, int $limit = 240): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->orderBy('id', 'DESC')
			->setMaxResults(max(1, min(500, $limit)));
		return $this->findEntities($qb);
	}

	/** @return list<Cardtransition> oldest first */
	public function findForUserQuestion(string $uid, int $questionId, int $limit = 500): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults(max(1, min(1000, $limit)));
		return $this->findEntities($qb);
	}
}
