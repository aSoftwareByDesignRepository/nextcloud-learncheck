<?php

declare(strict_types=1);

namespace OCA\LearnCheck\BackgroundJob;

use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Service\NotificationService;
use OCA\LearnCheck\Service\ObligationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Nightly obligation engine: fan-out reconcile (group churn), overdue
 * flip, recurrence renewal, reminder escalation. Interval = 1h so
 * reminder windows (T-30/T-7/due) fire same-day.
 */
class ObligationJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly ObligationService $obligations,
		private readonly AssignmentMapper $assignments,
		private readonly NotificationService $notifications,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run($argument): void
	{
		foreach ($this->assignments->findActive() as $a) {
			$this->obligations->reconcile((int)$a->getId());
		}
		$this->obligations->sweep();
	}
}
