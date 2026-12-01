<?php

declare(strict_types=1);

namespace OCA\LearnCheck\BackgroundJob;

use OCA\LearnCheck\Db\AijobMapper;
use OCA\LearnCheck\Db\AiUsageMapper;
use OCA\LearnCheck\Db\AnonattemptMapper;
use OCA\LearnCheck\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IDBConnection;

/**
 * Data-retention sweep: anonattempt/anonresp and aijob rows age out per
 * instance retention settings. Runs daily; deletes in bounded batches.
 */
class RetentionPurgeJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly IDBConnection $db,
		private readonly AnonattemptMapper $anonAttempts,
		private readonly AijobMapper $aiJobs,
		private readonly AiUsageMapper $aiUsage,
		private readonly SettingsService $settings,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run($argument): void
	{
		$anonMonths = $this->settings->getAnonRetentionMonths();
		if ($anonMonths > 0) {
			$cutoff = (new \DateTime())->modify("-{$anonMonths} months")->format('Y-m-d H:i:s');
			foreach ($this->anonAttempts->findOlderThan($cutoff) as $a) {
				$this->db->getQueryBuilder()
					->delete('lrc_anonresp')
					->where($this->db->getQueryBuilder()->expr()->eq('anonattempt_id', $this->db->getQueryBuilder()->createNamedParameter((int)$a->getId())))
					->executeStatement();
				$this->anonAttempts->delete($a);
			}
		}
		// AI job metadata purged after 90 days (§10.3b).
		$cutoff = (new \DateTime())->modify('-90 days')->format('Y-m-d H:i:s');
		foreach ($this->aiJobs->findOlderThan($cutoff) as $j) {
			$this->aiJobs->delete($j);
		}
		// Daily cap buckets are authorization state, not history. Past days
		// cannot authorize anything and age out with the daily sweep.
		$this->aiUsage->deleteBeforeDay((new \DateTime())->format('Y-m-d'));
	}
}
