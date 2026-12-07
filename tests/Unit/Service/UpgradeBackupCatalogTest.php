<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Service\UpgradeBackupCatalog;
use PHPUnit\Framework\TestCase;

final class UpgradeBackupCatalogTest extends TestCase
{
	public function testSortedRestoreTablesAppendsUnknownTables(): void
	{
		$ordered = UpgradeBackupCatalog::sortedRestoreTables(['extra_table']);

		self::assertSame(['extra_table'], $ordered);
	}

	public function testClampMaxSnapshots(): void
	{
		self::assertSame(1, UpgradeBackupCatalog::clampMaxSnapshots(0));
		self::assertSame(5, UpgradeBackupCatalog::clampMaxSnapshots(5));
		self::assertSame(20, UpgradeBackupCatalog::clampMaxSnapshots(999));
	}

	public function testBackupTablesAlignWithUninstallList(): void
	{
		$uninstall = \OCA\LearnCheck\Repair\UninstallDropTables::TABLES;
		sort($uninstall);
		$backup = UpgradeBackupCatalog::BACKUP_TABLES;
		sort($backup);
		self::assertSame(
			$uninstall,
			$backup,
			'learncheck: upgrade backup and uninstall table lists must match.',
		);
	}

	public function testSchedulerTransitionFactsAreBackedUpRestoredAndUninstalled(): void
	{
		self::assertContains('lrc_cardtrans', UpgradeBackupCatalog::BACKUP_TABLES);
		self::assertContains('lrc_cardtrans', UpgradeBackupCatalog::RESTORE_TABLE_ORDER);
		self::assertContains('lrc_cardtrans', \OCA\LearnCheck\Repair\UninstallDropTables::TABLES);
		self::assertContains('lrc_cardtrans', \OCA\LearnCheck\Repair\SchemaTableCatalog::EXPECTED_TABLES);
	}
}
