<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Immutable answer facts. The stored correct/needs_review columns are the
 * immutable auto-scoring outcome captured at insert time; reads expose the
 * effective learner-facing outcome by deriving review verdicts through SQL.
 * Neither column is ever updated after review (NN-02).
 *
 * @extends LrcMapper<Response>
 */
class ResponseMapper extends LrcMapper
{
	public const TABLE = 'lrc_response';

	public function __construct(IDBConnection $db)
	{
		parent::__construct($db, self::TABLE, Response::class);
	}

	public function update(Entity $entity): Entity
	{
		throw new \LogicException('lrc_response is append-only; derive review outcomes instead (NN-02)');
	}

	public function delete(Entity $entity): Entity
	{
		throw new \LogicException('lrc_response is append-only (NN-02)');
	}

	public function findById(int $id): ?Response
	{
		$qb = $this->effectiveQuery();
		$qb->where($qb->expr()->eq('r.id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findByAttempt(int $attemptId): array
	{
		$qb = $this->effectiveQuery();
		$qb->where($qb->expr()->eq('r.attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->orderBy('r.id', 'ASC');
		return $this->findEntities($qb);
	}

	public function findByAttemptQuestion(int $attemptId, int $questionId): ?Response
	{
		$qb = $this->effectiveQuery();
		$qb->where($qb->expr()->eq('r.attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('r.question_id', $qb->createNamedParameter($questionId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	public function findByClientUuid(string $clientUuid): ?Response
	{
		$qb = $this->effectiveQuery();
		$qb->where($qb->expr()->eq('r.client_uuid', $qb->createNamedParameter($clientUuid)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Raw correctness counts feeding the server-internal adaptive-practice
	 * difficulty signal. This deliberately mirrors pool-health numerator
	 * semantics; no learner identity or row payload is exposed.
	 *
	 * @param list<int> $questionIds
	 * @return array<int,array{n:int,correct_n:int}>
	 */
	public function correctnessStatsForQuestions(array $questionIds): array
	{
		$ids = array_values(array_unique(array_map('intval', $questionIds)));
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('question_id')
			->selectAlias($qb->func()->count('id'), 'n')
			->selectAlias($qb->createFunction('SUM(CASE WHEN correct = 1 THEN 1 ELSE 0 END)'), 'correct_n')
			->from($this->getTableName())
			->where($qb->expr()->in('question_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->groupBy('question_id');
		$out = [];
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$out[(int)$row['question_id']] = [
				'n' => (int)$row['n'],
				'correct_n' => (int)$row['correct_n'],
			];
		}
		return $out;
	}

	public function countByPool(int $poolId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('r.id'))->from($this->getTableName(), 'r')
			->innerJoin('r', 'lrc_question', 'q', 'r.question_id = q.id')
			->where($qb->expr()->eq('q.pool_id', $qb->createNamedParameter($poolId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Count effective correctness: review verdict wins over immutable auto-score. */
	public function countCorrectByAttempt(int $attemptId): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('r.id'))->from($this->getTableName(), 'r')
			->leftJoin('r', ReviewMapper::TABLE, 'rev', 'rev.response_id = r.id')
			->where($qb->expr()->eq('r.attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->eq('rev.verdict', $qb->createNamedParameter('accepted')),
				$qb->expr()->andX(
					$this->pendingVerdictPredicate($qb),
					$qb->expr()->eq('r.correct', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
				)
			));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** Responses whose initial fact requires review and whose review is still unresolved. */
	public function findPendingReview(int $attemptId): array
	{
		$qb = $this->effectiveQuery();
		$qb->where($qb->expr()->eq('r.attempt_id', $qb->createNamedParameter($attemptId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('r.needs_review', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($this->pendingVerdictPredicate($qb));
		return $this->findEntities($qb);
	}

	/** @return list<Response> newest first */
	/**
	 * Question ids (subset of $questionIds) this user has any recorded
	 * response for — FM-11 checkpoint gating evidence.
	 * @param list<int> $questionIds @return list<int>
	 */
	public function answeredQuestionIdsForUser(string $uid, array $questionIds): array
	{
		$ids = array_values(array_unique(array_map('intval', $questionIds)));
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('question_id')
			->from($this->getTableName())
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->in('question_id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->groupBy('question_id');
		return array_map('intval', array_column($qb->executeQuery()->fetchAll(), 'question_id'));
	}

	public function findForUser(string $uid, int $limit = 1000): array
	{
		$qb = $this->effectiveQuery();
		$qb->where($qb->expr()->eq('r.user_id', $qb->createNamedParameter($uid)))
			->orderBy('r.id', 'DESC')
			->setMaxResults(max(1, min(5000, $limit)));
		return $this->findEntities($qb);
	}

	/**
	 * Select immutable fact columns explicitly, then project effective outcome:
	 * accepted => correct, rejected => incorrect, unresolved => original auto fact.
	 * needs_review becomes false once any verdict exists.
	 */
	private function effectiveQuery(): IQueryBuilder
	{
		$qb = $this->db->getQueryBuilder();
		foreach ([
			'id', 'attempt_id', 'question_id', 'user_id', 'payload', 'auto_scored',
			'responded_at', 'client_uuid', 'confidence', 'recall', 'elapsed_ms', 'created_at',
		] as $column) {
			$qb->selectAlias('r.' . $column, $column);
		}
		$qb->selectAlias($qb->createFunction(
			"CASE WHEN rev.verdict = 'accepted' THEN 1 "
			. "WHEN rev.verdict = 'rejected' THEN 0 ELSE r.correct END"
		), 'correct')
			->selectAlias($qb->createFunction(
				"CASE WHEN COALESCE(rev.verdict, '') = '' THEN r.needs_review ELSE 0 END"
			), 'needs_review')
			->from($this->getTableName(), 'r')
			->leftJoin('r', ReviewMapper::TABLE, 'rev', 'rev.response_id = r.id');
		return $qb;
	}

	private function pendingVerdictPredicate(IQueryBuilder $qb): mixed
	{
		return $qb->expr()->orX(
			$qb->expr()->isNull('rev.verdict'),
			$qb->expr()->eq('rev.verdict', $qb->createNamedParameter(''))
		);
	}
}
