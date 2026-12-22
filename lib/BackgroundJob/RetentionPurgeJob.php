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
		$responseMonths = $this->settings->getResponseRetentionMonths();
		if ($responseMonths > 0) {
			$responseCutoff = (new \DateTime())->modify("-{$responseMonths} months")->format('Y-m-d H:i:s');
			$select = $this->db->getQueryBuilder();
			$select->select('id')->from('lrc_response')
				->where($select->expr()->lt('responded_at', $select->createNamedParameter($responseCutoff)))
				->orderBy('id', 'ASC')
				->setMaxResults(1000);
			$ids = array_map('intval', array_column($select->executeQuery()->fetchAll(), 'id'));
			if ($ids !== []) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete('lrc_review')
					->where($qb->expr()->in('response_id', $qb->createNamedParameter($ids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
				$qb = $this->db->getQueryBuilder();
				$qb->update('lrc_qflag')
					->set('response_id', $qb->createNamedParameter(null, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_NULL))
					->where($qb->expr()->in('response_id', $qb->createNamedParameter($ids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
				$qb = $this->db->getQueryBuilder();
				$qb->delete('lrc_response')
					->where($qb->expr()->in('id', $qb->createNamedParameter($ids, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
			}
			// Append-only review/sync history carries the same personal facts
			// as the responses above, so it follows the same configured
			// retention. Bounded per run exactly like responses. The XP
			// ledger (totals are summed from it) and the attempt-event audit
			// trail are deliberately NOT purged here: deleting them changes
			// earned totals / certificate audit evidence and needs an
			// explicit DPO decision.
			foreach (['lrc_cardtrans', 'lrc_syncevent'] as $historyTable) {
				$select = $this->db->getQueryBuilder();
				$select->select('id')->from($historyTable)
					->where($select->expr()->lt('occurred_at', $select->createNamedParameter($responseCutoff)))
					->orderBy('id', 'ASC')
					->setMaxResults(1000);
				$historyIds = array_map('intval', array_column($select->executeQuery()->fetchAll(), 'id'));
				if ($historyIds === []) {
					continue;
				}
				$qb = $this->db->getQueryBuilder();
				$qb->delete($historyTable)
					->where($qb->expr()->in('id', $qb->createNamedParameter($historyIds, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
					->executeStatement();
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
