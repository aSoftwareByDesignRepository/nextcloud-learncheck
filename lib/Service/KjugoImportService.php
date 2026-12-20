<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\Import;
use OCA\LearnCheck\Db\ImportMapper;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Kjugo 1.x SQL dump importer (spec §14 / M15).
 *
 * Real dump shape (verified against d03c10f1.sql):
 *   kurs(id,title,lecturer,institute,description,advertisement,access,...)
 *   quiz(id,title,description,modus,kurs_id,...)
 *   question(id,type enum('multiple-choice','single-choice','flash-card',''),title,question,quiz_id,...)
 *   answer(id,answer,true,question_id,...)
 *
 * Mapping:
 *   kurs  → course (source_ref = kjugo:kurs:<id>)
 *   quiz  → pool + quiz module (one module per quiz)
 *   question → question (source_ref = kjugo:q:<id>)
 *   answer rows → options; `true`=1 flags correct
 *
 * Type inference (kjugo's 'multiple-choice' means "option list", the
 * single/multi split is decided by the count of correct answers):
 *   exactly [True,False] options with one correct  → 'truefalse'
 *   single-choice | *-choice with 1 correct        → 'single'
 *   *-choice with ≥2 correct                       → 'multi'
 *   flash-card / unknown type                      → 'freetext' fallback
 *     (accepted = all correct answer texts) — counted in the report
 *   0 correct answers                              → skipped (invalid)
 *
 * Guarantees (MH-19):
 *   - atomic: one DB transaction for the whole import — all or nothing
 *   - locked: unique lrc_import.source_hash marker inserted first → a
 *     second/concurrent run of the same file fails cleanly
 *   - idempotent: per-entity source_ref dedupe — a re-run of an edited
 *     dump never duplicates questions
 *   - dry-run: identical parse+validate pipeline inside the transaction,
 *     then ROLLBACK — zero writes, full report
 */
class KjugoImportService
{
	public function __construct(
		private readonly CourseService $courses,
		private readonly CourseMapper $courseMapper,
		private readonly QuestionService $questions,
		private readonly QuestionMapper $questionMapper,
		private readonly ModuleService $modules,
		private readonly PoolMapper $poolMapper,
		private readonly ModuleMapper $moduleMapper,
		private readonly ImportMapper $imports,
		private readonly IDBConnection $db,
		private readonly IUserManager $userManager,
	) {
	}

	/**
	 * @return array<string,mixed> report (also persisted to lrc_import.report_json)
	 */
	public function import(string $uid, string $file, array $opts = []): array
	{
		$dryRun = (bool)($opts['dry_run'] ?? false);
		$force = (bool)($opts['force'] ?? false);
		$titleOverride = trim((string)($opts['title'] ?? ''));

		$raw = file_get_contents($file);
		if ($raw === false || $raw === '') {
			throw new DomainException('empty_dump', 'Dump file is empty or unreadable', 422);
		}
		$parsed = $this->parseDump($raw);
		$tables = $parsed['tables'];
		if (($tables['kurs'] ?? []) === [] || ($tables['question'] ?? []) === []) {
			throw new DomainException('not_a_kjugo_dump', 'No kurs/question data found — is this a Kjugo export?', 422);
		}
		$fileHash = hash('sha256', $raw);

		// Users table: kurs.user_id → kjugo user email → NC uid (§14.2).
		$kjugoUsers = [];
		foreach ($tables['users'] ?? [] as $u) {
			$kjugoUsers[(int)$u['id']] = trim((string)($u['email'] ?? ''));
		}

		// Not migrated by design (§14.2, BQ-4) — counted, never silently dropped.
		$notMigrated = [];
		foreach (['participation', 'selanswer', 'eigene', 'share'] as $ignored) {
			$n = count($tables[$ignored] ?? []);
			if ($n > 0) {
				$notMigrated[$ignored] = $n;
			}
		}

		$mediaFlags = $this->countMediaFlags($tables);
		$droppedTotal = array_sum($parsed['dropped']);

		$report = [
			'source' => 'kjugo',
			'source_hash' => $fileHash,
			'dry_run' => $dryRun,
			'already_imported' => false,
			'courses' => [],
			'skipped' => [],
			'type_counts' => [],
			'freetext_fallbacks' => 0,
			'not_migrated' => $notMigrated,
			'media_flags' => $mediaFlags,
			'dropped_rows' => $parsed['dropped'],
			'totals' => ['courses' => 0, 'pools' => 0, 'modules' => 0, 'questions' => 0, 'deduplicated' => 0, 'skipped' => 0, 'dropped' => $droppedTotal],
		];

		// Marker + dedupe guard. On a real run the marker row is inserted
		// inside the transaction first: unique(source_hash) violation =>
		// already imported or import in progress.
		$existing = $this->imports->findBySourceHash($fileHash);
		if ($existing !== null) {
			$report['already_imported'] = true;
			if ($dryRun) {
				return $report; // nothing to validate against — report prior state
			}
			if (!$force) {
				throw new DomainException('already_imported', 'This dump was already imported (use --force to re-import)', 409);
			}
		}

		$answersByQuestion = [];
		foreach ($tables['answer'] ?? [] as $a) {
			$answersByQuestion[(int)$a['question_id']][] = $a;
		}
		foreach ($answersByQuestion as &$list) {
			usort($list, fn ($x, $y) => (int)$x['id'] <=> (int)$y['id']);
		}
		unset($list);
		$questionsByQuiz = [];
		foreach ($tables['question'] ?? [] as $q) {
			$questionsByQuiz[(int)$q['quiz_id']][] = $q;
		}
		$quizzesByKurs = [];
		foreach ($tables['quiz'] ?? [] as $z) {
			$quizzesByKurs[(int)$z['kurs_id']][] = $z;
		}

		$this->db->beginTransaction();
		try {
			if (!$dryRun) {
				if ($existing !== null) {
					// --force: drop the prior marker inside the same transaction
					// so a failed re-import never leaves the file unlocked.
					$this->imports->delete($existing);
				}
				$marker = new Import();
				$marker->setAdminUid($uid);
				$marker->setSource('kjugo');
				$marker->setSourceHash($fileHash);
				$marker->setDryRun(0);
				$marker->setCreatedAt(new \DateTime());
				$this->imports->insert($marker); // unique-key = advisory lock
			}

			foreach ($tables['kurs'] as $kurs) {
				$kursRef = 'kjugo:kurs:' . $kurs['id'];
				$owner = $this->resolveOwner($uid, $kurs, $kjugoUsers);
				$course = $this->courseMapper->findBySourceRef($kursRef);
				if ($course === null) {
					$course = $this->courses->create($owner['uid'], [
						'title' => $titleOverride !== '' && count($tables['kurs']) === 1
							? $titleOverride
							: trim((string)$kurs['title']),
						'description' => trim((string)($kurs['description'] ?? '')) ?: null,
						// §14.2: access public → instance, anything else private;
						// kjugo had no enforced ordering → free path, no cert track.
						'visibility' => strtolower(trim((string)($kurs['access'] ?? ''))) === 'public' ? 'instance' : 'private',
						'path_mode' => 'free',
						'cert_track' => 0,
						'source_ref' => $kursRef,
					]);
					$report['totals']['courses']++;
				}
				$courseReport = [
					'kurs_id' => (int)$kurs['id'],
					'title' => $kurs['title'],
					'course_id' => (int)$course->getId(),
					'owner_uid' => $owner['uid'],
					'owner_attributed_to_importer' => $owner['fallback'],
					'lecturer' => trim((string)($kurs['lecturer'] ?? '')) ?: null,
					'quizzes' => [],
				];

				foreach ($quizzesByKurs[(int)$kurs['id']] ?? [] as $quiz) {
					$quizTitle = trim((string)$quiz['title']) ?: 'Quiz ' . $quiz['id'];
					$poolRef = 'kjugo:quiz:' . $quiz['id'] . ':pool';
					$modRef = 'kjugo:quiz:' . $quiz['id'] . ':module';
					$pool = $this->poolMapper->findBySourceRef($poolRef);
					if ($pool === null) {
						$pool = $this->questions->createPool($owner['uid'], (int)$course->getId(), [
							'title' => $quizTitle,
							'description' => trim((string)($quiz['description'] ?? '')) ?: null,
							'source_ref' => $poolRef,
						]);
						$report['totals']['pools']++;
					} else {
						$report['totals']['deduplicated']++;
					}
					$module = $this->moduleMapper->findBySourceRef($modRef);
					if ($module === null) {
						// §14.2: modus 'learn' → practice quiz module; anything
						// exam-like → exam module with a default exam config.
						$modus = strtolower(trim((string)($quiz['modus'] ?? 'learn')));
						$isExam = $modus !== '' && $modus !== 'learn';
						$module = $this->modules->create($owner['uid'], (int)$course->getId(), [
							'title' => $quizTitle,
							'kind' => $isExam ? 'exam' : 'quiz',
							'payload' => $isExam
								? ['pool_id' => (int)$pool->getId(), 'pass_percent' => 60, 'duration_minutes' => 30]
								: ['pool_id' => (int)$pool->getId(), 'pass_percent' => 0],
							'source_ref' => $modRef,
						]);
						$report['totals']['modules']++;
					} else {
						$report['totals']['deduplicated']++;
					}

					$qCount = 0;
					$pos = 0;
					foreach ($questionsByQuiz[(int)$quiz['id']] ?? [] as $row) {
						$pos++;
						$ref = 'kjugo:q:' . $row['id'];
						if ($this->questionMapper->findBySourceRef($ref) !== null) {
							$report['totals']['deduplicated']++;
							continue;
						}
						$mapped = $this->mapQuestion($row, $answersByQuestion[(int)$row['id']] ?? []);
						if ($mapped === null) {
							$report['skipped'][] = ['question_id' => (int)$row['id'], 'reason' => 'no_valid_options'];
							$report['totals']['skipped']++;
							continue;
						}
						try {
							$this->questions->createQuestion($owner['uid'], (int)$pool->getId(), [
								'type' => $mapped['type'],
								'stem' => $mapped['stem'],
								'payload' => $mapped['payload'],
								'source_ref' => $ref,
								'position' => $pos,
								// FM-04: declared source lang wins; the
								// importer's UI locale is the automatic
								// fallback inside createQuestion.
								'lang' => $opts['lang'] ?? null,
							]);
							$qCount++;
							$report['totals']['questions']++;
							$report['type_counts'][$mapped['type']] = ($report['type_counts'][$mapped['type']] ?? 0) + 1;
							if ($mapped['fallback'] ?? false) {
								$report['freetext_fallbacks']++;
							}
						} catch (\Throwable $e) {
							$report['skipped'][] = ['question_id' => (int)$row['id'], 'reason' => 'validation: ' . $e->getMessage()];
							$report['totals']['skipped']++;
						}
					}
					$courseReport['quizzes'][] = ['quiz_id' => (int)$quiz['id'], 'title' => $quizTitle, 'module_id' => (int)$module->getId(), 'questions' => $qCount];
				}
				$report['courses'][] = $courseReport;
			}

			if ($dryRun) {
				$this->db->rollBack();
			} else {
				$marker->setReportJson(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				$this->imports->update($marker);
				$this->db->commit();
			}
		} catch (\Throwable $e) {
			$this->db->rollBack();
			if ($this->isUniqueViolation($e)) {
				throw new DomainException('already_imported', 'This dump was already imported (or an import is in progress)', 409);
			}
			throw $e;
		}
		return $report;
	}

	// ── dump parsing ─────────────────────────────────────────────

	/**
	 * Parse INSERT statements. The statement end is located by a quote-aware
	 * char scan, never by regex — a `;` inside a string literal must not
	 * terminate the statement early (that silently dropped rows before).
	 *
	 * @return array{tables:array<string,list<array<string,?string>>>,dropped:array<string,int>}
	 */
	private function parseDump(string $raw): array
	{
		$out = [];
		$dropped = [];
		if (!preg_match_all('/INSERT INTO `(\w+)`\s*\(([^)]*)\)\s*VALUES\s*/s', $raw, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
			return ['tables' => $out, 'dropped' => $dropped];
		}
		foreach ($m as $stmt) {
			$table = $stmt[1][0];
			$cols = array_map(fn ($c) => trim($c, " `\t\n"), explode(',', $stmt[2][0]));
			$start = $stmt[0][1] + strlen($stmt[0][0]);
			$values = $this->scanValuesBody($raw, $start);
			foreach ($this->splitTuples($values) as $tuple) {
				if (count($tuple) === count($cols)) {
					$out[$table][] = array_combine($cols, $tuple);
				} else {
					// Column-count mismatch: row is unusable — counted, never silent.
					$dropped[$table] = ($dropped[$table] ?? 0) + 1;
				}
			}
		}
		return ['tables' => $out, 'dropped' => $dropped];
	}

	/**
	 * Return the VALUES body starting at $start up to (not including) the
	 * terminating unquoted semicolon — or end of input if unterminated.
	 */
	private function scanValuesBody(string $raw, int $start): string
	{
		$len = strlen($raw);
		$inStr = false;
		for ($i = $start; $i < $len; $i++) {
			$ch = $raw[$i];
			if ($inStr) {
				if ($ch === '\\') {
					$i++; // skip escaped char
				} elseif ($ch === "'") {
					if ($i + 1 < $len && $raw[$i + 1] === "'") {
						$i++; // doubled-quote escape stays inside the string
					} else {
						$inStr = false;
					}
				}
				continue;
			}
			if ($ch === "'") {
				$inStr = true;
			} elseif ($ch === ';') {
				return substr($raw, $start, $i - $start);
			}
		}
		return substr($raw, $start);
	}

	/**
	 * Resolve the owning NC user for a kurs row (§14.2): kurs.user_id →
	 * kjugo users.email → NC account with that email; falls back to the
	 * importing admin when no match exists.
	 *
	 * @return array{uid:string,fallback:bool}
	 */
	private function resolveOwner(string $importerUid, array $kurs, array $kjugoUsers): array
	{
		$email = $kjugoUsers[(int)($kurs['user_id'] ?? 0)] ?? '';
		if ($email !== '') {
			try {
				$matches = $this->userManager->getByEmail($email);
				if (($matches[0] ?? null) instanceof \OCP\IUser) {
					$candidate = (string)$matches[0]->getUID();
					if ($candidate !== '') {
						return ['uid' => $candidate, 'fallback' => false];
					}
				}
			} catch (\Throwable) {
				// user backend failure must not abort the import — fall back
			}
		}
		return ['uid' => $importerUid, 'fallback' => true];
	}

	/**
	 * §14.3: Kjugo dumps carry no file media in practice — but if any row has
	 * a non-empty media-ish column, flag it in the report instead of failing
	 * or silently losing it.
	 *
	 * @return array<string,int> table → flagged row count
	 */
	private function countMediaFlags(array $tables): array
	{
		$flags = [];
		foreach (['kurs', 'quiz', 'question', 'answer'] as $table) {
			foreach ($tables[$table] ?? [] as $row) {
				foreach ($row as $col => $val) {
					if ($val !== null && trim((string)$val) !== '' && preg_match('/media|image|img|file|attach/i', (string)$col)) {
						$flags[$table] = ($flags[$table] ?? 0) + 1;
						break; // one flag per row
					}
				}
			}
		}
		return $flags;
	}

	/**
	 * Split the VALUES body into per-row value lists. Char-walks so
	 * parentheses/commas/semicolons inside quoted strings never split.
	 * @return list<list<?string>>
	 */
	private function splitTuples(string $values): array
	{
		$rows = [];
		$len = strlen($values);
		$i = 0;
		while ($i < $len) {
			while ($i < $len && ($values[$i] === ',' || trim($values[$i]) === '')) {
				$i++;
			}
			if ($i >= $len || $values[$i] !== '(') {
				break;
			}
			$i++; // consume '('
			$row = [];
			$cur = '';
			$inStr = false;
			while ($i < $len) {
				$ch = $values[$i];
				if ($inStr) {
					if ($ch === '\\' && $i + 1 < $len) {
						$cur .= $ch . $values[$i + 1];
						$i += 2;
						continue;
					}
					if ($ch === "'") {
						if ($i + 1 < $len && $values[$i + 1] === "'") {
							$cur .= "''"; // doubled-quote escape
							$i += 2;
							continue;
						}
						$inStr = false;
						$i++;
						continue;
					}
					$cur .= $ch;
					$i++;
					continue;
				}
				if ($ch === "'") {
					$inStr = true;
					$i++;
					continue;
				}
				if ($ch === ',') {
					$row[] = $this->unquote($cur);
					$cur = '';
					$i++;
					continue;
				}
				if ($ch === ')') {
					$row[] = $this->unquote($cur);
					$rows[] = $row;
					$i++;
					break;
				}
				$cur .= $ch;
				$i++;
			}
		}
		return $rows;
	}

	private function unquote(string $v): ?string
	{
		$v = trim($v);
		if (strcasecmp($v, 'NULL') === 0) {
			return null;
		}
		// MySQL escape sequences: \\ \' \" \0 \b \n \r \t \Z (\%, \_ are
		// LIKE-escapes, literal elsewhere). strtr doesn't rescan, so the
		// double-backslash entry placed first consumes '\\\\' correctly.
		return strtr($v, [
			'\\\\' => '\\',
			"\\'" => "'", '\\"' => '"', "\\0" => "\0", '\\b' => "\b",
			'\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\Z' => "\x1A",
			"''" => "'",
		]);
	}

	// ── mapping ──────────────────────────────────────────────────

	/** @return array{type:string,stem:string,payload:array}|null */
	private function mapQuestion(array $row, array $answers): ?array
	{
		$stem = $this->htmlToText((string)($row['question'] ?? ''));
		$title = trim((string)($row['title'] ?? ''));
		if ($title !== '') {
			$stem = $title . ($stem !== '' ? "\n" . $stem : '');
		}
		if ($stem === '') {
			return null;
		}
		$options = [];
		$correctIdx = [];
		foreach ($answers as $i => $a) {
			$text = $this->htmlToText((string)$a['answer']);
			if ($text === '') {
				continue;
			}
			$options[] = ['id' => 'o' . count($options), 'text' => $text, 'correct' => (int)($a['true'] ?? 0) === 1];
			if ((int)($a['true'] ?? 0) === 1) {
				$correctIdx[] = count($options) - 1;
			}
		}
		$type = (string)($row['type'] ?? '');

		// True/False pair → dedicated type.
		if (count($options) === 2 && count($correctIdx) === 1) {
			$l = strtolower($options[0]['text']);
			$r = strtolower($options[1]['text']);
			if (($l === 'true' && $r === 'false') || ($l === 'wahr' && $r === 'falsch')) {
				return ['type' => 'truefalse', 'stem' => $stem,
					'payload' => ['correct' => $correctIdx[0] === 0]];
			}
		}

		$nCorrect = count($correctIdx);
		if ($type === 'flash-card' || $type === '' || !in_array($type, ['single-choice', 'multiple-choice'], true)) {
			// Unknown/flash types → free-text fallback (never dropped, counted).
			$accepted = array_values(array_map(fn ($i) => $options[$i]['text'], $correctIdx));
			if ($accepted === []) {
				$accepted = array_map(fn ($o) => $o['text'], $options);
			}
			if ($accepted === []) {
				return null;
			}
			return ['type' => 'freetext', 'stem' => $stem, 'fallback' => true,
				'payload' => ['accepted' => $accepted, 'match' => ['case' => false]]];
		}
		if ($nCorrect === 0 || $options === []) {
			return null;
		}
		return ['type' => $nCorrect === 1 ? 'single' : 'multi', 'stem' => $stem,
			'payload' => ['options' => $options]];
	}

	private function htmlToText(string $html): string
	{
		$s = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $html);
		$s = preg_replace('/<\/(p|div|li|tr|h[1-6]|ul|ol)\s*>/i', "\n", $s);
		$s = preg_replace('/<(script|style)[^>]*>.*?<\/\1>/si', '', $s);
		$s = strip_tags($s);
		$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$s = str_replace("\r\n", "\n", $s);
		$s = preg_replace('/[ \t\x{00A0}]+/u', ' ', $s);
		$s = preg_replace('/\n[ \t]+/', "\n", $s);
		$s = preg_replace('/\n{3,}/', "\n\n", $s);
		return trim($s);
	}

	private function isUniqueViolation(\Throwable $e): bool
	{
		$msg = $e->getMessage();
		return str_contains($msg, 'Duplicate entry') || str_contains($msg, 'UNIQUE constraint') || str_contains($msg, 'duplicate key');
	}
}
