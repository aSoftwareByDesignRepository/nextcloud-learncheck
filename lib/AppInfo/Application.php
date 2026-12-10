<?php

declare(strict_types=1);

namespace OCA\LearnCheck\AppInfo;

use OCA\LearnCheck\Capabilities;
use OCA\LearnCheck\Event\CardStateChangedEvent;
use OCA\LearnCheck\Listener\StudyPlanCardStateListener;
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
use OCA\LearnCheck\Repair\VerifyDeployedTree;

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
		$context->registerService(VerifyDeployedTree::class, function ($c): VerifyDeployedTree {
			return new VerifyDeployedTree();
		});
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
		$context->registerEventListener(CardStateChangedEvent::class, StudyPlanCardStateListener::class);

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

		// ── Spaced repetition (explicit factories pin optional scheduler/history
		//    dependencies; autowiring nullable constructor arguments is not a DI contract) ──
		$context->registerService(\OCA\LearnCheck\Service\FsrsLiteScheduler::class, function ($c): \OCA\LearnCheck\Service\FsrsLiteScheduler {
			return new \OCA\LearnCheck\Service\FsrsLiteScheduler($c->get(\OCA\LearnCheck\Db\CardtransitionMapper::class));
		});
		$context->registerService(\OCA\LearnCheck\Service\CardStateService::class, function ($c): \OCA\LearnCheck\Service\CardStateService {
			return new \OCA\LearnCheck\Service\CardStateService(
				$c->get(\OCA\LearnCheck\Db\CardstateMapper::class),
				$c->get(\OCA\LearnCheck\Db\QuestionMapper::class),
				$c->get(\OCA\LearnCheck\Db\PoolMapper::class),
				$c->get(\OCA\LearnCheck\Service\ModuleService::class),
				$c->get(\OCA\LearnCheck\Service\LeitnerScheduler::class),
				$c->get(\OCA\LearnCheck\Service\UserClock::class),
				$c->get(\OCP\EventDispatcher\IEventDispatcher::class),
				$c->get(LoggerInterface::class),
				$c->get(\OCA\LearnCheck\Service\FsrsLiteScheduler::class),
				$c->get(\OCA\LearnCheck\Db\PrefMapper::class),
				$c->get(\OCA\LearnCheck\Db\AttemptMapper::class),
				$c->get(IDBConnection::class),
				$c->get(\OCA\LearnCheck\Db\CardtransitionMapper::class),
			);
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

		// ── Config & data transfer (test → production) ──────────────────
		$context->registerService(\OCA\LearnCheck\ConfigTransfer\TransferManifest::class, fn () => new \OCA\LearnCheck\ConfigTransfer\TransferManifest());
		$context->registerService(\OCA\LearnCheck\ConfigTransfer\TransferHooks::class, function ($c): \OCA\LearnCheck\ConfigTransfer\TransferHooks {
			return new \OCA\LearnCheck\ConfigTransfer\TransferHooks(
				$c->get(AccessControlService::class),
				$c->get(UpgradeBackupService::class),
				$c->get(LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\LearnCheck\ConfigTransfer\TransferPendingStore::class, function ($c): \OCA\LearnCheck\ConfigTransfer\TransferPendingStore {
			return new \OCA\LearnCheck\ConfigTransfer\TransferPendingStore(
				$c->get(IRootFolder::class),
				$c->get(IConfig::class),
				'learncheck',
				$c->get(LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\LearnCheck\ConfigTransfer\TransferReceiptStore::class, function ($c): \OCA\LearnCheck\ConfigTransfer\TransferReceiptStore {
			return new \OCA\LearnCheck\ConfigTransfer\TransferReceiptStore(
				$c->get(IConfig::class),
				'learncheck',
			);
		});
		$context->registerService(\OCA\LearnCheck\ConfigTransfer\TransferService::class, function ($c): \OCA\LearnCheck\ConfigTransfer\TransferService {
			return new \OCA\LearnCheck\ConfigTransfer\TransferService(
				$c->get(IDBConnection::class),
				$c->get(IConfig::class),
				$c->get(\OCP\IUserManager::class),
				$c->get(IGroupManager::class),
				$c->get(IRootFolder::class),
				$c->get(IAppManager::class),
				$c->get(ILockingProvider::class),
				$c->get(\OCP\IURLGenerator::class),
				$c->get(LoggerInterface::class),
				$c->get(\OCA\LearnCheck\ConfigTransfer\TransferManifest::class),
				$c->get(\OCA\LearnCheck\ConfigTransfer\TransferHooks::class),
				$c->get(\OCA\LearnCheck\ConfigTransfer\TransferPendingStore::class),
				$c->get(\OCA\LearnCheck\ConfigTransfer\TransferReceiptStore::class),
				'learncheck',
				$c->get(\OCP\IAppConfig::class),
			);
		});
		$context->registerService(\OCA\LearnCheck\BackgroundJob\TransferApplyJob::class, function ($c): \OCA\LearnCheck\BackgroundJob\TransferApplyJob {
			return new \OCA\LearnCheck\BackgroundJob\TransferApplyJob(
				$c->get(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->get(\OCA\LearnCheck\ConfigTransfer\TransferService::class),
				$c->get(ILockingProvider::class),
				$c->get(\OCP\BackgroundJob\IJobList::class),
				$c->get(LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\LearnCheck\Controller\TransferApiController::class, function ($c): \OCA\LearnCheck\Controller\TransferApiController {
			return new \OCA\LearnCheck\Controller\TransferApiController(
				'learncheck',
				$c->get(\OCP\IRequest::class),
				$c->get(\OCA\LearnCheck\ConfigTransfer\TransferHooks::class),
				$c->get(\OCA\LearnCheck\ConfigTransfer\TransferService::class),
				$c->get(\OCP\BackgroundJob\IJobList::class),
				$c->get(\OCP\Security\Bruteforce\IThrottler::class),
				$c->get(IGroupManager::class),
				$c->get(\OCP\IUserSession::class),
				$c->get(\OCP\L10N\IFactory::class),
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
