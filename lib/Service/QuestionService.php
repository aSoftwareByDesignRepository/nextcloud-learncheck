<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;

/**
 * Pool + question CRUD (§10.1 pool/question; §10.2 six types).
 * Every write goes through ScoringService::validatePayload — a malformed or
 * zero-correct question can never persist (edge 19).
 */
class QuestionService
{
	public function __construct(
		private readonly PoolMapper $pools,
		private readonly QuestionMapper $questions,
		private readonly ScoringService $scoring,
		private readonly CourseService $courses,
	) {
	}

	// ── Pools ──────────────────────────────────────────────────────

	public function createPool(string $uid, int $courseId, array $data): Pool
	{
		$this->courses->requireEditable($uid, $courseId);
		$title = trim((string)($data['title'] ?? ''));
		if ($title === '') {
			throw new ValidationException(['title' => 'title required']);
		}
		$pool = new Pool();
		$pool->setCourseId($courseId);
		$pool->setTitle($title);
		$pool->setDescription(isset($data['description']) ? (string)$data['description'] : null);
		if (isset($data['recall_first'])) {
			$pool->setRecallFirst((int)(bool)$data['recall_first']);
		}
		if (isset($data['feedback']) && in_array($data['feedback'], ['immediate', 'deferred'], true)) {
			$pool->setFeedback($data['feedback']);
		}
		if (isset($data['session_cap'])) {
			$pool->setSessionCap($data['session_cap'] === null ? null : max(1, (int)$data['session_cap']));
		}
		$pool->setSourceRef(isset($data['source_ref']) ? (string)$data['source_ref'] : null);
		$pool->setCreatedAt(new \DateTime());
		$pool->setUpdatedAt(new \DateTime());
		return $this->pools->insert($pool);
	}

	/** @return list<Pool> pools visible to the user via the course */
	public function poolsForCourse(string $uid, int $courseId): array
	{
		$this->courses->requireVisible($uid, $courseId);
		return $this->pools->findByCourse($courseId);
	}

	public function requirePool(string $uid, int $poolId, bool $edit = false): Pool
	{
		$pool = $this->pools->findById($poolId);
		if ($pool === null) {
			throw new NotFoundException();
		}
		if ($edit) {
			$this->courses->requireEditable($uid, (int)$pool->getCourseId());
		} else {
			$this->courses->requireVisible($uid, (int)$pool->getCourseId());
		}
		return $pool;
	}

	// ── Questions ──────────────────────────────────────────────────

	public function createQuestion(string $uid, int $poolId, array $data): Question
	{
		$pool = $this->requirePool($uid, $poolId, true);
		$type = (string)($data['type'] ?? '');
		$payload = (array)($data['payload'] ?? []);
		$this->scoring->validatePayload($type, $payload);
		$stem = trim((string)($data['stem'] ?? ''));
		if ($stem === '') {
			throw new ValidationException(['stem' => 'stem required']);
		}
		$q = new Question();
		$q->setPoolId($poolId);
		$q->setType($type);
		$q->setStem($stem);
		$q->setPayload(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		$q->setExplanation(isset($data['explanation']) ? (string)$data['explanation'] : null);
		$q->setTags(isset($data['tags']) ? json_encode(array_values(array_map('strval', (array)$data['tags']))) : null);
		$q->setSourceRef(isset($data['source_ref']) ? (string)$data['source_ref'] : null);
		$q->setAiSourced(isset($data['ai_sourced']) ? (int)(bool)$data['ai_sourced'] : 0);
		$q->setPosition(isset($data['position']) ? (int)$data['position'] : 0);
		$q->setActive(1);
		$q->setCreatedAt(new \DateTime());
		$q->setUpdatedAt(new \DateTime());
		return $this->questions->insert($q);
	}

	public function updateQuestion(string $uid, int $questionId, array $data): Question
	{
		$q = $this->requireQuestion($uid, $questionId, true);
		if (array_key_exists('stem', $data)) {
			$stem = trim((string)$data['stem']);
			if ($stem === '') {
				throw new ValidationException(['stem' => 'stem required']);
			}
			$q->setStem($stem);
		}
		if (array_key_exists('payload', $data)) {
			$payload = (array)$data['payload'];
			$this->scoring->validatePayload($q->getType(), $payload);
			$q->setPayload(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
		}
		if (array_key_exists('explanation', $data)) {
			$q->setExplanation($data['explanation'] === null ? null : (string)$data['explanation']);
		}
		if (array_key_exists('tags', $data)) {
			$q->setTags(json_encode(array_values(array_map('strval', (array)$data['tags']))));
		}
		if (array_key_exists('active', $data)) {
			$q->setActive((int)(bool)$data['active']);
		}
		if (array_key_exists('disabled', $data)) {
			$q->setActive((int)!$data['disabled']);
		}
		$q->setUpdatedAt(new \DateTime());
		return $this->questions->update($q);
	}

	public function requireQuestion(string $uid, int $questionId, bool $edit = false): Question
	{
		$q = $this->questions->findById($questionId);
		if ($q === null) {
			throw new NotFoundException();
		}
		$this->requirePool($uid, (int)$q->getPoolId(), $edit);
		return $q;
	}

	/** @return list<Question> */
	public function listQuestions(string $uid, int $poolId): array
	{
		$this->requirePool($uid, $poolId);
		return $this->questions->findByPool($poolId);
	}

	public function deleteQuestion(string $uid, int $questionId): void
	{
		$q = $this->requireQuestion($uid, $questionId, true);
		$this->questions->delete($q);
	}
}
