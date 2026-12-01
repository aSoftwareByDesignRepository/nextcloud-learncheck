<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCP\IConfig;

/**
 * User-local calendar days (streaks, due counts, obligations) — never UTC
 * (dutycheck 20261019 / invoicecheck 20261031 lesson).
 */
final class UserClock
{
	public function __construct(
		private readonly IConfig $config,
	) {
	}

	public function timezoneFor(string $uid): \DateTimeZone
	{
		$tz = (string)$this->config->getUserValue($uid, 'core', 'timezone', '');
		try {
			return $tz !== '' ? new \DateTimeZone($tz) : new \DateTimeZone('UTC');
		} catch (\Throwable) {
			return new \DateTimeZone('UTC');
		}
	}

	/** 'YYYY-MM-DD' in the user's timezone. */
	public function dayFor(string $uid, ?\DateTimeInterface $at = null): string
	{
		$at = $at ?? new \DateTimeImmutable('now', $this->timezoneFor($uid));
		$local = \DateTimeImmutable::createFromInterface($at)->setTimezone($this->timezoneFor($uid));
		return $local->format('Y-m-d');
	}

	/** Start of the user's local day as a UTC instant. */
	public function dayStartUtc(string $uid, string $day): \DateTimeImmutable
	{
		$local = new \DateTimeImmutable($day . ' 00:00:00', $this->timezoneFor($uid));
		return $local->setTimezone(new \DateTimeZone('UTC'));
	}

	/**
	 * Count of user-local days between two instants (>=0).
	 */
	public function daysBetween(string $uid, \DateTimeInterface $from, \DateTimeInterface $to): int
	{
		$tz = $this->timezoneFor($uid);
		$a = \DateTimeImmutable::createFromInterface($from)->setTimezone($tz)->setTime(0, 0);
		$b = \DateTimeImmutable::createFromInterface($to)->setTimezone($tz)->setTime(0, 0);
		return (int)$a->diff($b)->format('%r%a');
	}
}
