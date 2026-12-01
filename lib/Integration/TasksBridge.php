<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Integration;

use OCP\App\IAppManager;
use OCP\Calendar\ICalendarIsWritable;
use OCP\Calendar\ICreateFromString;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * NC Tasks/Calendar bridge (US-083 AC-2), copied in shape from the family
 * CustomerCheck VTodoService but without a sibling dependency.
 *
 * This is deliberately a one-way create primitive: Nextcloud's public
 * calendar API exposes createFromString, not update/delete. Completion
 * lifecycle wiring therefore must not promise removal until a supported
 * write/delete contract exists. Absent Tasks app, no writable calendar, or
 * a CalDAV failure all degrade to false/null — never a business-action 500.
 */
class TasksBridge
{
	public const TASKS_APP_ID = 'tasks';

	public function __construct(
		private readonly IAppManager $appManager,
		private readonly ICalendarManager $calendarManager,
		private readonly IUserManager $userManager,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @return array{app:bool,writable_calendar:bool,usable:bool,reason:?string} */
	public function status(string $uid): array
	{
		if (!$this->tasksEnabled($uid)) {
			return ['app' => false, 'writable_calendar' => false, 'usable' => false, 'reason' => 'disabled'];
		}
		$calendar = $this->pickCalendar($uid);
		if ($calendar === null) {
			return ['app' => true, 'writable_calendar' => false, 'usable' => false, 'reason' => 'no_writable_calendar'];
		}
		return ['app' => true, 'writable_calendar' => true, 'usable' => true, 'reason' => null];
	}

	public function isAvailable(string $uid): bool
	{
		return $this->status($uid)['usable'];
	}

	/**
	 * Create the deterministic VTODO object for one obligation.
	 * Returns the object URI-like identifier or null when unavailable/failed.
	 * A repeated create for the same obligation is expected to fail closed
	 * because CalDAV rejects duplicate UIDs; callers must treat null as
	 * "not created now", not as data loss.
	 */
	public function createObligationTask(
		string $uid,
		int $obligationId,
		string $title,
		?\DateTimeInterface $due,
		?string $courseUrl = null,
	): ?string {
		$title = trim($title);
		if (trim($uid) === '' || $obligationId <= 0 || $title === '' || !$this->tasksEnabled($uid)) {
			return null;
		}
		$calendar = $this->pickCalendar($uid);
		if ($calendar === null) {
			return null;
		}

		$objectUid = 'learncheck-obligation-' . $obligationId . '@learncheck';
		$objectName = $objectUid . '.ics';
		try {
			// VTODOs carry no invitations/scheduling; the minimal writer avoids
			// spinning up the full CalDAV/iMIP pipeline (NC ≥32 public API).
			$calendar->createFromStringMinimal($objectName, $this->buildVTodo($objectUid, $title, $due, $courseUrl));
			return $calendar->getUri() . '/' . $objectName;
		} catch (\Throwable $e) {
			$this->logger->warning('learncheck could not create obligation VTODO', [
				'obligationId' => $obligationId,
				'exception' => $e->getMessage(),
			]);
			return null;
		}
	}

	private function tasksEnabled(string $uid): bool
	{
		try {
			$user = $this->userManager->get($uid);
			if ($user === null) {
				return false;
			}
			return $this->appManager->isEnabledForUser(self::TASKS_APP_ID, $user);
		} catch (\Throwable) {
			return false;
		}
	}

	private function pickCalendar(string $uid): ?ICreateFromString
	{
		foreach ($this->calendarsFor($uid) as $calendar) {
			return $calendar;
		}
		return null;
	}

	/** @return list<ICreateFromString> */
	private function calendarsFor(string $uid): array
	{
		if (trim($uid) === '') {
			return [];
		}
		try {
			$calendars = $this->calendarManager->getCalendarsForPrincipal('principals/users/' . $uid);
		} catch (\Throwable $e) {
			$this->logger->debug('learncheck could not enumerate calendars', ['exception' => $e->getMessage()]);
			return [];
		}

		$writable = [];
		foreach ($calendars as $calendar) {
			if (!$calendar instanceof ICreateFromString || $calendar->isDeleted()) {
				continue;
			}
			if ($calendar instanceof ICalendarIsWritable && !$calendar->isWritable()) {
				continue;
			}
			$writable[] = $calendar;
		}
		return $writable;
	}

	private function buildVTodo(string $uid, string $title, ?\DateTimeInterface $due, ?string $courseUrl): string
	{
		$lines = [
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Software by Design//LearnCheck//EN',
			'CALSCALE:GREGORIAN',
			'BEGIN:VTODO',
			'UID:' . self::escapeText($uid),
			'DTSTAMP:' . gmdate('Ymd\THis\Z'),
			'SUMMARY:' . self::escapeText($title),
			'STATUS:NEEDS-ACTION',
			'PERCENT-COMPLETE:0',
			'CATEGORIES:LearnCheck',
		];
		if ($due !== null) {
			$lines[] = 'DUE;VALUE=DATE:' . $due->format('Ymd');
		}
		if ($courseUrl !== null && trim($courseUrl) !== '') {
			$url = preg_replace('/[\x00-\x1F\x7F\s]/', '', $courseUrl);
			if (is_string($url) && $url !== '') {
				$lines[] = 'URL:' . $url;
			}
		}
		$lines[] = 'END:VTODO';
		$lines[] = 'END:VCALENDAR';
		return self::fold($lines);
	}

	/** RFC 5545 TEXT escaping. */
	private static function escapeText(string $value): string
	{
		$value = str_replace(["\r\n", "\r"], "\n", $value);
		return str_replace(
			['\\', ';', ',', "\n"],
			['\\\\', '\\;', '\\,', '\\n'],
			$value,
		);
	}

	/**
	 * RFC 5545 line joining/folding; multi-byte characters are never split.
	 * @param list<string> $lines
	 */
	private static function fold(array $lines): string
	{
		$out = [];
		foreach ($lines as $line) {
			if (strlen($line) <= 75) {
				$out[] = $line;
				continue;
			}
			$current = '';
			$length = mb_strlen($line, 'UTF-8');
			for ($i = 0; $i < $length; $i++) {
				$char = mb_substr($line, $i, 1, 'UTF-8');
				if (strlen($current) + strlen($char) > 75) {
					$out[] = $current;
					$current = ' ' . $char;
					continue;
				}
				$current .= $char;
			}
			if ($current !== '') {
				$out[] = $current;
			}
		}
		return implode("\r\n", $out) . "\r\n";
	}
}
