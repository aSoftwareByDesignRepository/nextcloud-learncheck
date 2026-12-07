<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;

/**
 * LearnCheck schema v1 — spec §10.1 + forward-compat columns §10.9f/g.
 *
 * Conventions (nextcloud-db-standards):
 * - no DB-level foreign keys (logical refs only)
 * - booleans as SMALLINT 0/1 ('notnull' => true, default) — never real BOOLEAN
 * - timestamps as DATETIME; day keys as STRING(10) 'YYYY-MM-DD' (user-local day)
 * - every index/PK name ≤ 30 chars, every table name ≤ 27 logical chars
 * - idempotent: createTable/addColumn/addIndex only inside has*() guards
 */
final class LearnCheckSchema
{
	public const TABLES = [
		'lrc_course', 'lrc_module', 'lrc_modprog', 'lrc_pool', 'lrc_share',
		'lrc_question', 'lrc_media', 'lrc_attempt', 'lrc_attempt_proj', 'lrc_attempt_event',
		'lrc_attsnap', 'lrc_response', 'lrc_review', 'lrc_qflag', 'lrc_cardstate', 'lrc_cardtrans', 'lrc_assignment', 'lrc_assignee',
		'lrc_obligation', 'lrc_completion', 'lrc_ledger', 'lrc_leaderoptin',
		'lrc_pubshare', 'lrc_anonattempt', 'lrc_anonresp', 'lrc_import',
		'lrc_aijob', 'lrc_aiusage', 'lrc_extgate', 'lrc_studyplan', 'lrc_daily', 'lrc_pref',
		'lrc_seat', 'lrc_syncevent', 'lrc_objective', 'lrc_objlink', 'lrc_objprereq', 'lrc_objmast', 'lrc_bprint', 'lrc_miscon',
	];

	public static function apply(ISchemaWrapper $schema): bool
	{
		$changed = false;

		// ── lrc_course ──────────────────────────────────────────────
		if (!$schema->hasTable('lrc_course')) {
			$t = $schema->createTable('lrc_course');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 191]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('visibility', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'private']);
			$t->addColumn('media_file_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('path_mode', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'free']);
			$t->addColumn('cert_track', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('cert_validity_months', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('published', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('adaptive_practice', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('interleave', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('gamification_off', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('leaderboard_on', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('team_circle_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('source_ref', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_course_pk');
			$t->addIndex(['owner_uid'], 'lrc_course_owner');
			$t->addIndex(['visibility', 'published'], 'lrc_course_vis');
			$changed = true;
		} else {
			$t = $schema->getTable('lrc_course');
			if (!$t->hasColumn('team_circle_id')) {
				$t->addColumn('team_circle_id', Types::STRING, ['notnull' => false, 'length' => 64]);
				$changed = true;
			}
		}

		// ── lrc_module ──────────────────────────────────────────────
		if (!$schema->hasTable('lrc_module')) {
			$t = $schema->createTable('lrc_module');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('ref_pool_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 191]);
			$t->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('payload_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('min_dwell_seconds', Types::INTEGER, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('required', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('pretest', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('source_ref', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('last_edited_mode', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_module_pk');
			$t->addIndex(['course_id', 'position'], 'lrc_module_course');
			$t->addIndex(['source_ref'], 'lrc_module_srcref');
			$changed = true;
		} else {
			$t = $schema->getTable('lrc_module');
			if (!$t->hasColumn('source_ref')) {
				$t->addColumn('source_ref', Types::STRING, ['notnull' => false, 'length' => 191]);
				$t->addIndex(['source_ref'], 'lrc_module_srcref');
				$changed = true;
			}
			if (!$t->hasColumn('last_edited_mode')) {
				$t->addColumn('last_edited_mode', Types::STRING, ['notnull' => false, 'length' => 16]);
				$changed = true;
			}
		}

		// ── lrc_modprog ─────────────────────────────────────────────
		if (!$schema->hasTable('lrc_modprog')) {
			$t = $schema->createTable('lrc_modprog');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('module_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'locked']);
			$t->addColumn('dwell_seconds', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$t->addColumn('completed_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_modprog_pk');
			$t->addUniqueIndex(['user_id', 'module_id'], 'lrc_modprog_uq');
			$t->addIndex(['module_id'], 'lrc_modprog_mod');
			$changed = true;
		}

		// ── lrc_pool ────────────────────────────────────────────────
		if (!$schema->hasTable('lrc_pool')) {
			$t = $schema->createTable('lrc_pool');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 191]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('recall_first', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('feedback', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'immediate']);
			$t->addColumn('session_cap', Types::INTEGER, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('source_ref', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_pool_pk');
			$t->addIndex(['course_id', 'position'], 'lrc_pool_course');
			$t->addIndex(['source_ref'], 'lrc_pool_srcref');
			$changed = true;
		} else {
			$t = $schema->getTable('lrc_pool');
			if (!$t->hasColumn('source_ref')) {
				$t->addColumn('source_ref', Types::STRING, ['notnull' => false, 'length' => 191]);
				$t->addIndex(['source_ref'], 'lrc_pool_srcref');
				$changed = true;
			}
		}

		// ── lrc_share ───────────────────────────────────────────────
		if (!$schema->hasTable('lrc_share')) {
			$t = $schema->createTable('lrc_share');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('target_type', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('target_id', Types::STRING, ['notnull' => true, 'length' => 191]);
			$t->addColumn('role', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'view']);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_share_pk');
			$t->addIndex(['course_id'], 'lrc_share_course');
			$t->addIndex(['target_type', 'target_id'], 'lrc_share_target');
			$changed = true;
		}

		// ── lrc_question ────────────────────────────────────────────
		if (!$schema->hasTable('lrc_question')) {
			$t = $schema->createTable('lrc_question');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('pool_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('stem', Types::TEXT, ['notnull' => true]);
			$t->addColumn('media_file_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('payload', Types::TEXT, ['notnull' => true]);
			$t->addColumn('explanation', Types::TEXT, ['notnull' => false]);
			$t->addColumn('mnemonic', Types::TEXT, ['notnull' => false]);
			$t->addColumn('tags', Types::TEXT, ['notnull' => false]);
			$t->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('active', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('ai_sourced', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('source_ref', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_question_pk');
			$t->addIndex(['pool_id', 'active', 'position'], 'lrc_question_pool');
			$changed = true;
		}

		// ── lrc_media ───────────────────────────────────────────────
		if (!$schema->hasTable('lrc_media')) {
			$t = $schema->createTable('lrc_media');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('alt_text', Types::STRING, ['notnull' => true, 'length' => 500]);
			$t->addColumn('transcript', Types::TEXT, ['notnull' => false]);
			$t->addColumn('mime', Types::STRING, ['notnull' => true, 'length' => 127]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_media_pk');
			$t->addIndex(['file_id'], 'lrc_media_file');
			$t->addIndex(['owner_uid'], 'lrc_media_owner');
			$changed = true;
		}

		// ── lrc_attempt (immutable start fact, NN-02) ───────────────
		// Current state lives in lrc_attempt_proj; lifecycle transitions live in
		// lrc_attempt_event. Legacy pre-refactor installs may still physically carry
		// state/score/passed/submitted_at until Version1003 drops them after the
		// projection backfill. The mapper never reads or writes those legacy columns.
		if (!$schema->hasTable('lrc_attempt')) {
			$t = $schema->createTable('lrc_attempt');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('quiz_kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('pool_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('module_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('assignment_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('started_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('expires_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('seed', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('question_ids', Types::TEXT, ['notnull' => false]);
			$t->addColumn('config_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('request_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_attempt_pk');
			$t->addIndex(['user_id'], 'lrc_attempt_user');
			$t->addIndex(['pool_id'], 'lrc_attempt_pool');
			$t->addIndex(['assignment_id'], 'lrc_attempt_assign');
			$t->addUniqueIndex(['request_id'], 'lrc_attempt_req_uq');
			$changed = true;
		}

		// ── lrc_attempt_proj (mutable current-state projection) ─────
		if (!$schema->hasTable('lrc_attempt_proj')) {
			$t = $schema->createTable('lrc_attempt_proj');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('attempt_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'in_progress']);
			$t->addColumn('score', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('passed', Types::SMALLINT, ['notnull' => false]);
			$t->addColumn('submitted_at', Types::DATETIME, ['notnull' => false]);
			// Open-key columns enforce one open attempt per user+module at the
			// storage layer; submit clears them. NULLs do not collide.
			$t->addColumn('open_user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('open_module_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_attempt_proj_pk');
			$t->addUniqueIndex(['attempt_id'], 'lrc_attempt_proj_uq');
			$t->addUniqueIndex(['open_user_id', 'open_module_id'], 'lrc_attproj_open_uq');
			$t->addIndex(['state'], 'lrc_attproj_state');
			$changed = true;
		}

		// ── lrc_attempt_event (append-only lifecycle events) ────────
		if (!$schema->hasTable('lrc_attempt_event')) {
			$t = $schema->createTable('lrc_attempt_event');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('attempt_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 24]);
			$t->addColumn('payload_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_attempt_event_pk');
			$t->addIndex(['attempt_id', 'id'], 'lrc_attevent_attempt');
			$changed = true;
		}

		// ── lrc_attsnap (frozen served payloads, edge 1) ────────────
		if (!$schema->hasTable('lrc_attsnap')) {
			$t = $schema->createTable('lrc_attsnap');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('attempt_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('snapshot_json', Types::TEXT, ['notnull' => true]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_attsnap_pk');
			$t->addUniqueIndex(['attempt_id', 'question_id'], 'lrc_attsnap_uq');
			$changed = true;
		}

		// ── lrc_response (append-only, NN-02) ───────────────────────
		if (!$schema->hasTable('lrc_response')) {
			$t = $schema->createTable('lrc_response');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('attempt_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('payload', Types::TEXT, ['notnull' => true]);
			$t->addColumn('correct', Types::SMALLINT, ['notnull' => false]);
			$t->addColumn('auto_scored', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('needs_review', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('responded_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('client_uuid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('confidence', Types::SMALLINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('recall', Types::TEXT, ['notnull' => false]);
			$t->addColumn('elapsed_ms', Types::INTEGER, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_response_pk');
			$t->addUniqueIndex(['attempt_id', 'question_id'], 'lrc_response_uq');
			$t->addUniqueIndex(['client_uuid'], 'lrc_response_uuid_uq');
			$t->addIndex(['question_id'], 'lrc_response_q');
			$t->addIndex(['user_id'], 'lrc_response_user');
			$t->addIndex(['needs_review'], 'lrc_response_review');
			$changed = true;
		} else {
			$t = $schema->getTable('lrc_response');
			foreach ([
				'confidence' => [Types::SMALLINT, ['notnull' => false, 'unsigned' => true]],
				'recall' => [Types::TEXT, ['notnull' => false]],
				'elapsed_ms' => [Types::INTEGER, ['notnull' => false, 'unsigned' => true]],
			] as $col => [$type, $opts]) {
				if (!$t->hasColumn($col)) {
					$t->addColumn($col, $type, $opts);
					$changed = true;
				}
			}
			if ($t->hasColumn('attempt_id') && $t->getColumn('attempt_id')->getNotnull()) {
				// Companion review events are append-only responses without an
				// attempt container. NULL keeps the (attempt_id, question_id)
				// unique index usable for real attempts on every supported DB.
				$t->changeColumn('attempt_id', ['notnull' => false]);
				$changed = true;
			}
		}


		// ── learning objectives backbone (learnability FM-01) ───────
		if (!$schema->hasTable('lrc_objective')) {
			$t = $schema->createTable('lrc_objective');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 191]);
			$t->addColumn('learner_statement', Types::STRING, ['notnull' => true, 'length' => 500]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('parent_objective_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('position', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('mastery_threshold', Types::SMALLINT, ['notnull' => true, 'default' => 80]);
			$t->addColumn('blueprint_weight', Types::SMALLINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('active', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('revision', Types::INTEGER, ['notnull' => true, 'default' => 1, 'unsigned' => true]);
			$t->addColumn('source_ref', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_objective_pk');
			$t->addUniqueIndex(['course_id', 'title'], 'lrc_objective_title_uq');
			$t->addIndex(['course_id', 'active', 'position'], 'lrc_objective_course');
			$changed = true;
		}

		if (!$schema->hasTable('lrc_objlink')) {
			$t = $schema->createTable('lrc_objlink');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('objective_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('target_type', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('target_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('weight', Types::SMALLINT, ['notnull' => true, 'default' => 1, 'unsigned' => true]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_objlink_pk');
			$t->addUniqueIndex(['objective_id', 'target_type', 'target_id'], 'lrc_objlink_uq');
			$t->addIndex(['course_id', 'target_type', 'target_id'], 'lrc_objlink_target');
			$changed = true;
		}

		if (!$schema->hasTable('lrc_objprereq')) {
			$t = $schema->createTable('lrc_objprereq');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('objective_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('prereq_objective_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_objprereq_pk');
			$t->addUniqueIndex(['objective_id', 'prereq_objective_id'], 'lrc_objprereq_uq');
			$t->addIndex(['course_id', 'prereq_objective_id'], 'lrc_objprereq_course');
			$changed = true;
		}


		// ── lrc_objmast (deterministic objective mastery projection, FM-03) ──
		if (!$schema->hasTable('lrc_objmast')) {
			$t = $schema->createTable('lrc_objmast');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('objective_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('algorithm_version', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'objmast_v1']);
			$t->addColumn('mastery_score', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('evidence_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('weighted_correct', Types::FLOAT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('weighted_total', Types::FLOAT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('uncertainty', Types::FLOAT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'not_started']);
			$t->addColumn('last_evidence_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('projection_stale', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_objmast_pk');
			$t->addUniqueIndex(['user_id', 'objective_id'], 'lrc_objmast_uq');
			$t->addIndex(['user_id', 'course_id', 'state'], 'lrc_objmast_user');
			$t->addIndex(['course_id', 'objective_id'], 'lrc_objmast_course');
			$changed = true;
		}

		// ── lrc_miscon (course misconception taxonomy, FM-07) ─────────
		if (!$schema->hasTable('lrc_miscon')) {
			$t = $schema->createTable('lrc_miscon');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 191]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('objective_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('revision', Types::INTEGER, ['notnull' => true, 'default' => 1, 'unsigned' => true]);
			$t->addColumn('active', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_miscon_pk');
			$t->addUniqueIndex(['course_id', 'code'], 'lrc_miscon_code_uq');
			$t->addIndex(['course_id', 'active'], 'lrc_miscon_course');
			$t->addIndex(['objective_id'], 'lrc_miscon_objective');
			$changed = true;
		}

		// ── lrc_bprint (cached course blueprint projection, FM-02) ─────
		// Contains no learner/user identity. Payload is derived author-facing
		// coverage analysis and exists only so a later calculation failure can
		// serve a clearly labeled stale result instead of a blank page.
		if (!$schema->hasTable('lrc_bprint')) {
			$t = $schema->createTable('lrc_bprint');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('payload_json', Types::TEXT, ['notnull' => true]);
			$t->addColumn('generated_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_bprint_pk');
			$t->addUniqueIndex(['course_id'], 'lrc_bprint_course_uq');
			$changed = true;
		}

		// ── lrc_syncevent (append-only companion event claim/fact) ─────
		if (!$schema->hasTable('lrc_syncevent')) {
			$t = $schema->createTable('lrc_syncevent');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('correct', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('confidence', Types::SMALLINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('recall', Types::TEXT, ['notnull' => false]);
			$t->addColumn('payload', Types::TEXT, ['notnull' => false]);
			$t->addColumn('occurred_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('client_uuid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_sync_pk');
			$t->addUniqueIndex(['user_id', 'client_uuid'], 'lrc_sync_uuid_uq');
			$t->addIndex(['user_id', 'occurred_at'], 'lrc_sync_user_time');
			$t->addIndex(['question_id'], 'lrc_sync_question');
			$changed = true;
		} else {
			$t = $schema->getTable('lrc_syncevent');
			if (!$t->hasColumn('recall')) {
				$t->addColumn('recall', Types::TEXT, ['notnull' => false]);
				$changed = true;
			}
		}

		// ── lrc_review ──────────────────────────────────────────────
		// A row starts as a pending review assignment and later receives exactly
		// one verdict through the mapper's compare-and-set update. The answer fact
		// in lrc_response is never mutated; readers derive effective correctness.
		if (!$schema->hasTable('lrc_review')) {
			$t = $schema->createTable('lrc_review');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('response_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('reviewer_uid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('verdict', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('ai_verdict', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('resolved_at', Types::DATETIME, ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'lrc_review_pk');
			$t->addUniqueIndex(['response_id'], 'lrc_review_resp_uq');
			$changed = true;
		} else {
			// v1 schema incorrectly marked pending-review fields NOT NULL while
			// the service inserted response_id-only queue rows. Relax in place;
			// verdicts are still single-use through resolveIfPending().
			$t = $schema->getTable('lrc_review');
			foreach (['reviewer_uid', 'verdict', 'resolved_at'] as $col) {
				if ($t->hasColumn($col) && $t->getColumn($col)->getNotnull()) {
					$t->changeColumn($col, ['notnull' => false]);
					$changed = true;
				}
			}
		}

		// ── lrc_qflag (report-this-question, US-110) ────────────────
		if (!$schema->hasTable('lrc_qflag')) {
			$t = $schema->createTable('lrc_qflag');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('reason', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('comment', Types::TEXT, ['notnull' => false]);
			$t->addColumn('response_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'open']);
			$t->addColumn('dismiss_reason', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('resolved_at', Types::DATETIME, ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'lrc_qflag_pk');
			$t->addIndex(['question_id', 'status'], 'lrc_qflag_q');
			$t->addIndex(['user_id', 'created_at'], 'lrc_qflag_user');
			$changed = true;
		}

		// ── lrc_cardstate ───────────────────────────────────────────
		if (!$schema->hasTable('lrc_cardstate')) {
			$t = $schema->createTable('lrc_cardstate');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('box', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('due_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('lapses', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$t->addColumn('last_event_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('engine', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'leitner']);
			$t->addColumn('stability', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('difficulty', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('reps', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_cardstate_pk');
			$t->addUniqueIndex(['user_id', 'question_id'], 'lrc_cs_uq');
			$t->addIndex(['user_id', 'due_at'], 'lrc_cs_due');
			$changed = true;
		} else {
			$t = $schema->getTable('lrc_cardstate');
			foreach ([
				'stability' => [Types::FLOAT, ['notnull' => false]],
				'difficulty' => [Types::FLOAT, ['notnull' => false]],
				'reps' => [Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]],
			] as $col => [$type, $opts]) {
				if (!$t->hasColumn($col)) {
					$t->addColumn($col, $type, $opts);
					$changed = true;
				}
			}
		}


		// ── lrc_cardtrans (append-only scheduler transition facts) ─────
		// Cardstate is only the current projection. This append-only log records
		// which concrete scheduler engine produced each transition, together with
		// the stability/difficulty snapshot, so FSRS fitting and later engine
		// switches never have to reinterpret a mutable row.
		if (!$schema->hasTable('lrc_cardtrans')) {
			$t = $schema->createTable('lrc_cardtrans');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('engine', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('correct', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('box', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('due_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('lapses', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$t->addColumn('stability', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('difficulty', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('reps', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$t->addColumn('occurred_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_cardtrans_pk');
			$t->addIndex(['user_id', 'occurred_at'], 'lrc_ct_user_time');
			$t->addIndex(['user_id', 'question_id', 'occurred_at'], 'lrc_ct_card_time');
			$changed = true;
		}

		// ── lrc_assignment ──────────────────────────────────────────
		if (!$schema->hasTable('lrc_assignment')) {
			$t = $schema->createTable('lrc_assignment');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('creator_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('title', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('mandatory', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('available_from', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('due_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('recur_months', Types::INTEGER, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('renewal_window_days', Types::INTEGER, ['notnull' => true, 'default' => 60, 'unsigned' => true]);
			$t->addColumn('recur_mode', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'rolling']);
			$t->addColumn('anchor_month', Types::SMALLINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('pass_required', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('proof_mode', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('gamification_off', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('create_task', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('active', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_assign_pk');
			$t->addIndex(['course_id'], 'lrc_assign_course');
			$t->addIndex(['creator_uid'], 'lrc_assign_creator');
			$changed = true;
		}

		// ── lrc_assignee ────────────────────────────────────────────
		if (!$schema->hasTable('lrc_assignee')) {
			$t = $schema->createTable('lrc_assignee');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('assignment_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('target_type', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('target_id', Types::STRING, ['notnull' => true, 'length' => 191]);
			$t->setPrimaryKey(['id'], 'lrc_assignee_pk');
			$t->addUniqueIndex(['assignment_id', 'target_type', 'target_id'], 'lrc_assignee_uq');
			$changed = true;
		}

		// ── lrc_obligation ──────────────────────────────────────────
		if (!$schema->hasTable('lrc_obligation')) {
			$t = $schema->createTable('lrc_obligation');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('assignment_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('window_start', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('window_due', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 20, 'default' => 'scheduled']);
			$t->addColumn('completed_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('completion_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('cycle', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('remind_t30_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('remind_t7_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('remind_due_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('escalated_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('renewal_notified_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('declined_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('waived_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('waived_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('waiver_reason', Types::STRING, ['notnull' => false, 'length' => 500]);
			$t->addColumn('removed_from_status', Types::STRING, ['notnull' => false, 'length' => 20]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_obligation_pk');
			// Fan-out is idempotent per concrete training window (spec §10.1/§10.10).
			// The older cycle key could never express concurrent rejoin/renewal rows.
			$t->addUniqueIndex(['assignment_id', 'user_id', 'window_start'], 'lrc_obl_window_uq');
			$t->addIndex(['user_id', 'status', 'window_due'], 'lrc_obl_user_due');
			$t->addIndex(['status', 'window_due'], 'lrc_obl_status_due');
			$changed = true;
		} else {
			$t = $schema->getTable('lrc_obligation');
			foreach ([
				'renewal_notified_at' => [Types::DATETIME, ['notnull' => false]],
				'declined_at' => [Types::DATETIME, ['notnull' => false]],
				'waived_at' => [Types::DATETIME, ['notnull' => false]],
				'removed_from_status' => [Types::STRING, ['notnull' => false, 'length' => 20]],
			] as $col => [$type, $opts]) {
				if (!$t->hasColumn($col)) {
					$t->addColumn($col, $type, $opts);
					$changed = true;
				}
			}
			foreach ([
				'waived_by' => 64,
				'waiver_reason' => 500,
			] as $col => $len) {
				if (!$t->hasColumn($col)) {
					$t->addColumn($col, Types::STRING, ['notnull' => false, 'length' => $len]);
					$changed = true;
				}
			}
			if ($t->hasIndex('lrc_obl_uq')) {
				$t->dropIndex('lrc_obl_uq');
				$changed = true;
			}
			if (!$t->hasIndex('lrc_obl_window_uq')) {
				$t->addUniqueIndex(['assignment_id', 'user_id', 'window_start'], 'lrc_obl_window_uq');
				$changed = true;
			}
		}

		// ── lrc_completion (immutable, NN-02) ───────────────────────
		if (!$schema->hasTable('lrc_completion')) {
			$t = $schema->createTable('lrc_completion');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('assignment_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('score', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('content_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('course_title', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('holder_name', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('cert_signature', Types::TEXT, ['notnull' => false]);
			$t->addColumn('cert_public_key', Types::STRING, ['notnull' => false, 'length' => 128]);
			// cert_id/verify_token_hash are NULL for non-cert completions —
			// both are unique-indexed and NULLs never collide ('' would).
			$t->addColumn('cert_id', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('verify_token_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('acknowledged_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('ack_text_version', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('valid_until', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('late_completion', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('prev_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('entry_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('issued_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_completion_pk');
			$t->addUniqueIndex(['cert_id'], 'lrc_completion_cert_uq');
			$t->addUniqueIndex(['verify_token_hash'], 'lrc_completion_vt_uq');
			$t->addIndex(['user_id', 'course_id'], 'lrc_completion_user');
			$t->addIndex(['assignment_id'], 'lrc_completion_assign');
			$changed = true;
		} else {
			// Existing installs: cert_id/verify_token_hash were created
			// NOT NULL — non-cert completions collided on ''. Relax to
			// nullable so NULL rows coexist under the unique indexes.
			$t = $schema->getTable('lrc_completion');
			foreach (['cert_id', 'verify_token_hash'] as $col) {
				if ($t->getColumn($col)->getNotnull()) {
					$t->changeColumn($col, ['notnull' => false]);
					$changed = true;
				}
			}
			foreach (['course_title' => 191, 'holder_name' => 191, 'cert_public_key' => 128] as $col => $len) {
				if (!$t->hasColumn($col)) {
					$t->addColumn($col, Types::STRING, ['notnull' => false, 'length' => $len]);
					$changed = true;
				}
			}
			if (!$t->hasColumn('cert_signature')) {
				$t->addColumn('cert_signature', Types::TEXT, ['notnull' => false]);
				$changed = true;
			}
		}

		// ── lrc_ledger (append-only, NN-02) ─────────────────────────
		if (!$schema->hasTable('lrc_ledger')) {
			$t = $schema->createTable('lrc_ledger');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 24]);
			$t->addColumn('payload', Types::TEXT, ['notnull' => false]);
			$t->addColumn('points', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('client_uuid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_ledger_pk');
			$t->addUniqueIndex(['client_uuid'], 'lrc_ledger_uuid_uq');
			$t->addIndex(['user_id', 'day', 'kind'], 'lrc_ledger_udk');
			$t->addIndex(['user_id', 'kind'], 'lrc_ledger_uk');
			$t->addIndex(['course_id', 'day'], 'lrc_ledger_cd');
			$changed = true;
		}

		// ── lrc_leaderoptin ─────────────────────────────────────────
		if (!$schema->hasTable('lrc_leaderoptin')) {
			$t = $schema->createTable('lrc_leaderoptin');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('pseudonym', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_leaderoptin_pk');
			$t->addUniqueIndex(['user_id', 'course_id'], 'lrc_optin_uq');
			$t->addUniqueIndex(['course_id', 'pseudonym'], 'lrc_optin_pseudo_uq');
			$changed = true;
		}

		// ── lrc_pubshare ────────────────────────────────────────────
		if (!$schema->hasTable('lrc_pubshare')) {
			$t = $schema->createTable('lrc_pubshare');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('token_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('pool_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addColumn('creator_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('label', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('active', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('expires_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('starts_count', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$t->addColumn('submits_count', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_pubshare_pk');
			$t->addUniqueIndex(['token_hash'], 'lrc_pubshare_tok_uq');
			$t->addIndex(['course_id'], 'lrc_pubshare_course');
			$changed = true;
		}

		// ── lrc_anonattempt (zero identity columns, NN-17) ──────────
		if (!$schema->hasTable('lrc_anonattempt')) {
			$t = $schema->createTable('lrc_anonattempt');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('pubshare_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'in_progress']);
			$t->addColumn('score', Types::FLOAT, ['notnull' => false]);
			$t->addColumn('passed', Types::SMALLINT, ['notnull' => false]);
			$t->addColumn('started_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('submitted_at', Types::DATETIME, ['notnull' => false]);
			$t->addColumn('seed', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('question_ids', Types::TEXT, ['notnull' => false]);
			$t->addColumn('client_uuid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->setPrimaryKey(['id'], 'lrc_anonattempt_pk');
			$t->addIndex(['pubshare_id'], 'lrc_anonatt_share');
			// One client_uuid = one anonymous session PER SHARE. The uuid is a
			// random session key (NN-17: no identity), so the same browser may
			// practice several shared pools — uniqueness must be composite.
			$t->addUniqueIndex(['pubshare_id', 'client_uuid'], 'lrc_anonatt_shuu_uq');
			$changed = true;
		} else {
			// Existing installs carried a global unique key on client_uuid
			// alone — one uuid could never practice two shares, and uuid
			// reuse across shares collided. Migrate to the composite key.
			// Safe: the old global unique is strictly stricter, so no
			// existing row set can violate the composite. Idempotent.
			$t = $schema->getTable('lrc_anonattempt');
			if ($t->hasIndex('lrc_anonatt_uuid_uq')) {
				$t->dropIndex('lrc_anonatt_uuid_uq');
				$changed = true;
			}
			if (!$t->hasIndex('lrc_anonatt_shuu_uq')) {
				$t->addUniqueIndex(['pubshare_id', 'client_uuid'], 'lrc_anonatt_shuu_uq');
				$changed = true;
			}
		}

		// ── lrc_anonresp (anonymous responses, NN-16/17) ────────────
		if (!$schema->hasTable('lrc_anonresp')) {
			$t = $schema->createTable('lrc_anonresp');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('anonattempt_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('question_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('correct', Types::SMALLINT, ['notnull' => false]);
			$t->addColumn('responded_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_anonresp_pk');
			$t->addUniqueIndex(['anonattempt_id', 'question_id'], 'lrc_anonresp_uq');
			$t->addIndex(['question_id'], 'lrc_anonresp_q');
			$changed = true;
		}

		// ── lrc_import ──────────────────────────────────────────────
		if (!$schema->hasTable('lrc_import')) {
			$t = $schema->createTable('lrc_import');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('admin_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('source', Types::STRING, ['notnull' => true, 'length' => 191]);
			$t->addColumn('source_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('dry_run', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('report_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_import_pk');
			// Unique: the source-hash marker insert IS the import lock —
			// a duplicate means already-imported or import-in-progress.
			$t->addUniqueIndex(['source_hash'], 'lrc_import_hash');
			$changed = true;
		} else {
			// Existing installs: lrc_import_hash was a plain index — the
			// import marker needs uniqueness to be the advisory lock.
			$t = $schema->getTable('lrc_import');
			$idx = $t->getIndex('lrc_import_hash');
			if ($idx !== null && !$idx->isUnique()) {
				$t->dropIndex('lrc_import_hash');
				$t->addUniqueIndex(['source_hash'], 'lrc_import_hash');
				$changed = true;
			}
		}

		// ── lrc_aijob ───────────────────────────────────────────────
		if (!$schema->hasTable('lrc_aijob')) {
			$t = $schema->createTable('lrc_aijob');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('requester_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 24]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'queued']);
			$t->addColumn('input_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('input_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('result_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('provider_task_id', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('error', Types::STRING, ['notnull' => false, 'length' => 191]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('completed_at', Types::DATETIME, ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'lrc_aijob_pk');
			$t->addIndex(['requester_uid', 'status'], 'lrc_aijob_req');
			$t->addIndex(['status'], 'lrc_aijob_status');
			$changed = true;
		}

		// ── lrc_aiusage (atomic AI cap/budget counters) ─────────────
		if (!$schema->hasTable('lrc_aiusage')) {
			$t = $schema->createTable('lrc_aiusage');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('scope', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('used_count', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_aiusage_pk');
			// The unique bucket is the race primitive: row creation is
			// idempotent, conditional increment is one atomic UPDATE.
			$t->addUniqueIndex(['scope', 'owner_uid', 'day'], 'lrc_aiusage_uq');
			$t->addIndex(['day'], 'lrc_aiusage_day');
			$changed = true;
		} else {
			$t = $schema->getTable('lrc_aiusage');
			if ($t->hasColumn('owner_uid') && $t->getColumn('owner_uid')->getDefault() === '') {
				// Oracle maps '' to NULL, so an empty-string default is not portable.
				// Buckets always write an explicit owner ('__instance__' or a uid).
				$t->changeColumn('owner_uid', ['notnull' => true, 'default' => null]);
				$changed = true;
			}
		}

		// ── lrc_extgate ─────────────────────────────────────────────
		if (!$schema->hasTable('lrc_extgate')) {
			$t = $schema->createTable('lrc_extgate');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 24]);
			$t->addColumn('ext_ref', Types::STRING, ['notnull' => true, 'length' => 191]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('config_json', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_extgate_pk');
			$t->addIndex(['kind', 'ext_ref'], 'lrc_extgate_ref');
			$changed = true;
		}

		// ── lrc_studyplan (v1.1 E3 — schema ships now, §10.9f) ──────
		if (!$schema->hasTable('lrc_studyplan')) {
			$t = $schema->createTable('lrc_studyplan');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('target_date', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('daily_target', Types::INTEGER, ['notnull' => true, 'default' => 0, 'unsigned' => true]);
			$t->addColumn('active', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_studyplan_pk');
			$t->addUniqueIndex(['course_id', 'user_id'], 'lrc_studyplan_uq');
			$changed = true;
		}

		// ── lrc_daily (v1.1 E4 — schema ships now, §10.9f) ──────────
		if (!$schema->hasTable('lrc_daily')) {
			$t = $schema->createTable('lrc_daily');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('course_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('day', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('question_ids', Types::TEXT, ['notnull' => true]);
			$t->addColumn('seed', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_daily_pk');
			$t->addUniqueIndex(['course_id', 'day'], 'lrc_daily_uq');
			$changed = true;
		}

		// ── lrc_pref (per-user prefs: editor_mode, srs_engine, …) ───
		if (!$schema->hasTable('lrc_pref')) {
			$t = $schema->createTable('lrc_pref');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('key', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('value', Types::TEXT, ['notnull' => false]);
			$t->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$t->setPrimaryKey(['id'], 'lrc_pref_pk');
			$t->addUniqueIndex(['user_id', 'key'], 'lrc_pref_uq');
			$changed = true;
		}

		// ── lrc_seat ───────────────────────────────────────────────
		if (!$schema->hasTable('lrc_seat')) {
			$t = $schema->createTable('lrc_seat');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('kind', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('grant_json', Types::TEXT, ['notnull' => true]);
			$t->addColumn('granted_at', Types::DATETIME, ['notnull' => true]);
			$t->addColumn('expires_at', Types::DATETIME, ['notnull' => false]);
			$t->setPrimaryKey(['id'], 'lrc_seat_pk');
			$t->addIndex(['user_id'], 'lrc_seat_user');
			$changed = true;
		}

		return $changed;
	}
}
