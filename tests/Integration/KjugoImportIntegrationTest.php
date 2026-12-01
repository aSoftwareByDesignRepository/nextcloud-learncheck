<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\KjugoImportService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Real-DB coverage for the M15 Kjugo importer: end-to-end import, idempotent
 * re-run (source_ref dedupe), dry-run zero writes, advisory lock by source
 * hash. Uses a small synthetic fixture — never the private kjugo dump.
 */
final class KjugoImportIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private KjugoImportService $importer;
	/** @var list<string> */
	private array $files = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		if (!$this->db->tableExists('lrc_import')) {
			self::markTestSkipped('LearnCheck tables not present in this instance.');
		}
		if (!\OCP\Server::get(\OCP\IUserManager::class)->userExists(self::OWNER)) {
			self::markTestSkipped('admin user not present in this instance.');
		}
		$this->importer = \OCP\Server::get(KjugoImportService::class);
		$this->cleanupImportedRows();
	}

	protected function tearDown(): void
	{
		$this->cleanupImportedRows();
		foreach ($this->files as $f) {
			@unlink($f);
		}
		$this->files = [];
		parent::tearDown();
	}

	private function cleanupImportedRows(): void
	{
		foreach (['lrc_import' => "source = 'kjugo'", 'lrc_question' => "source_ref LIKE 'kjugo:%'",
			'lrc_module' => "source_ref LIKE 'kjugo:%'", 'lrc_pool' => "source_ref LIKE 'kjugo:%'",
			'lrc_course' => "source_ref LIKE 'kjugo:%'"] as $table => $where) {
			if ($this->db->tableExists($table)) {
				try {
					$this->db->executeStatement("DELETE FROM `*PREFIX*$table` WHERE $where");
				} catch (\Throwable) {
					// prefix expansion differs per version — fall back to QB below
					$qb = $this->db->getQueryBuilder();
					$qb->delete($table)->where($where)->executeStatement();
				}
			}
		}
	}

	private function fixtureSql(): string
	{
		return <<<'SQL'
INSERT INTO `kurs` (`id`, `title`, `lecturer`, `institute`, `description`, `advertisement`, `access`, `user_id`, `created_at`, `updated_at`) VALUES
(1,'Integration Kurs','Dr. X','Uni','Beschreibung','','public',7,'2020-01-01 00:00:00','2020-01-01 00:00:00');
INSERT INTO `quiz` (`id`, `title`, `description`, `modus`, `kurs_id`, `created_at`, `updated_at`) VALUES
(10,'Lernquiz','', 'learn',1,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(11,'Abschluss','', 'exam',1,'2020-01-01 00:00:00','2020-01-01 00:00:00');
INSERT INTO `question` (`id`, `type`, `title`, `question`, `quiz_id`, `created_at`, `updated_at`) VALUES
(100,'multiple-choice','','Hauptstadt?',10,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(101,'flash-card','','Begriff erklären',10,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(102,'multiple-choice','','Prüfungsfrage',11,'2020-01-01 00:00:00','2020-01-01 00:00:00');
INSERT INTO `answer` (`id`, `answer`, `true`, `question_id`, `created_at`, `updated_at`) VALUES
(1,'Paris',1,100,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(2,'London',0,100,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(3,'Antworttext',1,101,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(4,'wahr',1,102,'2020-01-01 00:00:00','2020-01-01 00:00:00'),
(5,'falsch',0,102,'2020-01-01 00:00:00','2020-01-01 00:00:00');
INSERT INTO `participation` (`id`, `user_id`, `quiz_id`) VALUES (1,7,10);
SQL;
	}

	private function writeFixture(): string
	{
		$f = tempnam(sys_get_temp_dir(), 'kjugoint') . '.sql';
		file_put_contents($f, $this->fixtureSql());
		$this->files[] = $f;
		return $f;
	}

	private function countWhere(string $table, string $col, string $like): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))
			->from($table)
			->where($qb->expr()->like($col, $qb->createNamedParameter($like)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	public function testEndToEndImportIsIdempotentAndDryRunWritesNothing(): void
	{
		$file = $this->writeFixture();

		// 1. dry-run: full pipeline, zero rows written
		$dry = $this->importer->import(self::OWNER, $file, ['dry_run' => true]);
		self::assertTrue($dry['dry_run']);
		self::assertSame(3, $dry['totals']['questions']);
		self::assertSame(0, $this->countWhere('lrc_course', 'source_ref', 'kjugo:%'), 'dry-run must not write courses');
		self::assertSame(0, $this->countWhere('lrc_question', 'source_ref', 'kjugo:%'), 'dry-run must not write questions');

		// 2. real import
		$report = $this->importer->import(self::OWNER, $file);
		self::assertSame(1, $report['totals']['courses']);
		self::assertSame(2, $report['totals']['pools']);
		self::assertSame(2, $report['totals']['modules']);
		self::assertSame(3, $report['totals']['questions']);
		self::assertSame(['participation' => 1], $report['not_migrated']);
		self::assertSame(1, $report['freetext_fallbacks']);

		// kurs mapping: access public → instance visibility, free path, no cert
		$qb = $this->db->getQueryBuilder();
		$row = $qb->select('visibility', 'path_mode', 'cert_track', 'owner_uid')
			->from('lrc_course')
			->where($qb->expr()->eq('source_ref', $qb->createNamedParameter('kjugo:kurs:1')))
			->executeQuery()->fetch();
		self::assertSame('instance', $row['visibility']);
		self::assertSame('free', $row['path_mode']);
		self::assertSame(0, (int)$row['cert_track']);
		self::assertSame(self::OWNER, $row['owner_uid'], 'no users table in fixture → importer attribution');

		// modus exam → exam module with default config; learn → quiz practice module
		$qb = $this->db->getQueryBuilder();
		$modules = $qb->select('kind', 'payload_json', 'source_ref')
			->from('lrc_module')
			->where($qb->expr()->like('source_ref', $qb->createNamedParameter('kjugo:%')))
			->executeQuery()->fetchAll();
		$byRef = array_column($modules, null, 'source_ref');
		self::assertSame('quiz', $byRef['kjugo:quiz:10:module']['kind']);
		self::assertSame('exam', $byRef['kjugo:quiz:11:module']['kind']);
		$examPayload = json_decode($byRef['kjugo:quiz:11:module']['payload_json'], true);
		self::assertSame(60, $examPayload['pass_percent']);
		self::assertSame(30, $examPayload['duration_minutes']);

		// type mapping on real rows
		$qb = $this->db->getQueryBuilder();
		$types = $qb->select('type', 'source_ref')
			->from('lrc_question')
			->where($qb->expr()->like('source_ref', $qb->createNamedParameter('kjugo:%')))
			->executeQuery()->fetchAll();
		$typeByRef = array_column($types, 'type', 'source_ref');
		self::assertSame('single', $typeByRef['kjugo:q:100']);
		self::assertSame('freetext', $typeByRef['kjugo:q:101']);
		self::assertSame('truefalse', $typeByRef['kjugo:q:102']);

		// 3. participation rows exist in the dump but no attempt/progress rows were created
		if ($this->db->tableExists('lrc_attempt')) {
			$qb = $this->db->getQueryBuilder();
			$qb->select($qb->func()->count('*'))->from('lrc_attempt');
			// no assertion on absolute count (other tests may use it) — instead
			// assert the importer created nothing tied to the kjugo pools:
			// pools are fresh, so any attempt referencing them would be proof of migration.
			$qb2 = $this->db->getQueryBuilder();
			$n = $qb2->select($qb2->func()->count('*'))
				->from('lrc_attempt', 'a')
				->join('a', 'lrc_pool', 'p', 'a.pool_id = p.id')
				->where($qb2->expr()->like('p.source_ref', $qb2->createNamedParameter('kjugo:%')))
				->executeQuery()->fetchOne();
			self::assertSame(0, (int)$n, 'participation/selanswer must not be migrated');
		}

		// 4. re-run without force → advisory lock 409
		try {
			$this->importer->import(self::OWNER, $file);
			self::fail('expected already_imported');
		} catch (DomainException $e) {
			self::assertSame('already_imported', $e->getErrorCode());
		}

		// 5. re-run with force → idempotent dedupe, no duplicated questions
		$before = $this->countWhere('lrc_question', 'source_ref', 'kjugo:%');
		$again = $this->importer->import(self::OWNER, $file, ['force' => true]);
		$after = $this->countWhere('lrc_question', 'source_ref', 'kjugo:%');
		self::assertSame($before, $after, 'forced re-run must dedupe via source_ref, never duplicate');
		self::assertSame(0, $again['totals']['questions']);
		self::assertGreaterThan(0, $again['totals']['deduplicated']);

		// 6. marker row carries the full report_json
		$qb = $this->db->getQueryBuilder();
		$marker = $qb->select('report_json')
			->from('lrc_import')
			->where($qb->expr()->eq('source_hash', $qb->createNamedParameter(hash('sha256', $this->fixtureSql()))))
			->executeQuery()->fetch();
		self::assertNotFalse($marker);
		$persisted = json_decode((string)$marker['report_json'], true);
		self::assertIsArray($persisted);
		self::assertArrayHasKey('totals', $persisted);
		self::assertArrayHasKey('not_migrated', $persisted);
		self::assertArrayHasKey('dropped_rows', $persisted);
	}
}
