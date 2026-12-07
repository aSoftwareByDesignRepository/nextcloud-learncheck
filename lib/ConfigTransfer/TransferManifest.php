<?php

declare(strict_types=1);

/**
 * LearnCheck transfer manifest — every appconfig key and every lrc_* table
 * classified exactly once (gate: scripts/check-config-transfer-manifest.py).
 */

namespace OCA\LearnCheck\ConfigTransfer;

final class TransferManifest extends AbstractTransferManifest
{
	private const SCHEMA_VERSION = 1;

	public function schemaVersion(): int
	{
		return self::SCHEMA_VERSION;
	}

	/** @return array<string,array> */
	public function keys(): array
	{
		return self::normaliseKeys([
			// ── access door / role policy — app-local in LearnCheck ──
			'access_mode' => ['class' => 'plain', 'security' => true, 'section' => 'access'],
			'access_allowed_user_ids' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'uid_list_json'], 'section' => 'access'],
			'access_allowed_group_ids' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'gid_list_json'], 'section' => 'access'],
			'app_admin_user_ids' => ['class' => 'plain', 'security' => true, 'refs' => ['kind' => 'uid_list_json'], 'section' => 'access'],
			'authors_group_id' => ['class' => 'gid-ref', 'security' => true, 'section' => 'access'],
			'managers_group_id' => ['class' => 'gid-ref', 'security' => true, 'section' => 'access'],
			'admins_group_id' => ['class' => 'gid-ref', 'security' => true, 'section' => 'access'],

			// ── learning behaviour / gamification ──
			'gamification_enabled' => ['class' => 'plain', 'section' => 'gamification'],
			'streaks_enabled' => ['class' => 'plain', 'section' => 'gamification'],
			'xp_badges_enabled' => ['class' => 'plain', 'section' => 'gamification'],
			'leaderboards_enabled' => ['class' => 'plain', 'security' => true, 'section' => 'gamification'],
			'offline_sync_allowed' => ['class' => 'plain', 'security' => true, 'section' => 'general'],
			'exam_grace_seconds' => ['class' => 'plain', 'section' => 'general'],
			'flag_daily_cap' => ['class' => 'plain', 'section' => 'general'],
			'seed_demo' => ['class' => 'plain', 'section' => 'general'],
			'pack_max_questions' => ['class' => 'plain', 'section' => 'general'],
			'editor_default' => ['class' => 'plain', 'section' => 'general'],

			// ── AI assist — the master flag and its recorded acknowledgement
			//    are policy state; provider configuration stays platform-owned. ──
			'ai_master_enabled' => ['class' => 'plain', 'security' => true, 'section' => 'ai'],
			'ai_ack_uid' => ['class' => 'uid-ref', 'security' => true, 'section' => 'ai'],
			'ai_ack_at' => ['class' => 'plain', 'security' => true, 'section' => 'ai'],
			'ai_ack_version' => ['class' => 'plain', 'security' => true, 'section' => 'ai'],
			'ai_feat_draft' => ['class' => 'plain', 'section' => 'ai'],
			'ai_feat_improve' => ['class' => 'plain', 'section' => 'ai'],
			'ai_feat_review_assist' => ['class' => 'plain', 'section' => 'ai'],
			'ai_feat_summary' => ['class' => 'plain', 'section' => 'ai'],
			'ai_user_daily_cap' => ['class' => 'plain', 'section' => 'ai'],
			'ai_instance_daily_budget' => ['class' => 'plain', 'section' => 'ai'],
			'ai_counters_json' => 'internal',

			// ── privacy / content policy ──
			'public_shares_enabled' => ['class' => 'plain', 'security' => true, 'section' => 'privacy'],
			'public_shares_disabled_at' => 'internal',
			'media_max_mb' => ['class' => 'plain', 'section' => 'privacy'],
			'allow_external_media' => ['class' => 'plain', 'security' => true, 'section' => 'privacy'],
			'response_retention_months' => ['class' => 'plain', 'security' => true, 'section' => 'privacy'],
			'anon_retention_months' => ['class' => 'plain', 'security' => true, 'section' => 'privacy'],
			'integrations_json' => ['class' => 'plain', 'security' => true, 'section' => 'integrations'],

			// ── secrets and instance-bound license state — never ordinary wire data ──
			'cert_sign_secret' => ['class' => 'secret', 'section' => 'general'],
			'cert_sign_public' => ['class' => 'secret', 'section' => 'general'],
			'license_state_json' => 'internal',
			'license_key' => ['class' => 'secret', 'section' => 'general'],

			// ── internal bookkeeping — never transferred ──
			'seeded_once' => 'internal',
			'upgrade_backup_last_snapshot_id' => 'internal',
			'upgrade_backup_max_snapshots' => 'internal',
			'uninstall_repair_pass' => 'internal',
			'transfer_receipts' => 'internal',
			'transfer_job_state' => 'internal',
			'transfer_last_import_at' => 'internal',
		]);
	}

	/** @return array<string,array> */
	public function tables(): array
	{
		return self::normaliseTables([
			// ══ learning catalog / authored content ══
			'lrc_course' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['owner_uid', 'title', 'created_at'],
				'uid_ref' => ['owner_uid'],
				'env_columns' => ['media_file_id']],
			'lrc_pool' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['course_id', 'title', 'position'],
				'fk' => ['course_id' => 'lrc_course'], 'depends_on' => ['lrc_course']],
			'lrc_module' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['course_id', 'position', 'kind', 'title'],
				'fk' => ['course_id' => 'lrc_course', 'ref_pool_id' => 'lrc_pool'],
				'depends_on' => ['lrc_course', 'lrc_pool']],
			'lrc_question' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['pool_id', 'position', 'type'],
				'fk' => ['pool_id' => 'lrc_pool'], 'depends_on' => ['lrc_pool'],
				'env_columns' => ['media_file_id']],
			'lrc_objective' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['course_id', 'title'],
				'fk' => ['course_id' => 'lrc_course'], 'fk_late' => ['parent_objective_id' => 'lrc_objective'],
				'depends_on' => ['lrc_course']],
			'lrc_objlink' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['objective_id', 'target_type', 'target_id'],
				'pk' => ['objective_id', 'target_type', 'target_id'],
				'fk' => ['objective_id' => 'lrc_objective', 'course_id' => 'lrc_course'],
				'depends_on' => ['lrc_objective']],
			'lrc_objprereq' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['objective_id', 'prereq_objective_id'],
				'pk' => ['objective_id', 'prereq_objective_id'],
				'fk' => ['objective_id' => 'lrc_objective', 'prereq_objective_id' => 'lrc_objective', 'course_id' => 'lrc_course'],
				'depends_on' => ['lrc_objective']],
			'lrc_miscon' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['course_id', 'code'],
				'fk' => ['course_id' => 'lrc_course', 'objective_id' => 'lrc_objective'],
				'depends_on' => ['lrc_course', 'lrc_objective']],
			'lrc_share' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['course_id', 'target_type', 'target_id', 'role'],
				'fk' => ['course_id' => 'lrc_course'], 'depends_on' => ['lrc_course']],
			'lrc_extgate' => ['class' => 'catalog', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['kind', 'ext_ref', 'course_id'],
				'fk' => ['course_id' => 'lrc_course'], 'depends_on' => ['lrc_course']],

			// ══ assignment configuration and targeting ══
			'lrc_assignment' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['course_id', 'title', 'available_from', 'due_at'],
				'fk' => ['course_id' => 'lrc_course'], 'depends_on' => ['lrc_course'],
				'uid_ref' => ['creator_uid']],
			'lrc_assignee' => ['class' => 'business', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['assignment_id', 'target_type', 'target_id'],
				'pk' => ['assignment_id', 'target_type', 'target_id'],
				'fk' => ['assignment_id' => 'lrc_assignment'], 'depends_on' => ['lrc_assignment']],

			// ══ learner state and compliance records ══
			'lrc_modprog' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['user_id', 'module_id'],
				'fk' => ['module_id' => 'lrc_module'], 'depends_on' => ['lrc_module'],
				'uid_ref' => ['user_id']],
			'lrc_cardstate' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['user_id', 'question_id'],
				'fk' => ['question_id' => 'lrc_question'], 'depends_on' => ['lrc_question'],
				'uid_ref' => ['user_id']],
			'lrc_pref' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['user_id', 'key'],
				'pk' => ['user_id', 'key'],
				'uid_ref' => ['user_id']],
			'lrc_leaderoptin' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['user_id', 'course_id'],
				'fk' => ['course_id' => 'lrc_course'], 'depends_on' => ['lrc_course'],
				'uid_ref' => ['user_id']],
			'lrc_studyplan' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['course_id', 'user_id'],
				'fk' => ['course_id' => 'lrc_course'], 'depends_on' => ['lrc_course'],
				'uid_ref' => ['user_id']],
			'lrc_attempt' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['user_id', 'pool_id', 'started_at', 'seed'],
				'fk' => ['pool_id' => 'lrc_pool', 'module_id' => 'lrc_module', 'assignment_id' => 'lrc_assignment'],
				'depends_on' => ['lrc_pool', 'lrc_module', 'lrc_assignment'],
				'uid_ref' => ['user_id']],
			'lrc_attempt_proj' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['attempt_id'],
				'fk' => ['attempt_id' => 'lrc_attempt'], 'depends_on' => ['lrc_attempt'],
				'uid_ref' => ['open_user_id'], 'uid_ref_nullable' => ['open_user_id']],
			'lrc_attsnap' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['attempt_id', 'question_id'],
				'pk' => ['attempt_id', 'question_id'],
				'fk' => ['attempt_id' => 'lrc_attempt', 'question_id' => 'lrc_question'],
				'depends_on' => ['lrc_attempt', 'lrc_question']],
			'lrc_response' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['attempt_id', 'question_id', 'client_uuid'],
				'fk' => ['attempt_id' => 'lrc_attempt', 'question_id' => 'lrc_question'],
				'depends_on' => ['lrc_attempt', 'lrc_question'],
				'uid_ref' => ['user_id']],
			'lrc_review' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['response_id'],
				'fk' => ['response_id' => 'lrc_response'], 'depends_on' => ['lrc_response'],
				'uid_ref' => ['reviewer_uid']],
			'lrc_qflag' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['question_id', 'user_id', 'created_at', 'response_id'],
				'fk' => ['question_id' => 'lrc_question', 'response_id' => 'lrc_response'],
				'depends_on' => ['lrc_question', 'lrc_response'],
				'uid_ref' => ['user_id']],
			'lrc_completion' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['user_id', 'course_id', 'assignment_id', 'issued_at', 'content_hash'],
				'fk' => ['assignment_id' => 'lrc_assignment', 'course_id' => 'lrc_course'],
				'depends_on' => ['lrc_assignment', 'lrc_course'],
				'uid_ref' => ['user_id']],
			'lrc_obligation' => ['class' => 'user-data', 'strategy' => 'upsert-natural-key',
				'natural_key' => ['assignment_id', 'user_id', 'window_start'],
				'pk' => ['assignment_id', 'user_id', 'window_start'],
				'fk' => ['assignment_id' => 'lrc_assignment'],
				'fk_late' => ['completion_id' => 'lrc_completion'],
				'depends_on' => ['lrc_assignment', 'lrc_completion'],
				'uid_ref' => ['user_id', 'waived_by'], 'uid_ref_nullable' => ['waived_by']],

			// ══ internal / derived / log / credential-bound — NEVER transferred ══
			'lrc_attempt_event' => ['class' => 'log'],
			'lrc_cardtrans' => ['class' => 'log'],
			'lrc_ledger' => ['class' => 'log'],
			'lrc_import' => ['class' => 'log'],
			'lrc_aijob' => ['class' => 'log'],
			'lrc_aiusage' => ['class' => 'internal'],
			'lrc_syncevent' => ['class' => 'internal'],
			'lrc_daily' => ['class' => 'derived'],
			'lrc_objmast' => ['class' => 'derived'],
			'lrc_bprint' => ['class' => 'derived'],
			'lrc_media' => ['class' => 'internal'],
			'lrc_pubshare' => ['class' => 'internal'],
			'lrc_anonattempt' => ['class' => 'internal'],
			'lrc_anonresp' => ['class' => 'internal'],
			'lrc_seat' => ['class' => 'internal'],
		]);
	}
}
