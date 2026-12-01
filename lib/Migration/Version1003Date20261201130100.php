<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * NN-02 attempt architecture, step 2: drop legacy mutable columns only after
 * Version1002 copied their values into lrc_attempt_proj/lrc_attempt_event.
 */
class Version1003Date20261201130100 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('lrc_attempt')) {
			return null;
		}
		$t = $schema->getTable('lrc_attempt');
		$changed = false;
		$rebuildUserIndex = false;
		$index = $t->hasIndex('lrc_attempt_user') ? $t->getIndex('lrc_attempt_user') : null;
		if ($index !== null && in_array('state', $index->getColumns(), true)) {
			$t->dropIndex('lrc_attempt_user');
			$rebuildUserIndex = true;
			$changed = true;
		}
		foreach (['state', 'score', 'passed', 'submitted_at'] as $column) {
			if ($t->hasColumn($column)) {
				$t->dropColumn($column);
				$changed = true;
			}
		}
		if ($rebuildUserIndex && !$t->hasIndex('lrc_attempt_user')) {
			$t->addIndex(['user_id'], 'lrc_attempt_user');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
