<?php

declare(strict_types=1);

namespace OCA\LearnCheck\BackgroundJob;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IDBConnection;

/**
 * Idempotency hygiene: attempt request_ids and response client_uuids are
 * only meaningful while the attempt lives (append-only rows — NN-02), so
 * this job purges nothing from domain tables. What it does purge is the
 * dedupe window on anonattempt rows still in 'in_progress' older than
 * 72h — abandoned guest sessions, cleared so the UUID space stays clean.
 */
class IdempotencyPurgeJob extends TimedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly IDBConnection $db,
	) {
		parent::__construct($time);
		$this->setInterval(86400);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run($argument): void
	{
		$cutoff = (new \DateTime())->modify('-72 hours')->format('Y-m-d H:i:s');
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('lrc_anonattempt')
			->where($qb->expr()->eq('state', $qb->createNamedParameter('in_progress')))
			->andWhere($qb->expr()->lt('started_at', $qb->createNamedParameter($cutoff)))
			->setMaxResults(500);
		foreach ($qb->executeQuery()->fetchAll() as $row) {
			$id = (int)$row['id'];
			$del = $this->db->getQueryBuilder();
			$del->delete('lrc_anonresp')->where($del->expr()->eq('anonattempt_id', $del->createNamedParameter($id)));
			$del->executeStatement();
			$del = $this->db->getQueryBuilder();
			$del->delete('lrc_anonattempt')->where($del->expr()->eq('id', $del->createNamedParameter($id)));
			$del->executeStatement();
		}
	}
}
