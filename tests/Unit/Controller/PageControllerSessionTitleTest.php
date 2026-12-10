<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\ConfigTransfer\TransferReceiptStore;
use OCA\LearnCheck\Controller\PageController;
use OCA\LearnCheck\Db\Attempt;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\DemoSeedService;
use OCA\LearnCheck\Service\LicenseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\AppFramework\Services\IInitialState;
use Test\TestCase;

/**
 * First-run usability FM-01: the session page title names the course —
 * never the bare system noun when an entity is in context.
 */
final class PageControllerSessionTitleTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		// page() registers front-end assets via the NC container
		// (AssetRegistrar → Util). Host unit runs have OCP stubs only;
		// this test executes in the Docker suite where lib/base.php loads.
		if (!class_exists('OC', false)) {
			self::markTestSkipped('Needs a booted Nextcloud container (run in Docker)');
		}
	}

	private function controller(AttemptService $attempts, ModuleService $modules, CourseService $courses): PageController
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('learner1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static function (string $text, array $params = []): string {
			foreach ($params as $i => $param) {
				$text = str_replace('%' . ($i + 1) . '$s', (string)$param, $text);
				$text = str_replace('%s', (string)$param, $text);
			}
			return $text;
		});

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/apps/learncheck/x');

		$access = $this->createMock(AccessControlService::class);
		$access->method('roleOf')->willReturn('learner');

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
			$attempts,
			$modules,
			$courses,
			$this->createMock(SettingsService::class),
			$preferences,
			$this->createMock(LicenseService::class),
			$config,
			$this->createMock(TransferReceiptStore::class),
		);
	}

	private function attemptWithModule(?int $moduleId, string $kind): Attempt
	{
		$attempt = new Attempt();
		$attempt->setId(55);
		$attempt->setModuleId($moduleId);
		$attempt->setQuizKind($kind);
		return $attempt;
	}

	public function testSessionTitleContainsCourseAndKind(): void
	{
		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('requireVisibleAttempt')->willReturn($this->attemptWithModule(6, 'practice'));
		$module = new Module();
		$module->setId(6);
		$module->setCourseId(7);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->willReturn($module);
		$course = new Course();
		$course->setId(7);
		$course->setTitle('IREB Foundation');
		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->willReturn($course);

		$response = $this->controller($attempts, $modules, $courses)->session(55);
		$this->assertSame('IREB Foundation · Practice', $response->getParams()['pageTitle']);
	}

	public function testSessionTitleExamKind(): void
	{
		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('requireVisibleAttempt')->willReturn($this->attemptWithModule(6, 'exam'));
		$module = new Module();
		$module->setId(6);
		$module->setCourseId(7);
		$modules = $this->createMock(ModuleService::class);
		$modules->method('requireModule')->willReturn($module);
		$course = new Course();
		$course->setId(7);
		$course->setTitle('IREB Foundation');
		$courses = $this->createMock(CourseService::class);
		$courses->method('get')->willReturn($course);

		$response = $this->controller($attempts, $modules, $courses)->session(55);
		$this->assertSame('IREB Foundation · Exam', $response->getParams()['pageTitle']);
	}

	public function testSessionTitleFallsBackWhenAttemptNotVisible(): void
	{
		$attempts = $this->createMock(AttemptService::class);
		$attempts->method('requireVisibleAttempt')->willThrowException(new \RuntimeException('hidden'));
		$modules = $this->createMock(ModuleService::class);
		$modules->expects($this->never())->method('requireModule');
		$courses = $this->createMock(CourseService::class);
		$courses->expects($this->never())->method('get');

		$response = $this->controller($attempts, $modules, $courses)->session(55);
		$this->assertSame('Session', $response->getParams()['pageTitle']);
	}
}
