<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCP\Notification\IManager as INotificationManager;

/**
 * NC notifications for LearnCheck events — obligation reminders,
 * review-queue pings, assignment fan-out. Fail-open: a notification
 * failure never blocks the business action.
 */
class NotificationService
{
	public const APP = 'learncheck';

	public function __construct(
		private readonly INotificationManager $notifications,
	) {
	}

	/**
	 * @return bool true only when the notifier accepted dispatch. Reminder
	 * callers must stamp rows solely on true (claim-after-delivery).
	 */
	public function send(string $uid, string $subject, string $objectType, string $objectId, array $params = []): bool
	{
		try {
			$n = $this->notifications->createNotification();
			$n->setApp(self::APP)
				->setUser($uid)
				->setDateTime(new \DateTime())
				->setObject($objectType, $objectId)
				->setSubject($subject, $params);
			$this->notifications->notify($n);
			return true;
		} catch (\Throwable) {
			// Notification failure never blocks the business action, but the
			// caller can retry because no delivery claim was written.
			return false;
		}
	}
}
