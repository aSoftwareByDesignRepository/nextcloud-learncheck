<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Service\CompletionService;
use OCA\LearnCheck\Support\AssetRegistrar;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;

/**
 * Public certificate verification — no login, rate-limited, returns only
 * the fields a verifier needs (no learner PII beyond course+date).
 */
class VerifyController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly CompletionService $completions,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function page(string $certId): TemplateResponse
	{
		AssetRegistrar::registerStyles();
		return new TemplateResponse(Application::APP_ID, 'verify', [
			'cert_id' => $certId,
			'result' => $this->completions->verify($certId),
		], 'guest');
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function check(string $certId): JSONResponse
	{
		$r = $this->completions->verify($certId);
		return new JSONResponse($r === null ? ['valid' => false] : $r, $r === null ? 404 : 200);
	}
}
