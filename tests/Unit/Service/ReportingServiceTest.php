<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AssignmentAuthorizationService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\OdsBuilder;
use OCA\LearnCheck\Service\ReportingService;
use OCA\LearnCheck\Service\UserClock;
use OCP\DB\IResult;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IURLGenerator;
use PDO;
use Test\TestCase;
use Traversable;

final class ReportingArrayResult implements IResult
{
	private int $pos = 0;

	public function __construct(private readonly array $rows)
	{
	}

	public function closeCursor(): bool
	{
		return true;
	}

	public function fetch(int $fetchMode = PDO::FETCH_ASSOC)
	{
		return $this->rows[$this->pos++] ?? false;
	}

	public function fetchAssociative(): array|false
	{
		return $this->fetch();
	}

	public function fetchNumeric(): array|false
	{
		$row = $this->fetch();
		return $row === false ? false : array_values($row);
	}

	public function fetchOne()
	{
		$row = $this->fetch();
		return $row === false ? false : reset($row);
	}

	public function fetchAll(int $fetchMode = PDO::FETCH_ASSOC): array
	{
		return $this->rows;
	}

	public function fetchAllAssociative(): array
	{
		return $this->rows;
	}

	public function fetchAllNumeric(): array
	{
		return array_map('array_values', $this->rows);
	}

	public function fetchFirstColumn(): array
	{
		return array_map(static fn (array $r) => reset($r), $this->rows);
	}

	public function fetchColumn()
	{
		return $this->fetchOne();
	}

	public function rowCount(): int
	{
		return count($this->rows);
	}

	public function iterateNumeric(): Traversable
	{
		yield from $this->fetchAllNumeric();
	}

	public function iterateAssociative(): Traversable
	{
		yield from $this->rows;
	}
}

final class ReportingServiceTest extends TestCase
{
	private CourseService $courses;
	private AccessControlService $access;
	private AssignmentAuthorizationService $assignmentAuth;
	private IDBConnection $db;
	private array $sqlRows = [];
	private array $sqlLog = [];

	protected function setUp(): void
	{
		$this->courses = $this->createMock(CourseService::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->assignmentAuth = $this->createMock(AssignmentAuthorizationService::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->sqlRows = [];
		$this->db->method('executeQuery')->willReturnCallback(function (string $sql) {
			$this->sqlLog[] = $sql;
			foreach ($this->sqlRows as [$needle, $rows]) {
				if (str_contains($sql, $needle)) {
					return new ReportingArrayResult($rows);
				}
			}
			return new ReportingArrayResult([]);
		});
	}

	private function service(?UserClock $clock = null): ReportingService
	{
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(static fn (string $key, mixed $default = null) => $key === 'dbtableprefix' ? 'oc_' : $default);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params) => 'https://cloud.example/verify/' . ($params['certId'] ?? '')
		);
		return new ReportingService(
			$this->db,
			$config,
			$this->courses,
			$this->access,
			$this->assignmentAuth,
			new OdsBuilder(),
			$urls,
			$clock ?? new UserClock($config),
		);
	}

	private function course(): Course
	{
		$c = new Course();
		$c->setId(3);
		$c->setTitle('Safety');
		return $c;
	}

	private function assignment(): Assignment
	{
		$a = new Assignment();
		$a->setId(7);
		$a->setCourseId(3);
		$a->setCreatorUid('manager');
		$a->setTitle('Mandatory safety');
		$a->setMandatory(1);
		return $a;
	}

	/** @param list<array{0:string,1:list<array<string,mixed>>}> $rows */
	private function withSqlRows(array $rows): void
	{
		$this->sqlRows = $rows;
	}

	public function testPoolHealthAppliesPrivacyFloorAndShowsAnonymousSeparately(): void
	{
		$this->courses->expects($this->once())->method('requireEditable')->with('author', 3);
		$this->withSqlRows([
			['FROM oc_lrc_pool', [['id' => 5, 'course_id' => 3, 'title' => 'Pool']]],
			['SELECT id, type, stem, payload, active FROM oc_lrc_question', [['id' => 11, 'type' => 'single', 'stem' => 'Question?', 'payload' => '{}', 'active' => 1]]],
			['FROM oc_lrc_anonresp WHERE question_id IN', [['question_id' => 11, 'anon_n' => 12, 'anon_correct_n' => 6]]],
			['FROM oc_lrc_qflag', [['question_id' => 11, 'flag_n' => 2, 'flag_users' => 2]]],
			['SELECT question_id, COUNT(*) AS n', [['question_id' => 11, 'n' => 9, 'correct_n' => 3, 'review_n' => 2]]],
			['SELECT question_id, payload FROM oc_lrc_response', [
				['question_id' => 11, 'payload' => '{"option_id":"a"}'],
			]],
		]);

		$r = $this->service()->poolHealth('author', 5);
		$q = $r['questions'][0];
		$this->assertSame(9, $q['n']);
		$this->assertFalse($q['sufficient_data']);
		$this->assertNull($q['pct_correct'], 'identified-cohort percentage must stay hidden below n=10');
		$this->assertNull($q['option_picks'], 'option distribution must stay hidden below n=10');
		$this->assertSame(12, $q['anon_n']);
		$this->assertSame(50.0, $q['anon_pct_correct']);
		$this->assertContains('review_backlog', $q['health_flags']);
		$this->assertSame(10, $r['privacy_floor']);
	}

	public function testPoolHealthSurfacesConfidentWrongAsPrivacyFlooredMisconceptionSignal(): void
	{
		$this->courses->method('requireEditable');
		$this->withSqlRows([
			['FROM oc_lrc_pool', [['id' => 5, 'course_id' => 3, 'title' => 'Pool']]],
			['SELECT id, type, stem, payload, active FROM oc_lrc_question', [
				['id' => 11, 'type' => 'single', 'stem' => 'Confident trap?', 'payload' => '{}', 'active' => 1],
				['id' => 12, 'type' => 'single', 'stem' => 'Small cohort?', 'payload' => '{}', 'active' => 1],
			]],
			['SELECT question_id, COUNT(*) AS n', [
				['question_id' => 11, 'n' => 10, 'correct_n' => 5, 'review_n' => 0, 'confident_wrong_n' => 4],
				['question_id' => 12, 'n' => 9, 'correct_n' => 4, 'review_n' => 0, 'confident_wrong_n' => 3],
			]],
		]);

		$r = $this->service()->poolHealth('author', 5);
		$rows = array_column($r['questions'], null, 'question_id');

		$this->assertSame(4, $rows[11]['confident_wrong']);
		$this->assertContains('misconception', $rows[11]['health_flags']);
		$this->assertNull($rows[12]['confident_wrong'], 'the more specific confidence aggregate stays hidden below n=10');
		$this->assertNotContains('misconception', $rows[12]['health_flags']);
	}

	public function testCourseCohortSuppressesEverythingBelowPrivacyFloor(): void
	{
		$this->courses->method('requireVisible')->willReturn($this->course());
		$this->access->expects($this->once())->method('assertAuthor')->with('author');
		$users = [];
		for ($i = 1; $i <= 9; $i++) {
			$users[] = ['user_id' => 'learner' . $i];
		}
		$this->withSqlRows([
			['SELECT DISTINCT o.user_id', $users],
		]);

		$r = $this->service()->cohort('author', 3);
		$this->assertTrue($r['suppressed']);
		$this->assertSame(9, $r['learner_count']);
		$this->assertArrayNotHasKey('learners', $r);
		$this->assertStringNotContainsString('learner1', json_encode($r));
	}

	public function testCourseCohortScoreBandsReadAttemptProjection(): void
	{
		$this->courses->method('requireVisible')->willReturn($this->course());
		$this->access->expects($this->once())->method('assertAuthor')->with('author');
		$users = [];
		for ($i = 1; $i <= 10; $i++) {
			$users[] = ['user_id' => 'learner' . $i];
		}
		$this->withSqlRows([
			['SELECT DISTINCT o.user_id', $users],
			['GROUP BY o.status', [['status' => 'open', 'n' => 10]]],
			['FROM oc_lrc_module WHERE course_id', [['n' => 2]]],
			['COUNT(DISTINCT CASE WHEN mp.status', [
				['user_id' => 'learner1', 'done' => 2],
				['user_id' => 'learner2', 'done' => 0],
			]],
			['best_score', [
				['user_id' => 'learner1', 'best_score' => 90.0],
				['user_id' => 'learner2', 'best_score' => 70.0],
				['user_id' => 'learner3', 'best_score' => null],
				['user_id' => 'learner4', 'best_score' => null],
				['user_id' => 'learner5', 'best_score' => null],
				['user_id' => 'learner6', 'best_score' => null],
				['user_id' => 'learner7', 'best_score' => null],
				['user_id' => 'learner8', 'best_score' => null],
				['user_id' => 'learner9', 'best_score' => null],
				['user_id' => 'learner10', 'best_score' => null],
			]],
		]);

		$r = $this->service()->cohort('author', 3);

		$this->assertFalse($r['suppressed']);
		$this->assertSame(1, $r['score_bands']['85-100']);
		$this->assertSame(1, $r['score_bands']['60-84']);
		$this->assertSame(8, $r['score_bands']['no_score']);

		$scoreSql = '';
		foreach ($this->sqlLog as $sql) {
			if (str_contains($sql, 'best_score')) {
				$scoreSql = $sql;
			}
		}
		$this->assertNotSame('', $scoreSql);
		$this->assertStringContainsString('lrc_attempt_proj ap', $scoreSql);
		$this->assertStringContainsString("ap.state = 'submitted'", $scoreSql, 'abandoned/in-progress attempts must not count as scored');
		$this->assertStringNotContainsString('at.state', $scoreSql, 'lrc_attempt fact rows carry no state column');
		$this->assertStringNotContainsString('at.score', $scoreSql, 'lrc_attempt fact rows carry no score column');
	}

	public function testAssignmentReportIsNamedOnlyBehindAssignmentAuthorization(): void
	{
		$this->assignmentAuth->expects($this->once())->method('requireManageable')
			->with('manager', 7)->willReturn($this->assignment());
		$this->withSqlRows([
			['FROM oc_lrc_obligation o', [[
				'obligation_id' => 1, 'user_id' => 'alice', 'status' => 'completed',
				'window_start' => '2026-01-01 00:00:00', 'window_due' => '2026-02-01 00:00:00',
				'completed_at' => '2026-01-20 10:00:00', 'cycle' => 1,
				'completion_id' => 8, 'score' => 91.0, 'cert_id' => 'LRC-0123456789ABCDEF',
				'issued_at' => '2026-01-20 10:00:00', 'valid_until' => null,
			]]],
			['FROM oc_lrc_response r', [[
				'question_id' => 11, 'stem' => 'Small cohort question', 'n' => 9, 'correct_n' => 1,
			]]],
		]);

		$r = $this->service()->assignmentReport('manager', 7);
		$this->assertSame('alice', $r['rows'][0]['user_id'], 'assignment scope may expose names');
		$this->assertSame(91.0, (float)$r['rows'][0]['score']);
		$this->assertSame([], $r['most_missed'], 'most-missed aggregate must enforce n>=10 even inside assignments');
		$this->assertSame(1, $r['score_bands']['85-100']);
	}

	public function testComplianceDashboardFiltersAssignmentsThroughCanManage(): void
	{
		$this->access->expects($this->once())->method('assertManager')->with('manager');
		$this->assignmentAuth->method('canManage')->willReturnCallback(
			static fn (string $uid, Assignment $a): bool => (int)$a->getId() === 7
		);
		$this->withSqlRows([
			['FROM oc_lrc_assignment a LEFT JOIN', [
				['id' => 7, 'course_id' => 3, 'creator_uid' => 'manager', 'assignment_title' => 'Mine', 'due_at' => null, 'active' => 1, 'course_title' => 'Safety'],
				['id' => 8, 'course_id' => 4, 'creator_uid' => 'other', 'assignment_title' => 'Not mine', 'due_at' => null, 'active' => 1, 'course_title' => 'Other'],
			]],
			['SELECT status, COUNT(*) AS n', [['status' => 'overdue', 'n' => 2]]],
			['SELECT ae.target_id AS team', [['team' => 'team-blue', 'overdue' => 2]]],
			['SELECT CAST(window_due AS DATE)', [['day' => '2026-02-01', 'n' => 2]]],
		]);

		$r = $this->service()->complianceDashboard('manager');
		$this->assertCount(1, $r['assignments']);
		$this->assertSame(7, $r['assignments'][0]['assignment_id']);
		$this->assertSame(2, $r['assignments'][0]['rag']['red']);
		$this->assertStringNotContainsString('Not mine', json_encode($r));
	}

	public function testComplianceSnapshotRequiresManageableAssignment(): void
	{
		$this->access->method('isManager')->willReturn(true);
		$this->access->expects($this->once())->method('assertManager')->with('manager');
		$this->assignmentAuth->expects($this->once())->method('requireManageable')
			->with('manager', 7)->willReturn($this->assignment());
		$this->withSqlRows([
			['FROM oc_lrc_obligation WHERE assignment_id', [[
				'user_id' => 'alice', 'status' => 'completed', 'window_start' => '2026-01-01 00:00:00',
				'window_due' => '2026-03-01 00:00:00', 'completed_at' => '2026-02-01 12:00:00',
				'created_at' => '2026-01-01 00:00:00',
			]]],
		]);
		$r = $this->service()->complianceSnapshot('manager', 7, '2026-02-15');
		$this->assertSame('done', $r['rows'][0]['status_as_of']);
		$this->assertSame('assignment:7@2026-02-15', $r['scope']);
	}

	public function testTranscriptReadsExamStateFromProjectionTable(): void
	{
		$this->service()->transcript('alice');
		$examSql = '';
		foreach ($this->sqlLog as $sql) {
			if (str_contains($sql, 'best_score')) {
				$examSql = $sql;
			}
		}
		$this->assertNotSame('', $examSql);
		$this->assertStringContainsString('lrc_attempt_proj ap', $examSql);
		$this->assertStringContainsString('ap.state', $examSql);
		$this->assertStringNotContainsString('a.score', $examSql, 'attempt fact rows no longer carry mutable score state');
		$this->assertStringNotContainsString(
			'SELECT id, quiz_kind, pool_id, module_id, state, score, passed, started_at, submitted_at FROM oc_lrc_attempt',
			implode("\n", $this->sqlLog),
			'per-user transcript attempts must join the mutable projection'
		);
	}

	public function testTranscriptIncludesCalibrationCurveAndThresholdGatedTagInsight(): void
	{
		$rows = [];
		for ($i = 0; $i < 28; $i++) {
			$rows[] = ['tags' => '[]', 'confidence' => 1, 'effective_correct' => 1];
		}
		$rows[] = ['tags' => '["safety","fire"]', 'confidence' => 2, 'effective_correct' => 0];
		$rows[] = ['tags' => '["fire"]', 'confidence' => 2, 'effective_correct' => 0];
		$this->withSqlRows([
			['SELECT q.tags, r.confidence,', $rows],
		]);

		$transcript = $this->service()->transcript('alice');
		$calibration = $transcript['calibration'];
		$this->assertSame(30, $calibration['confidence_answers']);
		$this->assertTrue($calibration['sufficient_data']);
		$this->assertSame('fire', $calibration['overconfident_tags'][0]['tag']);
		$this->assertSame(2, $calibration['overconfident_tags'][0]['confident_wrong']);
		$calibrationSql = '';
		foreach ($this->sqlLog as $sql) {
			if (str_contains($sql, 'SELECT q.tags, r.confidence,')) {
				$calibrationSql = $sql;
			}
		}
		$this->assertStringContainsString('LEFT JOIN oc_lrc_review rev', $calibrationSql);
		$this->assertStringContainsString("WHEN rev.verdict = 'accepted' THEN 1", $calibrationSql);
		$this->assertStringContainsString('WHERE r.user_id = ?', $calibrationSql);
	}


	public function testTranscriptStreakUsesUserLocalLedgerDays(): void
	{
		$clock = $this->createMock(UserClock::class);
		$clock->expects($this->once())->method('dayFor')->with('alice')->willReturn('2026-03-10');
		$this->withSqlRows([
			['SELECT DISTINCT day FROM oc_lrc_ledger', [['day' => '2026-03-10'], ['day' => '2026-03-09'], ['day' => '2026-03-08']]],
		]);

		$transcript = $this->service($clock)->transcript('alice');
		$this->assertSame(3, $transcript['streak_days']);
	}

	public function testCsvLinesAreFormulaSafeAndHandleLargeRowCountsIncrementally(): void
	{
		$rows = [];
		for ($i = 1; $i <= 600; $i++) {
			$rows[] = ['name' => '=HYPERLINK("https://evil","x")', 'n' => $i];
		}
		$lines = iterator_to_array(ReportingService::iterCsvLines(['name', 'n'], $rows, ['scope' => 'test']), false);
		$dataLines = array_slice($lines, -600);
		$this->assertCount(600, $dataLines);
		$this->assertStringContainsString('export_meta', implode("\n", array_slice($lines, 0, 4)));
		$this->assertStringStartsWith("\"'=HYPERLINK", $dataLines[0], 'formula prefix must be neutralized inside the quoted cell');
		$this->assertStringContainsString(',"600"', $dataLines[599]);
	}

	public function testGdprExportIncludesAppendOnlySchedulerTransitions(): void
	{
		$this->withSqlRows([
			['FROM oc_lrc_cardtrans WHERE user_id', [['id' => 9, 'user_id' => 'alice', 'engine' => 'fsrs', 'correct' => 0]]],
		]);
		$export = $this->service()->gdprExport('alice');
		$this->assertSame([['id' => 9, 'user_id' => 'alice', 'engine' => 'fsrs', 'correct' => 0]], $export['card_transitions']);
	}

	public function testGdprZipContainsCanonicalJsonAndCsvSections(): void
	{
		$this->withSqlRows([
			['FROM oc_lrc_attempt WHERE user_id', [['id' => 1, 'user_id' => 'alice', 'state' => 'submitted']]],
			['FROM oc_lrc_response WHERE user_id', [['id' => 2, 'attempt_id' => 1, 'user_id' => 'alice', 'payload' => '=cmd']]],
			['FROM oc_lrc_attsnap', [['id' => 3, 'attempt_id' => 1]]],
		]);
		$export = $this->service()->gdprExportZip('alice');
		$this->assertStringStartsWith('PK', $export['zip']);
		$tmp = tempnam(sys_get_temp_dir(), 'lrc-gdpr-test-');
		file_put_contents($tmp, $export['zip']);
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($tmp));
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = $zip->getNameIndex($i);
		}
		$this->assertContains('personal-data.json', $names);
		$this->assertContains('csv/responses.csv', $names);
		$csv = $zip->getFromName('csv/responses.csv');
		$this->assertStringContainsString('\'=cmd', $csv);
		$json = json_decode($zip->getFromName('personal-data.json'), true);
		$this->assertSame('alice', $json['user_id']);
		$this->assertSame('self:alice', $json['scope']);
		$zip->close();
		unlink($tmp);
	}
}
