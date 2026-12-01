<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Command;

use OCA\LearnCheck\Command\ImportKjugoCommand;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\KjugoImportService;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Test\TestCase;

final class ImportKjugoCommandTest extends TestCase
{
	private function report(array $overrides = []): array
	{
		return array_merge([
			'source' => 'kjugo', 'source_hash' => 'abc', 'dry_run' => false,
			'already_imported' => false,
			'courses' => [['kurs_id' => 1, 'title' => 'Anatomy', 'course_id' => 5, 'owner_uid' => 'admin', 'owner_attributed_to_importer' => true, 'quizzes' => [['quiz_id' => 10, 'title' => 'Quiz A', 'module_id' => 9, 'questions' => 3]]]],
			'skipped' => [['question_id' => 7, 'reason' => 'no_valid_options']],
			'type_counts' => ['single' => 2, 'freetext' => 1],
			'freetext_fallbacks' => 1,
			'not_migrated' => ['participation' => 4, 'selanswer' => 9],
			'media_flags' => [],
			'dropped_rows' => [],
			'totals' => ['courses' => 1, 'pools' => 1, 'modules' => 1, 'questions' => 3, 'deduplicated' => 0, 'skipped' => 1, 'dropped' => 0],
		], $overrides);
	}

	private function file(): string
	{
		$f = tempnam(sys_get_temp_dir(), 'kjugocmd') . '.sql';
		file_put_contents($f, "INSERT INTO `kurs` (`id`) VALUES (1);\n");
		return $f;
	}

	public function testEnglishOnlyOutputAndCounts(): void
	{
		$importer = $this->createMock(KjugoImportService::class);
		$importer->expects($this->once())->method('import')
			->with('admin', $this->anything(), $this->arrayHasKey('dry_run'))
			->willReturn($this->report());
		$cmd = new ImportKjugoCommand($importer);
		$file = $this->file();
		$out = new BufferedOutput();
		$code = $cmd->run(new ArrayInput(['file' => $file, '--owner' => 'admin']), $out);
		unlink($file);
		$text = $out->fetch();
		$this->assertSame(0, $code);
		$this->assertStringContainsString('Courses: 1', $text);
		$this->assertStringContainsString('Questions: 3', $text);
		$this->assertStringContainsString('Skipped: 1', $text);
		$this->assertStringContainsString('Types: single=2, freetext=1', $text);
		$this->assertStringContainsString('not migrated by design: participation (4 rows)', $text);
		$this->assertStringContainsString('attributed to importer', $text);
		// occ output is English-only: no German UI strings leak
		$this->assertDoesNotMatchRegularExpression('/Kurse|Fragen|übersprungen|Importiert|nicht migriert/i', $text);
	}

	public function testMissingOwnerFailsWithExit1(): void
	{
		$importer = $this->createMock(KjugoImportService::class);
		$importer->expects($this->never())->method('import');
		$cmd = new ImportKjugoCommand($importer);
		$file = $this->file();
		$out = new BufferedOutput();
		$code = $cmd->run(new ArrayInput(['file' => $file]), $out);
		unlink($file);
		$this->assertSame(1, $code);
		$this->assertStringContainsString('--owner', $out->fetch());
	}

	public function testPositionalOwnerStillAcceptedForBc(): void
	{
		$importer = $this->createMock(KjugoImportService::class);
		$importer->expects($this->once())->method('import')
			->with('legacyadmin', $this->anything(), $this->anything())
			->willReturn($this->report());
		$cmd = new ImportKjugoCommand($importer);
		$file = $this->file();
		$out = new BufferedOutput();
		$code = $cmd->run(new ArrayInput(['file' => $file, 'owner' => 'legacyadmin']), $out);
		unlink($file);
		$this->assertSame(0, $code);
	}

	public function testMissingFileFails(): void
	{
		$cmd = new ImportKjugoCommand($this->createMock(KjugoImportService::class));
		$out = new BufferedOutput();
		$code = $cmd->run(new ArrayInput(['file' => '/nonexistent/x.sql', '--owner' => 'admin']), $out);
		$this->assertSame(1, $code);
		$this->assertStringContainsString('File not found', $out->fetch());
	}

	public function testDomainExceptionExit1(): void
	{
		$importer = $this->createMock(KjugoImportService::class);
		$importer->method('import')->willThrowException(new DomainException('already_imported', 'This dump was already imported', 409));
		$cmd = new ImportKjugoCommand($importer);
		$file = $this->file();
		$out = new BufferedOutput();
		$code = $cmd->run(new ArrayInput(['file' => $file, '--owner' => 'admin']), $out);
		unlink($file);
		$this->assertSame(1, $code);
		$this->assertStringContainsString('already imported', $out->fetch());
	}

	public function testDryRunModeIsMarkedInOutput(): void
	{
		$importer = $this->createMock(KjugoImportService::class);
		$importer->method('import')->willReturn($this->report(['dry_run' => true]));
		$cmd = new ImportKjugoCommand($importer);
		$file = $this->file();
		$out = new BufferedOutput();
		$code = $cmd->run(new ArrayInput(['file' => $file, '--owner' => 'admin', '--dry-run' => true]), $out);
		unlink($file);
		$this->assertSame(0, $code);
		$this->assertStringContainsString('DRY RUN — nothing written', $out->fetch());
	}
}
