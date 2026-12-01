<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Activity;

use OCA\LearnCheck\AppInfo\Application;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Emission half of the activity integration. CompletionService wiring is
 * intentionally outside this service; callers may invoke these methods after
 * a completion/certificate transaction commits. Publishing is fail-open and
 * disappears when the NC activity app is not enabled for the affected user.
 */
class ActivityEventService
{
	public function __construct(
		private readonly IManager $activityManager,
		private readonly IAppManager $appManager,
		private readonly IURLGenerator $urlGenerator,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	public function completionIssued(string $uid, int $courseId, string $courseTitle): bool
	{
		return $this->publish($uid, $courseId, 'completion_issued', [
			'course_title' => $courseTitle,
		]);
	}

	public function certificateIssued(string $uid, int $courseId, string $courseTitle, string $certId): bool
	{
		return $this->publish($uid, $courseId, 'certificate_issued', [
			'course_title' => $courseTitle,
			'cert_id' => $certId,
		]);
	}

	/** @param array<string,string> $params */
	private function publish(string $uid, int $courseId, string $subject, array $params): bool
	{
		if (trim($uid) === '' || $courseId <= 0 || !$this->activityEnabled($uid)) {
			return false;
		}
		try {
			$event = $this->activityManager->generateEvent();
			$event->setApp(Application::APP_ID)
				->setType(Application::APP_ID)
				->setAffectedUser($uid)
				->setAuthor($uid)
				->setTimestamp(time())
				->setObject('course', $courseId, (string)($params['course_title'] ?? ''))
				->setLink($this->urlGenerator->linkToRouteAbsolute('learncheck.page.course', ['courseId' => $courseId]))
				->setSubject($subject, $params)
				->setGenerateNotification(false);
			$this->activityManager->publish($event);
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('learncheck activity publish failed', [
				'subject' => $subject,
				'courseId' => $courseId,
				'exception' => $e->getMessage(),
			]);
			return false;
		}
	}

	private function activityEnabled(string $uid): bool
	{
		try {
			$user = $this->userManager->get($uid);
			if ($user === null) {
				return false;
			}
			return $this->appManager->isEnabledForUser('activity', $user);
		} catch (\Throwable) {
			return false;
		}
	}
}
