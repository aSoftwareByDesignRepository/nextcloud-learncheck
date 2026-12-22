<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCP\IDBConnection;

/**
 * Per-user data erasure: every lrc_* table keyed on user_id is swept on
 * account deletion (GDPR). Order matters — children first. Completed
 * course completions are retained as anonymized rows (user_id blanked)
 * because cert verification is a legitimate-interest public surface;
 * the uid is replaced so no PII remains.
 */
class ErasureService
{
	/** Tables wiped by user_id equality, child-first order. */
	private const WIPE_TABLES = [
		// Same order as CourseDeletionService (modprog → cardtrans →
		// cardstate → objmast): two transactions touching the same tables
		// in opposite orders is a deadlock invitation.
		'lrc_modprog' => 'user_id',
		'lrc_cardtrans' => 'user_id',
		'lrc_cardstate' => 'user_id',
		'lrc_objmast' => 'user_id',
		'lrc_ledger' => 'user_id',
		'lrc_leaderoptin' => 'user_id',
		'lrc_syncevent' => 'user_id',
		'lrc_pref' => 'user_id',
		'lrc_obligation' => 'user_id',
		'lrc_studyplan' => 'user_id',
		'lrc_aijob' => 'requester_uid',
		'lrc_aiusage' => 'owner_uid',
		'lrc_qflag' => 'user_id',
		'lrc_import' => 'admin_uid',
		'lrc_seat' => 'user_id',
	];

	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function eraseUser(string $uid): void
	{
		$this->db->beginTransaction();
		try {
			// responses + attempt snapshots via the user's attempts
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')->from('lrc_attempt')
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
			$attemptIds = array_map('intval', array_column($qb->executeQuery()->fetchAll(), 'id'));
			$responseIds = [];
			foreach ($attemptIds as $id) {
				$responseIds = array_merge($responseIds, $this->idsWhere('lrc_response', 'attempt_id', $id));
			}
			$responseIds = array_merge($responseIds, $this->idsWhere('lrc_response', 'user_id', $uid));
			foreach (array_unique($responseIds) as $responseId) {
				$this->deleteWhere('lrc_review', 'response_id', $responseId);
			}
			foreach ($attemptIds as $id) {
				$this->deleteWhere('lrc_response', 'attempt_id', $id);
				$this->deleteWhere('lrc_attsnap', 'attempt_id', $id);
				$this->deleteWhere('lrc_attempt_event', 'attempt_id', $id);
				$this->deleteWhere('lrc_attempt_proj', 'attempt_id', $id);
			}
			$this->deleteWhere('lrc_response', 'user_id', $uid);
			$this->deleteWhere('lrc_attempt', 'user_id', $uid);
			foreach (self::WIPE_TABLES as $table => $col) {
				$this->deleteWhere($table, $col, $uid);
			}
			$this->deleteUserTargetRows('lrc_assignee', $uid);
			$this->deleteUserTargetRows('lrc_share', $uid);
			// Audit/operational rows are kept but deanonymised where the actor
			// uid is not the row subject. Blank strings satisfy NOT NULL schema.
			$this->blankWhere('lrc_review', 'reviewer_uid', $uid);
			$this->blankWhere('lrc_assignment', 'creator_uid', $uid);
			$this->blankWhere('lrc_pubshare', 'creator_uid', $uid);
			$this->blankWhere('lrc_media', 'owner_uid', $uid);
			$this->blankWhere('lrc_obligation', 'waived_by', $uid);
			$this->blankWhere('lrc_course', 'owner_uid', $uid);
			// Completions: blank the uid (cert verify surface survives
			// without PII — the cert_id is already unguessable).
			$qb = $this->db->getQueryBuilder();
			$qb->update('lrc_completion')
				->set('user_id', $qb->createNamedParameter(''))
				->set('holder_name', $qb->createNamedParameter(''))
				->where($qb->expr()->eq('user_id', $qb->createNamedParameter($uid)));
			$qb->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
	}

	private function deleteUserTargetRows(string $table, string $uid): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)
			->where($qb->expr()->eq('target_type', $qb->createNamedParameter('user')))
			->andWhere($qb->expr()->eq('target_id', $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}

	private function blankWhere(string $table, string $col, string $uid): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->update($table)
			->set($col, $qb->createNamedParameter(''))
			->where($qb->expr()->eq($col, $qb->createNamedParameter($uid)));
		$qb->executeStatement();
	}

	/** @return list<int> */
	private function idsWhere(string $table, string $col, mixed $val): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($table)
			->where($qb->expr()->eq($col, $qb->createNamedParameter($val)));
		return array_map('intval', array_column($qb->executeQuery()->fetchAll(), 'id'));
	}

	private function deleteWhere(string $table, string $col, mixed $val): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->delete($table)->where($qb->expr()->eq($col, $qb->createNamedParameter($val)));
		$qb->executeStatement();
	}
}
