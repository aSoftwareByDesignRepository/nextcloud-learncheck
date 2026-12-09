<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Db\AiUsageMapper;
use OCP\IConfig;

/**
 * Instance-level configuration — access door + every §3.3 toggle.
 * All reads are fresh per call (occ-writes must be visible to web workers —
 * family bug 20261029: never cache appconfig in statics).
 */
class SettingsService
{
	public const APP_ID = Application::APP_ID;

	// ── Access door ────────────────────────────────────────────────
	public const KEY_ACCESS_MODE = 'access_mode'; // open|restricted
	public const KEY_ACCESS_ALLOWED_USER_IDS = 'access_allowed_user_ids';
	public const KEY_ACCESS_ALLOWED_GROUP_IDS = 'access_allowed_group_ids';
	public const KEY_APP_ADMIN_USER_IDS = 'app_admin_user_ids';
	public const KEY_AUTHORS_GROUP = 'authors_group_id';
	public const KEY_MANAGERS_GROUP = 'managers_group_id';
	public const KEY_ADMINS_GROUP = 'admins_group_id';

	// ── Gamification toggles ───────────────────────────────────────
	public const KEY_GAMIFICATION = 'gamification_enabled';
	public const KEY_STREAKS = 'streaks_enabled';
	public const KEY_XP_BADGES = 'xp_badges_enabled';
	public const KEY_LEADERBOARDS = 'leaderboards_enabled';
	public const KEY_OFFLINE_SYNC = 'offline_sync_allowed';

	// ── AI assist ──────────────────────────────────────────────────
	public const KEY_AI_MASTER = 'ai_master_enabled';
	public const KEY_AI_ACK_UID = 'ai_ack_uid';
	public const KEY_AI_ACK_AT = 'ai_ack_at';
	public const KEY_AI_ACK_VERSION = 'ai_ack_version';
	public const KEY_AI_DRAFT = 'ai_feat_draft';
	public const KEY_AI_IMPROVE = 'ai_feat_improve';
	public const KEY_AI_REVIEW = 'ai_feat_review_assist';
	public const KEY_AI_SUMMARY = 'ai_feat_summary';
	public const KEY_AI_USER_DAILY_CAP = 'ai_user_daily_cap';
	public const KEY_AI_INSTANCE_DAILY_BUDGET = 'ai_instance_daily_budget';
	public const KEY_AI_COUNTERS = 'ai_counters_json';
	/** Bump when the data-protection notice text changes — re-ack required. */
	public const AI_NOTICE_VERSION = 'v1';

	// ── Public shares ──────────────────────────────────────────────
	public const KEY_PUBLIC_SHARES = 'public_shares_enabled';
	public const KEY_PUBLIC_SHARES_DISABLED_AT = 'public_shares_disabled_at';

	// ── Content / media ────────────────────────────────────────────
	public const KEY_MEDIA_MAX_MB = 'media_max_mb';
	public const KEY_ALLOW_EXTERNAL_MEDIA = 'allow_external_media';
	public const KEY_EDITOR_DEFAULT = 'editor_default'; // rich|markdown

	// ── Retention ──────────────────────────────────────────────────
	public const KEY_RESPONSE_RETENTION_MONTHS = 'response_retention_months';
	public const KEY_ANON_RETENTION_MONTHS = 'anon_retention_months';
	public const KEY_PACK_MAX_QUESTIONS = 'pack_max_questions';

	// ── Behaviour ──────────────────────────────────────────────────
	public const KEY_EXAM_GRACE_SECONDS = 'exam_grace_seconds';
	public const KEY_FLAG_DAILY_CAP = 'flag_daily_cap';
	public const KEY_SEED_DEMO = 'seed_demo';
	public const KEY_SEEDED_ONCE = 'seeded_once';
	public const KEY_INTEGRATIONS = 'integrations_json';
	public const KEY_LICENSE_STATE = 'license_state_json';

	public function __construct(
		private readonly IConfig $config,
		private readonly AiUsageMapper $aiUsage,
	) {
	}

	public function get(string $key, string $default = ''): string
	{
		return (string)$this->config->getAppValue(self::APP_ID, $key, $default);
	}

	public function set(string $key, string $value): void
	{
		$this->config->setAppValue(self::APP_ID, $key, $value);
	}

	public function getBool(string $key, bool $default): bool
	{
		$v = $this->config->getAppValue(self::APP_ID, $key, $default ? '1' : '0');
		return $v === '1' || $v === 'true';
	}

	public function setBool(string $key, bool $value): void
	{
		$this->config->setAppValue(self::APP_ID, $key, $value ? '1' : '0');
	}

	public function getInt(string $key, int $default): int
	{
		$v = trim((string)$this->config->getAppValue(self::APP_ID, $key, ''));
		return $v === '' || !is_numeric($v) ? $default : (int)$v;
	}

	public function setInt(string $key, int $value): void
	{
		$this->config->setAppValue(self::APP_ID, $key, (string)$value);
	}

	/** @return list<string> */
	public function getJsonList(string $key): array
	{
		$raw = trim($this->get($key, ''));
		if ($raw === '') {
			return [];
		}
		$decoded = json_decode($raw, true);
		if (!is_array($decoded)) {
			return [];
		}
		$out = [];
		foreach ($decoded as $v) {
			if (is_string($v) && $v !== '') {
				$out[] = $v;
			}
		}
		return array_values(array_unique($out));
	}

	/** @param list<string> $values */
	public function setJsonList(string $key, array $values): void
	{
		$this->set($key, json_encode(array_values(array_unique(array_filter($values, 'is_string')))));
	}

	/** @return array<string,mixed> */
	public function getJson(string $key): array
	{
		$raw = trim($this->get($key, ''));
		if ($raw === '') {
			return [];
		}
		$decoded = json_decode($raw, true);
		return is_array($decoded) ? $decoded : [];
	}

	public function setJson(string $key, array $value): void
	{
		$this->set($key, json_encode($value));
	}

	// ── Typed accessors ────────────────────────────────────────────

	public function getAccessMode(): string
	{
		$mode = $this->get(self::KEY_ACCESS_MODE, 'open');
		return $mode === 'restricted' ? 'restricted' : 'open';
	}

	/** @return list<string> */
	public function getAccessAllowedUserIds(): array
	{
		return $this->getJsonList(self::KEY_ACCESS_ALLOWED_USER_IDS);
	}

	/** @return list<string> */
	public function getAccessAllowedGroupIds(): array
	{
		return $this->getJsonList(self::KEY_ACCESS_ALLOWED_GROUP_IDS);
	}

	/** @return list<string> */
	public function getAppAdminUserIds(): array
	{
		return $this->getJsonList(self::KEY_APP_ADMIN_USER_IDS);
	}

	public function getAuthorsGroupId(): string
	{
		return $this->get(self::KEY_AUTHORS_GROUP, 'lrc_authors');
	}

	public function getManagersGroupId(): string
	{
		return $this->get(self::KEY_MANAGERS_GROUP, 'lrc_managers');
	}

	public function getAdminsGroupId(): string
	{
		return $this->get(self::KEY_ADMINS_GROUP, 'lrc_admins');
	}

	public function isGamificationEnabled(): bool
	{
		return $this->getBool(self::KEY_GAMIFICATION, true);
	}

	public function areStreaksEnabled(): bool
	{
		return $this->isGamificationEnabled() && $this->getBool(self::KEY_STREAKS, true);
	}

	public function areXpBadgesEnabled(): bool
	{
		return $this->isGamificationEnabled() && $this->getBool(self::KEY_XP_BADGES, true);
	}

	public function areLeaderboardsEnabled(): bool
	{
		return $this->isGamificationEnabled() && $this->getBool(self::KEY_LEADERBOARDS, false);
	}

	public function isOfflineSyncAllowed(): bool
	{
		return $this->getBool(self::KEY_OFFLINE_SYNC, true);
	}

	/**
	 * Master switch + recorded acknowledgement (§12.5.3): flipping AI on
	 * requires an admin to acknowledge the data-protection notice, and the
	 * ack (uid + timestamp + notice version) is persisted — auditable proof
	 * the provider data flow was a deliberate decision. No valid ack → the
	 * whole AI surface stays off even if the flag was set by other means.
	 */
	public function isAiMasterEnabled(): bool
	{
		return $this->getBool(self::KEY_AI_MASTER, false) && $this->isAiAckRecorded();
	}

	public function isAiAckRecorded(): bool
	{
		return $this->get(self::KEY_AI_ACK_UID, '') !== ''
			&& $this->get(self::KEY_AI_ACK_AT, '') !== ''
			&& $this->get(self::KEY_AI_ACK_VERSION, '') === self::AI_NOTICE_VERSION;
	}

	public function recordAiAck(string $uid): void
	{
		$this->set(self::KEY_AI_ACK_UID, $uid);
		$this->set(self::KEY_AI_ACK_AT, (new \DateTime())->format('Y-m-d H:i:s'));
		$this->set(self::KEY_AI_ACK_VERSION, self::AI_NOTICE_VERSION);
	}

	/**
	 * AI submissions reserved today (instance budget counter, §8). This is
	 * read from the same atomic counter that authorizes submissions — never
	 * from a best-effort JSON shadow counter.
	 */
	public function aiCallsToday(): int
	{
		return $this->aiUsage->used(
			AiUsageMapper::SCOPE_INSTANCE,
			AiUsageMapper::INSTANCE_OWNER,
			(new \DateTime())->format('Y-m-d'),
		);
	}

	public function isAiFeatureEnabled(string $feature): bool
	{
		if (!$this->isAiMasterEnabled()) {
			return false;
		}
		$key = match ($feature) {
			'draft' => self::KEY_AI_DRAFT,
			'improve' => self::KEY_AI_IMPROVE,
			'review_assist' => self::KEY_AI_REVIEW,
			'summary' => self::KEY_AI_SUMMARY,
			default => null,
		};
		if ($key === null) {
			return false;
		}
		return $this->getBool($key, true);
	}

	public function getAiUserDailyCap(): int
	{
		return max(1, $this->getInt(self::KEY_AI_USER_DAILY_CAP, 50));
	}

	public function getAiInstanceDailyBudget(): int
	{
		return max(1, $this->getInt(self::KEY_AI_INSTANCE_DAILY_BUDGET, 500));
	}

	public function arePublicSharesEnabled(): bool
	{
		return $this->getBool(self::KEY_PUBLIC_SHARES, true);
	}

	public function getMediaMaxMb(): int
	{
		return max(1, $this->getInt(self::KEY_MEDIA_MAX_MB, 20));
	}

	public function isExternalMediaAllowed(): bool
	{
		return $this->getBool(self::KEY_ALLOW_EXTERNAL_MEDIA, false);
	}

	public function getEditorDefault(): string
	{
		$v = $this->get(self::KEY_EDITOR_DEFAULT, 'rich');
		return $v === 'markdown' ? 'markdown' : 'rich';
	}

	public function getResponseRetentionMonths(): int
	{
		return max(0, $this->getInt(self::KEY_RESPONSE_RETENTION_MONTHS, 0));
	}

	public function getAnonRetentionMonths(): int
	{
		return max(1, $this->getInt(self::KEY_ANON_RETENTION_MONTHS, 12));
	}

	public function getPackMaxQuestions(): int
	{
		return max(50, min(10000, $this->getInt(self::KEY_PACK_MAX_QUESTIONS, 2000)));
	}

	public function getExamGraceSeconds(): int
	{
		return max(0, $this->getInt(self::KEY_EXAM_GRACE_SECONDS, 120));
	}

	public function getFlagDailyCap(): int
	{
		return max(1, $this->getInt(self::KEY_FLAG_DAILY_CAP, 10));
	}

	public function isSeedDemoEnabled(): bool
	{
		return $this->getBool(self::KEY_SEED_DEMO, true);
	}

	public function wasDemoSeeded(): bool
	{
		return $this->getBool(self::KEY_SEEDED_ONCE, false);
	}

	public function markDemoSeeded(): void
	{
		$this->setBool(self::KEY_SEEDED_ONCE, true);
	}

	public function setAccessMode(string $mode): void
	{
		$this->set(self::KEY_ACCESS_MODE, $mode === 'restricted' ? 'restricted' : 'open');
	}

	/** @param list<string> $uids */
	public function setAccessAllowedUserIds(array $uids): void
	{
		$this->setJsonList(self::KEY_ACCESS_ALLOWED_USER_IDS, $uids);
	}

	/** @param list<string> $gids */
	public function setAccessAllowedGroupIds(array $gids): void
	{
		$this->setJsonList(self::KEY_ACCESS_ALLOWED_GROUP_IDS, $gids);
	}

	/** @param list<string> $uids */
	public function setAppAdminUserIds(array $uids): void
	{
		$this->setJsonList(self::KEY_APP_ADMIN_USER_IDS, $uids);
	}

	public function publicSharesDisabledAt(): int
	{
		return (int)$this->get(self::KEY_PUBLIC_SHARES_DISABLED_AT, '0');
	}

	/**
	 * The whole §3.3 toggle surface for the settings GET — clients gate
	 * their UX off these (UI↔API contract §4 GET parity).
	 */
	public function allToggles(): array
	{
		return [
			'gamification_enabled' => $this->isGamificationEnabled(),
			'streaks_enabled' => $this->areStreaksEnabled(),
			'xp_badges_enabled' => $this->areXpBadgesEnabled(),
			'leaderboards_enabled' => $this->areLeaderboardsEnabled(),
			'offline_sync_allowed' => $this->isOfflineSyncAllowed(),
			'ai_master_enabled' => $this->isAiMasterEnabled(),
			'ai_features' => [
				'draft' => $this->isAiFeatureEnabled('draft'),
				'improve' => $this->isAiFeatureEnabled('improve'),
				'review_assist' => $this->isAiFeatureEnabled('review_assist'),
				'summary' => $this->isAiFeatureEnabled('summary'),
			],
			'ai_user_daily_cap' => $this->getAiUserDailyCap(),
			'ai_instance_daily_budget' => $this->getAiInstanceDailyBudget(),
			'ai_calls_today' => $this->aiCallsToday(),
			'ai_ack_recorded' => $this->isAiAckRecorded(),
			'ai_notice_version' => self::AI_NOTICE_VERSION,
			'public_shares_enabled' => $this->arePublicSharesEnabled(),
			'media_max_mb' => $this->getMediaMaxMb(),
			'allow_external_media' => $this->isExternalMediaAllowed(),
			'editor_default' => $this->getEditorDefault(),
			'response_retention_months' => $this->getResponseRetentionMonths(),
			'anon_retention_months' => $this->getAnonRetentionMonths(),
			'pack_max_questions' => $this->getPackMaxQuestions(),
			'exam_grace_seconds' => $this->getExamGraceSeconds(),
			'flag_daily_cap' => $this->getFlagDailyCap(),
			'seed_demo' => $this->isSeedDemoEnabled(),
		];
	}

	/**
	 * Persist the toggle surface from a settings POST. Booleans use the
	 * hidden-0 + checkbox-1 FormData last-wins convention; absent keys are
	 * left untouched so partial forms can't flip other toggles.
	 * @param array<string,mixed> $params
	 */
	public function saveToggles(array $params, ?string $uid = null): void
	{
		$coerceBool = static function (mixed $raw): ?bool {
			if (is_bool($raw)) {
				return $raw;
			}
			if (is_int($raw) && ($raw === 0 || $raw === 1)) {
				return $raw === 1;
			}
			if (is_string($raw)) {
				$v = strtolower(trim($raw));
				if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
					return true;
				}
				if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
					return false;
				}
			}
			return null;
		};
		$errors = [];
		$boolValues = [];
		foreach ([
			'gamification_enabled', 'streaks_enabled', 'xp_badges_enabled',
			'leaderboards_enabled', 'offline_sync_allowed', 'ai_master_enabled',
			'ai_feat_draft', 'ai_feat_improve', 'ai_feat_review_assist',
			'ai_feat_summary', 'public_shares_enabled', 'allow_external_media',
			'seed_demo',
		] as $param) {
			if (array_key_exists($param, $params)) {
				$v = $coerceBool($params[$param]);
				if ($v === null) {
					$errors[$param] = 'Must be a boolean value';
				} else {
					$boolValues[$param] = $v;
				}
			}
		}
		$intValues = [];
		foreach ([
			'ai_user_daily_cap', 'ai_instance_daily_budget', 'media_max_mb',
			'response_retention_months', 'anon_retention_months', 'pack_max_questions',
			'exam_grace_seconds', 'flag_daily_cap',
		] as $param) {
			if (array_key_exists($param, $params)) {
				$raw = $params[$param];
				$valid = is_int($raw) || (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1);
				if (!$valid || (int)$raw < 0) {
					$errors[$param] = 'Must be a non-negative whole number';
				} else {
					$intValues[$param] = (int)$raw;
				}
			}
		}
		if (array_key_exists('response_retention_months', $intValues) && !in_array($intValues['response_retention_months'], [0, 24, 60, 120], true)) {
			$errors['response_retention_months'] = 'Must be 0, 24, 60, or 120 months';
		}
		if (array_key_exists('editor_default', $params) && !in_array($params['editor_default'], ['rich', 'markdown'], true)) {
			$errors['editor_default'] = 'Must be rich or markdown';
		}
		if ($errors !== []) {
			throw new \OCA\LearnCheck\Exception\ValidationException($errors);
		}
		// Enable-acknowledgement gate (§12.5.3): turning the AI master
		// switch ON without a recorded ack requires ai_acknowledge=1 in
		// the same request — the ack is persisted with uid + timestamp +
		// notice version before the flag takes effect.
		$masterRaw = $params['ai_master_enabled'] ?? null;
		$masterOn = is_string($masterRaw)
			? in_array(strtolower($masterRaw), ['1', 'true', 'yes', 'on'], true)
			: (bool)$masterRaw;
		if ($masterOn && !$this->isAiAckRecorded()) {
			$ackRaw = $params['ai_acknowledge'] ?? null;
			$ack = is_string($ackRaw)
				? in_array(strtolower($ackRaw), ['1', 'true', 'yes', 'on'], true)
				: (bool)$ackRaw;
			if (!$ack || $uid === null || $uid === '') {
				throw new \OCA\LearnCheck\Exception\ValidationException(
					['ai_acknowledge' => 'Data-protection notice must be acknowledged to enable AI assist']
				);
			}
			$this->recordAiAck($uid);
		}

		$bools = [
			'gamification_enabled' => self::KEY_GAMIFICATION,
			'streaks_enabled' => self::KEY_STREAKS,
			'xp_badges_enabled' => self::KEY_XP_BADGES,
			'leaderboards_enabled' => self::KEY_LEADERBOARDS,
			'offline_sync_allowed' => self::KEY_OFFLINE_SYNC,
			'ai_master_enabled' => self::KEY_AI_MASTER,
			'ai_feat_draft' => self::KEY_AI_DRAFT,
			'ai_feat_improve' => self::KEY_AI_IMPROVE,
			'ai_feat_review_assist' => self::KEY_AI_REVIEW,
			'ai_feat_summary' => self::KEY_AI_SUMMARY,
			'public_shares_enabled' => self::KEY_PUBLIC_SHARES,
			'allow_external_media' => self::KEY_ALLOW_EXTERNAL_MEDIA,
			'seed_demo' => self::KEY_SEED_DEMO,
		];
		foreach ($bools as $param => $key) {
			if (array_key_exists($param, $boolValues)) {
				$val = $boolValues[$param];
				if ($key === self::KEY_PUBLIC_SHARES) {
					$wasEnabled = $this->arePublicSharesEnabled();
					if ($wasEnabled && !$val) {
						$this->set(self::KEY_PUBLIC_SHARES_DISABLED_AT, (string)time());
					} elseif ($val) {
						$this->config->deleteAppValue('learncheck', self::KEY_PUBLIC_SHARES_DISABLED_AT);
					}
				}
				$this->setBool($key, $val);
			}
		}
		$ints = [
			'ai_user_daily_cap' => self::KEY_AI_USER_DAILY_CAP,
			'ai_instance_daily_budget' => self::KEY_AI_INSTANCE_DAILY_BUDGET,
			'media_max_mb' => self::KEY_MEDIA_MAX_MB,
			'response_retention_months' => self::KEY_RESPONSE_RETENTION_MONTHS,
			'anon_retention_months' => self::KEY_ANON_RETENTION_MONTHS,
			'pack_max_questions' => self::KEY_PACK_MAX_QUESTIONS,
			'exam_grace_seconds' => self::KEY_EXAM_GRACE_SECONDS,
			'flag_daily_cap' => self::KEY_FLAG_DAILY_CAP,
		];
		foreach ($ints as $param => $key) {
			if (array_key_exists($param, $intValues)) {
				$this->setInt($key, $intValues[$param]);
			}
		}
		if (array_key_exists('editor_default', $params)) {
			$this->set(self::KEY_EDITOR_DEFAULT, (string)$params['editor_default']);
		}
	}
}
