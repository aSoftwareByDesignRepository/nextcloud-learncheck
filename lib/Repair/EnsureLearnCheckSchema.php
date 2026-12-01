<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Repair;

use OC\DB\Connection;
use OC\DB\ConnectionAdapter;
use OC\DB\SchemaWrapper;
use OCA\LearnCheck\Migration\LearnCheckSchema;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Safety net when migrations were marked complete without every table
 * existing (partial install, restored backup). Runs on install and
 * post-migration: verifies the full catalog, creates the role groups when
 * absent.
 */
final class EnsureLearnCheckSchema implements IRepairStep
{
	public const GROUP_AUTHORS = 'lrc_authors';
	public const GROUP_MANAGERS = 'lrc_managers';
	public const GROUP_ADMINS = 'lrc_admins';

	public function __construct(
		private readonly IDBConnection $db,
		private readonly IConfig $config,
		private readonly ITimeFactory $timeFactory,
		private readonly \OCP\IGroupManager $groupManager,
	) {
	}

	public function getName(): string
	{
		return 'Ensure LearnCheck database schema is complete';
	}

	public function run(IOutput $output): void
	{
		$this->config->deleteAppValue(UninstallDropTables::APP_ID, UninstallDropTables::REPAIR_PASS_KEY);

		$missing = [];
		foreach (SchemaTableCatalog::EXPECTED_TABLES as $table) {
			if (!$this->db->tableExists($table)) {
				$missing[] = $table;
			}
		}
		// The shared schema class is the SSoT — apply it unconditionally.
		// apply() is idempotent: creates missing tables AND relaxes columns
		// that drifted from spec (e.g. cert_id/verify_token_hash nullability);
		// a no-op returns false and costs nothing.
		$schema = $this->createSchemaWrapper();
		if (LearnCheckSchema::apply($schema)) {
			$this->db->migrateToSchema($schema->getWrappedSchema());
			$output->info('LearnCheck: schema drift applied.');
		}
		// If a restored/partial database still has the pre-NN-02 mutable attempt
		// columns, copy their values forward before any later migration drops them.
		// The backfill is insert-only and idempotent.
		if ($schema->hasTable('lrc_attempt') && $schema->getTable('lrc_attempt')->hasColumn('state')) {
			$copied = \OCA\LearnCheck\Migration\AttemptProjectionBackfill::copyLegacyRows($this->db);
			if ($copied > 0) {
				$output->info('LearnCheck: copied ' . $copied . ' legacy attempt state row(s) into the projection model.');
			}
		}
		if ($missing !== []) {
			$still = [];
			foreach (SchemaTableCatalog::EXPECTED_TABLES as $table) {
				if (!$this->db->tableExists($table)) {
					$still[] = $table;
				}
			}
			if ($still !== []) {
				throw new \RuntimeException(
					'LearnCheck schema still incomplete after apply: ' . implode(', ', $still)
				);
			}
			$output->info('LearnCheck: schema repair completed.');
		}

		// Legacy rows predate nullable cert identifiers and stored '' in both
		// unique columns. Normalize them to NULL so non-cert completions never
		// collide or mint empty verification routes. Idempotent by predicate.
		if ($this->db->tableExists('lrc_completion')) {
			foreach (['cert_id', 'verify_token_hash'] as $col) {
				$qb = $this->db->getQueryBuilder();
				$qb->update('lrc_completion')
					->set($col, $qb->createNamedParameter(null))
					->where($qb->expr()->eq($col, $qb->createNamedParameter('')));
				$qb->executeStatement();
			}
		}

		foreach ([self::GROUP_AUTHORS, self::GROUP_MANAGERS, self::GROUP_ADMINS] as $gid) {
			if (!$this->groupManager->groupExists($gid)) {
				$this->groupManager->createGroup($gid);
				$output->info('LearnCheck: created group ' . $gid);
			}
		}

		$output->info('LearnCheck: all ' . count(SchemaTableCatalog::EXPECTED_TABLES) . ' tables present.');
	}

	private function createSchemaWrapper(): SchemaWrapper
	{
		$connection = $this->db;
		if ($connection instanceof ConnectionAdapter) {
			$connection = $connection->getInner();
		}
		if (!$connection instanceof Connection) {
			throw new \RuntimeException(
				'LearnCheck schema repair requires OC\DB\Connection (got '
				. get_debug_type($connection) . ').'
			);
		}
		return new SchemaWrapper($connection);
	}
}
