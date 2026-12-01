<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

/**
 * Sequential-path gate: module cannot open until the blocking module is done.
 * Carries the blocker id so the UI can deep-link the corrective action (UX-1).
 */
class ModuleLockedException extends DomainException
{
	public function __construct(
		private readonly int $blockingModuleId,
	) {
		parent::__construct('module_locked', 'module_locked', 403, [
			'blocking_module_id' => (string)$blockingModuleId,
		]);
	}

	public function getBlockingModuleId(): int
	{
		return $this->blockingModuleId;
	}
}
