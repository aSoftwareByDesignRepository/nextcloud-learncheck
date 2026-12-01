<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Command;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\KjugoImportService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ learncheck:import-kjugo <file.sql> <owner> — M15: import a Kjugo
 * 1.x dump (kurs→quiz→question→answer) into LearnCheck courses.
 * occ-only, admin-run, English-only output (L10N-10).
 */
class ImportKjugoCommand extends Command
{
	public function __construct(
		private readonly KjugoImportService $importer,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->setName('learncheck:import-kjugo')
			->setDescription('Import a Kjugo SQL dump as LearnCheck courses')
			->addArgument('file', InputArgument::REQUIRED, 'Path to the Kjugo .sql dump (container-visible)')
			->addArgument('owner', InputArgument::OPTIONAL, 'Owning user id fallback (deprecated positional — use --owner)')
			->addOption('owner', null, InputOption::VALUE_REQUIRED, 'Importing admin user id; courses whose kjugo author has no matching NC account are attributed to this user')
			->addOption('title', null, InputOption::VALUE_REQUIRED, 'Course title (single-kurs dumps only)', '')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Run the identical pipeline, roll back — report only')
			->addOption('force', null, InputOption::VALUE_NONE, 'Re-import despite a prior import marker for this file');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$file = (string)$input->getArgument('file');
		if (!is_file($file)) {
			$output->writeln("<error>File not found: {$file}</error>");
			return 1;
		}
		$owner = trim((string)($input->getOption('owner') ?? ''));
		if ($owner === '') {
			$owner = trim((string)($input->getArgument('owner') ?? ''));
		}
		if ($owner === '') {
			$output->writeln('<error>Missing owner: pass --owner=<uid> (the importing admin; unmatched kjugo authors are attributed to this user)</error>');
			return 1;
		}
		try {
			$report = $this->importer->import($owner, $file, [
				'dry_run' => $input->getOption('dry-run'),
				'force' => $input->getOption('force'),
				'title' => (string)$input->getOption('title'),
			]);
		} catch (DomainException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		} catch (\Throwable $e) {
			$output->writeln('<error>Import failed: ' . $e->getMessage() . '</error>');
			return 1;
		}

		$t = $report['totals'];
		$mode = $report['dry_run'] ? ' [DRY RUN — nothing written]' : '';
		if ($report['already_imported'] && $report['dry_run']) {
			$output->writeln("<comment>This dump was already imported before.{$mode}</comment>");
			return 0;
		}
		$output->writeln("<info>Courses: {$t['courses']}  Pools: {$t['pools']}  Modules: {$t['modules']}  Questions: {$t['questions']}  Deduplicated: {$t['deduplicated']}  Skipped: " . count($report['skipped']) . "{$mode}</info>");
		foreach ($report['courses'] as $c) {
			$ownerNote = ($c['owner_attributed_to_importer'] ?? false) ? " — owner {$c['owner_uid']} (no NC account for the kjugo author, attributed to importer)" : " — owner {$c['owner_uid']}";
			$output->writeln("  #{$c['course_id']} {$c['title']} (kurs {$c['kurs_id']}){$ownerNote}");
			foreach ($c['quizzes'] as $z) {
				$output->writeln("    - {$z['title']}: {$z['questions']} questions");
			}
		}
		if ($report['type_counts'] !== []) {
			$dist = [];
			foreach ($report['type_counts'] as $type => $n) {
				$dist[] = "{$type}={$n}";
			}
			$output->writeln('Types: ' . implode(', ', $dist));
		}
		if (($report['freetext_fallbacks'] ?? 0) > 0) {
			$output->writeln("<comment>Freetext fallbacks (unknown/flash-card types, kept not dropped): {$report['freetext_fallbacks']}</comment>");
		}
		foreach (($report['not_migrated'] ?? []) as $table => $n) {
			$output->writeln("  not migrated by design: {$table} ({$n} rows)");
		}
		foreach (($report['media_flags'] ?? []) as $table => $n) {
			$output->writeln("<comment>  media columns flagged in {$table} ({$n} rows) — Kjugo media is not imported, review manually</comment>");
		}
		foreach (($report['dropped_rows'] ?? []) as $table => $n) {
			$output->writeln("<comment>  dropped malformed rows in {$table}: {$n}</comment>");
		}
		foreach (array_slice($report['skipped'], 0, 20) as $s) {
			$output->writeln("<comment>  skipped q#{$s['question_id']}: {$s['reason']}</comment>");
		}
		if (count($report['skipped']) > 20) {
			$output->writeln('<comment>  … and ' . (count($report['skipped']) - 20) . ' more skipped rows (see lrc_import.report_json)</comment>');
		}
		return 0;
	}
}
