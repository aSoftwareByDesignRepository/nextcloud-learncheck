<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * Learner-exclusion contract (§12.5.3, NN-11): the AI surface lives in
 * exactly one controller namespace, every /ai/* route is gated, and the
 * companion API exposes zero AI routes — structurally, not by policy.
 */
final class AiSurfaceContractTest extends TestCase
{
	private const APP = __DIR__ . '/../../..';

	private function routesFile(): string
	{
		$src = file_get_contents(self::APP . '/appinfo/routes.php');
		self::assertIsString($src);
		return $src;
	}

	public function testCompanionApiExposesNoAiRoutes(): void
	{
		$routes = $this->routesFile();
		// Companion namespace (/companion/*) must never route to aiApi.
		preg_match_all("/'url'\s*=>\s*'([^']*\/companion\/[^']*)'[^,]*,?\s*/", $routes, $m);
		foreach ($m[1] as $url) {
			$this->assertStringNotContainsString('/ai/', $url);
		}
		$companionSection = substr($routes, (int)strpos($routes, 'companionApi#'));
		$this->assertStringNotContainsString('aiApi#', $companionSection);
	}

	public function testCompanionControllerNeverTouchesAi(): void
	{
		$src = file_get_contents(self::APP . '/lib/Controller/CompanionApiController.php');
		self::assertIsString($src);
		$this->assertStringNotContainsString('AiAssistService', $src);
		$this->assertStringNotContainsString('TaskProcessing', $src);
		$this->assertStringNotContainsString('Aijob', $src);
	}

	public function testEveryAiRouteIsSessionGatedNotPublic(): void
	{
		$routes = $this->routesFile();
		preg_match_all("/'name'\s*=>\s*'aiApi#(\w+)'/", $routes, $m);
		$this->assertNotEmpty($m[1], 'aiApi routes must exist');
		$controller = file_get_contents(self::APP . '/lib/Controller/AiApiController.php');
		self::assertIsString($controller);
		foreach ($m[1] as $method) {
			// Every routed method must carry NoAdminRequired → session
			// auth via AppAccessMiddleware; PublicPage must never appear.
			$this->assertMatchesRegularExpression(
				'/NoAdminRequired\]\s*\n\s*public function ' . preg_quote($method, '/') . '\s*\(/',
				$controller,
				"aiApi#{$method} must be session-gated"
			);
		}
		$this->assertStringNotContainsString('PublicPage', $controller);
	}

	public function testEveryAiRouteUsesTheSelfGatingSubmitService(): void
	{
		$controller = file_get_contents(self::APP . '/lib/Controller/AiApiController.php');
		self::assertIsString($controller);
		// status() exposes availability only; every mutating route delegates to
		// submit(), which is itself gated. Controller-local gate calls are not
		// the security boundary and must not be required for safety.
		foreach (['draft', 'improve', 'reviewAssist', 'summary'] as $method) {
			$start = strpos($controller, 'public function ' . $method . '(');
			$this->assertIsInt($start, $method . ' must exist');
			$next = strpos($controller, "\n\tpublic function ", $start + 1);
			$body = substr($controller, $start, $next === false ? 1200 : $next - $start);
			$this->assertStringContainsString('->submit(', $body, "{$method} must delegate to the self-gating submit service");
		}

		$service = file_get_contents(self::APP . '/lib/Service/AiAssistService.php');
		self::assertIsString($service);
		$submitPos = strpos($service, 'public function submit(');
		self::assertIsInt($submitPos);
		$submitBody = substr((string)$service, $submitPos, 1800);
		$this->assertLessThan(strpos($submitBody, 'buildInput('), strpos($submitBody, 'gate($uid, $kind)'));
		$this->assertLessThan(strpos($submitBody, 'buildPrompt('), strpos($submitBody, 'buildInput('));
		$this->assertStringContainsString('insertJobReservingBudgets(', $submitBody);
	}

	public function testAcceptedDraftsCarryProvenance(): void
	{
		$service = file_get_contents(self::APP . '/lib/Service/QuestionService.php');
		self::assertIsString($service);
		$this->assertStringContainsString('setAiSourced', $service);
		$this->assertStringContainsString('setSourceRef', $service);
	}
}
