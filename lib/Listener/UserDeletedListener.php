<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Listener;

use OCA\LearnCheck\BackgroundJob\ErasureRetryJob;
use OCA\LearnCheck\Service\ErasureService;
use OCP\BackgroundJob\IJobList;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * GDPR erasure on account deletion — sweeps every learner-scoped table.
 * @implements IEventListener<UserDeletedEvent>
 */
class UserDeletedListener implements IEventListener
{
	public function __construct(
		private readonly ErasureService $erasure,
		private readonly IJobList $jobList,
	) {
	}

	public function handle(Event $event): void
	{
		if (!$event instanceof UserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		// Queue the second pass BEFORE the sweep: if this request dies
		// mid-erasure (or a late write lands after it), the retry still runs.
		// The retry is idempotent, so a successful first pass costs one no-op.
		$this->jobList->add(ErasureRetryJob::class, ['uid' => $uid]);
		$this->erasure->eraseUser($uid);
	}
}
