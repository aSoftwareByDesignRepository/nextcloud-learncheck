<?php

declare(strict_types=1);

namespace OCA\LearnCheck\AppInfo;

use OCA\LearnCheck\Capabilities;
use OCA\LearnCheck\Listener\UserDeletedListener;
use OCA\LearnCheck\Middleware\ApiExceptionMiddleware;
use OCA\LearnCheck\Middleware\AppAccessMiddleware;
use OCA\LearnCheck\Middleware\ClientLicenseMiddleware;
use OCA\LearnCheck\Middleware\SessionCsrfMiddleware;
use OCA\LearnCheck\Notification\Notifier;
use OCA\LearnCheck\Repair\BackupBeforeUpdate;
use OCA\LearnCheck\Repair\EnsureLearnCheckSchema;
use OCA\LearnCheck\Repair\UninstallDropTables;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\UpgradeBackupService;
use OCA\LearnCheck\Support\NavGate;
use OCP\App\IAppManager;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\Lock\ILockingProvider;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

// Bundled splitbrain/phpQRCode lives under lib/Vendor. Nextcloud only autoloads
// OCA\* classes, so map the vendored prefix locally (same family pattern as
// TourCheck; certificates must never call a third-party QR service).
spl_autoload_register(static function (string $class): void {
	$prefix = 'splitbrain\\phpQRCode\\';
	if (str_starts_with($class, $prefix)) {
		$file = __DIR__ . '/../Vendor/splitbrain/phpQRCode/'
			. str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($file)) {
			require_once $file;
		}
	}
}, true, false);

class Application extends App implements IBootstrap
{
	public const APP_ID = 'learncheck';

	public function __construct(array $urlParams = [])
	{
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void
	{
		// ── Middleware (order: exception last → consulted first) ──────
		$context->registerMiddleware(ApiExceptionMiddleware::class);
		$context->registerMiddleware(SessionCsrfMiddleware::class);
		$context->registerMiddleware(AppAccessMiddleware::class);
		$context->registerMiddleware(ClientLicenseMiddleware::class);

		// ── Platform surface ──────────────────────────────────────────
		$context->registerCapability(Capabilities::class);
		$context->registerDashboardWidget(\OCA\LearnCheck\Dashboard\DueTrainingsWidget::class);
		$context->registerSearchProvider(\OCA\LearnCheck\Search\CourseSearchProvider::class);
		$context->registerNotifierService(Notifier::class);
		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);

		// ── Upgrade backup (synced pack) ──────────────────────────────
		$context->registerService(UpgradeBackupService::class, function ($c): UpgradeBackupService {
			return new UpgradeBackupService(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(IRootFolder::class),
				$c->get(IAppManager::class),
				$c->get(ILockingProvider::class),
				$c->get(LoggerInterface::class),
			);
		});
		$context->registerService(BackupBeforeUpdate::class, function ($c): BackupBeforeUpdate {
			return new BackupBeforeUpdate($c->get(UpgradeBackupService::class));
		});

		// ── Repair steps (every repair-steps class in info.xml needs a
		//    factory — occ upgrade resolves them via the container) ─────
		$context->registerService(EnsureLearnCheckSchema::class, function ($c): EnsureLearnCheckSchema {
			return new EnsureLearnCheckSchema(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->get(IGroupManager::class),
			);
		});
		$context->registerService(UninstallDropTables::class, function ($c): UninstallDropTables {
			return new UninstallDropTables(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(IRootFolder::class),
			);
		});
	}

	public function boot(IBootContext $context): void
	{
		NavGate::register(
			$context->getAppContainer(),
			'learncheck.page.dashboard',
			'app.svg',
			'LearnCheck',
			60,
			function (string $uid, $container): bool {
				return $container->get(AccessControlService::class)->canUseApp($uid);
			}
		);
	}
}
