<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Db\Aijob;
use OCA\LearnCheck\Db\AijobMapper;
use OCA\LearnCheck\Db\AiUsageMapper;
use OCA\LearnCheck\Exception\AiForbiddenException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException as FileNotFoundException;
use OCP\IDBConnection;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use OCP\TaskProcessing\TaskTypes\TextToText;

/**
 * AI authoring assist — the ONLY code path that talks to TaskProcessing
 * (§12.5, NN-11/12/13, MH-15). Learners structurally cannot reach it:
 * every call passes the role+license+feature+cap+provider gauntlet.
 *
 * Job model (§10.3b): queued → running → done|failed. Jobs are created
 * queued, scheduled on the TaskProcessing queue, and lazily synced by
 * status() polls — a request thread never blocks on the provider.
 *
 * Privacy (NN-12): buildInput() whitelists per feature — learner-PII
 * fields cannot be passed because the builder has no slot for them.
 * lrc_aijob stores only an input digest, never raw prompt content.
 */
class AiAssistService
{
	public const KINDS = ['draft', 'improve', 'review_assist', 'summary'];
	private const MAX_SOURCE_CHARS = 50000;
	private const MAX_FILE_BYTES = 200000;

	public function __construct(
		private readonly SettingsService $settings,
		private readonly LicenseService $license,
		private readonly AccessControlService $access,
		private readonly AijobMapper $jobs,
		private readonly AiUsageMapper $usage,
		private readonly ScoringService $scoring,
		private readonly ITaskProcessingManager $taskManager,
		private readonly IRootFolder $rootFolder,
		private readonly IAppManager $appManager,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * The gauntlet, in order (NN-11 + BQ-6 + §8): role → master(+ack) →
	 * feature flag → license → provider availability → user cap →
	 * instance budget. Fails closed on every rung.
	 */
	public function gate(string $uid, string $feature): void
	{
		if (!in_array($feature, self::KINDS, true)) {
			throw new NotFoundException();
		}
		if (!$this->access->hasAiRole($uid)) {
			throw new AiForbiddenException('ai_role_required');
		}
		if (!$this->settings->isAiMasterEnabled()) {
			throw new AiForbiddenException('ai_disabled');
		}
		if (!$this->settings->isAiFeatureEnabled($feature)) {
			throw new AiForbiddenException('ai_feature_disabled');
		}
		$this->license->assertAiAccess();
		if (!$this->providerAvailable($uid)) {
			throw new AiForbiddenException('ai_provider_unavailable', 503);
		}
		$this->assertUnderUserCap($uid);
		$this->assertUnderInstanceBudget();
	}

	/** Fail-closed provider probe — no configured TextToText = UNAVAILABLE. */
	public function providerAvailable(string $uid): bool
	{
		try {
			$types = $this->taskManager->getAvailableTaskTypes(false, $uid);
		} catch (\Throwable) {
			return false;
		}
		return isset($types[TextToText::ID]);
	}

	private function assertUnderUserCap(string $uid): void
	{
		if ($this->usage->used(AiUsageMapper::SCOPE_USER, $uid, $this->today()) >= $this->settings->getAiUserDailyCap()) {
			throw new AiForbiddenException('ai_user_cap', 429);
		}
	}

	private function assertUnderInstanceBudget(): void
	{
		if ($this->usage->used(AiUsageMapper::SCOPE_INSTANCE, AiUsageMapper::INSTANCE_OWNER, $this->today()) >= $this->settings->getAiInstanceDailyBudget()) {
			throw new AiForbiddenException('ai_instance_budget', 429);
		}
	}

	private function today(): string
	{
		return (new \DateTime())->format('Y-m-d');
	}

	/**
	 * Whitelists the input fields a feature may carry into a prompt.
	 * Anything not listed is dropped before it can reach the provider.
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	public function buildInput(string $kind, array $raw): array
	{
		return match ($kind) {
			'draft' => [
				'source_kind' => (string)($raw['source_kind'] ?? 'text'),
				'source_text' => (string)($raw['source_text'] ?? ''),
				'file_path' => (string)($raw['file_path'] ?? ''),
				'kb_article_id' => (int)($raw['kb_article_id'] ?? 0),
				'type' => (string)($raw['type'] ?? 'single'),
				'count' => (int)($raw['count'] ?? 3),
			],
			'improve' => [
				'stem' => (string)($raw['stem'] ?? ''),
				'options' => $raw['options'] ?? [],
				'explanation' => (string)($raw['explanation'] ?? ''),
			],
			'review_assist' => [
				// question + submitted text, never a user id (§12.5.2)
				'stem' => (string)($raw['stem'] ?? ''),
				'submitted_text' => (string)($raw['submitted_text'] ?? ''),
			],
			'summary' => [
				'course_id' => (int)($raw['course_id'] ?? 0),
			],
			default => throw new NotFoundException(),
		};
	}

	/**
	 * Create a queued job, schedule the provider task, return the job.
	 *
	 * Defense in depth: submit is self-gating and re-applies the payload
	 * allowlist even when a caller bypassed the AI controllers. Budgets are
	 * reserved atomically with the job insert; scheduling happens only after
	 * that transaction commits, so no provider task is started for a job and
	 * reservation that failed to persist.
	 *
	 * @param array<string,mixed> $input raw or already allowlist-built input
	 */
	public function submit(string $uid, string $kind, array $input): Aijob
	{
		$this->gate($uid, $kind);
		$input = $this->buildInput($kind, $input);
		$prompt = $this->buildPrompt($uid, $kind, $input);

		$job = new Aijob();
		$job->setRequesterUid($uid);
		$job->setKind($kind);
		$job->setStatus('queued');
		// Input digest only — never the raw prompt (NN-06 privacy floor).
		$job->setInputHash(hash('sha256', $prompt));
		$job->setInputJson(json_encode($this->summarizeInput($kind, $input)));
		$job->setCreatedAt(new \DateTime());
		$job = $this->insertJobReservingBudgets($job, $uid);

		try {
			$task = new Task(TextToText::ID, ['input' => $prompt], Application::APP_ID, $uid);
			$this->taskManager->scheduleTask($task);
			$job->setProviderTaskId((string)$task->getId());
		} catch (\Throwable $e) {
			$job->setStatus('failed');
			$job->setError('schedule failed: ' . $e->getMessage());
			$job->setCompletedAt(new \DateTime());
		}
		$this->jobs->update($job);
		return $job;
	}

	/**
	 * Reserve both counters and insert the job in one transaction. Each
	 * counter increment is a conditional single UPDATE; the transaction makes
	 * the pair plus job row succeed or fail together. User rows are always
	 * locked before the instance row, so concurrent submissions cannot form a
	 * lock-order cycle.
	 */
	private function insertJobReservingBudgets(Aijob $job, string $uid): Aijob
	{
		$today = $this->today();
		$this->db->beginTransaction();
		try {
			if (!$this->usage->incrementIfBelow(AiUsageMapper::SCOPE_USER, $uid, $today, $this->settings->getAiUserDailyCap())) {
				throw new AiForbiddenException('ai_user_cap', 429);
			}
			if (!$this->usage->incrementIfBelow(AiUsageMapper::SCOPE_INSTANCE, AiUsageMapper::INSTANCE_OWNER, $today, $this->settings->getAiInstanceDailyBudget())) {
				throw new AiForbiddenException('ai_instance_budget', 429);
			}
			$inserted = $this->jobs->insert($job);
			$this->db->commit();
			return $inserted;
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
	}

	/**
	 * Lazy-sync a job with its provider task. Owners only — a job id is
	 * not a capability (uniform-404 on foreign/missing ids).
	 * @return array{status:string, result:?array, error:?string}
	 */
	public function status(string $uid, int $jobId): array
	{
		$job = $this->jobs->findById($jobId);
		if ($job === null || $job->getRequesterUid() !== $uid) {
			throw new NotFoundException();
		}
		if (in_array($job->getStatus(), ['done', 'failed'], true)) {
			return $this->jobView($job);
		}

		$taskId = (int)($job->getProviderTaskId() ?? 0);
		if ($taskId <= 0) {
			$job->setStatus('failed');
			$job->setError('no provider task');
			$job->setCompletedAt(new \DateTime());
			$this->jobs->update($job);
			return $this->jobView($job);
		}

		try {
			$task = $this->taskManager->getTask($taskId);
		} catch (\Throwable) {
			$job->setStatus('failed');
			$job->setError('provider task vanished');
			$job->setCompletedAt(new \DateTime());
			$this->jobs->update($job);
			return $this->jobView($job);
		}

		switch ($task->getStatus()) {
			case Task::STATUS_SUCCESSFUL:
				$raw = (string)($task->getOutput()['output'] ?? '');
				$result = $this->parseResult($job->getKind(), $raw);
				if ($result === null) {
					$job->setStatus('failed');
					$job->setError('unparseable provider output');
				} else {
					$job->setStatus('done');
					$job->setResultJson(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				}
				$job->setCompletedAt(new \DateTime());
				$this->jobs->update($job);
				break;
			case Task::STATUS_FAILED:
			case Task::STATUS_CANCELLED:
				$job->setStatus('failed');
				$job->setError('provider task ' . ($task->getStatus() === Task::STATUS_FAILED ? 'failed' : 'cancelled'));
				$job->setCompletedAt(new \DateTime());
				$this->jobs->update($job);
				break;
			case Task::STATUS_RUNNING:
				if ($job->getStatus() !== 'running') {
					$job->setStatus('running');
					$this->jobs->update($job);
				}
				break;
			default:
				// scheduled/unknown — still queued
				break;
		}
		return $this->jobView($job);
	}

	/** @return array{status:string, result:?array, error:?string} */
	private function jobView(Aijob $job): array
	{
		$result = null;
		if ($job->getStatus() === 'done' && $job->getResultJson() !== null) {
			$decoded = json_decode($job->getResultJson(), true);
			$result = is_array($decoded) ? $decoded : null;
		}
		return [
			'status' => $job->getStatus(),
			'result' => $result,
			'error' => $job->getStatus() === 'failed' ? $job->getError() : null,
		];
	}

	// ── prompt + input resolution ────────────────────────────────

	/** @param array<string,mixed> $input */
	private function buildPrompt(string $uid, string $kind, array $input): string
	{
		switch ($kind) {
			case 'draft':
				$type = in_array($input['type'], ['single', 'multi', 'truefalse', 'freetext'], true) ? $input['type'] : 'single';
				$count = min(10, max(1, $input['count']));
				$source = $this->resolveDraftSource($uid, $input);
				$schema = match ($type) {
					'single', 'multi' => '{"type": "' . $type . '", "stem": "...", "options": [{"text": "...", "correct": true|false}], "explanation": "..."}',
					'truefalse' => '{"type": "truefalse", "stem": "...", "correct": true|false, "explanation": "..."}',
					'freetext' => '{"type": "freetext", "stem": "...", "accepted": ["..."], "explanation": "..."}',
				};
				$shape = in_array($type, ['single', 'multi'], true)
					? 'Each question needs 2-6 options with at least one correct.'
					: ($type === 'truefalse'
						? 'Each question needs a boolean correct value.'
						: 'Each question needs at least one concise accepted answer.');
				return "You are a quiz author. Generate {$count} {$type} quiz questions from the source text below. "
					. "Return ONLY a JSON array: [{$schema}]. Every object must include the exact requested type value. "
					. $shape . " Source:\n" . $source;

			case 'improve':
				$stem = trim($input['stem']);
				if ($stem === '') {
					throw new ValidationException(['stem' => 'required']);
				}
				$options = '';
				foreach ((array)$input['options'] as $o) {
					if (is_array($o) && isset($o['text'])) {
						$options .= "\n- " . (string)$o['text'] . (!empty($o['correct']) ? ' [correct]' : '');
					}
				}
				return "Improve this quiz question for clarity, accessibility and unambiguous wording. "
					. "Return ONLY JSON {\"stem\": \"...\", \"options\": [{\"text\": \"...\", \"correct\": true|false}], \"notes\": \"...\"}."
					. "\nQuestion: {$stem}" . ($options !== '' ? "\nOptions:{$options}" : '');

			case 'review_assist':
				$stem = trim($input['stem']);
				$answer = trim($input['submitted_text']);
				if ($stem === '' || $answer === '') {
					$fields = [];
				if ($stem === '') { $fields['stem'] = 'required'; }
				if ($answer === '') { $fields['submitted_text'] = 'required'; }
				throw new ValidationException($fields);
				}
				return "A learner answered a free-text question. Suggest a verdict. "
					. "Return ONLY JSON {\"verdict\": \"correct\"|\"partial\"|\"incorrect\", \"rationale\": \"...\"}."
					. "\nQuestion: {$stem}\nSubmitted answer: {$answer}";

			case 'summary':
				return $this->buildSummaryPrompt((int)$input['course_id']);
		}
		throw new NotFoundException();
	}

	/**
	 * Aggregate-only compliance summary prompt (§12.5.2): counts, never
	 * per-learner rows. n<10 → refuse (re-identification floor).
	 */
	private function buildSummaryPrompt(int $courseId): string
	{
		if ($courseId <= 0) {
			throw new ValidationException(['course_id' => 'required']);
		}
		$obl = $this->db->executeQuery(
			'SELECT'
			. " SUM(CASE WHEN o.status = 'done' THEN 1 ELSE 0 END) AS satisfied,"
			. " SUM(CASE WHEN o.status IN ('open', 'in_progress', 'overdue', 'expired_renewal') THEN 1 ELSE 0 END) AS open_count,"
			. ' COUNT(DISTINCT o.user_id) AS learners'
			. ' FROM `*PREFIX*lrc_obligation` o'
			. ' JOIN `*PREFIX*lrc_assignment` a ON a.id = o.assignment_id'
			. " WHERE a.course_id = ? AND o.status != 'removed'",
			[$courseId]
		)->fetch() ?: [];
		$comp = $this->db->executeQuery(
			'SELECT COUNT(*) AS completions, AVG(score) AS avg_score'
			. ' FROM `*PREFIX*lrc_completion` WHERE course_id = ?',
			[$courseId]
		)->fetch() ?: [];

		$learners = (int)($obl['learners'] ?? 0);
		if ($learners < 10) {
			throw new AiForbiddenException('ai_summary_floor', 422);
		}
		$satisfied = (int)($obl['satisfied'] ?? 0);
		$open = (int)($obl['open_count'] ?? 0);
		$completions = (int)($comp['completions'] ?? 0);
		$avg = isset($comp['avg_score']) && $comp['avg_score'] !== null ? round((float)$comp['avg_score'], 1) : 0;
		return "Summarize this training compliance snapshot in 3 plain sentences for a manager. "
			. "Counts only, no names. assigned_learners={$learners}, satisfied={$satisfied}, open_obligations={$open}, "
			. "completions={$completions}, avg_score={$avg}.";
	}

	/** @param array<string,mixed> $input */
	private function resolveDraftSource(string $uid, array $input): string
	{
		switch ($input['source_kind']) {
			case 'text':
				$text = trim($input['source_text']);
				if ($text === '') {
					throw new ValidationException(['source_text' => 'required']);
				}
				return mb_substr($text, 0, self::MAX_SOURCE_CHARS);

			case 'file':
				$path = trim($input['file_path']);
				if ($path === '') {
					throw new ValidationException(['file_path' => 'required']);
				}
				try {
					$node = $this->rootFolder->getUserFolder($uid)->get($path);
				} catch (FileNotFoundException) {
					throw new ValidationException(['file_path' => 'not found']);
				}
				if (!$node instanceof File) {
					throw new ValidationException(['file_path' => 'not a file']);
				}
				if ($node->getSize() > self::MAX_FILE_BYTES) {
					throw new ValidationException(['file_path' => 'file too large (max ' . (self::MAX_FILE_BYTES / 1000) . 'KB)']);
				}
				$content = $node->getContent();
				if ($content === false || trim($content) === '') {
					throw new ValidationException(['file_path' => 'file is empty']);
				}
				return mb_substr($content, 0, self::MAX_SOURCE_CHARS);

			case 'tck_kb':
				return $this->resolveKbSource($uid, (int)$input['kb_article_id']);

			default:
				throw new ValidationException(['source_kind' => 'text, file or tck_kb']);
		}
	}

	/**
	 * TicketCheck KB source (§12.6): direct read of the sibling's article
	 * table, guarded by isEnabledForUser + published-only. Sibling absent
	 * → clean refusal, feature invisible.
	 */
	private function resolveKbSource(string $uid, int $articleId): string
	{
		if (!$this->appManager->isEnabledForUser('ticketcheck')) {
			throw new ValidationException(['source_kind' => 'tck_kb unavailable (TicketCheck not installed)']);
		}
		if ($articleId <= 0) {
			throw new ValidationException(['kb_article_id' => 'required']);
		}
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('title', 'content')
			->from('helpdesk_kb_articles')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($articleId)))
			->andWhere($qb->expr()->eq('published', $qb->createNamedParameter(1)))
			->setMaxResults(1)
			->executeQuery()->fetch();
		if ($row === false) {
			throw new ValidationException(['kb_article_id' => 'article not found or not published']);
		}
		$text = trim((string)$row['title'] . "\n\n" . (string)$row['content']);
		if ($text === '') {
			throw new ValidationException(['kb_article_id' => 'article is empty']);
		}
		return mb_substr($text, 0, self::MAX_SOURCE_CHARS);
	}

	/**
	 * What lands in lrc_aijob.input_json — a compact, non-PII description
	 * of the request (never the full prompt, never submitted learner text).
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	private function summarizeInput(string $kind, array $input): array
	{
		return match ($kind) {
			'draft' => [
				'source_kind' => $input['source_kind'],
				'type' => $input['type'],
				'count' => $input['count'],
				'kb_article_id' => $input['source_kind'] === 'tck_kb' ? $input['kb_article_id'] : null,
			],
			'improve' => ['stem_len' => mb_strlen($input['stem'])],
			'review_assist' => ['stem_len' => mb_strlen($input['stem']), 'answer_len' => mb_strlen($input['submitted_text'])],
			'summary' => ['course_id' => $input['course_id']],
			default => [],
		};
	}

	// ── structured output parsing ────────────────────────────────

	/**
	 * Strict per-kind parse of provider output (§12.5.3). Unparseable →
	 * null → job failed, no partial insertion.
	 * @return ?array<string,mixed>
	 */
	private function parseResult(string $kind, string $raw): ?array
	{
		return match ($kind) {
			'draft' => $this->parseDrafts($raw),
			'improve' => $this->parseImprove($raw),
			'review_assist' => $this->parseVerdict($raw),
			'summary' => $this->parseSummary($raw),
			default => null,
		};
	}

	/** Extract the first JSON value (array or object) from model output. */
	private function extractJson(string $raw): mixed
	{
		$decoded = json_decode($raw, true);
		if (is_array($decoded)) {
			return $decoded;
		}
		// Model may wrap JSON in prose or code fences — find outermost
		// balanced [...] or {...} and try that.
		foreach (['[', '{'] as $open) {
			$close = $open === '[' ? ']' : '}';
			$start = strpos($raw, $open);
			$end = strrpos($raw, $close);
			if ($start !== false && $end !== false && $end > $start) {
				$try = json_decode(substr($raw, $start, $end - $start + 1), true);
				if (is_array($try)) {
					return $try;
				}
			}
		}
		return null;
	}

	/**
	 * Drafts are suggestions, never trusted content (edge 34): each
	 * candidate must pass ScoringService::validatePayload or it is
	 * dropped. Zero valid drafts = null = job failed.
	 * @return ?array{drafts:list<array>}
	 */
	private function parseDrafts(string $raw): ?array
	{
		$decoded = $this->extractJson($raw);
		if (!is_array($decoded)) {
			return null;
		}
		$out = [];
		foreach ($decoded as $item) {
			if (!is_array($item) || trim((string)($item['stem'] ?? '')) === '') {
				continue;
			}
			$type = in_array($item['type'] ?? '', ['single', 'multi', 'truefalse', 'freetext'], true)
				? $item['type'] : 'single';
			if (in_array($type, ['single', 'multi'], true)) {
				$payload = [
					'options' => array_map(fn ($o) => [
						'id' => bin2hex(random_bytes(4)),
						'text' => (string)(is_array($o) ? ($o['text'] ?? '') : ''),
						'correct' => is_array($o) && ($o['correct'] ?? false) === true,
					], (array)($item['options'] ?? [])),
				];
			} elseif ($type === 'truefalse') {
				if (!array_key_exists('correct', $item) || !is_bool($item['correct'])) {
					continue;
				}
				$payload = ['correct' => $item['correct']];
			} else {
				$accepted = [];
				foreach ((array)($item['accepted'] ?? []) as $answer) {
					if (is_scalar($answer) && trim((string)$answer) !== '') {
						$accepted[] = trim((string)$answer);
					}
				}
				$payload = ['accepted' => array_values(array_unique($accepted))];
			}
			try {
				$this->scoring->validatePayload($type, $payload);
				$out[] = [
					'type' => $type,
					'stem' => (string)$item['stem'],
					'payload' => $payload,
					'explanation' => isset($item['explanation']) ? (string)$item['explanation'] : null,
					'ai_sourced' => 1,
				];
			} catch (\Throwable) {
				// invalid draft — dropped, not silently fixed
			}
		}
		return $out === [] ? null : ['drafts' => $out];
	}

	/** @return ?array{stem:string, options:list<array>, notes:?string} */
	private function parseImprove(string $raw): ?array
	{
		$decoded = $this->extractJson($raw);
		if (!is_array($decoded) || trim((string)($decoded['stem'] ?? '')) === '') {
			return null;
		}
		$options = [];
		foreach ((array)($decoded['options'] ?? []) as $o) {
			if (is_array($o) && trim((string)($o['text'] ?? '')) !== '') {
				$options[] = ['text' => (string)$o['text'], 'correct' => !empty($o['correct'])];
			}
		}
		return [
			'stem' => (string)$decoded['stem'],
			'options' => $options,
			'notes' => isset($decoded['notes']) ? (string)$decoded['notes'] : null,
		];
	}

	/** @return ?array{verdict:string, rationale:?string} */
	private function parseVerdict(string $raw): ?array
	{
		$decoded = $this->extractJson($raw);
		$verdict = is_array($decoded) ? (string)($decoded['verdict'] ?? '') : '';
		if (!in_array($verdict, ['correct', 'partial', 'incorrect'], true)) {
			return null;
		}
		return [
			'verdict' => $verdict,
			'rationale' => isset($decoded['rationale']) ? (string)$decoded['rationale'] : null,
		];
	}

	/** @return ?array{summary:string} */
	private function parseSummary(string $raw): ?array
	{
		$text = trim($raw);
		if ($text === '') {
			return null;
		}
		// Model may still wrap in JSON — prefer the summary field.
		$decoded = $this->extractJson($raw);
		if (is_array($decoded) && trim((string)($decoded['summary'] ?? '')) !== '') {
			$text = (string)$decoded['summary'];
		}
		return ['summary' => mb_substr($text, 0, 4000)];
	}
}
