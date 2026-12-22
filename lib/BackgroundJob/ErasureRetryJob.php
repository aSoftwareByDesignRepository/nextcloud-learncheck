<?php

declare(strict_types=1);

namespace OCA\LearnCheck\BackgroundJob;

use OCA\LearnCheck\Service\ErasureService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;

/**
 * Second erasure pass after account deletion.
 *
 * The synchronous sweep runs from UserDeletedEvent. An in-flight request of
 * the deleted account can still commit a row after that sweep (no global
 * write fence exists), which would resurrect personal data. This job re-runs
 * the idempotent sweep on the next cron tick so the final state is erased.
 * Argument: {uid: string}.
 */
class ErasureRetryJob extends QueuedJob
{
	public function __construct(
		ITimeFactory $time,
		private readonly ErasureService $erasure,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	protected function run($argument): void
	{
		$uid = is_array($argument) ? (string)($argument['uid'] ?? '') : '';
		if ($uid === '') {
			return;
		}
		try {
			$this->erasure->eraseUser($uid);
		} catch (\Throwable $e) {
			// The job is consumed either way; log loudly rather than hide it.
			$this->logger->error('LearnCheck erasure retry failed', ['uid' => $uid, 'exception' => $e]);
		}
	}
}
