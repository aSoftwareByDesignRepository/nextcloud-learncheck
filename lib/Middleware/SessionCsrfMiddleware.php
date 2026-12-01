<?php

declare(strict_types=1);

/**
 * Enforces the requesttoken on every session-authenticated mutation —
 * including routes marked #[NoCSRFRequired] and requests carrying
 * `OCS-APIRequest`.
 *
 * Exempt: `Authorization: Basic …` requests — the companion authenticates via
 * app-password, which carries no ambient authority and cannot be forged into
 * a cross-site request. Public share routes (/s/) carry no session and are
 * governed by their own abuse controls.
 */

namespace OCA\LearnCheck\Middleware;

use OCA\LearnCheck\Exception\SessionCsrfException;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;

class SessionCsrfMiddleware extends Middleware
{
	private const MUTATION_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

	public function __construct(
		private readonly IRequest $request,
		private readonly IUserSession $userSession,
	) {
	}

	public function beforeController($controller, $methodName): void
	{
		$class = is_object($controller) ? get_class($controller) : '';
		if (!str_starts_with($class, 'OCA\\LearnCheck\\Controller\\')) {
			return;
		}
		if (!in_array($this->request->getMethod(), self::MUTATION_METHODS, true)) {
			return;
		}
		$auth = strtolower((string)$this->request->getHeader('Authorization'));
		if (str_starts_with($auth, 'basic ')) {
			return; // app-password is non-ambient
		}
		if ($this->userSession->getUser() === null) {
			return; // public surface; nothing ambient to protect
		}
		if (!$this->request->passesCSRFCheck()) {
			throw new SessionCsrfException();
		}
	}
}
