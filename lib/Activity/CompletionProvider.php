<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Activity;

use OCA\LearnCheck\AppInfo\Application;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * Renders LearnCheck activity events for completion/certificate issuance.
 * Registered through info.xml `<activity><providers>`; emission itself is
 * the CompletionService hook (integration gap while that service is under
 * active work — events with unknown subjects are rejected, so partial
 * rollout is safe).
 *
 * Subject contract (params in brackets):
 *   completion_issued   [course_title]
 *   certificate_issued  [course_title, cert_id] — links the public verify page
 */
class CompletionProvider implements IProvider
{
	public function __construct(
		private readonly IL10N $l10n,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent
	{
		if ($event->getApp() !== Application::APP_ID) {
			throw new UnknownActivityException();
		}

		$params = $event->getSubjectParameters();
		$courseTitle = (string)($params['course_title'] ?? '');
		$label = $courseTitle !== '' ? $courseTitle : $this->l10n->t('a course');

		switch ($event->getSubject()) {
			case 'completion_issued':
				$event->setParsedSubject($this->l10n->t('You completed the training %s', [$label]));
				$event->setLink($this->urlGenerator->linkToRouteAbsolute('learncheck.page.dashboard'));
				break;
			case 'certificate_issued':
				$event->setParsedSubject($this->l10n->t('Certificate issued for %s', [$label]));
				$certId = (string)($params['cert_id'] ?? '');
				if ($certId !== '' && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $certId) === 1) {
					$event->setLink($this->urlGenerator->linkToRouteAbsolute('learncheck.verify.page', ['certId' => $certId]));
				} else {
					$event->setLink($this->urlGenerator->linkToRouteAbsolute('learncheck.page.dashboard'));
				}
				break;
			default:
				throw new UnknownActivityException();
		}

		$event->setIcon($this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')
		));

		if ($previousEvent !== null) {
			$event->setChildEvent($previousEvent);
		}

		return $event;
	}
}
