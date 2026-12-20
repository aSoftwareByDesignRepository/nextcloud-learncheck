<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\ConfigTransfer;

use OCA\LearnCheck\ConfigTransfer\TransferHooks;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\UpgradeBackupService;
use Psr\Log\LoggerInterface;
use Test\TestCase;

/**
 * TransferService holds UpgradeBackupService::LOCK_KEY shared for the whole
 * apply. The pre-replace snapshot must therefore run under that lock instead
 * of re-acquiring it exclusively (not reentrant, shared cannot upgrade).
 */
final class TransferHooksSnapshotTest extends TestCase
{
	public function testSafetySnapshotUsesTheAlreadyHeldLock(): void
	{
		$backups = $this->createMock(UpgradeBackupService::class);
		$backups->expects($this->never())->method('createSnapshot');
		$backups->expects($this->once())
			->method('createSnapshotWithoutLock')
			->with('pre-transfer-replace-1')
			->willReturn(['id' => 'snap1', 'manifest' => []]);
		$hooks = new TransferHooks(
			$this->createMock(AccessControlService::class),
			$backups,
			$this->createMock(LoggerInterface::class),
		);
		self::assertSame('snap1', $hooks->createSafetySnapshot('pre-transfer-replace-1'));
	}
}
