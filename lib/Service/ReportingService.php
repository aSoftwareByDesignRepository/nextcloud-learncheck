<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Db\Assignment;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IURLGenerator;

/**
 * Reporting layer (§10.9c, R1–R7). All aggregates run through
 * IDBConnection so no mapper needs report-specific finders.
 *
 * R1 learner transcript + certificate wallet (own data only)
 * R2 author pool-health report (miss-rate, option spread, flags)
 * R3 compliance matrix — lives in AssignmentApiController (CSV there)
 * R4 point-in-time compliance snapshot (deterministic, append-only)
 * R5 admin usage report (counts, attempts/day, AI jobs)
 * R6 GDPR personal-data export (everything stored about the user)
 * R7 teacher cohort report (per-user course progress)
 */
class ReportingService
{
	public function __construct(
		private readonly IDBConnection $db,
		private readonly IConfig $config,
		private readonly CourseService $courses,
		private readonly AccessControlService $access,
		private readonly AssignmentAuthorizationService $assignmentAuth,
		private readonly OdsBuilder $ods,
		private readonly IURLGenerator $urls,
	) {
	}

	private const PRIVACY_FLOOR = 10;

	private const EXPORT_NOTICE = 'Contains personal learning data. Handle according to your organisation data-protection policy and delete local copies when no longer needed.';

	/**
	 * R1 — learner transcript: per-course mastery/readiness, module progress,
	 * attempts, streak, completion/certificate wallet. Own data only (uid-scoped).
	 */
	public function transcript(string $uid): array
	{
		$courseRows = $this->query(
			'SELECT c.id AS course_id, c.title AS course_title, COUNT(m.id) AS modules_total,'
			. ' SUM(CASE WHEN mp.status = \'done\' THEN 1 ELSE 0 END) AS modules_done,'
			. ' MAX(mp.completed_at) AS last_module_completion'
			. ' FROM `*PREFIX*lrc_course` c'
			. ' JOIN `*PREFIX*lrc_module` m ON m.course_id = c.id'
			. ' LEFT JOIN `*PREFIX*lrc_modprog` mp ON mp.module_id = m.id AND mp.user_id = ?'
			. ' WHERE c.id IN ('
			. ' SELECT mm.course_id FROM `*PREFIX*lrc_modprog` mp2 JOIN `*PREFIX*lrc_module` mm ON mm.id = mp2.module_id WHERE mp2.user_id = ?'
			. ' UNION SELECT course_id FROM `*PREFIX*lrc_completion` WHERE user_id = ?'
			. ' UNION SELECT m3.course_id FROM `*PREFIX*lrc_attempt` a JOIN `*PREFIX*lrc_module` m3 ON m3.id = a.module_id WHERE a.user_id = ?'
			. ' ) GROUP BY c.id, c.title ORDER BY c.id',
			[$uid, $uid, $uid, $uid]
		);
		$cardRows = $this->indexBy($this->query(
			'SELECT p.course_id, COUNT(q.id) AS questions_total, COUNT(cs.id) AS seen,'
			. ' COALESCE(SUM(cs.box), 0) AS box_sum'
			. ' FROM `*PREFIX*lrc_pool` p'
			. ' JOIN `*PREFIX*lrc_question` q ON q.pool_id = p.id AND q.active = 1'
			. ' LEFT JOIN `*PREFIX*lrc_cardstate` cs ON cs.question_id = q.id AND cs.user_id = ?'
			. ' GROUP BY p.course_id',
			[$uid]
		), 'course_id');
		$examRows = $this->indexBy($this->query(
			'SELECT m.course_id, MAX(a.score) AS best_score, AVG(a.score) AS avg_score, MAX(a.submitted_at) AS last_exam_at'
			. ' FROM `*PREFIX*lrc_attempt` a'
			. ' JOIN `*PREFIX*lrc_module` m ON m.id = a.module_id'
			. ' WHERE a.user_id = ? AND a.quiz_kind = \'exam\' AND a.state = \'submitted\' AND a.score IS NOT NULL'
			. ' GROUP BY m.course_id',
			[$uid]
		), 'course_id');

		$courses = [];
		foreach ($courseRows as $r) {
			$courseId = (int)$r['course_id'];
			$total = (int)$r['modules_total'];
			$done = (int)$r['modules_done'];
			$card = $cardRows[(string)$courseId] ?? ['questions_total' => 0, 'seen' => 0, 'box_sum' => 0];
			$questionsTotal = (int)$card['questions_total'];
			$seen = (int)$card['seen'];
			$mastery = $questionsTotal > 0 ? ((float)$card['box_sum']) / ($questionsTotal * 5.0) : 0.0;
			$coverage = $questionsTotal > 0 ? $seen / $questionsTotal : 0.0;
			$exam = $examRows[(string)$courseId] ?? null;
			$examMean = $exam !== null && $exam['avg_score'] !== null ? ((float)$exam['avg_score']) / 100.0 : null;
			$enoughData = $seen >= 50 && $examMean !== null;
			$readinessScore = null;
			$readinessBand = 'insufficient_data';
			if ($enoughData) {
				$readinessScore = (int)round((0.5 * $mastery + 0.4 * $examMean + 0.1 * $coverage) * 100);
				$readinessBand = $readinessScore >= 85 ? 'ready' : ($readinessScore >= 60 ? 'building' : 'low');
			}
			$courses[] = [
				'course_id' => $courseId,
				'course_title' => $r['course_title'],
				'progress_pct' => $total > 0 ? round($done * 100 / $total, 1) : 0.0,
				'modules_done' => $done,
				'modules_total' => $total,
				'mastery' => round($mastery, 4),
				'coverage' => round($coverage, 4),
				'readiness_score' => $readinessScore,
				'readiness_band' => $readinessBand,
				'best_exam_score' => $exam !== null && $exam['best_score'] !== null ? (float)$exam['best_score'] : null,
				'last_exam_at' => $exam['last_exam_at'] ?? null,
				'last_module_completion' => $r['last_module_completion'],
			];
		}

		$rows = $this->query(
			'SELECT m.course_id, c.title AS course_title, m.id AS module_id, m.title AS module_title,'
			. ' m.kind, mp.status, mp.dwell_seconds, mp.completed_at'
			. ' FROM `*PREFIX*lrc_modprog` mp'
			. ' JOIN `*PREFIX*lrc_module` m ON m.id = mp.module_id'
			. ' JOIN `*PREFIX*lrc_course` c ON c.id = m.course_id'
			. ' WHERE mp.user_id = ?'
			. ' ORDER BY m.course_id, m.position',
			[$uid]
		);
		$attempts = $this->query(
			'SELECT id, quiz_kind, pool_id, module_id, state, score, passed, started_at, submitted_at'
			. ' FROM `*PREFIX*lrc_attempt` WHERE user_id = ? ORDER BY started_at',
			[$uid]
		);
		$completions = $this->query(
			'SELECT co.id, co.course_id, c.title AS course_title, co.score, co.cert_id,'
			. ' co.issued_at, co.valid_until, co.acknowledged_at'
			. ' FROM `*PREFIX*lrc_completion` co'
			. ' LEFT JOIN `*PREFIX*lrc_course` c ON c.id = co.course_id'
			. ' WHERE co.user_id = ?',
			[$uid]
		);
		foreach ($completions as &$c) {
			$c['verify_url'] = !empty($c['cert_id'])
				? $this->urls->linkToRouteAbsolute('learncheck.verify.page', ['certId' => $c['cert_id']])
				: null;
		}
		unset($c);
		return [
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'scope' => 'self:' . $uid,
			'data_protection_notice' => self::EXPORT_NOTICE,
			'courses' => $courses,
			'modules' => $rows,
			'attempts' => $attempts,
			'certificates' => $completions,
			'streak_days' => $this->streakDays($uid),
		];
	}

	/** Current consecutive-day learning streak from the append-only XP ledger. */
	private function streakDays(string $uid): int
	{
		$days = array_map(
			static fn (array $r): string => (string)$r['day'],
			$this->query('SELECT DISTINCT day FROM `*PREFIX*lrc_ledger` WHERE user_id = ? ORDER BY day DESC', [$uid])
		);
		if ($days === []) {
			return 0;
		}
		$set = array_fill_keys($days, true);
		$cursor = new \DateTimeImmutable('today');
		// A streak is still current when today simply has no learning event yet.
		if (!isset($set[$cursor->format('Y-m-d')])) {
			$cursor = $cursor->modify('-1 day');
		}
		$streak = 0;
		while (isset($set[$cursor->format('Y-m-d')])) {
			$streak++;
			$cursor = $cursor->modify('-1 day');
		}
		return $streak;
	}

	/**
	 * R2 — pool health for authors: per-question n, %correct, option-pick
	 * distribution, open flags; sorted by miss-rate descending. "Dead"
	 * questions (never answered) surface at the bottom with n=0.
	 */
	public function poolHealth(string $uid, int $poolId): array
	{
		$pool = $this->row('SELECT * FROM `*PREFIX*lrc_pool` WHERE id = ?', [$poolId]);
		if ($pool === null) {
			throw new NotFoundException();
		}
		$this->courses->requireEditable($uid, (int)$pool['course_id']);

		$questions = $this->query(
			'SELECT id, type, stem, payload, active FROM `*PREFIX*lrc_question` WHERE pool_id = ? ORDER BY id',
			[$poolId]
		);
		$stats = $this->indexBy($this->query(
			'SELECT question_id, COUNT(*) AS n, SUM(correct = 1) AS correct_n,'
			. ' SUM(needs_review = 1) AS review_n'
			. ' FROM `*PREFIX*lrc_response` WHERE question_id IN'
			. ' (SELECT id FROM `*PREFIX*lrc_question` WHERE pool_id = ?)'
			. ' GROUP BY question_id',
			[$poolId]
		), 'question_id');
		$anonStats = $this->indexBy($this->query(
			'SELECT question_id, COUNT(*) AS anon_n, SUM(correct = 1) AS anon_correct_n'
			. ' FROM `*PREFIX*lrc_anonresp` WHERE question_id IN'
			. ' (SELECT id FROM `*PREFIX*lrc_question` WHERE pool_id = ?)'
			. ' GROUP BY question_id',
			[$poolId]
		), 'question_id');
		$flags = $this->indexBy($this->query(
			'SELECT question_id, COUNT(*) AS flag_n, COUNT(DISTINCT user_id) AS flag_users'
			. ' FROM `*PREFIX*lrc_qflag` WHERE status = \'open\' AND question_id IN'
			. ' (SELECT id FROM `*PREFIX*lrc_question` WHERE pool_id = ?)'
			. ' GROUP BY question_id',
			[$poolId]
		), 'question_id');
		$picks = $this->optionPicks($poolId);

		$out = [];
		foreach ($questions as $q) {
			$s = $stats[$q['id']] ?? ['n' => 0, 'correct_n' => 0, 'review_n' => 0];
			$f = $flags[$q['id']] ?? ['flag_n' => 0, 'flag_users' => 0];
			$anon = $anonStats[$q['id']] ?? ['anon_n' => 0, 'anon_correct_n' => 0];
			$n = (int)$s['n'];
			$anonN = (int)$anon['anon_n'];
			$sufficient = $n >= self::PRIVACY_FLOOR;
			$pct = $sufficient ? round(((int)$s['correct_n']) * 100 / $n, 1) : null;
			$rawPicks = $picks[(int)$q['id']] ?? null;
			$healthFlags = [];
			if ($n === 0) {
				$healthFlags[] = 'dead';
			}
			if ((int)$s['review_n'] > 0) {
				$healthFlags[] = 'review_backlog';
			}
			if ($sufficient && $pct !== null && $pct < 50 && is_array($rawPicks) && $this->isEvenSpread($rawPicks)) {
				$healthFlags[] = 'ambiguous';
			}
			$out[] = [
				'question_id' => (int)$q['id'],
				'type' => $q['type'],
				'stem' => mb_strimwidth((string)$q['stem'], 0, 120, '…'),
				'active' => (int)$q['active'] === 1,
				'n' => $n,
				'pct_correct' => $pct,
				'sufficient_data' => $sufficient,
				'privacy_floor' => self::PRIVACY_FLOOR,
				'needs_review' => (int)$s['review_n'],
				'flags' => (int)$f['flag_n'],
				'flag_users' => (int)$f['flag_users'],
				'option_picks' => $sufficient ? $rawPicks : null,
				'anon_n' => $anonN,
				'anon_pct_correct' => $anonN >= self::PRIVACY_FLOOR ? round(((int)$anon['anon_correct_n']) * 100 / $anonN, 1) : null,
				'health_flags' => $healthFlags,
			];
		}
		usort($out, static function (array $a, array $b): int {
			// never-answered last, otherwise lowest pct_correct first
			if (($a['n'] === 0) !== ($b['n'] === 0)) {
				return $a['n'] === 0 ? 1 : -1;
			}
			return ($a['pct_correct'] ?? 101) <=> ($b['pct_correct'] ?? 101);
		});
		return [
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'scope' => 'pool:' . $poolId,
			'data_protection_notice' => self::EXPORT_NOTICE,
			'privacy_floor' => self::PRIVACY_FLOOR,
			'pool_id' => $poolId,
			'title' => $pool['title'],
			'questions' => $out,
		];
	}

	/** Even-enough option spread for the ambiguous-question heuristic. */
	private function isEvenSpread(array $picks): bool
	{
		$values = array_values(array_map('intval', $picks));
		if (count($values) < 2 || array_sum($values) < self::PRIVACY_FLOOR) {
			return false;
		}
		$max = max($values);
		$total = array_sum($values);
		return $max / $total <= 0.55;
	}

	/**
	 * Option-pick distribution per single/multi question in the pool —
	 * the "ambiguous vs dead" signal (even spread + low pct = bad stem).
	 */
	private function optionPicks(int $poolId): array
	{
		$rows = $this->query(
			'SELECT question_id, payload FROM `*PREFIX*lrc_response` WHERE question_id IN'
			. ' (SELECT id FROM `*PREFIX*lrc_question` WHERE pool_id = ?)',
			[$poolId]
		);
		$picks = [];
		foreach ($rows as $r) {
			$ans = json_decode((string)$r['payload'], true);
			$qid = (int)$r['question_id'];
			$chosen = [];
			if (is_array($ans)) {
				foreach (['option_id', 'choice'] as $k) {
					if (isset($ans[$k]) && is_scalar($ans[$k])) {
						$chosen[] = (string)$ans[$k];
					}
				}
				foreach (['selected', 'options', 'choices'] as $k) {
					if (isset($ans[$k]) && is_array($ans[$k])) {
						foreach ($ans[$k] as $v) {
							$chosen[] = is_array($v) ? (string)($v['id'] ?? '') : (string)$v;
						}
					}
				}
			}
			foreach (array_filter($chosen, static fn ($v) => $v !== '') as $id) {
				$picks[$qid][$id] = ($picks[$qid][$id] ?? 0) + 1;
			}
		}
		return $picks;
	}

	/**
	 * R7 — cohort report for a course: every obligated/assigned user with
	 * progress %, last activity, best exam score. Manager or author+.
	 */
	public function cohort(string $uid, int $courseId): array
	{
		$course = $this->courses->requireVisible($uid, $courseId);
		// Cohort rows are named personal progress data. Generic author role
		// alone is never sufficient: only instance managers or principals who
		// can edit this specific course may read them (§2 privacy wall).
		if (!$this->access->isManager($uid)) {
			$this->courses->requireEditable($uid, $courseId);
		}
		$users = $this->query(
			'SELECT DISTINCT o.user_id FROM `*PREFIX*lrc_obligation` o'
			. ' JOIN `*PREFIX*lrc_assignment` a ON a.id = o.assignment_id'
			. ' WHERE a.course_id = ? AND o.status != \'removed\'',
			[$courseId]
		);
		$moduleCount = (int)$this->scalar(
			'SELECT COUNT(*) FROM `*PREFIX*lrc_module` WHERE course_id = ?',
			[$courseId]
		);
		$out = [];
		foreach ($users as $u) {
			$target = (string)$u['user_id'];
			$done = (int)$this->scalar(
				'SELECT COUNT(*) FROM `*PREFIX*lrc_modprog` mp'
				. ' JOIN `*PREFIX*lrc_module` m ON m.id = mp.module_id'
				. ' WHERE m.course_id = ? AND mp.user_id = ? AND mp.status = \'done\'',
				[$courseId, $target]
			);
			$best = $this->scalar(
				'SELECT MAX(score) FROM `*PREFIX*lrc_attempt` a'
				. ' JOIN `*PREFIX*lrc_module` m ON m.id = a.module_id'
				. ' WHERE m.course_id = ? AND a.user_id = ? AND a.state = \'submitted\'',
				[$courseId, $target]
			);
			$last = $this->scalar(
				'SELECT MAX(submitted_at) FROM `*PREFIX*lrc_attempt` a'
				. ' JOIN `*PREFIX*lrc_module` m ON m.id = a.module_id'
				. ' WHERE m.course_id = ? AND a.user_id = ?',
				[$courseId, $target]
			);
			$out[] = [
				'user_id' => $target,
				'progress_pct' => $moduleCount > 0 ? round($done * 100 / $moduleCount, 1) : 0.0,
				'modules_done' => $done,
				'modules_total' => $moduleCount,
				'best_score' => $best !== null ? (float)$best : null,
				'last_activity' => $last,
			];
		}
		return ['course_id' => $courseId, 'title' => $course->getTitle(), 'learners' => $out];
	}

	/**
	 * R4 — point-in-time compliance snapshot: reconstructs obligation
	 * states as of $asOf from stable timestamps (created_at/window_due/
	 * completed_at are never rewritten → deterministic, auditable).
	 */
	public function complianceSnapshot(string $uid, int $assignmentId, string $asOf): array
	{
		$this->access->assertManager($uid);
		$dt = \DateTimeImmutable::createFromFormat('Y-m-d', $asOf)
			?: \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $asOf);
		if ($dt === false) {
			throw new ValidationException(['as_of' => 'YYYY-MM-DD']);
		}
		$assignment = $this->row('SELECT * FROM `*PREFIX*lrc_assignment` WHERE id = ?', [$assignmentId]);
		if ($assignment === null) {
			throw new NotFoundException();
		}
		$cutoff = $dt->setTime(23, 59, 59);
		$rows = $this->query(
			'SELECT user_id, status, window_start, window_due, completed_at, created_at'
			. ' FROM `*PREFIX*lrc_obligation` WHERE assignment_id = ? AND created_at <= ?',
			[$assignmentId, $cutoff->format('Y-m-d H:i:s')]
		);
		$out = [];
		foreach ($rows as $r) {
			$completedAt = $r['completed_at'] !== null ? new \DateTimeImmutable((string)$r['completed_at']) : null;
			$due = $r['window_due'] !== null ? new \DateTimeImmutable((string)$r['window_due']) : null;
			$state = 'open';
			if ($completedAt !== null && $completedAt <= $cutoff) {
				$state = 'done';
			} elseif ($due !== null && $due < $cutoff) {
				$state = 'overdue';
			}
			$out[] = [
				'user_id' => $r['user_id'],
				'status_as_of' => $state,
				'due_at' => $due?->format('Y-m-d'),
				'completed_at' => $completedAt?->format('c'),
			];
		}
		return [
			'assignment_id' => $assignmentId,
			'as_of' => $dt->format('Y-m-d'),
			'rows' => $out,
		];
	}

	/**
	 * R5 — admin usage report: table counts, attempts/day (30d),
	 * distinct active learners, AI job consumption. App-admin only.
	 */
	public function usage(string $uid): array
	{
		$this->access->assertAppAdmin($uid);
		$tables = [
			'courses' => 'lrc_course', 'modules' => 'lrc_module', 'pools' => 'lrc_pool',
			'questions' => 'lrc_question', 'attempts' => 'lrc_attempt',
			'responses' => 'lrc_response', 'completions' => 'lrc_completion',
			'obligations' => 'lrc_obligation', 'ledger' => 'lrc_ledger',
			'ai_jobs' => 'lrc_aijob', 'anon_attempts' => 'lrc_anonattempt',
		];
		$counts = [];
		foreach ($tables as $key => $table) {
			$counts[$key] = (int)$this->scalar("SELECT COUNT(*) FROM `*PREFIX*{$table}`");
		}
		$perDay = $this->query(
			'SELECT DATE(started_at) AS day, COUNT(*) AS n FROM `*PREFIX*lrc_attempt`'
			. ' WHERE started_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)'
			. ' GROUP BY DATE(started_at) ORDER BY day'
		);
		$active = (int)$this->scalar(
			'SELECT COUNT(DISTINCT user_id) FROM `*PREFIX*lrc_attempt`'
			. ' WHERE started_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)'
		);
		return ['counts' => $counts, 'attempts_per_day' => $perDay, 'active_learners_30d' => $active];
	}

	/**
	 * R6 — GDPR personal-data export: every lrc_* row keyed to this uid.
	 * Mirror of ErasureService's WIPE list + completions + attempts tree.
	 */
	public function gdprExport(string $uid): array
	{
		$attempts = $this->query('SELECT * FROM `*PREFIX*lrc_attempt` WHERE user_id = ?', [$uid]);
		$attemptIds = array_map(static fn ($r) => (int)$r['id'], $attempts);
		$responses = [];
		$snaps = [];
		if ($attemptIds !== []) {
			$in = implode(',', array_fill(0, count($attemptIds), '?'));
			$responses = $this->query("SELECT * FROM `*PREFIX*lrc_response` WHERE attempt_id IN ({$in})", $attemptIds);
			$snaps = $this->query("SELECT * FROM `*PREFIX*lrc_attsnap` WHERE attempt_id IN ({$in})", $attemptIds);
		}
		$byUser = [
			'module_progress' => ['lrc_modprog', 'user_id'],
			'card_states' => ['lrc_cardstate', 'user_id'],
			'xp_ledger' => ['lrc_ledger', 'user_id'],
			'leaderboard_optins' => ['lrc_leaderoptin', 'user_id'],
			'preferences' => ['lrc_pref', 'user_id'],
			'obligations' => ['lrc_obligation', 'user_id'],
			'study_plans' => ['lrc_studyplan', 'user_id'],
			'ai_jobs' => ['lrc_aijob', 'requester_uid'],
			'question_flags' => ['lrc_qflag', 'user_id'],
			'completions' => ['lrc_completion', 'user_id'],
			'seats' => ['lrc_seat', 'user_id'],
		];
		$data = ['user_id' => $uid, 'exported_at' => (new \DateTime())->format('c'), 'attempts' => $attempts, 'responses' => $responses, 'attempt_snapshots' => $snaps];
		foreach ($byUser as $key => [$table, $col]) {
			$data[$key] = $this->query("SELECT * FROM `*PREFIX*{$table}` WHERE `{$col}` = ?", [$uid]);
		}
		return $data;
	}

	// ── tiny query helpers ─────────────────────────────────────────

	private function query(string $sql, array $params = []): array
	{
		$sql = str_replace('*PREFIX*', $this->prefix(), $sql);
		return $this->db->executeQuery($sql, $params)->fetchAll();
	}

	private function row(string $sql, array $params = []): ?array
	{
		$rows = $this->query($sql, $params);
		return $rows[0] ?? null;
	}

	private function scalar(string $sql, array $params = []): mixed
	{
		$sql = str_replace('*PREFIX*', $this->prefix(), $sql);
		$v = $this->db->executeQuery($sql, $params)->fetchOne();
		return $v === false ? null : $v;
	}

	private function prefix(): string
	{
		return (string)$this->config->getSystemValue('dbtableprefix', 'oc_');
	}

	private function indexBy(array $rows, string $key): array
	{
		$out = [];
		foreach ($rows as $r) {
			$out[(string)$r[$key]] = $r;
		}
		return $out;
	}
}
