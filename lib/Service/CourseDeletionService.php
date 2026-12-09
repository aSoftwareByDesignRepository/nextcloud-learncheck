<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Course deletion guard/cascade.
 *
 * Courses are authoring scaffolding plus long-lived learner evidence. The
 * append-only evidence itself is never cascade-deleted: once learner history,
 * synchronization facts, progress, obligations, public attempts, or gamification
 * records exist, deletion fails closed with a corrective 409. Otherwise the
 * whole authoring scaffold is removed child-first in one transaction so no
 * logical orphan rows survive the missing database-level foreign keys.
 */
class CourseDeletionService
{
	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function deleteUnusedCourseCascade(int $courseId): void
	{
		$this->db->beginTransaction();
		try {
			$this->lockCourseRow($courseId);

			$poolIds = $this->idsEq('lrc_pool', 'course_id', $courseId);
			$moduleIds = $this->idsEq('lrc_module', 'course_id', $courseId);
			$assignmentIds = $this->idsEq('lrc_assignment', 'course_id', $courseId);
			$pubshareIds = $this->idsEq('lrc_pubshare', 'course_id', $courseId);
			$questionIds = $poolIds === [] ? [] : $this->idsIn('lrc_question', 'pool_id', $poolIds);
			$attemptIds = array_values(array_unique(array_merge(
				$this->idsIn('lrc_attempt', 'pool_id', $poolIds),
				$this->idsIn('lrc_attempt', 'module_id', $moduleIds),
				$this->idsIn('lrc_attempt', 'assignment_id', $assignmentIds),
			)));
			$responseIds = $this->idsIn('lrc_response', 'question_id', $questionIds);

			$references = [
				'attempts' => count($attemptIds),
				'attempt_projections' => $this->countIn('lrc_attempt_proj', 'attempt_id', $attemptIds),
				'attempt_events' => $this->countIn('lrc_attempt_event', 'attempt_id', $attemptIds),
				'attempt_snapshots' => $this->countIn('lrc_attsnap', 'attempt_id', $attemptIds)
					+ $this->countIn('lrc_attsnap', 'question_id', $questionIds),
				'responses' => count($responseIds),
				'answer_reviews' => $this->countIn('lrc_review', 'response_id', $responseIds),
				'question_flags' => $this->countIn('lrc_qflag', 'question_id', $questionIds),
				'card_states' => $this->countIn('lrc_cardstate', 'question_id', $questionIds),
				'card_transitions' => $this->countIn('lrc_cardtrans', 'question_id', $questionIds),
				'sync_events' => $this->countIn('lrc_syncevent', 'question_id', $questionIds),
				'module_progress' => $this->countIn('lrc_modprog', 'module_id', $moduleIds),
				'objective_mastery' => $this->countEq('lrc_objmast', 'course_id', $courseId),
				'ledger_entries' => $this->countEq('lrc_ledger', 'course_id', $courseId),
				'completions' => $this->countEq('lrc_completion', 'course_id', $courseId),
				'obligations' => $this->countIn('lrc_obligation', 'assignment_id', $assignmentIds),
				'anonymous_attempts' => $this->countIn('lrc_anonattempt', 'pubshare_id', $pubshareIds),
				'anonymous_responses' => $this->countIn('lrc_anonresp', 'question_id', $questionIds),
				'study_plans' => $this->countEq('lrc_studyplan', 'course_id', $courseId),
				'leaderboard_optins' => $this->countEq('lrc_leaderoptin', 'course_id', $courseId),
			];
			if (array_sum($references) > 0) {
				throw new DomainException(
					'course_in_use',
					'This course is in use and cannot be deleted.',
					409,
					['course' => 'Existing learner history or progress cannot be deleted. Archive the course instead of deleting it.']
				);
			}

			// Child-first deletion. Several of these counts are protected above;
			// the delete calls remain as defense-in-depth for zero-count rows and
			// keep the dependency order explicit if a future approved archive flow
			// reuses this service after anonymizing learner state.
			$this->deleteIn('lrc_modprog', 'module_id', $moduleIds);
			$this->deleteIn('lrc_cardtrans', 'question_id', $questionIds);
			$this->deleteIn('lrc_cardstate', 'question_id', $questionIds);
			$this->deleteEq('lrc_objmast', 'course_id', $courseId);
			$this->deleteEq('lrc_objlink', 'course_id', $courseId);
			$this->deleteEq('lrc_objprereq', 'course_id', $courseId);
			$this->deleteEq('lrc_miscon', 'course_id', $courseId);
			$this->deleteEq('lrc_objective', 'course_id', $courseId);
			$this->deleteEq('lrc_bprint', 'course_id', $courseId);
			$this->deleteEq('lrc_module', 'course_id', $courseId);
			$this->deleteIn('lrc_question', 'pool_id', $poolIds);
			$this->deleteEq('lrc_pool', 'course_id', $courseId);
			$this->deleteIn('lrc_assignee', 'assignment_id', $assignmentIds);
			$this->deleteEq('lrc_assignment', 'course_id', $courseId);
			$this->deleteEq('lrc_leaderoptin', 'course_id', $courseId);
			$this->deleteEq('lrc_pubshare', 'course_id', $courseId);
			$this->deleteEq('lrc_share', 'course_id', $courseId);
			$this->deleteEq('lrc_extgate', 'course_id', $courseId);
			$this->deleteEq('lrc_studyplan', 'course_id', $courseId);
			$this->deleteEq('lrc_daily', 'course_id', $courseId);
			$this->deleteEq('lrc_course', 'id', $courseId);

			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
	}

	private function lockCourseRow(int $courseId): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('lrc_course')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($courseId, IQueryBuilder::PARAM_INT)))
			->forUpdate();
		if ($qb->executeQuery()->fetchOne() === false) {
			throw new NotFoundException();
		}
	}

	/** @return list<int> */
	private function idsEq(string $table, string $column, int $value): array
	{
		if (!$this->db->tableExists($table)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT)));
		return array_map('intval', array_column($qb->executeQuery()->fetchAll(), 'id'));
	}

	/** @param list<int> $ids @return list<int> */
	private function idsIn(string $table, string $column, array $ids): array
	{
		if ($ids === [] || !$this->db->tableExists($table)) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($table)
			->where($qb->expr()->in($column, $qb->createNamedParameter(array_map('intval', $ids), IQueryBuilder::PARAM_INT_ARRAY)));
		return array_map('intval', array_column($qb->executeQuery()->fetchAll(), 'id'));
	}

	private function countEq(string $table, string $column, int $value): int
	{
		if (!$this->db->tableExists($table)) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/** @param list<int> $ids */
	private function countIn(string $table, string $column, array $ids): int
	{
		if ($ids === [] || !$this->db->tableExists($table)) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from($table)
			->where($qb->expr()->in($column, $qb->createNamedParameter(array_map('intval', $ids), IQueryBuilder::PARAM_INT_ARRAY)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	private function deleteEq(string $table, string $column, int $value): void
	{
		if (!$this->db->tableExists($table)) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)
			->where($qb->expr()->eq($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/** @param list<int> $ids */
	private function deleteIn(string $table, string $column, array $ids): void
	{
		if ($ids === [] || !$this->db->tableExists($table)) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)
			->where($qb->expr()->in($column, $qb->createNamedParameter(array_map('intval', $ids), IQueryBuilder::PARAM_INT_ARRAY)))
			->executeStatement();
	}
}
