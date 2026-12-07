<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Scheduler transition facts (§10.9g L1). The shared idempotent schema creates
 * lrc_cardtrans; this explicit migration version makes the upgrade path
 * deterministic instead of relying only on the post-migration repair net.
 */
class Version1013Date20261207120000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		LearnCheckSchema::apply($schema);
		return $schema;
	}
}
