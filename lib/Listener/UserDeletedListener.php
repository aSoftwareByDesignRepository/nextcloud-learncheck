<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Listener;

use OCA\LearnCheck\Service\ErasureService;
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
	) {
	}

	public function handle(Event $event): void
	{
		if ($event instanceof UserDeletedEvent) {
			$this->erasure->eraseUser($event->getUser()->getUID());
		}
	}
}
