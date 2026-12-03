<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Companion sync integrity: dedicated append-only sync-event claim/fact table
 * and nullable response.attempt_id for attempt-less offline review facts.
 */
class Version1006Date20261203232500 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		LearnCheckSchema::apply($schema);
		return $schema;
	}
}
