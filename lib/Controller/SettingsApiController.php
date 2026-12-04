<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\LicenseService;
use OCA\LearnCheck\Service\SettingsService;
use OCA\LearnCheck\Support\UserDirectorySearch;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Admin surface: access door, instance toggles, license apply/remove,
 * directory search for the people/group pickers.
 */
class SettingsApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly SettingsService $settings,
		private readonly LicenseService $license,
		private readonly IUserManager $userManager,
		private readonly IGroupManager $groupManager,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function get(): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		return $this->json([
			'access' => [
				'mode' => $this->settings->getAccessMode(),
				'groups' => $this->settings->getAccessAllowedGroupIds(),
				'users' => $this->settings->getAccessAllowedUserIds(),
			],
			'toggles' => $this->settings->allToggles(),
			'license' => $this->license->state(),
		]);
	}

	#[NoAdminRequired]
	public function saveAccess(): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		$this->settings->setAccessMode($this->strParam('mode', 'open'));
		$this->settings->setAccessAllowedGroupIds(array_map('strval', $this->arrayParam('groups')));
		$this->settings->setAccessAllowedUserIds(array_map('strval', $this->arrayParam('users')));
		return $this->json(['ok' => true]);
	}

	#[NoAdminRequired]
	public function saveToggles(): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		$this->settings->saveToggles($this->request->getParams(), $this->uid());
		return $this->json(['ok' => true]);
	}

	#[NoAdminRequired]
	public function applyLicense(): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		$key = $this->strParam('license_key');
		if ($key === '') {
			$key = $this->strParam('licenseKey');
		}
		$r = $this->license->apply($key, $this->uid());
		return $this->json(['ok' => true, 'license' => $r]);
	}

	#[NoAdminRequired]
	public function removeLicense(): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		$this->license->remove($this->uid());
		return $this->json(['ok' => true]);
	}

	/**
	 * People picker directory search (access door + any future seat surface).
	 * Matches user id OR display name; enabled accounts only; admin or manager-gated.
	 */
	#[NoAdminRequired]
	public function searchUsers(): JSONResponse
	{
		$uid = $this->uid();
		if (!$this->access->isAppAdmin($uid)) {
			// Managers must choose assignment audiences from the directory; raw-ID
			// entry is intentionally unavailable. Saving access settings remains admin-only.
			$this->access->assertManager($uid);
		}
		$q = mb_substr(trim($this->strParam('q')), 0, 64);
		if (mb_strlen($q) < 2) {
			return $this->json(['ok' => true, 'users' => [], 'truncated' => false]);
		}
		$limit = min(25, max(1, (int)($this->intParam('limit', 15) ?? 15)));
		$result = UserDirectorySearch::searchByIdOrName($this->userManager, $q, $limit);
		$users = [];
		foreach ($result['users'] as $user) {
			$uid = $user->getUID();
			$users[] = [
				'id' => $uid,
				'userId' => $uid,
				'displayName' => $user->getDisplayName(),
			];
		}
		return $this->json(['ok' => true, 'users' => $users, 'truncated' => $result['truncated']]);
	}

	/** Group picker directory search for the access door and assignment audiences; admin or manager-gated. */
	#[NoAdminRequired]
	public function searchGroups(): JSONResponse
	{
		$uid = $this->uid();
		if (!$this->access->isAppAdmin($uid)) {
			$this->access->assertManager($uid);
		}
		$q = mb_substr(trim($this->strParam('q')), 0, 64);
		if (mb_strlen($q) < 2) {
			return $this->json(['ok' => true, 'groups' => [], 'truncated' => false]);
		}
		$limit = min(25, max(1, (int)($this->intParam('limit', 15) ?? 15)));
		$matches = $this->groupManager->search($q, $limit + 1);
		$truncated = count($matches) > $limit;
		$groups = [];
		foreach (array_slice($matches, 0, $limit) as $group) {
			$gid = $group->getGID();
			$groups[] = [
				'id' => $gid,
				'groupId' => $gid,
				'displayName' => $group->getDisplayName(),
			];
		}
		return $this->json(['ok' => true, 'groups' => $groups, 'truncated' => $truncated]);
	}
}
