<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\Objective;
use OCA\LearnCheck\Db\ObjectiveLinkMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCP\IDBConnection;
use OCP\IURLGenerator;

/**
 * Learnability FM-10: instructor objective heatmap projection.
 *
 * Read-only aggregate over the deterministic objmast_v1 projection. Assignment
 * scope is enforced through AssignmentAuthorizationService and may use the
 * spec-approved small-cohort assignment rows; no learner identity is exposed.
 * Course-wide aggregate rows obey the hard privacy floor and are suppressed,
 * never approximated, below ten evidence-bearing learners.
 */
class HeatmapService
{
	public const PRIVACY_FLOOR = 10;

	public function __construct(
		private readonly AssignmentAuthorizationService $assignmentAuth,
		private readonly CourseService $courses,
		private readonly AccessControlService $access,
		private readonly ObjectiveMapper $objectives,
		private readonly ObjectiveLinkMapper $links,
		private readonly ModuleService $modules,
		private readonly SessionPlanService $sessionPlans,
		private readonly IDBConnection $db,
		private readonly IURLGenerator $urls,
	) {
	}

	/** Assignment-scoped aggregate heatmap; uniform 404 outside manager scope. */
	public function assignmentHeatmap(string $uid, int $assignmentId): array
	{
		$assignment = $this->assignmentAuth->requireManageable($uid, $assignmentId);
		$users = $this->assignmentUsers($assignmentId);
		$payload = $this->heatmap((int)$assignment->getCourseId(), $users, false);
		$payload['course_id'] = (int)$assignment->getCourseId();
		$payload['scope'] = ['type' => 'assignment', 'id' => $assignmentId];
		return $payload;
	}

	/** Course-wide aggregate heatmap. Small cohorts are suppressed wholesale. */
	public function courseHeatmap(string $uid, int $courseId): array
	{
		$course = $this->courses->get($courseId);
		if ($course === null) {
			throw new NotFoundException();
		}
		$allowed = $this->courses->canEdit($uid, $course)
			|| ($this->access->isManager($uid) && $this->courses->canView($uid, $course));
		if (!$allowed) {
			throw new NotFoundException();
		}
		$users = $this->courseEvidenceUsers($courseId);
		$payload = $this->heatmap($courseId, $users, true);
		$payload['course_id'] = $courseId;
		$payload['scope'] = ['type' => 'course', 'id' => $courseId];
		return $payload;
	}

	/**
	 * Create the deterministic reteach deep link and prove its server-side
	 * session plan is objective-filtered. No questions/pools are duplicated.
	 *
	 * @return array<string,mixed>
	 */
	public function reteach(string $uid, int $assignmentId, int $objectiveId, int $size = 10): array
	{
		$assignment = $this->assignmentAuth->requireManageable($uid, $assignmentId);
		if ($size < 1 || $size > 100) {
			throw new ValidationException(['size' => 'integer 1..100']);
		}
		$courseId = (int)$assignment->getCourseId();
		$objective = $this->objectiveInCourse($courseId, $objectiveId);
		if ((int)$objective->getActive() !== 1) {
			throw new ValidationException(['objective_id' => 'archived objectives are not offered for new reteach actions']);
		}
		$plan = $this->sessionPlans->planForUser($uid, $courseId, $size, 'normal', null, null, $objectiveId, false);
		$items = array_values(array_map(static fn (array $item): int => (int)$item['question_id'], (array)($plan['items'] ?? [])));
		if ($items === []) {
			throw new ValidationException(['objective_id' => 'no active non-exam questions are linked to this objective'], 'reteach_no_eligible_questions');
		}
		foreach ((array)($plan['items'] ?? []) as $item) {
			$linked = array_map('intval', (array)($item['objective_ids'] ?? []));
			if (!in_array($objectiveId, $linked, true)) {
				throw new \RuntimeException('reteach session plan escaped its objective filter');
			}
		}
		$deeplink = $this->practiceDeeplink($courseId, $objectiveId, $size);
		return [
			'reteach' => [
				'available' => true,
				'objective_id' => $objectiveId,
				'eligible_question_count' => $this->eligibleQuestionCount($courseId, $objectiveId),
				'deeplink' => $deeplink,
				'session_plan' => $plan,
			],
		];
	}

	/** Privacy floor boundary: 0..floor-1 suppresses; floor and above may aggregate. */
	public static function privacyFloorSuppressed(int $evidenceLearnerCount): bool
	{
		return $evidenceLearnerCount < self::PRIVACY_FLOOR;
	}

	/** @param list<string> $users @return array<string,mixed> */
	private function heatmap(int $courseId, array $users, bool $privacyFloorApplies): array
	{
		$generatedAt = gmdate('Y-m-d\TH:i:s\Z');
		$objectiveRows = $this->objectives->findByCourse($courseId, false);
		$mastery = $this->masteryAggregates($courseId, $users);
		$evidenceUsers = $this->evidenceUsersFromAggregates($mastery);
		$cohortSuppressed = $privacyFloorApplies && self::privacyFloorSuppressed(count($evidenceUsers));
		$misconceptions = $cohortSuppressed ? [] : $this->topMisconceptions($courseId, $users);
		$rows = [];
		foreach ($objectiveRows as $objective) {
			$objectiveId = (int)$objective->getId();
			$eligible = $this->eligibleQuestionCount($courseId, $objectiveId);
			$row = [
				'objective_id' => $objectiveId,
				'title' => (string)$objective->getTitle(),
				'archived' => (int)$objective->getActive() !== 1,
				'mastery_band' => 'not_started',
				'evidence_count' => 0,
				'learner_count' => 0,
				'top_misconception' => null,
				'last_activity_at' => null,
				'reteach' => [
					'eligible_question_count' => $eligible,
					'available' => (int)$objective->getActive() === 1 && $eligible > 0,
					'deeplink' => (int)$objective->getActive() === 1 && $eligible > 0 ? $this->practiceDeeplink($courseId, $objectiveId, 10) : null,
				],
			];
			$agg = $mastery[$objectiveId] ?? null;
			if ($agg !== null) {
				$row['evidence_count'] = (int)$agg['evidence_count'];
				$row['learner_count'] = (int)$agg['learner_count'];
				$row['mastery_band'] = $this->bandFor($objective, (int)$agg['evidence_count'], (float)$agg['weighted_correct'], (float)$agg['weighted_total'], $agg['last_unix'] !== null ? (int)$agg['last_unix'] : null);
				$row['last_activity_at'] = $agg['last_unix'] !== null ? gmdate('Y-m-d\TH:i:s\Z', (int)$agg['last_unix']) : null;
				$row['top_misconception'] = $misconceptions[$objectiveId] ?? null;
			}
			if ($cohortSuppressed) {
				$row['mastery_band'] = null;
				$row['evidence_count'] = null;
				$row['learner_count'] = null;
				$row['top_misconception'] = null;
				$row['last_activity_at'] = null;
				$row['suppressed'] = true;
				$row['suppression_reason'] = 'privacy_floor';
			}
			$rows[] = $row;
		}
		return [
			'generated_at' => $generatedAt,
			'algorithm_version' => 'objmast_v1',
			'privacy' => ['floor' => self::PRIVACY_FLOOR, 'suppressed' => $cohortSuppressed],
			'rows' => $rows,
		];
	}

	/** @return list<string> active obligation users */
	private function assignmentUsers(int $assignmentId): array
	{
		$rows = $this->db->executeQuery(
			'SELECT DISTINCT user_id FROM *PREFIX*lrc_obligation WHERE assignment_id = ? AND status != ? ORDER BY user_id ASC',
			[$assignmentId, 'removed']
		)->fetchAll();
		return array_values(array_map(static fn (array $row): string => (string)$row['user_id'], $rows));
	}

	/** @return list<string> users represented in the objective mastery projection */
	private function courseEvidenceUsers(int $courseId): array
	{
		$rows = $this->db->executeQuery(
			'SELECT DISTINCT user_id FROM *PREFIX*lrc_objmast WHERE course_id = ? AND evidence_count > 0 ORDER BY user_id ASC',
			[$courseId]
		)->fetchAll();
		return array_values(array_map(static fn (array $row): string => (string)$row['user_id'], $rows));
	}

	/**
	 * @param list<string> $users
	 * @return array<int,array{evidence_count:int,learner_count:int,weighted_correct:float,weighted_total:float,last_unix:?int,users:array<string,bool>}>
	 */
	private function masteryAggregates(int $courseId, array $users): array
	{
		if ($users === []) {
			return [];
		}
		$out = [];
		foreach (array_chunk($users, 200) as $chunk) {
			$marks = implode(',', array_fill(0, count($chunk), '?'));
			$rows = $this->db->executeQuery(
				'SELECT objective_id, user_id, evidence_count, weighted_correct, weighted_total, last_evidence_at'
				. ' FROM *PREFIX*lrc_objmast WHERE course_id = ? AND user_id IN (' . $marks . ')',
				array_merge([$courseId], $chunk)
			)->fetchAll();
			foreach ($rows as $row) {
				$objectiveId = (int)$row['objective_id'];
				$out[$objectiveId] ??= ['evidence_count' => 0, 'learner_count' => 0, 'weighted_correct' => 0.0, 'weighted_total' => 0.0, 'last_unix' => null, 'users' => []];
				$count = (int)$row['evidence_count'];
				$out[$objectiveId]['evidence_count'] += $count;
				$out[$objectiveId]['weighted_correct'] += (float)$row['weighted_correct'];
				$out[$objectiveId]['weighted_total'] += (float)$row['weighted_total'];
				if ($count > 0) {
					$out[$objectiveId]['users'][(string)$row['user_id']] = true;
				}
				$last = $row['last_evidence_at'] !== null ? strtotime((string)$row['last_evidence_at']) : null;
				if ($last !== null && $last !== false && ($out[$objectiveId]['last_unix'] === null || $last > $out[$objectiveId]['last_unix'])) {
					$out[$objectiveId]['last_unix'] = $last;
				}
			}
		}
		foreach ($out as &$agg) {
			$agg['learner_count'] = count($agg['users']);
		}
		return $out;
	}

	/** @param array<int,array<string,mixed>> $aggregates @return list<string> */
	private function evidenceUsersFromAggregates(array $aggregates): array
	{
		$users = [];
		foreach ($aggregates as $agg) {
			foreach (array_keys((array)($agg['users'] ?? [])) as $uid) {
				$users[(string)$uid] = true;
			}
		}
		return array_keys($users);
	}

	private function bandFor(Objective $objective, int $count, float $correct, float $total, ?int $lastUnix): string
	{
		if ($count === 0 || $total <= 0.0) {
			return 'not_started';
		}
		$score = 100 * $correct / $total;
		if ($count >= 3 && $score < 60) {
			return 'needs_review';
		}
		if ($count >= 5 && $score >= (int)$objective->getMasteryThreshold()) {
			$ageDays = $lastUnix === null ? PHP_INT_MAX : max(0, intdiv(time() - $lastUnix, 86400));
			return $ageDays <= 30 ? 'secure' : 'decaying';
		}
		return 'building';
	}

	private function objectiveInCourse(int $courseId, int $objectiveId): Objective
	{
		foreach ($this->objectives->findByCourse($courseId, false) as $objective) {
			if ((int)$objective->getId() === $objectiveId) {
				return $objective;
			}
		}
		throw new ValidationException(['objective_id' => 'objective in this course expected']);
	}

	private function practiceDeeplink(int $courseId, int $objectiveId, int $size): string
	{
		return $this->urls->linkToRoute('learncheck.page.practice', ['courseId' => $courseId])
			. '?' . http_build_query(['objective_id' => $objectiveId, 'size' => $size]);
	}

	/** Active, non-exam questions linked directly or through pool/module links. */
	private function eligibleQuestionCount(int $courseId, int $objectiveId): int
	{
		return count($this->eligibleQuestionIds($courseId, $objectiveId));
	}

	/** @return array<int,bool> question id set */
	private function eligibleQuestionIds(int $courseId, int $objectiveId): array
	{
		$examPoolIds = array_fill_keys($this->modules->examPoolIds($courseId), true);
		$modulePool = [];
		foreach ($this->modules->listForCourseInternal($courseId) as $module) {
			if ($module instanceof Module && $module->getRefPoolId() !== null) {
				$modulePool[(int)$module->getId()] = (int)$module->getRefPoolId();
			}
		}
		$questionIds = [];
		$poolIds = [];
		foreach ($this->links->findByObjectives([$objectiveId]) as $link) {
			if ((int)$link->getObjectiveId() !== $objectiveId) {
				continue;
			}
			if ($link->getTargetType() === 'question') {
				$questionIds[(int)$link->getTargetId()] = true;
			} elseif ($link->getTargetType() === 'pool') {
				$poolIds[(int)$link->getTargetId()] = true;
			} elseif ($link->getTargetType() === 'module' && isset($modulePool[(int)$link->getTargetId()])) {
				$poolIds[$modulePool[(int)$link->getTargetId()]] = true;
			}
		}
		if ($poolIds !== []) {
			$marks = implode(',', array_fill(0, count($poolIds), '?'));
			$rows = $this->db->executeQuery(
				'SELECT id FROM *PREFIX*lrc_question WHERE pool_id IN (' . $marks . ')',
				array_keys($poolIds)
			)->fetchAll();
			foreach ($rows as $row) {
				$questionIds[(int)$row['id']] = true;
			}
		}
		if ($questionIds === []) {
			return [];
		}
		$marks = implode(',', array_fill(0, count($questionIds), '?'));
		$rows = $this->db->executeQuery(
			'SELECT q.id, q.pool_id FROM *PREFIX*lrc_question q WHERE q.active = 1 AND q.id IN (' . $marks . ')',
			array_keys($questionIds)
		)->fetchAll();
		$out = [];
		foreach ($rows as $row) {
			if (!isset($examPoolIds[(int)$row['pool_id']])) {
				$out[(int)$row['id']] = true;
			}
		}
		return $out;
	}

	/**
	 * Historical evidence linkage for heatmap misconception aggregation. Unlike
	 * reteach eligibility this deliberately includes inactive questions and
	 * exam-pool questions: the heatmap explains evidence that already happened;
	 * it must not rewrite history when content is deactivated or assessed in an
	 * exam. Reteach filtering remains separately enforced by eligibleQuestionIds().
	 *
	 * @return array<int,bool> question id set
	 */
	private function evidenceQuestionIds(int $courseId, int $objectiveId): array
	{
		$modulePool = [];
		foreach ($this->modules->listForCourseInternal($courseId) as $module) {
			if ($module instanceof Module && $module->getRefPoolId() !== null) {
				$modulePool[(int)$module->getId()] = (int)$module->getRefPoolId();
			}
		}
		$questionIds = [];
		$poolIds = [];
		foreach ($this->links->findByObjectives([$objectiveId]) as $link) {
			if ((int)$link->getObjectiveId() !== $objectiveId) {
				continue;
			}
			if ($link->getTargetType() === 'question') {
				$questionIds[(int)$link->getTargetId()] = true;
			} elseif ($link->getTargetType() === 'pool') {
				$poolIds[(int)$link->getTargetId()] = true;
			} elseif ($link->getTargetType() === 'module' && isset($modulePool[(int)$link->getTargetId()])) {
				$poolIds[$modulePool[(int)$link->getTargetId()]] = true;
			}
		}
		if ($poolIds !== []) {
			$marks = implode(',', array_fill(0, count($poolIds), '?'));
			$rows = $this->db->executeQuery(
				'SELECT id FROM *PREFIX*lrc_question WHERE pool_id IN (' . $marks . ')',
				array_keys($poolIds)
			)->fetchAll();
			foreach ($rows as $row) {
				$questionIds[(int)$row['id']] = true;
			}
		}
		return $questionIds;
	}

	/**
	 * Best-effort aggregate distractor misconception counts from immutable served
	 * snapshots; no learner identity is returned.
	 *
	 * @param list<string> $users
	 * @return array<int,array{code:string,title:string,count:int}>
	 */
	private function topMisconceptions(int $courseId, array $users): array
	{
		if ($users === []) {
			return [];
		}
		$objectiveByQuestion = [];
		foreach ($this->objectives->findByCourse($courseId, false) as $objective) {
			foreach (array_keys($this->evidenceQuestionIds($courseId, (int)$objective->getId())) as $questionId) {
				$objectiveByQuestion[$questionId][] = (int)$objective->getId();
			}
		}
		if ($objectiveByQuestion === []) {
			return [];
		}
		$counts = [];
		foreach (array_chunk($users, 200) as $chunk) {
			$marks = implode(',', array_fill(0, count($chunk), '?'));
			$rows = $this->db->executeQuery(
				'SELECT r.question_id, r.payload AS answer_payload, s.snapshot_json'
				. ' FROM *PREFIX*lrc_response r'
				. ' JOIN *PREFIX*lrc_question q ON q.id = r.question_id'
				. ' JOIN *PREFIX*lrc_pool p ON p.id = q.pool_id'
				. ' LEFT JOIN *PREFIX*lrc_attsnap s ON s.attempt_id = r.attempt_id AND s.question_id = r.question_id'
				. ' WHERE p.course_id = ? AND r.correct = 0 AND r.user_id IN (' . $marks . ')',
				array_merge([$courseId], $chunk)
			)->fetchAll();
			foreach ($rows as $row) {
				$questionId = (int)$row['question_id'];
				$objectiveIds = $objectiveByQuestion[$questionId] ?? [];
				if ($objectiveIds === []) {
					continue;
				}
				$snapshot = json_decode((string)($row['snapshot_json'] ?? ''), true);
				$answer = json_decode((string)$row['answer_payload'], true);
				$selected = $this->selectedOptionIds((string)($snapshot['type'] ?? ''), $answer);
				foreach ((array)($snapshot['payload']['options'] ?? []) as $option) {
					if (!is_array($option) || !in_array((string)($option['id'] ?? ''), $selected, true)) {
						continue;
					}
					$code = trim((string)($option['misconception_code'] ?? ''));
					if ($code === '') {
						continue;
					}
					$title = $this->misconceptionTitle($courseId, $code) ?? $code;
					foreach ($objectiveIds as $objectiveId) {
						$counts[$objectiveId][$code]['title'] = $title;
						$counts[$objectiveId][$code]['count'] = ($counts[$objectiveId][$code]['count'] ?? 0) + 1;
					}
				}
			}
		}
		$out = [];
		foreach ($counts as $objectiveId => $byCode) {
			uasort($byCode, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp((string)$a['title'], (string)$b['title']));
			$code = (string)array_key_first($byCode);
			$out[$objectiveId] = ['code' => $code, 'title' => (string)$byCode[$code]['title'], 'count' => (int)$byCode[$code]['count']];
		}
		return $out;
	}

	private function misconceptionTitle(int $courseId, string $code): ?string
	{
		$row = $this->db->executeQuery('SELECT title FROM *PREFIX*lrc_miscon WHERE course_id = ? AND code = ? AND active = 1', [$courseId, $code])->fetch();
		return is_array($row) ? (string)$row['title'] : null;
	}

	/** @return list<string> */
	private function selectedOptionIds(string $type, mixed $answer): array
	{
		if ($type === 'single') {
			$chosen = is_array($answer) ? ($answer['option_id'] ?? $answer[0] ?? null) : $answer;
			return $chosen === null ? [] : [(string)$chosen];
		}
		if ($type === 'multi') {
			$ids = is_array($answer) ? ($answer['option_ids'] ?? $answer) : [];
			return is_array($ids) ? array_values(array_map('strval', $ids)) : [];
		}
		return [];
	}
}
