<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Learnability v3.3, slice S3 foundation: additive course-local objective
 * backbone tables (FM-01). Existing learning content and learner history are
 * untouched; unmapped legacy courses remain fully usable.
 */
class Version1008Date20261204091500 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		LearnCheckSchema::apply($schema);
		return $schema;
	}
}
