<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud DB-Standards (auto-generated)
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Tables that must exist after learncheck's current migrations ran —
 * every table ever created minus those intentionally dropped by later
 * migrations. Schema-repair (Ensure*Schema) and schema-readiness probes
 * use EXPECTED_TABLES; uninstall drop lists use UninstallDropTables::TABLES
 * (which deliberately keeps dropped legacy tables for complete cleanup).
 *
 * Regenerate via:
 *     php scripts/check-nextcloud-db-standards.php sync-uninstall --app=learncheck
 */
namespace OCA\LearnCheck\Repair;

final class SchemaTableCatalog
{
	/** @var list<string> */
	public const EXPECTED_TABLES = [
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

	/** @var list<string> tables dropped intentionally by later migrations */
	public const DROPPED_LEGACY_TABLES = [

	];
}
