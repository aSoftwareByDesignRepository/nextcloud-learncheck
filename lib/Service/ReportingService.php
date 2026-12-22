<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Support\CalibrationInsight;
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
		private readonly UserClock $clock,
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
			'SELECT c.id AS course_id, c.title AS course_title, SUM(CASE WHEN m.pretest = 0 THEN 1 ELSE 0 END) AS modules_total,'
			. ' SUM(CASE WHEN m.pretest = 0 AND mp.status = \'done\' THEN 1 ELSE 0 END) AS modules_done,'
			. ' MAX(mp.completed_at) AS last_module_completion'
			. ' FROM *PREFIX*lrc_course c'
			. ' JOIN *PREFIX*lrc_module m ON m.course_id = c.id'
			. ' LEFT JOIN *PREFIX*lrc_modprog mp ON mp.module_id = m.id AND mp.user_id = ?'
			. ' WHERE c.id IN ('
			. ' SELECT mm.course_id FROM *PREFIX*lrc_modprog mp2 JOIN *PREFIX*lrc_module mm ON mm.id = mp2.module_id WHERE mp2.user_id = ?'
			. ' UNION SELECT course_id FROM *PREFIX*lrc_completion WHERE user_id = ?'
			. ' UNION SELECT m3.course_id FROM *PREFIX*lrc_attempt a JOIN *PREFIX*lrc_module m3 ON m3.id = a.module_id WHERE a.user_id = ?'
			. ' ) GROUP BY c.id, c.title ORDER BY c.id',
			[$uid, $uid, $uid, $uid]
		);
		$cardRows = $this->indexBy($this->query(
			'SELECT p.course_id, COUNT(q.id) AS questions_total, COUNT(cs.id) AS seen,'
			. ' COALESCE(SUM(cs.box), 0) AS box_sum'
			. ' FROM *PREFIX*lrc_pool p'
			. ' JOIN *PREFIX*lrc_question q ON q.pool_id = p.id AND q.active = 1'
			. ' LEFT JOIN *PREFIX*lrc_cardstate cs ON cs.question_id = q.id AND cs.user_id = ?'
			. ' GROUP BY p.course_id',
			[$uid]
		), 'course_id');
		$examRows = $this->indexBy($this->query(
			'SELECT m.course_id, MAX(ap.score) AS best_score, AVG(ap.score) AS avg_score, MAX(ap.submitted_at) AS last_exam_at'
			. ' FROM *PREFIX*lrc_attempt a'
			. ' JOIN *PREFIX*lrc_attempt_proj ap ON ap.attempt_id = a.id'
			. ' JOIN *PREFIX*lrc_module m ON m.id = a.module_id'
			. ' WHERE a.user_id = ? AND a.quiz_kind = \'exam\' AND ap.state = \'submitted\' AND ap.score IS NOT NULL'
			. ' GROUP BY m.course_id',
			[$uid]
		), 'course_id');
		$pretestRows = $this->pretestDeltas($uid);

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
			$pretest = $pretestRows[(string)$courseId] ?? [
				'pretest_baseline_score' => null,
				'pretest_baseline_at' => null,
				'final_assessment_score' => null,
				'final_assessment_at' => null,
				'baseline_final_delta' => null,
				'baseline_final_status' => 'pending_baseline',
			];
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
				'pretest_baseline_score' => $pretest['pretest_baseline_score'],
				'pretest_baseline_at' => $pretest['pretest_baseline_at'],
				'final_assessment_score' => $pretest['final_assessment_score'],
				'final_assessment_at' => $pretest['final_assessment_at'],
				'baseline_final_delta' => $pretest['baseline_final_delta'],
				'baseline_final_status' => $pretest['baseline_final_status'],
				'last_module_completion' => $r['last_module_completion'],
			];
		}

		$rows = $this->query(
			'SELECT m.course_id, c.title AS course_title, m.id AS module_id, m.title AS module_title,'
			. ' m.kind, m.pretest, mp.status, mp.dwell_seconds, mp.completed_at'
			. ' FROM *PREFIX*lrc_modprog mp'
			. ' JOIN *PREFIX*lrc_module m ON m.id = mp.module_id'
			. ' JOIN *PREFIX*lrc_course c ON c.id = m.course_id'
			. ' WHERE mp.user_id = ?'
			. ' ORDER BY m.course_id, m.position',
			[$uid]
		);
		$attempts = $this->query(
			'SELECT a.id, a.quiz_kind, a.pool_id, a.module_id, ap.state, ap.score, ap.passed, a.started_at, ap.submitted_at'
			. ' FROM *PREFIX*lrc_attempt a'
			. ' JOIN *PREFIX*lrc_attempt_proj ap ON ap.attempt_id = a.id'
			. ' WHERE a.user_id = ? AND ap.state != \'abandoned\' ORDER BY a.started_at',
			[$uid]
		);
		$completions = $this->query(
			'SELECT co.id, co.course_id, c.title AS course_title, co.score, co.cert_id,'
			. ' co.issued_at, co.valid_until, co.acknowledged_at'
			. ' FROM *PREFIX*lrc_completion co'
			. ' LEFT JOIN *PREFIX*lrc_course c ON c.id = co.course_id'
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
			'calibration' => $this->calibrationInsight($uid),
			'streak_days' => $this->streakDays($uid),
		];
	}


	/**
	 * L8 diagnostic-pretest measurement: first submitted pretest is the frozen
	 * baseline; the latest non-pretest quiz/exam is the final assessment.
	 * Retaking a pretest never rewrites the baseline.
	 *
	 * @return array<string,array{pretest_baseline_score:?float,pretest_baseline_at:?string,final_assessment_score:?float,final_assessment_at:?string,baseline_final_delta:?float,baseline_final_status:string}>
	 */
	private function pretestDeltas(string $uid): array
	{
		$rows = $this->query(
			'SELECT m.course_id, m.kind, m.pretest, ap.score, ap.submitted_at'
			. ' FROM *PREFIX*lrc_attempt a'
			. ' JOIN *PREFIX*lrc_attempt_proj ap ON ap.attempt_id = a.id'
			. ' JOIN *PREFIX*lrc_module m ON m.id = a.module_id'
			. ' WHERE a.user_id = ? AND ap.state = \'submitted\' AND ap.score IS NOT NULL'
			. ' ORDER BY m.course_id, ap.submitted_at ASC, a.id ASC',
			[$uid]
		);
		$out = [];
		foreach ($rows as $row) {
			$courseId = (string)(int)$row['course_id'];
			$out[$courseId] ??= [
				'pretest_baseline_score' => null,
				'pretest_baseline_at' => null,
				'final_assessment_score' => null,
				'final_assessment_at' => null,
			];
			if ((int)$row['pretest'] === 1) {
				if ($out[$courseId]['pretest_baseline_score'] === null) {
					$out[$courseId]['pretest_baseline_score'] = (float)$row['score'];
					$out[$courseId]['pretest_baseline_at'] = (string)$row['submitted_at'];
				}
				continue;
			}
			if (!in_array((string)$row['kind'], ['quiz', 'exam'], true)) {
				continue;
			}
			// Scores recorded before the diagnostic baseline are prior practice,
			// not a baseline→final measurement.
			if ($out[$courseId]['pretest_baseline_score'] === null) {
				continue;
			}
			$out[$courseId]['final_assessment_score'] = (float)$row['score'];
			$out[$courseId]['final_assessment_at'] = (string)$row['submitted_at'];
		}
		foreach ($out as &$row) {
			$baseline = $row['pretest_baseline_score'];
			$final = $row['final_assessment_score'];
			$row['baseline_final_delta'] = $baseline !== null && $final !== null ? round($final - $baseline, 2) : null;
			$row['baseline_final_status'] = $baseline === null ? 'pending_baseline' : ($final === null ? 'pending_final' : 'ready');
		}
		unset($row);
		return $out;
	}

	/**
	 * L4 transcript calibration curve + tag-level overconfidence insight.
	 * Effective correctness mirrors the immutable-fact/review-verdict contract:
	 * an accepted free-text review counts as correct, a rejected one as wrong.
	 */
	private function calibrationInsight(string $uid): array
	{
		$rows = $this->query(
			'SELECT q.tags, r.confidence,'
			. " CASE WHEN rev.verdict = 'accepted' THEN 1 WHEN rev.verdict = 'rejected' THEN 0 ELSE r.correct END AS effective_correct"
			. ' FROM *PREFIX*lrc_response r'
			. ' JOIN *PREFIX*lrc_question q ON q.id = r.question_id'
			. ' LEFT JOIN *PREFIX*lrc_review rev ON rev.response_id = r.id'
			. ' WHERE r.user_id = ? AND r.confidence IS NOT NULL',
			[$uid]
		);
		$state = CalibrationInsight::init();
		foreach ($rows as $row) {
			CalibrationInsight::add(
				$state,
				$row['confidence'] === null ? null : (int)$row['confidence'],
				$row['effective_correct'] === null ? null : (int)$row['effective_correct'],
				CalibrationInsight::tagsFromJson(isset($row['tags']) ? (string)$row['tags'] : null)
			);
		}
		return CalibrationInsight::finish($state);
	}

	/** Current consecutive-day learning streak from the append-only XP ledger. */
	private function streakDays(string $uid): int
	{
		$days = array_map(
			static fn (array $r): string => (string)$r['day'],
			$this->query('SELECT DISTINCT day FROM *PREFIX*lrc_ledger WHERE user_id = ? ORDER BY day DESC', [$uid])
		);
		if ($days === []) {
			return 0;
		}
		$set = array_fill_keys($days, true);
		$cursor = new \DateTimeImmutable($this->clock->dayFor($uid));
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
		$pool = $this->row('SELECT * FROM *PREFIX*lrc_pool WHERE id = ?', [$poolId]);
		if ($pool === null) {
			throw new NotFoundException();
		}
		$this->courses->requireEditable($uid, (int)$pool['course_id']);

		$questions = $this->query(
			'SELECT id, type, stem, payload, active FROM *PREFIX*lrc_question WHERE pool_id = ? ORDER BY id',
			[$poolId]
		);
		$stats = $this->indexBy($this->query(
			'SELECT question_id, COUNT(*) AS n, SUM(CASE WHEN correct = 1 THEN 1 ELSE 0 END) AS correct_n,'
			. ' SUM(CASE WHEN needs_review = 1 THEN 1 ELSE 0 END) AS review_n,'
			. ' SUM(CASE WHEN correct = 0 AND confidence = 2 THEN 1 ELSE 0 END) AS confident_wrong_n'
			. ' FROM *PREFIX*lrc_response WHERE question_id IN'
			. ' (SELECT id FROM *PREFIX*lrc_question WHERE pool_id = ?)'
			. ' GROUP BY question_id',
			[$poolId]
		), 'question_id');
		$anonStats = $this->indexBy($this->query(
			'SELECT question_id, COUNT(*) AS anon_n, SUM(CASE WHEN correct = 1 THEN 1 ELSE 0 END) AS anon_correct_n'
			. ' FROM *PREFIX*lrc_anonresp WHERE question_id IN'
			. ' (SELECT id FROM *PREFIX*lrc_question WHERE pool_id = ?)'
			. ' GROUP BY question_id',
			[$poolId]
		), 'question_id');
		$flags = $this->indexBy($this->query(
			'SELECT question_id, COUNT(*) AS flag_n, COUNT(DISTINCT user_id) AS flag_users'
			. ' FROM *PREFIX*lrc_qflag WHERE status = \'open\' AND question_id IN'
			. ' (SELECT id FROM *PREFIX*lrc_question WHERE pool_id = ?)'
			. ' GROUP BY question_id',
			[$poolId]
		), 'question_id');
		$picks = $this->optionPicks($poolId);

		$out = [];
		foreach ($questions as $q) {
			$s = $stats[$q['id']] ?? ['n' => 0, 'correct_n' => 0, 'review_n' => 0, 'confident_wrong_n' => 0];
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
			if ($sufficient && (int)$s['confident_wrong_n'] > 0) {
				$healthFlags[] = 'misconception';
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
				'confident_wrong' => $sufficient ? (int)$s['confident_wrong_n'] : null,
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
			'SELECT question_id, payload FROM *PREFIX*lrc_response WHERE question_id IN'
			. ' (SELECT id FROM *PREFIX*lrc_question WHERE pool_id = ?)',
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
	 * Course-scoped cohort view (legacy read model): aggregate-only. Named
	 * learner rows are assignment-scoped and live in assignmentReport(); at
	 * course level the n≥10 privacy floor is normative (NN-06/§10.9c).
	 */
	public function cohort(string $uid, int $courseId): array
	{
		$course = $this->courses->requireVisible($uid, $courseId);
		$this->access->assertAuthor($uid);
		$users = $this->query(
			'SELECT DISTINCT o.user_id FROM *PREFIX*lrc_obligation o'
			. ' JOIN *PREFIX*lrc_assignment a ON a.id = o.assignment_id'
			. ' WHERE a.course_id = ? AND o.status != \'removed\'',
			[$courseId]
		);
		$learnerCount = count($users);
		$result = [
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'scope' => 'course:' . $courseId,
			'data_protection_notice' => self::EXPORT_NOTICE,
			'privacy_floor' => self::PRIVACY_FLOOR,
			'course_id' => $courseId,
			'title' => $course->getTitle(),
			'learner_count' => $learnerCount,
			'suppressed' => $learnerCount < self::PRIVACY_FLOOR,
			'status_counts' => [],
			'progress_bands' => ['0-24' => 0, '25-49' => 0, '50-74' => 0, '75-99' => 0, '100' => 0],
			'score_bands' => ['0-59' => 0, '60-84' => 0, '85-100' => 0, 'no_score' => 0],
		];
		if ($learnerCount < self::PRIVACY_FLOOR) {
			return $result;
		}

		foreach ($this->query(
			'SELECT o.status, COUNT(*) AS n FROM *PREFIX*lrc_obligation o'
			. ' JOIN *PREFIX*lrc_assignment a ON a.id = o.assignment_id'
			. ' WHERE a.course_id = ? AND o.status != \'removed\' GROUP BY o.status',
			[$courseId]
		) as $r) {
			$result['status_counts'][(string)$r['status']] = (int)$r['n'];
		}

		$moduleCount = (int)$this->scalar('SELECT COUNT(*) FROM *PREFIX*lrc_module WHERE course_id = ?', [$courseId]);
		$progressRows = $this->query(
			'SELECT o.user_id, COUNT(DISTINCT CASE WHEN mp.status = \'done\' THEN m.id ELSE NULL END) AS done'
			. ' FROM *PREFIX*lrc_obligation o'
			. ' JOIN *PREFIX*lrc_assignment a ON a.id = o.assignment_id'
			. ' LEFT JOIN *PREFIX*lrc_module m ON m.course_id = a.course_id'
			. ' LEFT JOIN *PREFIX*lrc_modprog mp ON mp.module_id = m.id AND mp.user_id = o.user_id'
			. ' WHERE a.course_id = ? AND o.status != \'removed\' GROUP BY o.user_id',
			[$courseId]
		);
		foreach ($progressRows as $r) {
			$pct = $moduleCount > 0 ? ((int)$r['done']) * 100 / $moduleCount : 0.0;
			$band = $pct >= 100 ? '100' : ($pct >= 75 ? '75-99' : ($pct >= 50 ? '50-74' : ($pct >= 25 ? '25-49' : '0-24')));
			$result['progress_bands'][$band]++;
		}

		$scoreRows = $this->query(
			'SELECT o.user_id, MAX(ap.score) AS best_score'
			. ' FROM *PREFIX*lrc_obligation o'
			. ' JOIN *PREFIX*lrc_assignment a ON a.id = o.assignment_id'
			. ' LEFT JOIN *PREFIX*lrc_module am ON am.course_id = a.course_id'
			. ' LEFT JOIN *PREFIX*lrc_attempt at ON at.module_id = am.id AND at.user_id = o.user_id'
			. ' LEFT JOIN *PREFIX*lrc_attempt_proj ap ON ap.attempt_id = at.id AND ap.state = \'submitted\''
			. ' WHERE a.course_id = ? AND o.status != \'removed\' GROUP BY o.user_id',
			[$courseId]
		);
		foreach ($scoreRows as $r) {
			if ($r['best_score'] === null) {
				$result['score_bands']['no_score']++;
				continue;
			}
			$score = (float)$r['best_score'];
			$band = $score >= 85 ? '85-100' : ($score >= 60 ? '60-84' : '0-59');
			$result['score_bands'][$band]++;
		}
		return $result;
	}

	/**
	 * R3 — assignment-scoped cohort report. This is the only reporting path
	 * that returns named learner rows, and AssignmentAuthorizationService is
	 * the hard boundary (creator manager, app admin, or targeted-group subadmin).
	 */
	public function assignmentReport(string $uid, int $assignmentId): array
	{
		$assignment = $this->assignmentAuth->requireManageable($uid, $assignmentId);
		$courseId = (int)$assignment->getCourseId();
		$rows = $this->query(
			'SELECT o.id AS obligation_id, o.user_id, o.status, o.window_start, o.window_due,'
			. ' o.completed_at, o.cycle, c.id AS completion_id, c.score, c.cert_id, c.issued_at, c.valid_until'
			. ' FROM *PREFIX*lrc_obligation o'
			. ' LEFT JOIN *PREFIX*lrc_completion c ON c.id = o.completion_id'
			. ' WHERE o.assignment_id = ? AND o.status != \'removed\''
			. ' ORDER BY o.user_id, o.cycle, o.id',
			[$assignmentId]
		);
		$statusCounts = [];
		$scoreBands = ['0-59' => 0, '60-84' => 0, '85-100' => 0, 'no_score' => 0];
		foreach ($rows as $r) {
			$statusCounts[(string)$r['status']] = ($statusCounts[(string)$r['status']] ?? 0) + 1;
			if ($r['score'] === null) {
				$scoreBands['no_score']++;
			} else {
				$score = (float)$r['score'];
				$scoreBands[$score >= 85 ? '85-100' : ($score >= 60 ? '60-84' : '0-59')]++;
			}
		}

		$missed = [];
		foreach ($this->query(
			'SELECT q.id AS question_id, q.stem, COUNT(r.id) AS n, SUM(CASE WHEN r.correct = 1 THEN 1 ELSE 0 END) AS correct_n'
			. ' FROM *PREFIX*lrc_response r'
			. ' JOIN *PREFIX*lrc_attempt at ON at.id = r.attempt_id'
			. ' JOIN *PREFIX*lrc_module m ON m.id = at.module_id'
			. ' JOIN *PREFIX*lrc_question q ON q.id = r.question_id'
			. ' WHERE m.course_id = ? AND at.user_id IN'
			. ' (SELECT user_id FROM *PREFIX*lrc_obligation WHERE assignment_id = ? AND status != \'removed\')'
			. ' GROUP BY q.id, q.stem',
			[$courseId, $assignmentId]
		) as $r) {
			$n = (int)$r['n'];
			if ($n < self::PRIVACY_FLOOR) {
				continue;
			}
			$missed[] = [
				'question_id' => (int)$r['question_id'],
				'stem' => mb_strimwidth((string)$r['stem'], 0, 120, '…'),
				'n' => $n,
				'pct_correct' => round(((int)$r['correct_n']) * 100 / $n, 1),
			];
		}
		usort($missed, static fn (array $a, array $b): int => $a['pct_correct'] <=> $b['pct_correct']);
		return [
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'scope' => 'assignment:' . $assignmentId,
			'data_protection_notice' => self::EXPORT_NOTICE,
			'privacy_floor' => self::PRIVACY_FLOOR,
			'assignment' => [
				'id' => $assignmentId,
				'course_id' => $courseId,
				'title' => $assignment->getTitle(),
				'mandatory' => $assignment->getMandatory() === 1,
				'due_at' => $assignment->getDueAt()?->format('Y-m-d'),
			],
			'rows' => $rows,
			'status_counts' => $statusCounts,
			'score_bands' => $scoreBands,
			'most_missed' => array_slice($missed, 0, 10),
		];
	}

	/**
	 * R4 — compliance dashboard: per-assignment RAG counts, overdue-by-team,
	 * and the next-30-days due curve over exactly the assignments the viewer
	 * may manage.
	 */
	public function complianceDashboard(string $uid): array
	{
		$this->access->assertManager($uid);
		$assignmentRows = $this->query(
			'SELECT a.id, a.course_id, a.creator_uid, a.title AS assignment_title, a.due_at, a.active, c.title AS course_title'
			. ' FROM *PREFIX*lrc_assignment a LEFT JOIN *PREFIX*lrc_course c ON c.id = a.course_id'
			. ' ORDER BY a.id DESC'
		);
		$assignments = [];
		$ids = [];
		foreach ($assignmentRows as $a) {
			$entity = new Assignment();
			$entity->setId((int)$a['id']);
			$entity->setCreatorUid((string)$a['creator_uid']);
			if (!$this->assignmentAuth->canManage($uid, $entity)) {
				continue;
			}
			$id = (int)$a['id'];
			$ids[] = $id;
			$counts = [];
			foreach ($this->query(
				'SELECT status, COUNT(*) AS n FROM *PREFIX*lrc_obligation WHERE assignment_id = ? AND status != \'removed\' GROUP BY status',
				[$id]
			) as $r) {
				$counts[(string)$r['status']] = (int)$r['n'];
			}
			$red = ($counts['overdue'] ?? 0) + ($counts['expired_renewal'] ?? 0);
			$green = ($counts['completed'] ?? 0) + ($counts['done'] ?? 0) + ($counts['waived'] ?? 0);
			$total = array_sum($counts);
			$assignments[] = [
				'assignment_id' => $id,
				'course_id' => (int)$a['course_id'],
				'title' => $a['assignment_title'] ?: $a['course_title'],
				'course_title' => $a['course_title'],
				'active' => (int)$a['active'] === 1,
				'due_at' => $a['due_at'],
				'status_counts' => $counts,
				'rag' => [
					'red' => $red,
					'amber' => max(0, $total - $red - $green),
					'green' => $green,
				],
				'overdue_by_team' => $this->query(
					'SELECT ae.target_id AS team, COUNT(o.id) AS overdue'
					. ' FROM *PREFIX*lrc_assignee ae'
					. ' JOIN *PREFIX*lrc_obligation o ON o.assignment_id = ae.assignment_id'
					. ' WHERE ae.assignment_id = ? AND ae.target_type = \'group\' AND o.status = \'overdue\''
					. ' GROUP BY ae.target_id ORDER BY overdue DESC',
					[$id]
				),
			];
		}

		$dueCurve = [];
		if ($ids !== []) {
			$in = implode(',', array_fill(0, count($ids), '?'));
			$start = new \DateTimeImmutable('today');
			$end = $start->modify('+31 days');
			$dueCurve = $this->query(
				'SELECT CAST(window_due AS DATE) AS day, COUNT(*) AS n FROM *PREFIX*lrc_obligation'
				. " WHERE assignment_id IN ({$in}) AND window_due >= ? AND window_due < ? AND status NOT IN ('completed','done','waived','removed')"
				. ' GROUP BY CAST(window_due AS DATE) ORDER BY day',
				array_merge($ids, [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
			);
		}
		return [
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'scope' => 'manager:' . $uid,
			'data_protection_notice' => self::EXPORT_NOTICE,
			'assignments' => $assignments,
			'due_curve' => $dueCurve,
		];
	}

	/**
	 * R6 — certificate registry for managers/admins. This is the product's
	 * explicit audit registry exception to course-level aggregation.
	 */
	public function certificateRegistry(string $uid): array
	{
		$this->access->assertManager($uid);
		$rows = $this->query(
			'SELECT co.id, co.user_id, co.assignment_id, co.course_id,'
			. ' COALESCE(co.course_title, c.title) AS course_title, co.score, co.cert_id,'
			. ' co.issued_at, co.valid_until, co.acknowledged_at'
			. ' FROM *PREFIX*lrc_completion co LEFT JOIN *PREFIX*lrc_course c ON c.id = co.course_id'
			. ' WHERE co.cert_id IS NOT NULL AND co.cert_id != \'\''
			. ' ORDER BY co.issued_at DESC, co.id DESC'
		);
		if (!$this->access->isAppAdmin($uid)) {
			// Instance-wide registry is admin-only data; a manager sees only
			// certificates of assignments they administer (same rule as the
			// assignment reports and the certificate PDF).
			$rows = array_values(array_filter(
				$rows,
				fn (array $r): bool => $this->assignmentAuth->canManageAssignmentId($uid, isset($r['assignment_id']) ? (int)$r['assignment_id'] : null)
			));
		}
		foreach ($rows as &$r) {
			$r['verify_url'] = $this->urls->linkToRouteAbsolute('learncheck.verify.page', ['certId' => $r['cert_id']]);
		}
		unset($r);
		return [
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'scope' => 'certificate-registry',
			'data_protection_notice' => self::EXPORT_NOTICE,
			'rows' => $rows,
		];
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
		$this->assignmentAuth->requireManageable($uid, $assignmentId);
		$cutoff = $dt->setTime(23, 59, 59);
		$rows = $this->query(
			'SELECT user_id, status, window_start, window_due, completed_at, created_at'
			. ' FROM *PREFIX*lrc_obligation WHERE assignment_id = ? AND created_at <= ?',
			[$assignmentId, $cutoff->format('Y-m-d H:i:s')]
		);
		$out = [];
		foreach ($rows as $r) {
			$completedAt = $r['completed_at'] !== null ? new \DateTimeImmutable((string)$r['completed_at']) : null;
			$due = $r['window_due'] !== null ? new \DateTimeImmutable((string)$r['window_due']) : null;
			$windowStart = $r['window_start'] !== null ? new \DateTimeImmutable((string)$r['window_start']) : null;
			$state = $windowStart !== null && $windowStart > $cutoff ? 'scheduled' : 'open';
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
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'scope' => 'assignment:' . $assignmentId . '@' . $dt->format('Y-m-d'),
			'data_protection_notice' => self::EXPORT_NOTICE,
			'assignment_id' => $assignmentId,
			'as_of' => $dt->format('Y-m-d'),
			'rows' => $out,
		];
	}

	/**
	 * R7 — admin usage report: table counts, identified and anonymous
	 * attempts/day (30d), distinct active learners, storage footprint and AI
	 * job consumption. App-admin only, aggregate-only by design.
	 */
	public function usage(string $uid): array
	{
		$this->access->assertAppAdmin($uid);
		$tables = [
			'courses' => 'lrc_course', 'modules' => 'lrc_module', 'pools' => 'lrc_pool',
			'questions' => 'lrc_question', 'attempts' => 'lrc_attempt',
			'responses' => 'lrc_response', 'completions' => 'lrc_completion',
			'obligations' => 'lrc_obligation', 'ledger' => 'lrc_ledger',
			'ai_jobs' => 'lrc_aijob', 'ai_usage_rows' => 'lrc_aiusage', 'anon_attempts' => 'lrc_anonattempt',
			'media' => 'lrc_media',
		];
		$counts = [];
		foreach ($tables as $key => $table) {
			$counts[$key] = (int)$this->scalar("SELECT COUNT(*) FROM *PREFIX*{$table}");
		}
		$cutoff = (new \DateTimeImmutable('-30 days'))->format('Y-m-d H:i:s');
		$perDay = $this->query(
			'SELECT CAST(started_at AS DATE) AS day, COUNT(*) AS n FROM *PREFIX*lrc_attempt'
			. ' WHERE started_at >= ? GROUP BY CAST(started_at AS DATE) ORDER BY day',
			[$cutoff]
		);
		$anonPerDay = $this->query(
			'SELECT CAST(started_at AS DATE) AS day, COUNT(*) AS n FROM *PREFIX*lrc_anonattempt'
			. ' WHERE started_at >= ? GROUP BY CAST(started_at AS DATE) ORDER BY day',
			[$cutoff]
		);
		$active = (int)$this->scalar(
			'SELECT COUNT(DISTINCT user_id) FROM *PREFIX*lrc_attempt WHERE started_at >= ?',
			[$cutoff]
		);
		$aiByStatus = $this->query('SELECT status, COUNT(*) AS n FROM *PREFIX*lrc_aijob GROUP BY status ORDER BY status');
		$aiByKind = $this->query('SELECT kind, COUNT(*) AS n FROM *PREFIX*lrc_aijob GROUP BY kind ORDER BY kind');
		$aiUsage30d = (int)$this->scalar(
			'SELECT COALESCE(SUM(used_count), 0) FROM *PREFIX*lrc_aiusage WHERE day >= ?',
			[(new \DateTimeImmutable('-30 days'))->format('Y-m-d')]
		);
		$storageBytes = (int)$this->scalar(
			'SELECT COALESCE(SUM(fc.size), 0) FROM *PREFIX*lrc_media m'
			. ' JOIN *PREFIX*filecache fc ON fc.fileid = m.file_id'
		);
		return [
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'scope' => 'instance-usage',
			'counts' => $counts,
			'attempts_per_day' => $perDay,
			'anon_attempts_per_day' => $anonPerDay,
			'active_learners_30d' => $active,
			'storage_bytes' => $storageBytes,
			'ai_jobs_by_status' => $aiByStatus,
			'ai_jobs_by_kind' => $aiByKind,
			'ai_usage_count_30d' => $aiUsage30d,
		];
	}

	/**
	 * R6 — GDPR personal-data export: every lrc_* row keyed to this uid.
	 * Mirror of ErasureService's WIPE list + completions + attempts tree.
	 */
	public function gdprExport(string $uid): array
	{
		$attempts = $this->query('SELECT * FROM *PREFIX*lrc_attempt WHERE user_id = ?', [$uid]);
		$attemptIds = array_map(static fn ($r) => (int)$r['id'], $attempts);
		$responses = $this->query('SELECT * FROM *PREFIX*lrc_response WHERE user_id = ?', [$uid]);
		$snaps = [];
		if ($attemptIds !== []) {
			$in = implode(',', array_fill(0, count($attemptIds), '?'));
			$snaps = $this->query("SELECT * FROM *PREFIX*lrc_attsnap WHERE attempt_id IN ({$in})", $attemptIds);
		}
		$byUser = [
			'objective_mastery' => ['lrc_objmast', 'user_id'],
			'module_progress' => ['lrc_modprog', 'user_id'],
			'card_states' => ['lrc_cardstate', 'user_id'],
			'card_transitions' => ['lrc_cardtrans', 'user_id'],
			'xp_ledger' => ['lrc_ledger', 'user_id'],
			'leaderboard_optins' => ['lrc_leaderoptin', 'user_id'],
			'preferences' => ['lrc_pref', 'user_id'],
			'obligations' => ['lrc_obligation', 'user_id'],
			'study_plans' => ['lrc_studyplan', 'user_id'],
			'ai_jobs' => ['lrc_aijob', 'requester_uid'],
			'question_flags' => ['lrc_qflag', 'user_id'],
			'completions' => ['lrc_completion', 'user_id'],
			'seats' => ['lrc_seat', 'user_id'],
			'imports' => ['lrc_import', 'admin_uid'],
			'reviews_given' => ['lrc_review', 'reviewer_uid'],
			'owned_courses' => ['lrc_course', 'owner_uid'],
			'created_assignments' => ['lrc_assignment', 'creator_uid'],
			'created_public_shares' => ['lrc_pubshare', 'creator_uid'],
			'owned_media' => ['lrc_media', 'owner_uid'],
			'ai_usage' => ['lrc_aiusage', 'owner_uid'],
		];
		$data = ['user_id' => $uid, 'exported_at' => (new \DateTime())->format('c'), 'attempts' => $attempts, 'responses' => $responses, 'attempt_snapshots' => $snaps];
		foreach ($byUser as $key => [$table, $col]) {
			$data[$key] = $this->query("SELECT * FROM *PREFIX*{$table} WHERE {$col} = ?", [$uid]);
		}
		$data['assignment_target_rows'] = $this->query(
			"SELECT * FROM *PREFIX*lrc_assignee WHERE target_type = 'user' AND target_id = ?",
			[$uid]
		);
		$data['course_share_target_rows'] = $this->query(
			"SELECT * FROM *PREFIX*lrc_share WHERE target_type = 'user' AND target_id = ?",
			[$uid]
		);
		$data['obligations_waived_by_me'] = $this->query('SELECT * FROM *PREFIX*lrc_obligation WHERE waived_by = ?', [$uid]);
		return $data;
	}

	/**
	 * R1b — GDPR self-export ZIP: canonical JSON plus one formula-safe CSV
	 * per data section so a learner can inspect the export without tooling.
	 *
	 * @return array{zip:string,filename:string,sections:int}
	 */
	public function gdprExportZip(string $uid): array
	{
		$data = $this->gdprExport($uid);
		$data['generated_at'] = gmdate('Y-m-d\TH:i:s\Z');
		$data['scope'] = 'self:' . $uid;
		$data['data_protection_notice'] = self::EXPORT_NOTICE;
		$files = [
			'README.txt' => "LearnCheck personal data export\n"
				. "Generated: {$data['generated_at']}\n"
				. "Scope: only data stored about {$uid}\n"
				. self::EXPORT_NOTICE . "\n",
			'personal-data.json' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
		];
		$sections = 0;
		foreach ($data as $key => $rows) {
			if (!is_array($rows) || $rows === [] || !is_array(reset($rows))) {
				continue;
			}
			$columns = [];
			foreach ($rows as $row) {
				foreach (array_keys($row) as $col) {
					$columns[$col] = true;
				}
			}
			$cols = array_keys($columns);
			$csv = fopen('php://temp/maxmemory:1048576', 'w+');
			if ($csv === false) {
				throw new \RuntimeException('Could not create export stream.');
			}
			self::writeCsvStream($csv, $cols, $rows, [
				'generated_at' => $data['generated_at'],
				'scope' => 'self',
				'section' => (string)$key,
			]);
			rewind($csv);
			$files['csv/' . preg_replace('/[^a-z0-9_-]/i', '-', (string)$key) . '.csv'] = (string)stream_get_contents($csv);
			fclose($csv);
			$sections++;
		}
		return [
			'zip' => AuditPackService::zip($files),
			'filename' => 'learncheck-gdpr-export-' . gmdate('Ymd') . '.zip',
			'sections' => $sections,
		];
	}

	/**
	 * Formula-safe CSV row. Values are always quoted; spreadsheet formula
	 * prefixes are neutralized before quoting.
	 */
	public static function csvRow(array $cells): string
	{
		return implode(',', array_map(
			static fn ($v) => '"' . str_replace('"', '""', CsvFormulaSanitizer::sanitize(self::cellString($v))) . '"',
			$cells
		));
	}

	/**
	 * Iterate CSV lines incrementally. Export responses yield these lines
	 * directly; stream-backed callers can also write them to a resource.
	 *
	 * @param list<string> $columns
	 * @param iterable<array<string,mixed>|list<mixed>> $rows
	 * @param array<string,mixed> $metadata
	 * @return \Generator<int,string>
	 */
	public static function iterCsvLines(array $columns, iterable $rows, array $metadata = []): \Generator
	{
		$meta = $metadata + [
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'data_protection_notice' => self::EXPORT_NOTICE,
		];
		foreach ($meta as $key => $value) {
			yield self::csvRow(['export_meta', $key, self::cellString($value)]);
		}
		yield '';
		yield self::csvRow($columns);
		foreach ($rows as $row) {
			$cells = [];
			if (array_is_list($row)) {
				$cells = $row;
			} else {
				foreach ($columns as $col) {
					$cells[] = $row[$col] ?? '';
				}
			}
			yield self::csvRow($cells);
		}
	}

	/**
	 * Write an export incrementally to a stream.
	 *
	 * @param resource $stream
	 * @param list<string> $columns
	 * @param iterable<array<string,mixed>|list<mixed>> $rows
	 * @param array<string,mixed> $metadata
	 */
	public static function writeCsvStream($stream, array $columns, iterable $rows, array $metadata = []): void
	{
		foreach (self::iterCsvLines($columns, $rows, $metadata) as $line) {
			self::writeLine($stream, $line);
		}
	}

	/** @param resource $stream */
	private static function writeLine($stream, string $line): void
	{
		fwrite($stream, $line . "\r\n");
	}

	/**
	 * Spreadsheet-native export with a metadata sheet. ODS text cells cannot
	 * become formulas implicitly; the CSV path remains formula-neutralized.
	 *
	 * @param list<string> $columns
	 * @param list<array<string,mixed>|list<mixed>> $rows
	 * @param array<string,mixed> $metadata
	 */
	public function odsDocument(string $sheetName, array $columns, array $rows, array $metadata = []): string
	{
		$metaRows = [];
		foreach (($metadata + [
			'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
			'data_protection_notice' => self::EXPORT_NOTICE,
		]) as $key => $value) {
			$metaRows[] = [$key, self::cellString($value)];
		}
		$dataRows = [];
		foreach ($rows as $row) {
			if (array_is_list($row)) {
				$dataRows[] = $row;
				continue;
			}
			$cells = [];
			foreach ($columns as $col) {
				$cells[] = $row[$col] ?? '';
			}
			$dataRows[] = $cells;
		}
		return $this->ods->build([
			['name' => 'Export metadata', 'columns' => ['key', 'value'], 'rows' => $metaRows],
			['name' => $sheetName, 'columns' => $columns, 'rows' => $dataRows],
		]);
	}

	/** R1 PDF transcript: complete own record, paginated, no external service. */
	public function transcriptPdf(string $uid): string
	{
		$t = $this->transcript($uid);
		$lines = [
			['LearnCheck learning transcript', 20, true],
			['Generated: ' . $t['generated_at'] . ' · Scope: own record only', 9, false],
			[self::EXPORT_NOTICE, 8, false],
			['', 8, false],
			['Current streak: ' . $t['streak_days'] . ' day(s)', 11, true],
		];
		if (isset($t['calibration']) && is_array($t['calibration'])) {
			$cal = $t['calibration'];
			$lines[] = ['Calibration confidence answers: ' . ($cal['confidence_answers'] ?? 0), 10, true];
			if (($cal['sufficient_data'] ?? false)) {
				foreach (($cal['buckets'] ?? []) as $bucket) {
					$accuracy = $bucket['accuracy'] === null ? 'no data' : round($bucket['accuracy'] * 100, 1) . '% correct';
					$lines[] = ['  ' . ucfirst((string)$bucket['label']) . ' confidence: ' . $accuracy . ' across ' . $bucket['answers'] . ' answers.', 9, false];
				}
			}
			if (($cal['sufficient_data'] ?? false) && ($cal['overconfident_tags'] ?? []) !== []) {
				$lines[] = ['Overconfident topics:', 10, true];
				foreach ($cal['overconfident_tags'] as $tag) {
					$lines[] = ['  ' . $tag['tag'] . ': ' . $tag['confident_wrong'] . ' of ' . $tag['high_confidence_answers'] . ' high-confidence answers wrong', 9, false];
				}
			} elseif (!($cal['sufficient_data'] ?? false)) {
				$lines[] = ['Tag-level calibration unlocks after ' . ($cal['required_confidence_answers'] ?? 30) . ' confidence-marked answers.', 9, false];
			}
		}
		foreach ($t['courses'] as $c) {
			$lines[] = [
				(string)$c['course_title'] . ' — progress ' . $c['progress_pct'] . '%, mastery '
					. round(((float)$c['mastery']) * 100, 1) . '%, readiness '
					. ($c['readiness_score'] !== null ? $c['readiness_score'] . '% (' . $c['readiness_band'] . ')' : 'insufficient data')
					. ($c['baseline_final_status'] === 'ready'
						? ', diagnostic growth ' . ($c['baseline_final_delta'] >= 0 ? '+' : '') . $c['baseline_final_delta'] . ' points'
						: ', diagnostic growth ' . str_replace('_', ' ', $c['baseline_final_status'])),
				10,
				false,
			];
		}
		$lines[] = ['', 8, false];
		$lines[] = ['Certificates', 14, true];
		if ($t['certificates'] === []) {
			$lines[] = ['No certificates issued yet.', 10, false];
		}
		foreach ($t['certificates'] as $c) {
			$lines[] = [
				($c['course_title'] ?: 'Course') . ' · ' . ($c['cert_id'] ?: 'no cert id') . ' · issued ' . (string)$c['issued_at']
					. ' · valid until ' . ($c['valid_until'] ?: 'no expiry'),
				9,
				false,
			];
			if (!empty($c['verify_url'])) {
				$lines[] = ['Verify: ' . $c['verify_url'], 8, false];
			}
		}
		$lines[] = ['', 8, false];
		$lines[] = ['Attempt history', 14, true];
		if ($t['attempts'] === []) {
			$lines[] = ['No attempts yet.', 10, false];
		}
		foreach ($t['attempts'] as $a) {
			$lines[] = [
				'#' . $a['id'] . ' · ' . $a['quiz_kind'] . ' · ' . $a['state'] . ' · score '
					. ($a['score'] !== null ? round((float)$a['score'], 1) . '%' : '—') . ' · '
					. ($a['submitted_at'] ?: $a['started_at']),
				9,
				false,
			];
		}
		return $this->paginatedPdf('LearnCheck learning transcript', $lines);
	}

	/**
	 * Minimal paginated PDF 1.4 writer using core fonts. Input lines are
	 * [text, size, bold]; non-WinAnsi text is transliterated like certificates.
	 *
	 * @param list<array{0:string,1:int,2:bool}> $lines
	 */
	private function paginatedPdf(string $title, array $lines): string
	{
		$w = 595.28;
		$h = 841.89;
		$pages = [];
		$ops = '';
		$y = $h - 62;
		foreach ($lines as [$text, $size, $bold]) {
			if ($y < 58) {
				$pages[] = $ops;
				$ops = '';
				$y = $h - 62;
			}
			if ($text !== '') {
				$font = $bold ? '/F2' : '/F1';
				$encoded = $this->winAnsi(mb_strimwidth($text, 0, 118, '…'));
				$ops .= sprintf('0.12 0.16 0.24 rg BT %s %d Tf 1 0 0 1 54 %.2F Tm (%s) Tj ET', $font, $size, $y, $this->pdfEscape($encoded)) . "\n";
			}
			$y -= max(12, $size + 6);
		}
		$pages[] = $ops;

		$objects = [
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
			4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
		];
		$kids = [];
		$next = 5;
		foreach ($pages as $pageOps) {
			$pageId = $next++;
			$contentId = $next++;
			$kids[] = $pageId . ' 0 R';
			$objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', $w, $h, $contentId);
			$objects[$contentId] = '<< /Length ' . strlen($pageOps) . " >>\nstream\n" . $pageOps . "endstream";
		}
		$objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
		ksort($objects);
		$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = [];
		foreach ($objects as $id => $body) {
			$offsets[$id] = strlen($pdf);
			$pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$max = max(array_keys($objects));
		$xref = strlen($pdf);
		$pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
		for ($i = 1; $i <= $max; $i++) {
			$pdf .= sprintf('%010d 00000 n ', $offsets[$i] ?? 0) . "\n";
		}
		$pdf .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
		return $pdf;
	}

	private function winAnsi(string $text): string
	{
		$out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
		return $out === false ? (preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '') : $out;
	}

	private function pdfEscape(string $text): string
	{
		return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $text);
	}

	private static function cellString(mixed $value): string
	{
		if ($value === null) {
			return '';
		}
		if (is_bool($value)) {
			return $value ? '1' : '0';
		}
		if ($value instanceof \DateTimeInterface) {
			return $value->format('c');
		}
		if (is_array($value)) {
			return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		}
		return (string)$value;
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
