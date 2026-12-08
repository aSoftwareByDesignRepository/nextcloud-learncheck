<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Objective;
use OCA\LearnCheck\Db\ObjectiveLinkMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Db\ObjectiveMastery;
use OCA\LearnCheck\Db\ObjectiveMasteryMapper;
use OCA\LearnCheck\Db\ObjectivePrereqMapper;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use Psr\Log\LoggerInterface;

/**
 * Learnability FM-03: deterministic objective mastery projection `objmast_v1`.
 *
 * The projection is rebuilt only from append-only response facts, the current
 * objective mapping/configuration and an explicit projection-as-of instant.
 * Scheduler/card state is deliberately not an input. Rows in lrc_objmast are
 * derived current-state projections, never hand-maintained mastery truth.
 */
class MasteryProjectionService
{
	public const ALGORITHM_VERSION = 'objmast_v1';

	public function __construct(
		private readonly ObjectiveMapper $objectives,
		private readonly ObjectiveLinkMapper $links,
		private readonly ObjectivePrereqMapper $prereqs,
		private readonly ObjectiveMasteryMapper $mastery,
		private readonly CourseService $courses,
		private readonly IDBConnection $db,
		private readonly ILockingProvider $locking,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Rebuild and return the caller's current course mastery. The API performs
	 * the rebuild synchronously so learners never receive a silently stale
	 * projection after answering; the same rebuild method is reusable by a
	 * future batch job.
	 *
	 * @return array<string,mixed> §11.8 output shape
	 */
	public function learnerMastery(string $uid, int $courseId, ?\DateTimeImmutable $projectionAsOf = null): array
	{
		$this->courses->requireVisible($uid, $courseId);
		$asOf = ($projectionAsOf ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
		return $this->rebuildForUserCourse($uid, $courseId, $asOf);
	}

	/**
	 * Rebuild one user+course projection atomically. Rows with zero current
	 * evidence are not persisted: they are presentation derivations, while the
	 * table remains an evidence-bearing projection whose presence also gates
	 * objective hard deletion honestly.
	 *
	 * @return array<string,mixed>
	 */
	public function rebuildForUserCourse(string $uid, int $courseId, \DateTimeImmutable $projectionAsOf): array
	{
		$asOf = $projectionAsOf->setTimezone(new \DateTimeZone('UTC'));
		$lockKey = 'learncheck-mastery-' . sha1($courseId . ':' . $uid);
		$this->locking->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE, 'objective mastery rebuild');
		try {
			$this->logger->info('learncheck mastery rebuild started', [
				'app' => 'learncheck',
				'course_id' => $courseId,
				'user_id' => $uid,
			]);
			$projection = $this->project($uid, $courseId, $asOf);
			$this->db->beginTransaction();
			try {
				$this->mastery->deleteForUserCourse($uid, $courseId);
				foreach ($projection['persist_rows'] as $row) {
					$this->mastery->insert($row);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				if ($this->db->inTransaction()) {
					$this->db->rollBack();
				}
				throw $e;
			}
			$this->logger->info('learncheck mastery rebuild finished', [
				'app' => 'learncheck',
				'course_id' => $courseId,
				'user_id' => $uid,
				'objectives' => count($projection['output']['objectives']),
				'persisted' => count($projection['persist_rows']),
			]);
			return $projection['output'];
		} finally {
			$this->locking->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}

	/**
	 * Structural course facts shared by the projection and the session
	 * planner so one request scans questions, modules and objective links
	 * once instead of once per consumer.
	 *
	 * @return array{objectives:list<Objective>,objectiveIds:list<int>,activeQuestions:array<int,array{pool_id:int}>,questionWeights:array<int,array<int,int>>,lessonLinks:array<int,int>,mappedQuestionIds:array<int,bool>}
	 */
	public function courseStructure(int $courseId): array
	{
		$objectives = $this->objectives->findByCourse($courseId, false);
		$objectiveIds = array_map(static fn (Objective $o): int => (int)$o->getId(), $objectives);
		$modules = $this->courseModules($courseId);
		$activeQuestions = $this->activeCourseQuestions($courseId);
		[$questionWeights, $lessonLinks, $mappedQuestionIds] = $this->expandMappings($objectiveIds, $activeQuestions, $modules);
		return [
			'objectives' => $objectives,
			'objectiveIds' => $objectiveIds,
			'activeQuestions' => $activeQuestions,
			'questionWeights' => $questionWeights,
			'lessonLinks' => $lessonLinks,
			'mappedQuestionIds' => $mappedQuestionIds,
		];
	}

	/**
	 * Pure projection calculation exposed for deterministic replay tests. This
	 * method reads input facts but does not write projection rows.
	 *
	 * @param array{objectives:list<Objective>,objectiveIds:list<int>,activeQuestions:array<int,array{pool_id:int}>,questionWeights:array<int,array<int,int>>,lessonLinks:array<int,int>,mappedQuestionIds:array<int,bool>}|null $structure
	 *        precomputed {@see courseStructure()} result; computed on demand when null
	 * @return array{output:array<string,mixed>,persist_rows:list<ObjectiveMastery>}
	 */
	public function project(string $uid, int $courseId, \DateTimeImmutable $projectionAsOf, ?array $structure = null): array
	{
		$asOf = $projectionAsOf->setTimezone(new \DateTimeZone('UTC'));
		$asOfUnix = $asOf->getTimestamp();
		$structure = $structure ?? $this->courseStructure($courseId);
		$objectives = $structure['objectives'];
		$objectiveIds = $structure['objectiveIds'];
		$activeQuestions = $structure['activeQuestions'];
		$questionWeights = $structure['questionWeights'];
		$lessonLinks = $structure['lessonLinks'];
		$mappedQuestionIds = $structure['mappedQuestionIds'];

		$aggregates = [];
		foreach ($objectives as $objective) {
			$aggregates[(int)$objective->getId()] = [
				'evidence_count' => 0,
				'weighted_correct' => 0.0,
				'weighted_total' => 0.0,
				'last_unix' => null,
			];
		}
		$unmappedResponseCount = 0;
		foreach ($this->evidenceRows($uid, $courseId) as $row) {
			$effective = $this->effectiveEvidence($row);
			if ($effective === null) {
				continue;
			}
			$questionId = (int)$row['question_id'];
			if (!isset($activeQuestions[$questionId])) {
				continue;
			}
			$mappedAny = false;
			foreach ($objectiveIds as $objectiveId) {
				$linkWeight = $questionWeights[$objectiveId][$questionId] ?? null;
				if ($linkWeight === null) {
					continue;
				}
				$mappedAny = true;
				$respondedUnix = $this->unix($row['responded_at']);
				$ageDays = max(0, intdiv($asOfUnix - $respondedUnix, 86400));
				$recency = max(0.05, pow(0.5, $ageDays / 30));
				$weight = $effective['base_weight'] * $linkWeight * $recency;
				$agg = &$aggregates[$objectiveId];
				$agg['evidence_count']++;
				$agg['weighted_total'] += $weight;
				$agg['weighted_correct'] += $weight * $effective['outcome'];
				$agg['last_unix'] = max($agg['last_unix'] ?? 0, $respondedUnix);
				unset($agg);
			}
			if (!$mappedAny && !isset($mappedQuestionIds[$questionId])) {
				$unmappedResponseCount++;
			}
		}

		$states = [];
		foreach ($objectives as $objective) {
			$objectiveId = (int)$objective->getId();
			$agg = $aggregates[$objectiveId];
			$count = $agg['evidence_count'];
			$score = $count === 0 ? null : round(100 * $agg['weighted_correct'] / $agg['weighted_total'], 1);
			$uncertainty = round(1 / sqrt($count + 1), 3);
			$lastUnix = $agg['last_unix'];
			$state = 'building';
			if ($count === 0) {
				$state = 'not_started';
			} elseif ($count >= 3 && $score !== null && $score < 60) {
				$state = 'needs_review';
			} elseif ($count >= 5 && $score !== null && $score >= (int)$objective->getMasteryThreshold()) {
				$lastAgeDays = $lastUnix === null ? PHP_INT_MAX : max(0, intdiv($asOfUnix - $lastUnix, 86400));
				$state = $lastAgeDays <= 30 ? 'secure' : 'decaying';
			}
			$states[$objectiveId] = [
				'objective' => $objective,
				'state' => $state,
				'mastery_score' => $score,
				'evidence_count' => $count,
				'weighted_correct' => $agg['weighted_correct'],
				'weighted_total' => $agg['weighted_total'],
				'uncertainty' => $uncertainty,
				'last_unix' => $lastUnix,
			];
		}

		$prereqMap = [];
		foreach ($this->prereqs->findByCourse($courseId) as $row) {
			$prereqMap[(int)$row->getObjectiveId()][] = (int)$row->getPrereqObjectiveId();
		}
		$outObjectives = [];
		$persistRows = [];
		foreach ($objectives as $objective) {
			$objectiveId = (int)$objective->getId();
			$calc = $states[$objectiveId];
			$weakPrereqs = [];
			foreach ($prereqMap[$objectiveId] ?? [] as $prereqId) {
				if (in_array($states[$prereqId]['state'] ?? 'not_started', ['needs_review', 'decaying'], true)) {
					$weakPrereqs[] = $prereqId;
				}
			}
			sort($weakPrereqs, SORT_NUMERIC);
			$lastEvidenceAt = $calc['last_unix'] === null ? null : gmdate('Y-m-d\TH:i:s+00:00', $calc['last_unix']);
			$rowOut = [
				'objective_id' => $objectiveId,
				'title' => $objective->getTitle(),
				'learner_statement' => $objective->getLearnerStatement(),
				'state' => $calc['state'],
				'mastery_score' => $calc['mastery_score'],
				'evidence_count' => $calc['evidence_count'],
				'uncertainty' => $calc['uncertainty'],
				'last_evidence_at' => $lastEvidenceAt,
				'weak_prereq_objective_ids' => $weakPrereqs,
				'remediation' => [
					'lesson_module_id' => $lessonLinks[$objectiveId] ?? null,
					'practice_available' => ($questionWeights[$objectiveId] ?? []) !== [],
				],
				'archived' => (int)$objective->getActive() !== 1,
			];
			$outObjectives[] = $rowOut;

			if ($calc['evidence_count'] > 0) {
				$persist = new ObjectiveMastery();
				$persist->setUserId($uid);
				$persist->setCourseId($courseId);
				$persist->setObjectiveId($objectiveId);
				$persist->setAlgorithmVersion(self::ALGORITHM_VERSION);
				$persist->setMasteryScore($calc['mastery_score']);
				$persist->setEvidenceCount($calc['evidence_count']);
				$persist->setWeightedCorrect(round($calc['weighted_correct'], 6));
				$persist->setWeightedTotal(round($calc['weighted_total'], 6));
				$persist->setUncertainty($calc['uncertainty']);
				$persist->setState($calc['state']);
				$persist->setLastEvidenceAt($calc['last_unix'] === null ? null : (new \DateTime('@' . $calc['last_unix']))->setTimezone(new \DateTimeZone('UTC')));
				$persist->setProjectionStale(0);
				$persistRows[] = $persist;
			}
		}

		$unmappedQuestionCount = 0;
		foreach (array_keys($activeQuestions) as $questionId) {
			if (!isset($mappedQuestionIds[$questionId])) {
				$unmappedQuestionCount++;
			}
		}
		return [
			'output' => [
				'algorithm_version' => self::ALGORITHM_VERSION,
				'generated_at' => $asOf->format('Y-m-d\TH:i:sP'),
				'stale' => false,
				'objectives' => $outObjectives,
				'unmapped_coverage' => [
					'question_count' => $unmappedQuestionCount,
					'response_count' => $unmappedResponseCount,
				],
			],
			'persist_rows' => $persistRows,
		];
	}

	/** @return array<int,array{id:int,kind:string,ref_pool_id:?int,position:int}> */
	private function courseModules(int $courseId): array
	{
		$rows = $this->db->executeQuery(
			'SELECT id, kind, ref_pool_id, position FROM *PREFIX*lrc_module WHERE course_id = ? ORDER BY position ASC, id ASC',
			[$courseId]
		)->fetchAll();
		$out = [];
		foreach ($rows as $row) {
			$out[(int)$row['id']] = [
				'id' => (int)$row['id'],
				'kind' => (string)$row['kind'],
				'ref_pool_id' => $row['ref_pool_id'] === null ? null : (int)$row['ref_pool_id'],
				'position' => (int)$row['position'],
			];
		}
		return $out;
	}

	/** @return array<int,array{pool_id:int}> active visible question facts keyed by question id */
	private function activeCourseQuestions(int $courseId): array
	{
		$rows = $this->db->executeQuery(
			'SELECT q.id, q.pool_id FROM *PREFIX*lrc_question q JOIN *PREFIX*lrc_pool p ON p.id = q.pool_id'
			. ' WHERE p.course_id = ? AND q.active = 1 ORDER BY q.id ASC',
			[$courseId]
		)->fetchAll();
		$out = [];
		foreach ($rows as $row) {
			$out[(int)$row['id']] = ['pool_id' => (int)$row['pool_id']];
		}
		return $out;
	}

	/**
	 * Expand question/pool/module links to question weights. If overlapping
	 * links reach the same question, the maximum configured link weight wins;
	 * one response then contributes once per objective, never multiple times.
	 *
	 * @param list<int> $objectiveIds
	 * @param array<int,array{pool_id:int}> $activeQuestions
	 * @param array<int,array{id:int,kind:string,ref_pool_id:?int,position:int}> $modules
	 * @return array{0:array<int,array<int,int>>,1:array<int,int>,2:array<int,bool>}
	 */
	private function expandMappings(array $objectiveIds, array $activeQuestions, array $modules): array
	{
		$weights = array_fill_keys($objectiveIds, []);
		$lessonLinks = [];
		$mappedQuestionIds = [];
		if ($objectiveIds === []) {
			return [$weights, $lessonLinks, $mappedQuestionIds];
		}
		$questionsByPool = [];
		foreach ($activeQuestions as $questionId => $question) {
			$questionsByPool[$question['pool_id']][] = $questionId;
		}
		foreach ($this->links->findRowsByObjectives($objectiveIds) as $link) {
			$objectiveId = $link['objective_id'];
			$targetType = $link['target_type'];
			$targetId = $link['target_id'];
			$weight = $link['weight'];
			$questionIds = [];
			if ($targetType === 'question') {
				if (isset($activeQuestions[$targetId])) {
					$questionIds = [$targetId];
				}
			} else {
				$poolId = null;
				if ($targetType === 'pool') {
					$poolId = $targetId;
				} elseif ($targetType === 'module' && isset($modules[$targetId])) {
					$module = $modules[$targetId];
					if ($module['kind'] === 'lesson') {
						$current = $lessonLinks[$objectiveId] ?? null;
						if ($current === null || $this->moduleLessThan($modules[$targetId], $modules[$current])) {
							$lessonLinks[$objectiveId] = $targetId;
						}
					}
					$poolId = $module['ref_pool_id'];
				}
				if ($poolId !== null) {
					$questionIds = $questionsByPool[$poolId] ?? [];
				}
			}
			foreach ($questionIds as $questionId) {
				$weights[$objectiveId][$questionId] = max($weights[$objectiveId][$questionId] ?? 0, $weight);
				$mappedQuestionIds[$questionId] = true;
			}
		}
		foreach ($weights as &$questionWeights) {
			ksort($questionWeights, SORT_NUMERIC);
		}
		unset($questionWeights);
		return [$weights, $lessonLinks, $mappedQuestionIds];
	}

	/** @param array{id:int,kind:string,ref_pool_id:?int,position:int} $a @param array{id:int,kind:string,ref_pool_id:?int,position:int} $b */
	private function moduleLessThan(array $a, array $b): bool
	{
		return $a['position'] !== $b['position'] ? $a['position'] < $b['position'] : $a['id'] < $b['id'];
	}

	/** @return list<array<string,mixed>> deterministic response-id order */
	private function evidenceRows(string $uid, int $courseId): array
	{
		return $this->db->executeQuery(
			'SELECT r.id AS response_id, r.question_id, r.responded_at, r.correct AS auto_correct, r.needs_review AS auto_needs_review,'
			. ' rev.verdict, a.id AS attempt_row_id, a.quiz_kind, a.module_id, m.kind AS module_kind, ap.submitted_at'
			. ' FROM *PREFIX*lrc_response r'
			. ' JOIN *PREFIX*lrc_question q ON q.id = r.question_id AND q.active = 1'
			. ' JOIN *PREFIX*lrc_pool p ON p.id = q.pool_id AND p.course_id = ?'
			. ' LEFT JOIN *PREFIX*lrc_review rev ON rev.response_id = r.id'
			. ' LEFT JOIN *PREFIX*lrc_attempt a ON a.id = r.attempt_id'
			. ' LEFT JOIN *PREFIX*lrc_attempt_proj ap ON ap.attempt_id = a.id'
			. ' LEFT JOIN *PREFIX*lrc_module m ON m.id = a.module_id'
			. ' WHERE r.user_id = ? ORDER BY r.id ASC',
			[$courseId, $uid]
		)->fetchAll();
	}

	/**
	 * Effective correctness after review resolution. Pending reviews contribute
	 * no mastery; exams contribute only after the standardized submit boundary.
	 *
	 * @param array<string,mixed> $row
	 * @return array{base_weight:float,outcome:int}|null
	 */
	private function effectiveEvidence(array $row): ?array
	{
		$verdict = $row['verdict'] === null ? '' : (string)$row['verdict'];
		$correct = match ($verdict) {
			'accepted' => 1,
			'rejected' => 0,
			default => $row['auto_correct'] === null ? null : (int)$row['auto_correct'],
		};
		$pendingReview = $verdict === '' && (int)$row['auto_needs_review'] === 1;
		if ($pendingReview || $correct === null) {
			return null;
		}
		$quizKind = $row['quiz_kind'] === null ? '' : (string)$row['quiz_kind'];
		if ($quizKind === 'exam' && empty($row['submitted_at'])) {
			return null;
		}
		$base = 1.0;
		if ($quizKind === 'exam') {
			$base = 1.5;
		} elseif (($row['module_kind'] ?? null) === 'lesson') {
			$base = 1.1;
		} elseif (($row['module_kind'] ?? null) === 'quiz') {
			$base = 1.2;
		}
		return ['base_weight' => $base, 'outcome' => $correct === 1 ? 1 : 0];
	}

	private function unix(mixed $value): int
	{
		if ($value instanceof \DateTimeInterface) {
			return $value->getTimestamp();
		}
		return (new \DateTimeImmutable((string)$value))->getTimestamp();
	}
}
