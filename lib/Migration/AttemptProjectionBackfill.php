<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Copies pre-refactor mutable attempt columns into the NN-02 projection/event
 * model. Idempotent by the projection's unique attempt_id and by terminal-event
 * existence; source rows are never updated or deleted here.
 */
final class AttemptProjectionBackfill
{
	public static function copyLegacyRows(IDBConnection $db): int
	{
		if (!$db->tableExists('lrc_attempt') || !$db->tableExists('lrc_attempt_proj') || !$db->tableExists('lrc_attempt_event')) {
			return 0;
		}

		$copied = 0;
		$now = new \DateTime();
		$qb = $db->getQueryBuilder();
		$qb->select('a.id', 'a.user_id', 'a.module_id', 'a.state', 'a.score', 'a.passed', 'a.submitted_at')
			->from('lrc_attempt', 'a')
			->leftJoin('a', 'lrc_attempt_proj', 'p', 'p.attempt_id = a.id')
			->where($qb->expr()->isNull('p.attempt_id'));
		$rows = $qb->executeQuery()->fetchAll();
		foreach ($rows as $row) {
			$state = (string)($row['state'] ?? 'in_progress');
			if (!in_array($state, ['in_progress', 'submitted', 'expired'], true)) {
				$state = ((string)($row['submitted_at'] ?? '')) !== '' ? 'submitted' : 'in_progress';
			}
			$insert = $db->getQueryBuilder();
			$insert->insert('lrc_attempt_proj')
				->setValue('attempt_id', $insert->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT))
				->setValue('state', $insert->createNamedParameter($state))
				->setValue('score', $insert->createNamedParameter($row['score'] === null ? null : (float)$row['score']))
				->setValue('passed', $insert->createNamedParameter($row['passed'] === null ? null : (int)$row['passed'], IQueryBuilder::PARAM_INT))
				->setValue('submitted_at', $insert->createNamedParameter(
					$row['submitted_at'] === null ? null : new \DateTime((string)$row['submitted_at']),
					IQueryBuilder::PARAM_DATETIME_MUTABLE
				))
				->setValue('open_user_id', $insert->createNamedParameter($state === 'in_progress' ? (string)$row['user_id'] : null))
				->setValue('open_module_id', $insert->createNamedParameter($state === 'in_progress' && $row['module_id'] !== null ? (int)$row['module_id'] : null, IQueryBuilder::PARAM_INT))
				->setValue('created_at', $insert->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE))
				->setValue('updated_at', $insert->createNamedParameter($now, IQueryBuilder::PARAM_DATETIME_MUTABLE));
			$insert->executeStatement();
			$copied++;
		}

		// Materialize terminal lifecycle events once for migrated rows. Payloads
		// explicitly say these are backfilled facts, not freshly observed submits.
		$terminal = $db->getQueryBuilder();
		$terminal->select('id', 'state', 'score', 'passed', 'submitted_at')
			->from('lrc_attempt')
			->where($terminal->expr()->isNotNull('submitted_at'));
		foreach ($terminal->executeQuery()->fetchAll() as $row) {
			$eventCount = $db->getQueryBuilder();
			$eventCount->select($eventCount->func()->count('id'))
				->from('lrc_attempt_event')
				->where($eventCount->expr()->eq('attempt_id', $eventCount->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT)))
				->andWhere($eventCount->expr()->in(
					'kind',
					$eventCount->createNamedParameter(['submitted', 'expired'], IQueryBuilder::PARAM_STR_ARRAY)
				));
			if ((int)$eventCount->executeQuery()->fetchOne() > 0) {
				continue;
			}
			$state = (string)($row['state'] ?? 'submitted');
			$insert = $db->getQueryBuilder();
			$insert->insert('lrc_attempt_event')
				->setValue('attempt_id', $insert->createNamedParameter((int)$row['id'], IQueryBuilder::PARAM_INT))
				->setValue('kind', $insert->createNamedParameter($state === 'expired' ? 'expired' : 'submitted'))
				->setValue('payload_json', $insert->createNamedParameter(json_encode([
					'score' => $row['score'] === null ? null : (float)$row['score'],
					'passed' => $row['passed'] === null ? null : (int)$row['passed'],
					'migrated_from_legacy_columns' => true,
				], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))
				->setValue('created_at', $insert->createNamedParameter(
					new \DateTime((string)$row['submitted_at']),
					IQueryBuilder::PARAM_DATETIME_MUTABLE
				));
			$insert->executeStatement();
		}

		return $copied;
	}
}
