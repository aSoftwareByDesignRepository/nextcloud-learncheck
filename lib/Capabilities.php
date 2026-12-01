<?php

declare(strict_types=1);

namespace OCA\LearnCheck;

use OCA\LearnCheck\Service\LicenseService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\Capabilities\ICapability;

/**
 * Capabilities exposure (MH-14): the companion adapts its UI to instance
 * toggles — gamification, leaderboards, AI, pack limits, offline sync —
 * without hardcoding assumptions (edge 36).
 */
class Capabilities implements ICapability
{
	public function __construct(
		private readonly SettingsService $settings,
		private readonly LicenseService $license,
	) {
	}

	public function getCapabilities(): array
	{
		return [
			'learncheck' => [
				'gamification' => $this->settings->isGamificationEnabled(),
				'streaks' => $this->settings->areStreaksEnabled(),
				'xpBadges' => $this->settings->areXpBadgesEnabled(),
				'leaderboards' => $this->settings->areLeaderboardsEnabled(),
				'offlineSync' => $this->settings->isOfflineSyncAllowed(),
				'publicShares' => $this->settings->arePublicSharesEnabled(),
				'ai' => [
					'enabled' => $this->settings->isAiMasterEnabled(),
					// AI is author/manager-only and license-gated; the
					// companion (learner surface) exposes zero AI routes.
					'companion' => false,
				],
				'packs' => [
					'maxQuestions' => $this->settings->getPackMaxQuestions(),
				],
				'exam' => [
					'onlineOnly' => true,
					'graceSeconds' => $this->settings->getExamGraceSeconds(),
				],
				'license' => [
					'active' => $this->license->isActive(),
				],
				'version' => '1.0.0',
			],
		];
	}
}
