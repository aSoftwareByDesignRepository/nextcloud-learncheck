<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * NN-02 attempt architecture, step 1: add projection/event tables and copy
 * legacy mutable attempt state forward without changing or deleting facts.
 */
class Version1002Date20261201130000 extends SimpleMigrationStep
{
	public function __construct(
		private readonly IDBConnection $db,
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
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('lrc_attempt') || !$schema->getTable('lrc_attempt')->hasColumn('state')) {
			return; // fresh installs already start in the projection model
		}
		$copied = AttemptProjectionBackfill::copyLegacyRows($this->db);
		if ($copied > 0) {
			$output->info('LearnCheck: copied ' . $copied . ' legacy attempt state row(s) into lrc_attempt_proj.');
		}
	}
}
