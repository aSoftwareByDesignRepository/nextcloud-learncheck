<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\ImportMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\KjugoImportService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use Test\TestCase;

final class KjugoImportServiceTest extends TestCase
{
	private array $createdCourses = [];
	private array $createdPools = [];
	private array $createdModules = [];
	private array $createdQuestions = [];
	private array $txLog = [];

	private function fixture(): string
	{
		return <<<'SQL'
INSERT INTO `users` (`id`, `name`, `email`, `password`, `remember_token`, `created_at`, `updated_at`, `last_login`, `active`, `blocked`, `activation_token`, `role`) VALUES
(1,'Sonja','sonja@example.org','x',NULL,'2020-01-01 00:00:00','2020-01-01 00:00:00',NULL,1,0,NULL,'admin'),
(2,'Ghost','ghost@example.org','x',NULL,'2020-01-01 00:00:00','2020-01-01 00:00:00',NULL,1,0,NULL,'user');
INSERT INTO `kurs` (`id`, `title`, `lecturer`, `institute`, `description`, `advertisement`, `access`, `user_id`, `created_at`, `updated_at`) VALUES
(1,'Anatomy','Dr. A','Uni','Desc <b>bold</b>','','public',1,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(2,'Biochem','Dr. B','Uni','','','private',2,'2020-01-01 00:00:00','2020-01-01 00:00:00');
INSERT INTO `quiz` (`id`, `title`, `description`, `modus`, `kurs_id`, `created_at`, `updated_at`) VALUES
(10,'Quiz A','', 'learn',1,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(11,'Exam B','', 'exam',2,'2020-01-01 00:00:00','2020-01-01 00:00:00');
INSERT INTO `question` (`id`, `type`, `title`, `question`, `quiz_id`, `created_at`, `updated_at`) VALUES
(100,'multiple-choice','','Capital of France?',10,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(101,'multiple-choice','','Pick two; note: semicolons\ninside strings',10,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(102,'flash-card','','Define osmosis',10,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(103,'multiple-choice','','TF question',10,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(104,'multiple-choice','','No correct answer here',10,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(105,'multiple-choice','','Exam question',11,'2020-01-01 00:00:00','2020-01-01 00:00:00');
INSERT INTO `answer` (`id`, `answer`, `true`, `question_id`, `created_at`, `updated_at`) VALUES
(1,'Paris',1,100,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(2,'London',0,100,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(3,'A',1,101,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(4,'B',1,101,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(5,'C',0,101,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(6,'diffusion of water',1,102,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(7,'true',1,103,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(8,'false',0,103,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(9,'opt1',0,104,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(10,'opt2',0,104,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(11,'yes',1,105,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(12,'no',0,105,'2020-01-01 00:00:00','2020-01-01 00:00:00');
INSERT INTO `participation` (`id`, `user_id`, `quiz_id`) VALUES
(1,1,10),(2,1,11);
INSERT INTO `selanswer` (`id`, `answer_id`, `participation_id`) VALUES
(1,1,1),(2,3,1),(3,6,2);
SQL;
	}

	private function makeService(array $opts = []): KjugoImportService
	{
		$this->createdCourses = [];
		$this->createdPools = [];
		$this->createdModules = [];
		$this->createdQuestions = [];
		$this->txLog = [];

		$courseService = $this->createMock(CourseService::class);
		$courseService->method('create')->willReturnCallback(function ($uid, $data) {
			$this->createdCourses[] = ['uid' => $uid] + $data;
			$c = new Course();
			$c->setId(1000 + count($this->createdCourses));
			return $c;
		});
		$courseMapper = $this->createMock(CourseMapper::class);
		$courseMapper->method('findBySourceRef')->willReturn(null);

		$questionService = $this->createMock(QuestionService::class);
		$questionService->method('createPool')->willReturnCallback(function ($uid, $courseId, $data) {
			$this->createdPools[] = ['uid' => $uid] + $data;
			$p = new Pool();
			$p->setId(2000 + count($this->createdPools));
			return $p;
		});
		$questionService->method('createQuestion')->willReturnCallback(function ($uid, $poolId, $data) use ($opts) {
			if (($opts['failOnStem'] ?? null) !== null && str_contains((string)$data['stem'], (string)$opts['failOnStem'])) {
				throw new \RuntimeException('bad stem');
			}
			$this->createdQuestions[] = ['uid' => $uid, 'pool' => $poolId] + $data;
			$q = new \OCA\LearnCheck\Db\Question();
			$q->setId(3000 + count($this->createdQuestions));
			return $q;
		});
		$questionMapper = $this->createMock(QuestionMapper::class);
		$questionMapper->method('findBySourceRef')->willReturn(null);

		$moduleService = $this->createMock(ModuleService::class);
		$moduleService->method('create')->willReturnCallback(function ($uid, $courseId, $data) {
			$this->createdModules[] = ['uid' => $uid] + $data;
			$m = new Module();
			$m->setId(4000 + count($this->createdModules));
			return $m;
		});
		$moduleMapper = $this->createMock(ModuleMapper::class);
		$moduleMapper->method('findBySourceRef')->willReturn(null);
		$poolMapper = $this->createMock(PoolMapper::class);
		$poolMapper->method('findBySourceRef')->willReturn(null);

		$imports = $this->createMock(ImportMapper::class);
		$imports->method('findBySourceHash')->willReturn($opts['existingImport'] ?? null);
		$inserted = [];
		$imports->method('insert')->willReturnCallback(function ($marker) use (&$inserted) {
			$inserted[] = $marker;
			$this->txLog[] = 'marker_insert';
			return $marker;
		});

		$db = $this->createMock(IDBConnection::class);
		$db->method('beginTransaction')->willReturnCallback(function () {
			$this->txLog[] = 'begin';
		});
		$db->method('commit')->willReturnCallback(function () {
			$this->txLog[] = 'commit';
		});
		$db->method('rollBack')->willReturnCallback(function () {
			$this->txLog[] = 'rollback';
		});

		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('getByEmail')->willReturnCallback(function ($email) {
			if ($email === 'sonja@example.org') {
				$u = $this->createMock(IUser::class);
				$u->method('getUID')->willReturn('sonja');
				return [$u];
			}
			return [];
		});

		return new KjugoImportService(
			$courseService, $courseMapper, $questionService, $questionMapper,
			$moduleService, $poolMapper, $moduleMapper, $imports, $db, $userManager,
		);
	}

	private function dumpFile(string $sql): string
	{
		$f = tempnam(sys_get_temp_dir(), 'kjugo') . '.sql';
		file_put_contents($f, $sql);
		return $f;
	}

	public function testMappingTypesAndOwnership(): void
	{
		$file = $this->dumpFile($this->fixture());
		$report = $this->makeService()->import('admin', $file);
		unlink($file);

		// §14.2 type mapping: single, multi, freetext fallback, truefalse; no-correct skipped
		$types = array_column($this->createdQuestions, 'type');
		$this->assertSame(['single', 'multi', 'freetext', 'truefalse', 'single'], $types);
		$this->assertSame(5, $report['totals']['questions']);
		$this->assertSame(1, $report['totals']['skipped']);
		$this->assertSame(104, $report['skipped'][0]['question_id']);
		$this->assertSame(1, $report['freetext_fallbacks']);
		$this->assertSame(['participation' => 2, 'selanswer' => 3], $report['not_migrated']);

		// freetext accepted answers
		$ft = $this->createdQuestions[2];
		$this->assertSame(['diffusion of water'], $ft['payload']['accepted']);
		// multi correct flags
		$multi = $this->createdQuestions[1];
		$this->assertTrue($multi['payload']['options'][0]['correct']);
		$this->assertTrue($multi['payload']['options'][1]['correct']);
		$this->assertFalse($multi['payload']['options'][2]['correct']);
		// truefalse payload
		$this->assertTrue($this->createdQuestions[3]['payload']['correct']);

		// §14.2 ownership: kurs 1 → sonja (email match); kurs 2 → importer fallback
		$this->assertSame('sonja', $this->createdCourses[0]['uid']);
		$this->assertFalse($report['courses'][0]['owner_attributed_to_importer']);
		$this->assertSame('admin', $this->createdCourses[1]['uid']);
		$this->assertTrue($report['courses'][1]['owner_attributed_to_importer']);

		// §14.2 visibility + path_mode + cert_track
		$this->assertSame('instance', $this->createdCourses[0]['visibility']);
		$this->assertSame('private', $this->createdCourses[1]['visibility']);
		$this->assertSame('free', $this->createdCourses[0]['path_mode']);
		$this->assertSame(0, $this->createdCourses[0]['cert_track']);

		// §14.2 modus: learn → quiz module; exam → exam module with default config
		$this->assertSame('quiz', $this->createdModules[0]['kind']);
		$this->assertSame(0, $this->createdModules[0]['payload']['pass_percent']);
		$this->assertSame('exam', $this->createdModules[1]['kind']);
		$this->assertSame(60, $this->createdModules[1]['payload']['pass_percent']);
		$this->assertSame(30, $this->createdModules[1]['payload']['duration_minutes']);

		$this->assertSame(['begin', 'marker_insert', 'commit'], $this->txLog);
		$this->assertFalse($report['dry_run']);
	}

	public function testDryRunRunsIdenticalPipelineThenRollsBack(): void
	{
		$file = $this->dumpFile($this->fixture());
		$report = $this->makeService()->import('admin', $file, ['dry_run' => true]);
		unlink($file);

		// identical validation pipeline: same counts as the real run…
		$this->assertSame(5, $report['totals']['questions']);
		$this->assertSame(1, $report['totals']['skipped']);
		// …but zero writes survive: no marker insert, rollback instead of commit
		$this->assertSame(['begin', 'rollback'], $this->txLog);
		$this->assertTrue($report['dry_run']);
	}

	public function testAlreadyImportedRejectedWithoutForce(): void
	{
		$existing = new \OCA\LearnCheck\Db\Import();
		$file = $this->dumpFile($this->fixture());
		try {
			$this->makeService(['existingImport' => $existing])->import('admin', $file);
			$this->fail('expected already_imported');
		} catch (DomainException $e) {
			$this->assertSame('already_imported', $e->getErrorCode());
			$this->assertSame(409, $e->getCode());
		} finally {
			unlink($file);
		}
	}

	public function testNotAKjugoDumpRejected(): void
	{
		$file = $this->dumpFile("INSERT INTO `other` (`id`) VALUES (1);\n");
		try {
			$this->makeService()->import('admin', $file);
			$this->fail('expected not_a_kjugo_dump');
		} catch (DomainException $e) {
			$this->assertSame('not_a_kjugo_dump', $e->getErrorCode());
		} finally {
			unlink($file);
		}
	}

	public function testMalformedRowsAreCountedAsDropped(): void
	{
		$sql = "INSERT INTO `kurs` (`id`, `title`, `access`, `user_id`) VALUES\n"
			. "(1,'A','public',1),(2,'B','private',1),(99,'broken-too-few',1);\n"
			. "INSERT INTO `quiz` (`id`, `title`, `modus`, `kurs_id`) VALUES (10,'Q','learn',1);\n"
			. "INSERT INTO `question` (`id`, `type`, `title`, `question`, `quiz_id`) VALUES (100,'multiple-choice','','S?',10);\n"
			. "INSERT INTO `answer` (`id`, `answer`, `true`, `question_id`) VALUES (1,'x',1,100);\n";
		$file = $this->dumpFile($sql);
		$report = $this->makeService()->import('admin', $file);
		unlink($file);
		// row 99 has 3 values for 4 columns → dropped + counted; valid rows still import
		$this->assertSame(['kurs' => 1], $report['dropped_rows']);
		$this->assertSame(1, $report['totals']['dropped']);
		$this->assertSame(2, $report['totals']['courses']);
	}

	public function testSemicolonInsideStringDoesNotTruncateStatement(): void
	{
		$sql = "INSERT INTO `kurs` (`id`, `title`, `access`, `user_id`) VALUES (1,'A','private',1);\n"
			. "INSERT INTO `quiz` (`id`, `title`, `modus`, `kurs_id`) VALUES (10,'Q','learn',1);\n"
			. "INSERT INTO `question` (`id`, `type`, `title`, `question`, `quiz_id`) VALUES\n"
			. "(100,'multiple-choice','','First part;\nsecond part after semicolon',10),\n"
			. "(101,'multiple-choice','','Another',10);\n"
			. "INSERT INTO `answer` (`id`, `answer`, `true`, `question_id`) VALUES (1,'x',1,100),(2,'y',1,101);\n";
		$file = $this->dumpFile($sql);
		$report = $this->makeService()->import('admin', $file);
		unlink($file);
		// both questions must survive — the regex parser used to cut at the first ';'
		$this->assertSame(2, $report['totals']['questions']);
		$this->assertSame([], $report['dropped_rows']);
		$this->assertStringContainsString('second part after semicolon', $this->createdQuestions[0]['stem']);
	}

	public function testValidationFailureOfOneQuestionSkipsOnlyThatRow(): void
	{
		$file = $this->dumpFile($this->fixture());
		$report = $this->makeService(['failOnStem' => 'Capital'])->import('admin', $file);
		unlink($file);
		$this->assertSame(4, $report['totals']['questions']);
		$this->assertSame(2, $report['totals']['skipped']);
		$reasons = array_column($report['skipped'], 'reason');
		$this->assertTrue((bool)array_filter($reasons, fn ($r) => str_starts_with($r, 'validation: ')));
	}

	public function testMediaColumnsFlaggedNotFailed(): void
	{
		$sql = "INSERT INTO `kurs` (`id`, `title`, `access`, `user_id`) VALUES (1,'A','private',1);\n"
			. "INSERT INTO `quiz` (`id`, `title`, `modus`, `kurs_id`) VALUES (10,'Q','learn',1);\n"
			. "INSERT INTO `question` (`id`, `type`, `title`, `question`, `quiz_id`, `image`) VALUES (100,'multiple-choice','','S?',10,'pic.png');\n"
			. "INSERT INTO `answer` (`id`, `answer`, `true`, `question_id`) VALUES (1,'x',1,100);\n";
		$file = $this->dumpFile($sql);
		$report = $this->makeService()->import('admin', $file);
		unlink($file);
		$this->assertSame(['question' => 1], $report['media_flags']);
		$this->assertSame(1, $report['totals']['questions']);
	}
}
