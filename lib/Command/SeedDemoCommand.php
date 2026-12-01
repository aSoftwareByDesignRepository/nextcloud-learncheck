<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Command;

use OCA\LearnCheck\Service\DemoSeedService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ learncheck:seed-demo <owner> — seed the US-111 demo course once
 * (honors seed_demo toggle + seeded_once flag + lrc:demo anchor).
 */
class SeedDemoCommand extends Command
{
	public function __construct(
		private readonly DemoSeedService $seed,
	) {
		parent::__construct();
	}

	protected function configure(): void
	{
		$this->setName('learncheck:seed-demo')
			->setDescription('Seed the Explore LearnCheck demo course (once-only)')
			->addArgument('owner', InputArgument::REQUIRED, 'Owning user id (author/admin)');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$course = $this->seed->seed((string)$input->getArgument('owner'));
		if ($course === null) {
			$output->writeln('<comment>Demo course already seeded or seeding disabled — nothing to do.</comment>');
			return 0;
		}
		$output->writeln("<info>Demo course #{$course->getId()} created: {$course->getTitle()}</info>");
		return 0;
	}
}
