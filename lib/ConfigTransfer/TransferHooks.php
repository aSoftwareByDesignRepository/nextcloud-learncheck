<?php

declare(strict_types=1);

/**
 * LearnCheck wiring for the shared transfer engine.
 *
 * Validation mirrors the settings API's semantic boundaries (booleans,
 * bounded integers, enums, JSON id lists). LearnCheck has no platform
 * restriction mirror: the access door is app-local appconfig, so the
 * mirrored-writer contract is deliberately a defensive no-op.
 */

namespace OCA\LearnCheck\ConfigTransfer;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\SettingsService;
use OCA\LearnCheck\Service\UpgradeBackupService;
use Psr\Log\LoggerInterface;

final class TransferHooks implements ConfigTransferHooks
{
	/** @var list<string> */
	private const BOOL_KEYS = [
		SettingsService::KEY_GAMIFICATION,
		SettingsService::KEY_STREAKS,
		SettingsService::KEY_XP_BADGES,
		SettingsService::KEY_LEADERBOARDS,
		SettingsService::KEY_OFFLINE_SYNC,
		SettingsService::KEY_AI_MASTER,
		SettingsService::KEY_AI_DRAFT,
		SettingsService::KEY_AI_IMPROVE,
		SettingsService::KEY_AI_REVIEW,
		SettingsService::KEY_AI_SUMMARY,
		SettingsService::KEY_PUBLIC_SHARES,
		SettingsService::KEY_ALLOW_EXTERNAL_MEDIA,
		SettingsService::KEY_SEED_DEMO,
	];

	/** @var array<string,array{0:int,1:int}> */
	private const INT_BOUNDS = [
		SettingsService::KEY_AI_USER_DAILY_CAP => [1, 10000],
		SettingsService::KEY_AI_INSTANCE_DAILY_BUDGET => [1, 1000000],
		SettingsService::KEY_MEDIA_MAX_MB => [1, 2048],
		SettingsService::KEY_RESPONSE_RETENTION_MONTHS => [0, 1200],
		SettingsService::KEY_ANON_RETENTION_MONTHS => [1, 1200],
		SettingsService::KEY_PACK_MAX_QUESTIONS => [50, 10000],
		SettingsService::KEY_EXAM_GRACE_SECONDS => [0, 86400],
		SettingsService::KEY_FLAG_DAILY_CAP => [1, 1000],
	];

	/** @var list<string> */
	private const JSON_LIST_KEYS = [
		SettingsService::KEY_ACCESS_ALLOWED_USER_IDS,
		SettingsService::KEY_ACCESS_ALLOWED_GROUP_IDS,
		SettingsService::KEY_APP_ADMIN_USER_IDS,
	];

	public function __construct(
		private readonly AccessControlService $access,
		private readonly UpgradeBackupService $backups,
		private readonly LoggerInterface $logger,
	) {
	}

	public function requireTransferAdmin(string $uid): void
	{
		$this->access->assertAppAdmin($uid);
	}

	public function validateValue(string $key, string $value): ?string
	{
		if (strlen($value) > 65536) {
			return 'TOO_LONG';
		}
		if (in_array($key, self::BOOL_KEYS, true)) {
			return in_array(strtolower($value), ['0', '1', 'true', 'false'], true) ? null : 'INVALID_BOOL';
		}
		if (isset(self::INT_BOUNDS[$key])) {
			if (!is_numeric($value) || (string)(int)$value !== trim($value)) {
				return 'INVALID_INT';
			}
			[$min, $max] = self::INT_BOUNDS[$key];
			$int = (int)$value;
			return $int >= $min && $int <= $max ? null : 'OUT_OF_RANGE';
		}
		if ($key === SettingsService::KEY_ACCESS_MODE) {
			return in_array($value, ['open', 'restricted'], true) ? null : 'INVALID_ACCESS_MODE';
		}
		if ($key === SettingsService::KEY_EDITOR_DEFAULT) {
			return in_array($value, ['rich', 'markdown'], true) ? null : 'INVALID_EDITOR_DEFAULT';
		}
		if (in_array($key, self::JSON_LIST_KEYS, true)) {
			if ($value === '') {
				return null;
			}
			$decoded = json_decode($value, true);
			if (!is_array($decoded)) {
				return 'INVALID_JSON';
			}
			foreach ($decoded as $item) {
				if (!is_string($item)) {
					return 'INVALID_ID_LIST';
				}
			}
			return null;
		}
		if ($key === SettingsService::KEY_INTEGRATIONS) {
			if ($value === '') {
				return null;
			}
			return is_array(json_decode($value, true)) ? null : 'INVALID_JSON';
		}
		if (in_array($key, [
			SettingsService::KEY_AUTHORS_GROUP,
			SettingsService::KEY_MANAGERS_GROUP,
			SettingsService::KEY_ADMINS_GROUP,
		], true)) {
			return preg_match('/^[^\\s]{1,191}$/', $value) === 1 ? null : 'INVALID_GROUP_ID';
		}
		if ($key === SettingsService::KEY_AI_ACK_AT) {
			return $value === '' || strtotime($value) !== false ? null : 'INVALID_TIMESTAMP';
		}
		if ($key === SettingsService::KEY_AI_ACK_VERSION) {
			return preg_match('/^v\\d+$/', $value) === 1 ? null : 'INVALID_VERSION';
		}
		return null;
	}

	public function normalizeValue(string $key, string $value): string
	{
		if (in_array($key, self::BOOL_KEYS, true)) {
			return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
		}
		if (isset(self::INT_BOUNDS[$key])) {
			return (string)(int)$value;
		}
		if ($key === SettingsService::KEY_ACCESS_MODE) {
			return $value === 'restricted' ? 'restricted' : 'open';
		}
		if ($key === SettingsService::KEY_EDITOR_DEFAULT) {
			return $value === 'markdown' ? 'markdown' : 'rich';
		}
		if (in_array($key, self::JSON_LIST_KEYS, true)) {
			$decoded = $value === '' ? [] : json_decode($value, true);
			if (!is_array($decoded)) {
				return $value; // validateValue already rejected malformed input
			}
			$strings = array_values(array_unique(array_filter($decoded, 'is_string')));
			return json_encode($strings, JSON_THROW_ON_ERROR);
		}
		return $value;
	}

	public function validateMirrored(array $keyValues): ?string
	{
		return $keyValues === [] ? null : 'NO_MIRRORED_KEYS';
	}

	public function writeMirrored(array $keyValues): void
	{
		if ($keyValues !== []) {
			throw new \InvalidArgumentException('NO_MIRRORED_KEYS');
		}
	}

	public function securityRelevantKeys(): array
	{
		return [
			SettingsService::KEY_ACCESS_MODE,
			SettingsService::KEY_ACCESS_ALLOWED_USER_IDS,
			SettingsService::KEY_ACCESS_ALLOWED_GROUP_IDS,
			SettingsService::KEY_APP_ADMIN_USER_IDS,
			SettingsService::KEY_AUTHORS_GROUP,
			SettingsService::KEY_MANAGERS_GROUP,
			SettingsService::KEY_ADMINS_GROUP,
			SettingsService::KEY_AI_MASTER,
			SettingsService::KEY_PUBLIC_SHARES,
			SettingsService::KEY_ALLOW_EXTERNAL_MEDIA,
			SettingsService::KEY_RESPONSE_RETENTION_MONTHS,
			SettingsService::KEY_ANON_RETENTION_MONTHS,
		];
	}

	public function createSafetySnapshot(string $reason): ?string
	{
		try {
			// TransferService holds UpgradeBackupService::LOCK_KEY shared for
			// the whole apply; re-acquiring it exclusively would deadlock.
			$result = $this->backups->createSnapshotWithoutLock($reason);
			return (string)($result['id'] ?? '');
		} catch (\Throwable) {
			if ($this->backups->hasDataToBackup()) {
				throw new \RuntimeException('TRANSFER_SNAPSHOT_FAILED');
			}
			return null;
		}
	}

	public function settingsSectionForKey(string $key): ?string
	{
		return match (true) {
			str_starts_with($key, 'access_') || $key === 'app_admin_user_ids'
				|| str_ends_with($key, '_group_id') => 'access',
			str_starts_with($key, 'ai_') => 'ai',
			str_contains($key, 'gamification') || str_contains($key, 'streaks')
				|| str_contains($key, 'xp_badges') || str_contains($key, 'leaderboards') => 'gamification',
			str_contains($key, 'public_shares') || str_contains($key, 'retention')
				|| str_contains($key, 'media') => 'privacy',
			$key === 'integrations_json' => 'integrations',
			default => 'general',
		};
	}

	public function auditEvent(string $action, string $actor, array $details): void
	{
		$this->logger->info('learncheck: config transfer ' . $action, [
			'app' => 'learncheck',
			'actor' => $actor === '' ? 'cli' : $actor,
			'details' => $details,
		]);
	}
}
