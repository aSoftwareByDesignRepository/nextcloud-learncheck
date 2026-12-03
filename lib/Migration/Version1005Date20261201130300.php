<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Canonical module-kind migration: the public contract calls content modules
 * `lesson`; 1.0.0 stored them as `content`. Rewrite persisted rows in one
 * narrow data migration. Incoming legacy API values are normalized separately
 * in ModuleService and may be removed once no 1.0.0 clients remain.
 */
class Version1005Date20261201130300 extends SimpleMigrationStep
{
	public function __construct(
		private readonly IDBConnection $db,
	) {
	}

	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('lrc_module')) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('lrc_module')
			->set('kind', $qb->createNamedParameter('lesson'))
			->where($qb->expr()->eq('kind', $qb->createNamedParameter('content')));
		$rows = $qb->executeStatement();
		if ($rows > 0) {
			$output->info('LearnCheck: canonicalized ' . $rows . ' module kind row(s) from content to lesson.');
		}
	}
}
