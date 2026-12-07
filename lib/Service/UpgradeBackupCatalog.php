<?php

declare(strict_types=1);

/**
 * Tables and app-data paths included in pre-update upgrade backups.
 *
 * SPDX-FileCopyrightText: 2026 Nextcloud DB-Standards (auto-generated)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Regenerate via:
 *     php scripts/sync-upgrade-backup.php --app=learncheck
 */
namespace OCA\LearnCheck\Service;

final class UpgradeBackupCatalog
{
	public const APP_ID = 'learncheck';

	public const FORMAT_VERSION = 1;

	public const APPDATA_ROOT = 'upgrade-backups';

	/** @var list<string> App-data folder names (under appdata_<instance>/learncheck/) to include in snapshots. */
	public const APPDATA_FOLDERS = [

	];

	public const CONFIG_MAX_SNAPSHOTS = 'upgrade_backup_max_snapshots';

	public const CONFIG_LAST_SNAPSHOT_ID = 'upgrade_backup_last_snapshot_id';

	public const DEFAULT_MAX_SNAPSHOTS = 5;

	public const MAX_SNAPSHOTS_LIMIT = 20;

	/** @var list<string> */
	public const BACKUP_TABLES = [
		'lrc_aijob',
		'lrc_aiusage',
		'lrc_anonattempt',
		'lrc_anonresp',
		'lrc_assignee',
		'lrc_assignment',
		'lrc_attempt',
		'lrc_attempt_event',
		'lrc_attempt_proj',
		'lrc_attsnap',
		'lrc_bprint',
		'lrc_cardstate',
		'lrc_cardtrans',
		'lrc_completion',
		'lrc_course',
		'lrc_daily',
		'lrc_extgate',
		'lrc_import',
		'lrc_leaderoptin',
		'lrc_ledger',
		'lrc_media',
		'lrc_miscon',
		'lrc_modprog',
		'lrc_module',
		'lrc_objective',
		'lrc_objlink',
		'lrc_objmast',
		'lrc_objprereq',
		'lrc_obligation',
		'lrc_pool',
		'lrc_pref',
		'lrc_pubshare',
		'lrc_qflag',
		'lrc_question',
		'lrc_response',
		'lrc_review',
		'lrc_seat',
		'lrc_share',
		'lrc_studyplan',
		'lrc_syncevent',
	];

	/** @var list<string> */
	public const RESTORE_TABLE_ORDER = [
		'lrc_aijob',
		'lrc_aiusage',
		'lrc_anonattempt',
		'lrc_anonresp',
		'lrc_assignee',
		'lrc_assignment',
		'lrc_attempt',
		'lrc_attempt_event',
		'lrc_attempt_proj',
		'lrc_attsnap',
		'lrc_bprint',
		'lrc_cardstate',
		'lrc_cardtrans',
		'lrc_completion',
		'lrc_course',
		'lrc_daily',
		'lrc_extgate',
		'lrc_import',
		'lrc_leaderoptin',
		'lrc_ledger',
		'lrc_media',
		'lrc_miscon',
		'lrc_modprog',
		'lrc_module',
		'lrc_objective',
		'lrc_objlink',
		'lrc_objmast',
		'lrc_objprereq',
		'lrc_obligation',
		'lrc_pool',
		'lrc_pref',
		'lrc_pubshare',
		'lrc_qflag',
		'lrc_question',
		'lrc_response',
		'lrc_review',
		'lrc_seat',
		'lrc_share',
		'lrc_studyplan',
		'lrc_syncevent',
	];

	public static function isBackupTable(string $table): bool
	{
		return in_array($table, self::BACKUP_TABLES, true);
	}

	public static function clampMaxSnapshots(int $requested): int
	{
		return max(1, min(self::MAX_SNAPSHOTS_LIMIT, $requested));
	}

	/**
	 * @return list<string>
	 */
	public static function existingBackupTables(callable $tableExists): array
	{
		$existing = [];
		foreach (self::BACKUP_TABLES as $table) {
			if ($tableExists($table)) {
				$existing[] = $table;
			}
		}

		return $existing;
	}

	/**
	 * @param list<string> $presentTables
	 * @return list<string>
	 */
	public static function sortedRestoreTables(array $presentTables): array
	{
		$present = array_fill_keys($presentTables, true);
		$ordered = [];
		foreach (self::RESTORE_TABLE_ORDER as $table) {
			if (isset($present[$table])) {
				$ordered[] = $table;
			}
		}

		foreach ($presentTables as $table) {
			if (!in_array($table, $ordered, true)) {
				$ordered[] = $table;
			}
		}

		return $ordered;
	}
}
