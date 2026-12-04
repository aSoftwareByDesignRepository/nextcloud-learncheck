<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\AttemptEvent;
use OCA\LearnCheck\Db\AttemptEventMapper;
use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\AttsnapMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\ObjectiveLinkMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\ResponseMapper;
use OCP\IURLGenerator;

/**
 * FM-07 feedback/debrief projection. It reads frozen attempt snapshots and
 * append-only responses; it never mutates response history.
 */
class MisconceptionFeedbackService
{
	public function __construct(
		private readonly MisconceptionService $misconceptions,
		private readonly ObjectiveMapper $objectives,
		private readonly ObjectiveLinkMapper $links,
		private readonly ModuleMapper $modules,
		private readonly PoolMapper $pools,
		private readonly QuestionMapper $questions,
		private readonly AttsnapMapper $snapshots,
		private readonly AttemptEventMapper $events,
		private readonly AttemptMapper $attemptRows,
		private readonly ResponseMapper $responses,
		private readonly ModuleService $moduleService,
		private readonly IURLGenerator $urls,
	) {
	}

	/**
	 * Resolve additive immediate-feedback metadata from the frozen snapshot.
	 * @param array<string,mixed> $snapshotPayload
	 * @return array{option_feedback:list<array<string,mixed>>,remediation:?array<string,mixed>}
	 */
	public function feedbackForResponse(Attempt $attempt, Response $response, string $type, array $snapshotPayload): array
	{
		$pool = $this->pools->findById((int)$attempt->getPoolId());
		if ($pool === null) {
			return ['option_feedback' => [], 'remediation' => null];
		}
		$courseId = (int)$pool->getCourseId();
		$answer = json_decode((string)$response->getPayload(), true);
		$selected = $this->selectedOptionIds($type, $answer);
		$out = [];
		foreach ((array)($snapshotPayload['options'] ?? []) as $option) {
			if (!is_array($option)) {
				continue;
			}
			$optionId = (string)($option['id'] ?? '');
			if ($optionId === '' || !in_array($optionId, $selected, true)) {
				continue;
			}
			$feedback = array_key_exists('feedback', $option) && trim((string)$option['feedback']) !== '' ? (string)$option['feedback'] : null;
			$code = array_key_exists('misconception_code', $option) && trim((string)$option['misconception_code']) !== '' ? trim((string)$option['misconception_code']) : null;
			if ($feedback === null && $code === null) {
				continue;
			}
			$row = [
				'option_id' => $optionId,
				'selected' => true,
				'correct' => (bool)($option['correct'] ?? false),
				'feedback' => $feedback,
				'misconception' => null,
			];
			if ($code !== null) {
				$misconception = $this->misconceptions->findActiveForCourse($courseId, $code);
				if ($misconception !== null) {
					$row['misconception'] = ['code' => (string)$misconception->getCode(), 'title' => (string)$misconception->getTitle()];
				}
			}
			$out[] = $row;
		}
		return [
			'option_feedback' => $out,
			'remediation' => $this->remediationForQuestion($courseId, (int)$response->getQuestionId(), $snapshotPayload, $out),
		];
	}

	/** @return array<string,mixed>|null */
	private function remediationForQuestion(int $courseId, int $questionId, array $payload, array $optionFeedback): ?array
	{
		$objectiveId = null;
		foreach ($optionFeedback as $row) {
			$code = $row['misconception']['code'] ?? null;
			if ($code !== null) {
				$misconception = $this->misconceptions->findActiveForCourse($courseId, (string)$code);
				if ($misconception?->getObjectiveId() !== null) {
					$objectiveId = (int)$misconception->getObjectiveId();
					break;
				}
			}
		}
		$payloadRemediation = is_array($payload['remediation'] ?? null) ? $payload['remediation'] : [];
		if ($objectiveId === null && isset($payloadRemediation['objective_id']) && is_numeric($payloadRemediation['objective_id'])) {
			$objectiveId = (int)$payloadRemediation['objective_id'];
		}
		if ($objectiveId === null) {
			$linked = $this->objectiveIdsForTarget($courseId, 'question', $questionId);
			$objectiveId = $linked[0] ?? null;
		}
		$objective = $objectiveId !== null ? $this->objectives->findById($objectiveId) : null;
		if ($objective === null || (int)$objective->getCourseId() !== $courseId) {
			return null;
		}
		$lessonModuleId = $this->lessonModuleFor($courseId, $objectiveId, isset($payloadRemediation['lesson_module_id']) && is_numeric($payloadRemediation['lesson_module_id']) ? (int)$payloadRemediation['lesson_module_id'] : null);
		return [
			'objective' => ['id' => $objectiveId, 'title' => (string)$objective->getTitle()],
			'course_id' => $courseId,
			'lesson_module_id' => $lessonModuleId,
			'practice_deeplink' => $this->practiceDeeplink($courseId, $objectiveId, 10),
		];
	}


	/**
	 * AC-106-5: record learner confusion as an append-only learning-help signal.
	 * It is deliberately not a question defect flag and never mutates response history.
	 * Repeat submission is idempotent at the API surface.
	 * @return array<string,mixed>
	 */
	public function recordLearningHelp(string $uid, int $responseId, ?string $source): array
	{
		$response = $this->responses->findById($responseId);
		if ($response === null || (string)$response->getUserId() !== $uid) {
			throw new \OCA\LearnCheck\Exception\NotFoundException();
		}
		$attemptId = (int)$response->getAttemptId();
		$attempt = $this->attemptRows->findById($attemptId);
		if ($attempt === null || $attempt->getQuizKind() !== 'practice') {
			throw new \OCA\LearnCheck\Exception\NotFoundException();
		}
		if ($source !== null && !in_array($source, ['immediate', 'debrief', 'companion'], true)) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['source' => 'one of immediate, debrief, companion']);
		}
		foreach ($this->events->findByAttempt($attemptId) as $event) {
			if ((string)$event->getKind() !== 'learning_help') {
				continue;
			}
			$payload = json_decode((string)$event->getPayloadJson(), true) ?: [];
			if ((int)($payload['response_id'] ?? 0) === $responseId) {
				return ['ok' => true, 'recorded' => true, 'duplicate' => true, 'response_id' => $responseId];
			}
		}
		$event = new AttemptEvent();
		$event->setAttemptId($attemptId);
		$event->setKind('learning_help');
		$event->setPayloadJson(json_encode([
			'response_id' => $responseId,
			'question_id' => (int)$response->getQuestionId(),
			'source' => $source ?? 'immediate',
		], JSON_UNESCAPED_SLASHES));
		$event->setCreatedAt(new \DateTime());
		$this->events->insert($event);
		return ['ok' => true, 'recorded' => true, 'duplicate' => false, 'response_id' => $responseId];
	}

	/**
	 * Build the additive learning debrief for one submitted practice attempt.
	 * @return array<string,mixed>|null null for exams/non-practice rows
	 */
	public function debriefForAttempt(Attempt $attempt): ?array
	{
		if ($attempt->getQuizKind() !== 'practice' || $attempt->getPoolId() === null) {
			return null;
		}
		$pool = $this->pools->findById((int)$attempt->getPoolId());
		if ($pool === null) {
			return null;
		}
		$courseId = (int)$pool->getCourseId();
		$attemptId = (int)$attempt->getId();
		$responses = $this->responses->findByAttempt($attemptId);
		$objectiveRows = $this->objectives->findByCourse($courseId, true);
		$objectiveById = [];
		foreach ($objectiveRows as $objective) {
			$objectiveById[(int)$objective->getId()] = $objective;
		}
		$stats = [];
		$misconceptionCounts = [];
		$calibration = ['confident_wrong' => 0, 'unsure_correct' => 0, 'confidence_answered' => 0];
		foreach ($responses as $response) {
			$questionId = (int)$response->getQuestionId();
			$linked = $this->objectiveIdsForQuestion($courseId, $questionId, $attempt->getModuleId() === null ? null : (int)$attempt->getModuleId());
			$correct = $response->getCorrect();
			$confidence = $response->getConfidence();
			if ($confidence !== null) {
				$calibration['confidence_answered']++;
				if ($confidence === 2 && $correct === 0) {
					$calibration['confident_wrong']++;
				}
				if ($confidence === 0 && $correct === 1) {
					$calibration['unsure_correct']++;
				}
			}
			foreach ($linked as $objectiveId) {
				if (!isset($objectiveById[$objectiveId])) {
					continue;
				}
				$stats[$objectiveId] ??= ['answered' => 0, 'correct' => 0, 'incorrect' => 0];
				$stats[$objectiveId]['answered']++;
				if ($correct === 1) {
					$stats[$objectiveId]['correct']++;
				} elseif ($correct === 0) {
					$stats[$objectiveId]['incorrect']++;
				}
			}
			if ($correct === 0) {
				foreach ($this->misconceptionsForResponse($courseId, $attemptId, $response) as $code => $title) {
					foreach ($linked as $objectiveId) {
						$misconceptionCounts[$objectiveId][$code]['title'] = $title;
						$misconceptionCounts[$objectiveId][$code]['count'] = ($misconceptionCounts[$objectiveId][$code]['count'] ?? 0) + 1;
					}
				}
			}
		}

		$objectiveResults = [];
		foreach ($stats as $objectiveId => $row) {
			$objective = $objectiveById[$objectiveId];
			$top = null;
			$rows = $misconceptionCounts[$objectiveId] ?? [];
			if ($rows !== []) {
				uasort($rows, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']) ?: strcmp((string)$a['title'], (string)$b['title']));
				$code = (string)array_key_first($rows);
				$top = ['code' => $code, 'title' => $rows[$code]['title'], 'count' => $rows[$code]['count']];
			}
			$lessonId = $this->lessonModuleFor($courseId, $objectiveId, null);
			$objectiveResults[] = [
				'objective_id' => $objectiveId,
				'title' => (string)$objective->getTitle(),
				'answered' => $row['answered'],
				'correct' => $row['correct'],
				'incorrect' => $row['incorrect'],
				'top_misconception' => $top,
				'remediation' => [
					'lesson_module_id' => $lessonId,
					'practice_available' => $this->practiceAvailable($courseId, $objectiveId),
				],
			];
		}
		usort($objectiveResults, static fn (array $a, array $b): int => ($b['incorrect'] <=> $a['incorrect']) ?: ($b['answered'] <=> $a['answered']) ?: ($a['objective_id'] <=> $b['objective_id']));
		return [
			'algorithm_version' => 'objmast_v1',
			'objective_results' => array_values($objectiveResults),
			'calibration' => $calibration,
			'next_action' => $this->nextAction($courseId, $attemptId, $objectiveResults, (string)$pool->getFeedback()),
		];
	}

	/** @param list<array<string,mixed>> $objectiveResults @return array<string,mixed> */
	private function nextAction(int $courseId, int $attemptId, array $objectiveResults, string $feedbackMode): array
	{
		$hasErrors = false;
		foreach ($objectiveResults as $row) {
			if (($row['incorrect'] ?? 0) > 0) {
				$hasErrors = true;
				break;
			}
		}
		if ($hasErrors && $feedbackMode !== 'immediate') {
			return [
				'type' => 'review_deferred_feedback',
				'deeplink' => $this->urls->linkToRoute('learncheck.page.session', ['attemptId' => $attemptId]),
				'reason' => 'highest_error_count',
			];
		}
		foreach ($objectiveResults as $row) {
			if (($row['incorrect'] ?? 0) < 1) {
				continue;
			}
			$objectiveId = (int)$row['objective_id'];
			if (($row['remediation']['practice_available'] ?? false) === true) {
				return [
					'type' => 'practice_objective',
					'objective_id' => $objectiveId,
					'lesson_module_id' => $row['remediation']['lesson_module_id'],
					'deeplink' => $this->practiceDeeplink($courseId, $objectiveId, 10),
					'reason' => 'highest_error_count',
				];
			}
			if ($row['remediation']['lesson_module_id'] !== null) {
				return [
					'type' => 'open_lesson',
					'objective_id' => $objectiveId,
					'lesson_module_id' => $row['remediation']['lesson_module_id'],
					'deeplink' => $this->urls->linkToRoute('learncheck.page.course', ['courseId' => $courseId]) . '#module-' . $row['remediation']['lesson_module_id'],
					'reason' => 'highest_error_count',
				];
			}
		}
		if ($objectiveResults === []) {
			return ['type' => 'none', 'reason' => 'no_mapped_objectives'];
		}
		if ($hasErrors) {
			return ['type' => 'none', 'reason' => 'no_eligible_questions'];
		}
		return ['type' => 'continue_course', 'deeplink' => $this->urls->linkToRoute('learncheck.page.course', ['courseId' => $courseId]), 'reason' => 'no_errors'];
	}

	private function practiceDeeplink(int $courseId, int $objectiveId, int $size): string
	{
		return $this->urls->linkToRoute('learncheck.page.practice', ['courseId' => $courseId])
			. '?' . http_build_query(['objective_id' => $objectiveId, 'size' => $size]);
	}

	/** @return list<int> */
	private function objectiveIdsForQuestion(int $courseId, int $questionId, ?int $moduleId): array
	{
		$ids = $this->objectiveIdsForTarget($courseId, 'question', $questionId);
		$question = $this->questions->findById($questionId);
		if ($question !== null) {
			$ids = array_merge($ids, $this->objectiveIdsForTarget($courseId, 'pool', (int)$question->getPoolId()));
		}
		if ($moduleId !== null) {
			$ids = array_merge($ids, $this->objectiveIdsForTarget($courseId, 'module', $moduleId));
		}
		$ids = array_values(array_unique(array_map('intval', $ids)));
		sort($ids, SORT_NUMERIC);
		return $ids;
	}

	/** @return list<int> */
	private function objectiveIdsForTarget(int $courseId, string $targetType, int $targetId): array
	{
		$out = [];
		foreach ($this->links->findByTarget($courseId, $targetType, $targetId) as $link) {
			$out[] = (int)$link->getObjectiveId();
		}
		sort($out, SORT_NUMERIC);
		return $out;
	}

	/** @return array<string,string> misconception code => title */
	private function misconceptionsForResponse(int $courseId, int $attemptId, Response $response): array
	{
		$payload = $this->snapshotPayload($attemptId, (int)$response->getQuestionId());
		$answer = json_decode((string)$response->getPayload(), true);
		$type = (string)($payload['type'] ?? '');
		$selected = $this->selectedOptionIds($type, $answer);
		$out = [];
		foreach ((array)($payload['payload']['options'] ?? []) as $option) {
			if (!is_array($option) || !in_array((string)($option['id'] ?? ''), $selected, true)) {
				continue;
			}
			$code = trim((string)($option['misconception_code'] ?? ''));
			if ($code === '') {
				continue;
			}
			$misconception = $this->misconceptions->findActiveForCourse($courseId, $code);
			if ($misconception !== null) {
				$out[(string)$misconception->getCode()] = (string)$misconception->getTitle();
			}
		}
		return $out;
	}

	/** @return array<string,mixed> snapshot row decoded (`type`,`payload`,`stem`) */
	public function snapshotPayload(int $attemptId, int $questionId): array
	{
		foreach ($this->snapshots->findByAttempt($attemptId) as $snapshot) {
			if ((int)$snapshot->getQuestionId() === $questionId) {
				return json_decode((string)$snapshot->getSnapshotJson(), true) ?: [];
			}
		}
		return [];
	}

	/** @return list<string> */
	private function selectedOptionIds(string $type, mixed $answer): array
	{
		if ($type === 'single') {
			$chosen = is_array($answer) ? ($answer['option_id'] ?? $answer[0] ?? null) : $answer;
			return $chosen === null ? [] : [(string)$chosen];
		}
		if ($type === 'multi') {
			$out = [];
			foreach ((array)$answer as $row) {
				$out[] = is_array($row) ? (string)($row['id'] ?? $row['option_id'] ?? '') : (string)$row;
			}
			return array_values(array_filter($out, static fn (string $id): bool => $id !== ''));
		}
		return [];
	}

	private function lessonModuleFor(int $courseId, int $objectiveId, ?int $preferred): ?int
	{
		if ($preferred !== null) {
			$module = $this->modules->findById($preferred);
			if ($module instanceof Module && (int)$module->getCourseId() === $courseId && $module->getKind() === 'lesson') {
				return $preferred;
			}
		}
		foreach ($this->links->findByObjective($objectiveId) as $link) {
			if ((string)$link->getTargetType() !== 'module') {
				continue;
			}
			$module = $this->modules->findById((int)$link->getTargetId());
			if ($module instanceof Module && (int)$module->getCourseId() === $courseId && $module->getKind() === 'lesson') {
				return (int)$module->getId();
			}
		}
		return null;
	}

	private function practiceAvailable(int $courseId, int $objectiveId): bool
	{
		$examPools = array_fill_keys($this->moduleService->examPoolIds($courseId), true);
		foreach ($this->links->findByObjective($objectiveId) as $link) {
			$type = (string)$link->getTargetType();
			$targetId = (int)$link->getTargetId();
			if ($type === 'question') {
				$question = $this->questions->findById($targetId);
				if ($question !== null && (int)$question->getActive() === 1 && !isset($examPools[(int)$question->getPoolId()])) {
					return true;
				}
			} elseif ($type === 'pool' && !isset($examPools[$targetId])) {
				foreach ($this->questions->findByPool($targetId) as $question) {
					if ((int)$question->getActive() === 1) {
						return true;
					}
				}
			}
		}
		return false;
	}
}
