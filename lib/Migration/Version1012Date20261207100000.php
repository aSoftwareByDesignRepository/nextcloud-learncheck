<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Dual-mode lesson editor storage contract (§10.9e). The schema gains the
 * per-lesson last_edited_mode flag, and legacy guided/expert preferences are
 * deliberately mapped onto the spec vocabulary: guided → auto (follow the
 * admin default), expert → markdown (full-control authoring).
 */
class Version1012Date20261207100000 extends SimpleMigrationStep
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
		if (!$schema->hasTable('lrc_pref')) {
			return;
		}
		foreach (['guided' => 'auto', 'expert' => 'markdown'] as $legacy => $modern) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('lrc_pref')
				->set('value', $qb->createNamedParameter($modern))
				->where($qb->expr()->eq('key', $qb->createNamedParameter('editor_mode')))
				->andWhere($qb->expr()->eq('value', $qb->createNamedParameter($legacy)));
			$rows = $qb->executeStatement();
			if ($rows > 0) {
				$output->info('LearnCheck: migrated ' . $rows . ' editor_mode preference row(s) from ' . $legacy . ' to ' . $modern . '.');
			}
		}
	}
}
