<?php

declare(strict_types=1);

/**
 * Catch-all JSON envelope for LearnCheck API/JSON surfaces. Without this an
 * unexpected Throwable escapes to core's HTML 500 page and API clients
 * (companion fetch, web LRC.api) cannot parse the failure.
 *
 * Registered FIRST in Application::register() so the dispatcher's
 * reverse-order afterException iteration consults it LAST — typed middleware
 * handles its own exceptions before it.
 */

namespace OCA\LearnCheck\Middleware;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\ValidationException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

class ApiExceptionMiddleware extends Middleware
{
	public function __construct(
		private readonly IRequest $request,
		private readonly IFactory $l10nFactory,
		private readonly LoggerInterface $logger,
	) {
	}

	public function afterException($controller, $methodName, \Exception $exception): JSONResponse
	{
		if (!$this->isJsonSurface($this->normalizedPath())) {
			throw $exception;
		}

		$l = $this->l10nFactory->get('learncheck');

		if ($exception instanceof DomainException) {
			if ($exception instanceof ValidationException) {
				// Field names only — validation messages are stable keys, user
				// input values must not reach logs (spec §7 observability/PII).
				$this->logger->info('learncheck validation failed', [
					'app' => 'learncheck',
					'path' => $this->normalizedPath(),
					'error_code' => $exception->getErrorCode(),
					'fields' => array_keys($exception->getFields()),
				]);
			}
			$message = $l->t($exception->getMessage());
			$fields = [];
			foreach ($exception->getFields() as $field => $fieldMessage) {
				$fields[$field] = $l->t($fieldMessage);
			}
			$body = [
				'ok' => false,
				'error' => [
					'code' => $exception->getErrorCode(),
					'message' => $message,
				],
				'error_code' => $exception->getErrorCode(),
			];
			if ($fields !== []) {
				$body['error']['fields'] = $fields;
				$body['fields'] = $fields;
			}
			return new JSONResponse($body, $exception->getHttpStatus());
		}

		$this->logger->error('LearnCheck API request failed', [
			'app' => 'learncheck',
			'exception' => $exception,
		]);

		$message = $l->t('An error occurred');
		return new JSONResponse([
			'ok' => false,
			'error' => [
				'code' => 'internal_error',
				'message' => $message,
			],
			'error_code' => 'internal_error',
			'message' => $message,
		], Http::STATUS_INTERNAL_SERVER_ERROR);
	}

	private function isJsonSurface(string $path): bool
	{
		if (str_contains($path, '/api/') || str_starts_with($path, '/s/') || str_starts_with($path, '/verify/')) {
			return true;
		}
		$accept = strtolower((string)$this->request->getHeader('Accept'));
		return str_contains($accept, 'application/json') || str_contains($accept, '+json');
	}

	private function normalizedPath(): string
	{
		$path = (string)$this->request->getPathInfo();
		$path = rawurldecode($path);
		$path = preg_replace('#/+#', '/', $path) ?? $path;
		foreach (['/index.php/apps/learncheck', '/apps/learncheck'] as $prefix) { // urlgate:ok — path matching, not URL emission
			if ($path === $prefix) {
				return '/';
			}
			if (str_starts_with($path, $prefix . '/')) {
				$rest = substr($path, strlen($prefix));
				return $rest === '' ? '/' : $rest;
			}
		}
		return $path === '' ? '/' : $path;
	}
}
