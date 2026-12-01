<?php

declare(strict_types=1);

/**
 * Companion API gate for /api/companion/* (plus pack + sync endpoints):
 * - Requires Authorization Basic AND an NC app_password token session —
 *   cookie-only (or cookie + forged Authorization) is rejected → CSRF-safe
 *   with NoCSRFRequired.
 * - Requires a valid LRC2 license (any tier) — the companion is the
 *   licensed add-on (spec §13.4).
 * Web routes are never gated here.
 */

namespace OCA\LearnCheck\Middleware;

use OCA\LearnCheck\Exception\CompanionUnauthorizedException;
use OCA\LearnCheck\Exception\LicenseException;
use OCA\LearnCheck\Service\LicenseService;
use OCP\AppFramework\Middleware;
use OCP\Authentication\Token\IProvider as ITokenProvider;
use OCP\IRequest;
use OCP\ISession;
use OCP\IUserSession;

class ClientLicenseMiddleware extends Middleware
{
	private const COMPANION_PREFIXES = ['/companion/api', '/api/companion'];

	public function __construct(
		private readonly IRequest $request,
		private readonly IUserSession $userSession,
		private readonly ISession $session,
		private readonly LicenseService $licenseService,
		private readonly ITokenProvider $tokenProvider,
	) {
	}

	public function beforeController($controller, $methodName): void
	{
		$path = $this->normalizeApiPath((string)$this->request->getPathInfo());
		if (!$this->isCompanionPath($path)) {
			return;
		}

		$auth = strtolower((string)$this->request->getHeader('Authorization'));
		if (!str_starts_with($auth, 'basic ') && !str_starts_with($auth, 'bearer ')) {
			throw new CompanionUnauthorizedException('not_authenticated');
		}
		if (!$this->usesAppPasswordAuth()) {
			throw new CompanionUnauthorizedException('not_authenticated');
		}
		if ($this->userSession->getUser() === null) {
			throw new CompanionUnauthorizedException('not_authenticated');
		}

		// Bootstrap is exempt from the seat gate — the client must learn its
		// role + license state to explain a lockout (spec §13.4).
		if ($path === '/companion/api/v1/bootstrap') {
			return;
		}
		$this->licenseService->assertCompanionAccess();
	}

	private function usesAppPasswordAuth(): bool
	{
		$token = null;
		try {
			$token = $this->session->get('token_credentials')
				?? $this->session->get('app_password');
		} catch (\Throwable) {
		}
		if (is_string($token) && $token !== '') {
			return true;
		}
		// NC token-login sessions mark the auth token id on the session.
		try {
			$tokenId = $this->session->get('token_id');
			if (is_int($tokenId) || (is_string($tokenId) && $tokenId !== '')) {
				return true;
			}
		} catch (\Throwable) {
		}
		return false;
	}

	private function isCompanionPath(string $path): bool
	{
		foreach (self::COMPANION_PREFIXES as $prefix) {
			if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
				return true;
			}
		}
		return false;
	}

	private function normalizeApiPath(string $path): string
	{
		$path = rawurldecode($path);
		$path = preg_replace('#/+#', '/', $path) ?? $path;
		foreach (['/index.php/apps/learncheck', '/apps/learncheck'] as $prefix) { // urlgate:ok — path matching, not URL emission
			if (str_starts_with($path, $prefix . '/')) {
				return substr($path, strlen($prefix));
			}
			if ($path === $prefix) {
				return '/';
			}
		}
		return $path === '' ? '/' : $path;
	}
}
