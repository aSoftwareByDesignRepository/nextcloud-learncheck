<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Exception\AppAccessDeniedException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\RoleDeniedException;
use OCP\IGroupManager;
use OCP\IUserSession;

/**
 * Access door (Open/Restricted + allowed groups/users + App Admin role) and
 * the LearCheck role model (§3.1):
 *   learner  — every allowed user (default)
 *   author   — member of authors group (default lrc_authors)
 *   manager  — member of managers group (default lrc_managers); implies author
 *   admin    — NC admin, admins group, or explicit app-admin list
 *
 * Role checks are per-request and never cached (edge 24).
 */
class AccessControlService
{
	public function __construct(
		private readonly SettingsService $settings,
		private readonly IGroupManager $groupManager,
		private readonly IUserSession $userSession,
	) {
	}

	public function currentUid(): ?string
	{
		return $this->userSession->getUser()?->getUID();
	}

	public function requireUid(): string
	{
		$uid = $this->currentUid();
		if ($uid === null) {
			throw new AppAccessDeniedException();
		}
		return $uid;
	}

	// ── Access door ────────────────────────────────────────────────

	public function canUseApp(string $uid): bool
	{
		if ($this->isAppAdmin($uid)) {
			return true;
		}
		if ($this->settings->getAccessMode() === 'open') {
			return true;
		}
		if (in_array($uid, $this->settings->getAccessAllowedUserIds(), true)) {
			return true;
		}
		foreach ($this->settings->getAccessAllowedGroupIds() as $gid) {
			if ($this->groupManager->isInGroup($uid, $gid)) {
				return true;
			}
		}
		return false;
	}

	public function isAppAdmin(string $uid): bool
	{
		if ($this->groupManager->isAdmin($uid)) {
			return true;
		}
		if (in_array($uid, $this->settings->getAppAdminUserIds(), true)) {
			return true;
		}
		return $this->groupManager->isInGroup($uid, $this->settings->getAdminsGroupId());
	}

	public function assertAccess(?string $uid = null): string
	{
		$uid = $uid ?? $this->requireUid();
		if (!$this->canUseApp($uid)) {
			throw new AppAccessDeniedException();
		}
		return $uid;
	}

	public function assertAppAdmin(?string $uid = null): string
	{
		$uid = $uid ?? $this->requireUid();
		if (!$this->isAppAdmin($uid)) {
			throw new RoleDeniedException('app_admin_required');
		}
		return $uid;
	}

	// ── Roles ──────────────────────────────────────────────────────

	public function isAuthor(string $uid): bool
	{
		if ($this->isAppAdmin($uid)) {
			return true;
		}
		return $this->groupManager->isInGroup($uid, $this->settings->getAuthorsGroupId())
			|| $this->groupManager->isInGroup($uid, $this->settings->getManagersGroupId());
	}

	public function isManager(string $uid): bool
	{
		if ($this->isAppAdmin($uid)) {
			return true;
		}
		return $this->groupManager->isInGroup($uid, $this->settings->getManagersGroupId());
	}

	/** author|manager|admin — the AI-assist role gate (NN-11) */
	public function hasAiRole(string $uid): bool
	{
		return $this->isAuthor($uid) || $this->isManager($uid);
	}

	public function assertAuthor(?string $uid = null): string
	{
		$uid = $this->assertAccess($uid);
		if (!$this->isAuthor($uid)) {
			throw new RoleDeniedException('author_required');
		}
		return $uid;
	}

	public function assertManager(?string $uid = null): string
	{
		$uid = $this->assertAccess($uid);
		if (!$this->isManager($uid)) {
			throw new RoleDeniedException('manager_required');
		}
		return $uid;
	}

	public function roleOf(string $uid): string
	{
		if ($this->isAppAdmin($uid)) {
			return 'admin';
		}
		if ($this->isManager($uid)) {
			return 'manager';
		}
		if ($this->isAuthor($uid)) {
			return 'author';
		}
		return 'learner';
	}
}
