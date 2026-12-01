<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Service\AccessControlService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Shared scalar coercion + identity for API controllers.
 */
abstract class ApiController extends Controller
{
	public function __construct(
		IRequest $request,
		protected readonly IUserSession $userSession,
		protected readonly AccessControlService $access,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function uid(): string
	{
		$user = $this->userSession->getUser();
		return $user !== null ? $user->getUID() : '';
	}

	protected function strParam(string $name, string $default = ''): string
	{
		$raw = $this->request->getParam($name, null);
		if ($raw === null) {
			return $default;
		}
		if (!is_string($raw)) {
			throw new \OCA\LearnCheck\Exception\ValidationException([$name => 'string expected']);
		}
		return $raw;
	}

	protected function intParam(string $name, ?int $default = null): ?int
	{
		$raw = $this->request->getParam($name, null);
		if ($raw === null || $raw === '') {
			return $default;
		}
		if (!is_numeric($raw)) {
			throw new \OCA\LearnCheck\Exception\ValidationException([$name => 'integer expected']);
		}
		return (int)$raw;
	}

	protected function boolParam(string $name, bool $default = false): bool
	{
		$raw = $this->request->getParam($name, null);
		if ($raw === null) {
			return $default;
		}
		// form-encoded "false" is a string, not false (api-security §4)
		if (is_string($raw)) {
			return in_array(strtolower($raw), ['1', 'true', 'yes', 'on'], true);
		}
		return (bool)$raw;
	}

	protected function arrayParam(string $name): array
	{
		$raw = $this->request->getParam($name, []);
		return is_array($raw) ? $raw : [];
	}

	protected function json(array $data, int $status = 200): JSONResponse
	{
		return new JSONResponse($data, $status);
	}
}
