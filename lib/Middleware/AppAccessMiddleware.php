<?php

declare(strict_types=1);

/**
 * The access door: blocks LearnCheck routes when the signed-in user cannot
 * use the app (instance policy). Public share + verify routes are exempt —
 * they have no session and their own perimeter.
 */

namespace OCA\LearnCheck\Middleware;

use OCA\LearnCheck\Exception\AppAccessDeniedException;
use OCA\LearnCheck\Service\AccessControlService;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Middleware;
use OCP\IURLGenerator;
use OCP\IRequest;
use OCP\IUserSession;

class AppAccessMiddleware extends Middleware
{
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly AccessControlService $accessControl,
		private readonly IRequest $request,
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	public function beforeController($controller, $methodName): void
	{
		$class = is_object($controller) ? get_class($controller) : '';
		if (!str_starts_with($class, 'OCA\\LearnCheck\\Controller\\')) {
			return;
		}
		// Public perimeter: share + verify + public page controllers gate themselves.
		if (str_contains($class, 'PublicShareController')
			|| str_contains($class, 'VerifyController')
			|| str_contains($class, 'CompanionApiController')
			|| $methodName === 'denied') {
			return;
		}
		$user = $this->userSession->getUser();
		if ($user === null) {
			return;
		}
		if (!$this->accessControl->canUseApp($user->getUID())) {
			throw new AppAccessDeniedException();
		}
	}
	/**
	 * HTML users get a corrective page instead of a framework exception.
	 * API/JSON clients still receive the stable error envelope from
	 * ApiExceptionMiddleware.
	 */
	public function afterException($controller, $methodName, \Exception $exception): RedirectResponse
	{
		if (!$exception instanceof AppAccessDeniedException || $this->isJsonSurface()) {
			throw $exception;
		}
		return new RedirectResponse($this->urlGenerator->linkToRoute('learncheck.page.denied'));
	}

	private function isJsonSurface(): bool
	{
		$path = rawurldecode((string)$this->request->getPathInfo());
		if (str_contains($path, '/api/') || str_contains($path, '/companion/api/')) {
			return true;
		}
		$accept = strtolower((string)$this->request->getHeader('Accept'));
		return str_contains($accept, 'application/json') || str_contains($accept, '+json');
	}

}
