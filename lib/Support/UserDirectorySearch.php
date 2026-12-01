<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Directory search matching people by BOTH user id and display name
 * (Check-family pattern, adapted from ArbeitszeitCheck — copy, not import:
 * apps stay standalone). IUserManager::search() alone only matches the id,
 * which is an email/UUID/LDAP fragment on many instances, so name searches
 * would silently hide most of the directory.
 */

namespace OCA\LearnCheck\Support;

use OCP\IUser;
use OCP\IUserManager;

final class UserDirectorySearch
{
	public const MAX_FETCH = 200;

	private function __construct()
	{
	}

	/**
	 * Merged, de-duplicated, display-name-sorted page of matches.
	 *
	 * @return array{users: list<IUser>, truncated: bool}
	 */
	public static function searchByIdOrName(
		IUserManager $userManager,
		string $pattern,
		int $limit,
		int $offset = 0,
	): array {
		$limit = max(1, $limit);
		$offset = max(0, $offset);

		// Over-fetch so merge + paging cannot starve the page, bounded for
		// DoS safety on very large directories.
		$fetchCap = (int)min(max(($offset + $limit) * 2, $offset + $limit + 25), self::MAX_FETCH);

		$byId = (array)$userManager->search($pattern, $fetchCap, 0);
		$byDisplayName = (array)$userManager->searchDisplayName($pattern, $fetchCap, 0);
		$backendCapped = count($byId) >= $fetchCap || count($byDisplayName) >= $fetchCap;

		/** @var array<string, IUser> $merged */
		$merged = [];
		foreach ([$byId, $byDisplayName] as $batch) {
			foreach ($batch as $user) {
				if (!$user instanceof IUser) {
					continue;
				}
				if (!$user->isEnabled()) {
					continue;
				}
				$uid = (string)$user->getUID();
				if ($uid === '' || isset($merged[$uid])) {
					continue;
				}
				$merged[$uid] = $user;
			}
		}

		$users = array_values($merged);
		usort($users, static function (IUser $a, IUser $b): int {
			$byName = strcasecmp((string)$a->getDisplayName(), (string)$b->getDisplayName());
			return $byName !== 0 ? $byName : strcasecmp((string)$a->getUID(), (string)$b->getUID());
		});

		$total = count($users);
		return [
			'users' => array_slice($users, $offset, $limit),
			'truncated' => $backendCapped || $total > ($offset + $limit),
		];
	}
}
