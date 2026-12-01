<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Notification;

use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Renders LearnCheck notifications — subject params are supplied by
 * NotificationService; everything else is l10n'd boilerplate.
 */
class Notifier implements INotifier
{
	public function __construct(
		private readonly IFactory $l10nFactory,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string
	{
		return 'learncheck';
	}

	public function getName(): string
	{
		return 'LearnCheck';
	}

	public function prepare(INotification $notification, string $languageCode): INotification
	{
		if ($notification->getApp() !== 'learncheck') {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get('learncheck', $languageCode);
		$params = $notification->getSubjectParameters();
		$notification->setLink($this->urlGenerator->linkToRouteAbsolute('learncheck.page.dashboard'));
		switch ($notification->getSubject()) {
			case 'obligation_due':
				$notification->setParsedSubject($l->t('Training due: %s', [$params[0] ?? '']));
				break;
			case 'obligation_overdue':
				$notification->setParsedSubject($l->t('Training overdue: %s', [$params[0] ?? '']));
				break;
			case 'renewal_open':
				$notification->setParsedSubject($l->t('Training renewal open: %s', [$params[0] ?? '']));
				break;
			case 'obligation_escalated':
				$notification->setParsedSubject($l->t('Overdue training in %s', [$params[0] ?? '']));
				break;
			case 'assigned':
				$notification->setParsedSubject($l->t('New training assigned: %s', [$params[0] ?? '']));
				break;
			case 'review_pending':
				$notification->setParsedSubject($l->t('Answers waiting for review in %s', [$params[0] ?? '']));
				break;
			case 'certificate':
				$notification->setParsedSubject($l->t('Certificate issued: %s', [$params[0] ?? '']));
				break;
			default:
				throw new UnknownNotificationException();
		}
		return $notification;
	}
}
