<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Integration;

use OCP\IDBConnection;
use OCP\IUserManager;

/**
 * Read-only Circles adapter for E6 study teams.
 *
 * Circles 35 exposes rich mutation services but no stable public OCP read
 * facade for "the local user members of this circle". This adapter therefore
 * performs narrow read-only SQL against the two Circles storage tables and
 * fails closed whenever the app or its schema is absent. It never writes to
 * Circles, never trusts cached display identities, and filters every returned
 * uid through the local user manager so remote/orphaned rows cannot become
 * LearnCheck users by accident.
 */
final class CirclesBridge
{
	private const APP_ID = 'circles';
	private const TYPE_USER = 1;
	private const LEVEL_MEMBER = 1;
	private const STATUS_MEMBER = 'Member';

	public function __construct(
		private readonly SiblingApps $siblings,
		private readonly IDBConnection $db,
		private readonly IUserManager $users,
	) {
	}

	public function available(): bool
	{
		try {
			return $this->siblings->isEnabled(self::APP_ID)
				&& $this->db->tableExists('circles_circle')
				&& $this->db->tableExists('circles_member');
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Circles in which the user has an active local user membership.
	 *
	 * @return list<array{id:string,name:string}>
	 */
	public function circlesForUser(string $uid): array
	{
		if (!$this->available()) {
			return [];
		}
		try {
			$rows = $this->db->executeQuery(
				'SELECT c.unique_id, c.display_name'
				. ' FROM *PREFIX*circles_circle c'
				. ' INNER JOIN *PREFIX*circles_member m ON m.circle_id = c.unique_id'
				. ' WHERE m.user_id = ? AND m.user_type = ? AND m.instance = ? AND m.level >= ? AND m.status = ?'
				. ' GROUP BY c.unique_id, c.display_name'
				. ' ORDER BY c.display_name ASC, c.unique_id ASC',
				[$uid, self::TYPE_USER, '', self::LEVEL_MEMBER, self::STATUS_MEMBER]
			)->fetchAll();
		} catch (\Throwable) {
			return [];
		}
		$out = [];
		foreach ($rows as $row) {
			$id = trim((string)($row['unique_id'] ?? ''));
			if ($id === '') {
				continue;
			}
			$out[] = [
				'id' => $id,
				'name' => trim((string)($row['display_name'] ?? '')) !== '' ? (string)$row['display_name'] : $id,
			];
		}
		return $out;
	}

	public function isActiveMember(string $uid, string $circleId): bool
	{
		if (!$this->available() || trim($circleId) === '') {
			return false;
		}
		try {
			$found = $this->db->executeQuery(
				'SELECT 1 FROM *PREFIX*circles_member'
				. ' WHERE circle_id = ? AND user_id = ? AND user_type = ? AND instance = ? AND level >= ? AND status = ?'
				. ' LIMIT 1',
				[$circleId, $uid, self::TYPE_USER, '', self::LEVEL_MEMBER, self::STATUS_MEMBER]
			)->fetchOne();
		} catch (\Throwable) {
			return false;
		}
		return $found !== false && $found !== null;
	}

	/**
	 * Internal local-user member resolution for system fan-out. Null means the
	 * circle or schema is absent; an existing empty circle is a legitimate empty
	 * list. Remote/orphaned member rows are filtered through the user manager.
	 *
	 * @return list<string>|null
	 */
	public function memberUserIds(string $circleId): ?array
	{
		$circleId = trim($circleId);
		if (!$this->available() || $circleId === '') {
			return null;
		}
		try {
			$exists = $this->db->executeQuery(
				'SELECT 1 FROM *PREFIX*circles_circle WHERE unique_id = ? LIMIT 1',
				[$circleId]
			)->fetchOne();
			if ($exists === false || $exists === null) {
				return null;
			}
			$rows = $this->db->executeQuery(
				'SELECT DISTINCT user_id FROM *PREFIX*circles_member'
				. ' WHERE circle_id = ? AND user_type = ? AND instance = ? AND level >= ? AND status = ?'
				. ' ORDER BY user_id ASC',
				[$circleId, self::TYPE_USER, '', self::LEVEL_MEMBER, self::STATUS_MEMBER]
			)->fetchAll();
		} catch (\Throwable) {
			return null;
		}
		$uids = [];
		foreach ($rows as $row) {
			$memberUid = trim((string)($row['user_id'] ?? ''));
			if ($memberUid !== '' && $this->users->get($memberUid) !== null) {
				$uids[$memberUid] = true;
			}
		}
		return array_keys($uids);
	}

	/**
	 * Member-visible, aggregate-only snapshot. Null means the requester is not
	 * an active member (or the circle/schema disappeared); callers must use the
	 * same public state for both cases so this endpoint is no existence oracle.
	 *
	 * @return array{circle_id:string,name:string,member_user_ids:list<string>}|null
	 */
	public function memberSnapshot(string $requesterUid, string $circleId): ?array
	{
		$circleId = trim($circleId);
		if (!$this->isActiveMember($requesterUid, $circleId)) {
			return null;
		}
		try {
			$name = $this->db->executeQuery(
				'SELECT display_name FROM *PREFIX*circles_circle WHERE unique_id = ? LIMIT 1',
				[$circleId]
			)->fetchOne();
		} catch (\Throwable) {
			return null;
		}
		$memberIds = $this->memberUserIds($circleId);
		if ($memberIds === null) {
			return null;
		}
		return [
			'circle_id' => $circleId,
			'name' => is_string($name) && trim($name) !== '' ? trim($name) : $circleId,
			'member_user_ids' => $memberIds,
		];
	}
}
