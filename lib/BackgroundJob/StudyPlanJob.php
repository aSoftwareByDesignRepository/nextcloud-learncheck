<?php

declare(strict_types=1);

namespace OCA\LearnCheck\BackgroundJob;

use OCA\LearnCheck\Service\StudyPlannerService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/** Nightly server-owned study-plan pace recompute. */
class StudyPlanJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly StudyPlannerService $planner,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run($argument): void
	{
		try {
			$this->planner->recomputeAllActive();
		} catch (\Throwable $e) {
			$this->logger->error('LearnCheck nightly study-plan recompute failed', ['exception' => $e]);
			throw $e;
		}
	}
}
