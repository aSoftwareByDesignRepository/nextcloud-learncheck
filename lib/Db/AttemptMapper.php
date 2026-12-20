<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Immutable attempt-start facts, exposed as a read model hydrated with the
 * mutable projection in lrc_attempt_proj. Insert is explicitly whitelisted so
 * state/score/submission fields can never be written to lrc_attempt (NN-02).
 *
 * @extends LrcMapper<Attempt>
 */
class AttemptMapper extends LrcMapper
{
	public const TABLE = 'lrc_attempt';

	/** Immutable fact properties belonging to lrc_attempt. */
	private const FACT_PROPERTIES = [
		'quizKind', 'poolId', 'moduleId', 'assignmentId', 'userId',
		'startedAt', 'expiresAt', 'seed', 'questionIds', 'configJson',
		'requestId', 'createdAt',
	];

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Attempt::class);
	}

	public function insert(Entity $entity): Entity
	{
		if (!$entity instanceof Attempt) {
			throw new \InvalidArgumentException('AttemptMapper only inserts Attempt entities');
		}
		$fact = new Attempt();
		foreach (self::FACT_PROPERTIES as $property) {
			$getter = 'get' . ucfirst($property);
			$setter = 'set' . ucfirst($property);
			$value = $entity->$getter();
			if ($value !== null) {
				$fact->$setter($value);
			}
		}
		$fact = parent::insert($fact);
		$entity->setId((int)$fact->getId());
		if ($entity->getCreatedAt() === null) {
			$entity->setCreatedAt($fact->getCreatedAt());
		}
		return $entity;
	}

	public function update(Entity $entity): Entity
	{
		throw new \LogicException('lrc_attempt is append-only; write lrc_attempt_proj/events instead (NN-02)');
	}

	public function delete(Entity $entity): Entity
	{
		throw new \LogicException('lrc_attempt is append-only (NN-02)');
	}

	public function findById(int $id): ?Attempt
	{
		$qb = $this->projectedQuery();
		$qb->where($qb->expr()->eq('a.id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findInProgress(string $uid, int $moduleId): ?Attempt
	{
		$qb = $this->projectedQuery();
		$qb->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('a.module_id', $qb->createNamedParameter($moduleId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('p.state', $qb->createNamedParameter('in_progress')),
				$qb->expr()->isNull('p.attempt_id')
			))
			->orderBy('a.id', 'DESC')
			->setMaxResults(1);
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findByRequestId(string $uid, string $requestId): ?Attempt
	{
		$qb = $this->projectedQuery();
		$qb->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('a.request_id', $qb->createNamedParameter($requestId)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findForUserCourse(string $uid, int $courseId): array
	{
		$qb = $this->projectedQuery();
		$qb->leftJoin('a', 'lrc_module', 'm', 'a.module_id = m.id')
			->leftJoin('a', 'lrc_pool', 'p2', 'a.pool_id = p2.id')
			->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('m.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('p2.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT))
			))
			->orderBy('a.id', 'DESC');
		return $this->findEntities($qb);
	}

	public function countByPool(int $poolId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($this->getTableName())
			->where($qb->expr()->eq('pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function countForCourse(int $courseId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('a.id'))->from($this->getTableName(), 'a')
			->leftJoin('a', 'lrc_module', 'm', 'a.module_id = m.id')
			->leftJoin('a', 'lrc_pool', 'p', 'a.pool_id = p.id')
			->leftJoin('a', AttemptProjectionMapper::TABLE, 'ap', 'ap.attempt_id = a.id')
			->where($qb->expr()->orX(
				$qb->expr()->eq('m.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('p.course_id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT))
			))
			->andWhere($qb->expr()->in('ap.state', $qb->createNamedParameter(['submitted', 'expired'], IQueryBuilder::PARAM_STR_ARRAY)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** @return list<Attempt> newest first */
	public function findForUser(string $uid, int $limit = 200): array
	{
		$qb = $this->projectedQuery();
		$qb->where($qb->expr()->eq('a.user_id', $qb->createNamedParameter($uid)))
			->orderBy('a.id', 'DESC')
			->setMaxResults(max(1, min(1000, $limit)));
		return $this->findEntities($qb);
	}

	/**
	 * Select immutable fact columns explicitly and hydrate current-state fields
	 * from the projection. Legacy databases may still carry the pre-refactor
	 * mutable columns until Version1003 drops them; they are never selected.
	 */
	private function projectedQuery(): IQueryBuilder
	{
		$qb = $this->db->getQueryBuilder();
		foreach ([
			'id', 'quiz_kind', 'pool_id', 'module_id', 'assignment_id', 'user_id',
			'started_at', 'expires_at', 'seed', 'question_ids', 'config_json',
			'request_id', 'created_at',
		] as $column) {
			$qb->selectAlias('a.' . $column, $column);
		}
		$qb->selectAlias($qb->createFunction("COALESCE(p.state, 'in_progress')"), 'state')
			->selectAlias('p.score', 'score')
			->selectAlias('p.passed', 'passed')
			->selectAlias('p.submitted_at', 'submitted_at')
			->from($this->getTableName(), 'a')
			->leftJoin('a', AttemptProjectionMapper::TABLE, 'p', 'p.attempt_id = a.id');
		return $qb;
	}
}
