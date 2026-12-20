<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\ConfigTransfer\TransferReceiptStore;
use OCA\LearnCheck\Controller\PageController;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\DemoSeedService;
use OCA\LearnCheck\Service\LicenseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use Test\TestCase;

/**
 * FM-05 behavioural gate: the privacy settings section is reachable for
 * non-admins (GDPR export must never become unreachable — NN-04), every
 * other settings section stays admin-only, and the admin form mount flag
 * is only set for admins.
 */
final class PageControllerPrivacyGateTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists('OC', false)) {
			self::markTestSkipped('Needs a booted Nextcloud container (run in Docker)');
		}
	}

	private function controller(bool $admin): PageController
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('user1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text): string => $text);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/learncheck/x');

		$access = $this->createMock(AccessControlService::class);
		$access->method('isAppAdmin')->willReturn($admin);
		$access->method('roleOf')->willReturn($admin ? 'admin' : 'learner');

		$preferences = $this->createMock(PreferenceService::class);
		$preferences->method('all')->willReturn([]);

		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturn('');
		$config->method('getSystemValue')->willReturn('en');

		return new PageController(
			$this->createMock(IRequest::class),
			$urlGenerator,
			$session,
			$access,
			$this->createMock(IInitialState::class),
			$l,
			$this->createMock(DemoSeedService::class),
			$this->createMock(AttemptService::class),
			$this->createMock(ModuleService::class),
			$this->createMock(CourseService::class),
			$this->createMock(SettingsService::class),
			$preferences,
			$this->createMock(LicenseService::class),
			$config,
			$this->createMock(TransferReceiptStore::class),
		);
	}

	public function testLearnerReachesPrivacySectionExportOnly(): void
	{
		$response = $this->controller(false)->settings('privacy');
		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertFalse($response->getParams()['privacyAdmin']);
		$this->assertSame('Privacy', $response->getParams()['pageTitle']);
	}

	public function testLearnerDeniedOtherSections(): void
	{
		foreach (['general', 'access', 'gamification', 'ai', 'integrations', 'transfer'] as $section) {
			$this->assertInstanceOf(
				RedirectResponse::class,
				$this->controller(false)->settings($section),
				'learner must be denied settings section ' . $section
			);
		}
	}

	public function testAdminGetsAdminMountFlag(): void
	{
		$response = $this->controller(true)->settings('privacy');
		$this->assertInstanceOf(TemplateResponse::class, $response);
		$this->assertTrue($response->getParams()['privacyAdmin']);
		$this->assertSame('Settings', $response->getParams()['pageTitle']);
	}
}
