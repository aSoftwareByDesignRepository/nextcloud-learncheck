<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use Closure;
use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Service\SettingsService;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * AI usage counters (BQ-6): introduce the unique counter buckets and seed
 * today's buckets from the pre-migration job/config state so an upgrade does
 * not reset a production user's in-flight daily allowance.
 */
class Version1002Date20261201130000 extends SimpleMigrationStep
{
	public function __construct(
		private readonly IDBConnection $db,
		private readonly IConfig $config,
	) {
	}

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		LearnCheckSchema::apply($schema);
		return $schema;
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void
	{
		if (!$this->db->tableExists('lrc_aiusage') || !$this->db->tableExists('lrc_aijob')) {
			return;
		}

		$today = (new \DateTime())->format('Y-m-d');
		$start = $today . ' 00:00:00';
		$end = (new \DateTime($start))->modify('+1 day')->format('Y-m-d H:i:s');

		$qb = $this->db->getQueryBuilder();
		$qb->select('requester_uid')
			->selectAlias($qb->func()->count('id'), 'cnt')
			->from('lrc_aijob')
			->where($qb->expr()->gte('created_at', $qb->createNamedParameter($start)))
			->andWhere($qb->expr()->lt('created_at', $qb->createNamedParameter($end)))
			->groupBy('requester_uid');
		$result = $qb->executeQuery();
		$perUser = [];
		$jobTotal = 0;
		while ($row = $result->fetch()) {
			$count = (int)$row['cnt'];
			$perUser[(string)$row['requester_uid']] = $count;
			$jobTotal += $count;
		}
		$result->closeCursor();

		foreach ($perUser as $uid => $count) {
			$this->raiseFloor('user', $uid, $today, $count);
		}
		$this->raiseFloor('instance', '', $today, max($jobTotal, $this->legacyInstanceCallsToday($today)));
	}

	/** Legacy appconfig counter retained the instance total before lrc_aiusage. */
	private function legacyInstanceCallsToday(string $today): int
	{
		$raw = (string)$this->config->getAppValue(Application::APP_ID, SettingsService::KEY_AI_COUNTERS, '');
		$decoded = $raw !== '' ? json_decode($raw, true) : null;
		return is_array($decoded) && ($decoded['date'] ?? '') === $today ? max(0, (int)($decoded['count'] ?? 0)) : 0;
	}

	/** Insert the bucket if needed, then monotonically raise it without lowering newer writes. */
	private function raiseFloor(string $scope, string $ownerUid, string $day, int $count): void
	{
		if ($count <= 0) {
			return;
		}
		$this->db->insertIgnoreConflict('lrc_aiusage', [
			'scope' => $scope,
			'owner_uid' => $ownerUid,
			'day' => $day,
			'used_count' => 0,
			'updated_at' => (new \DateTime())->format('Y-m-d H:i:s'),
		]);
		$qb = $this->db->getQueryBuilder();
		$qb->update('lrc_aiusage')
			->set('used_count', $qb->createNamedParameter($count, IQueryBuilder::PARAM_INT))
			->set('updated_at', $qb->createNamedParameter((new \DateTime())->format('Y-m-d H:i:s')))
			->where($qb->expr()->eq('scope', $qb->createNamedParameter($scope)))
			->andWhere($qb->expr()->eq('owner_uid', $qb->createNamedParameter($ownerUid)))
			->andWhere($qb->expr()->eq('day', $qb->createNamedParameter($day)))
			->andWhere($qb->expr()->lt('used_count', $qb->createNamedParameter($count, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
