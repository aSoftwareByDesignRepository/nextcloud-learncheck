<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\CardstateMapper;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\PubshareMapper;
use OCA\LearnCheck\Db\QflagMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\SynceventMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCP\IDBConnection;

/**
 * Pool deletion guard. Pools are author-owned content, but once learner
 * history, public share sessions, module bindings, SRS state, or flags exist
 * they are part of the learning record and must not silently orphan it.
 */
class PoolMaintenanceService
{
	public function __construct(
		private readonly QuestionService $questions,
		private readonly PoolMapper $pools,
		private readonly QuestionMapper $questionRows,
		private readonly ModuleMapper $modules,
		private readonly AttemptMapper $attempts,
		private readonly PubshareMapper $pubshares,
		private readonly CardstateMapper $cardstates,
		private readonly QflagMapper $flags,
		private readonly ResponseMapper $responses,
		private readonly SynceventMapper $syncEvents,
		private readonly IDBConnection $db,
	) {
	}

	public function deletePool(string $uid, int $poolId): void
	{
		$pool = $this->questions->requirePool($uid, $poolId, true);
		$references = [
			'modules' => $this->modules->countByRefPool($poolId),
			'attempts' => $this->attempts->countByPool($poolId),
			'public_shares' => $this->pubshares->countByPool($poolId),
			'card_states' => $this->cardstates->countByPool($poolId),
			'flags' => $this->flags->countByPool($poolId),
			'responses' => $this->responses->countByPool($poolId),
			'sync_events' => $this->syncEvents->countByPool($poolId),
		];
		if (array_sum($references) > 0) {
			throw new DomainException(
				'pool_in_use',
				'This pool is in use and cannot be deleted.',
				409,
				['pool' => 'Remove it from modules and retire shares first. Existing learner history cannot be deleted.']
			);
		}

		$this->db->beginTransaction();
		try {
			foreach ($this->questionRows->findByPool($poolId) as $question) {
				$this->questionRows->delete($question);
			}
			$this->pools->delete($pool);
			$this->db->commit();
		} catch (\Throwable $e) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			throw $e;
		}
	}
}
