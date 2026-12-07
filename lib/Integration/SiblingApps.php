<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Integration;

use OCP\App\IAppManager;

/**
 * §12.6 sibling availability probe — every LearnCheck integration
 * "degrades to nothing when the sibling isn't installed". All checks go
 * through {@see IAppManager::isEnabledForUser()} so group-scoped app
 * enablement is respected for the current user; any error degrades to
 * `false`: a sibling in a broken state must never take LearnCheck
 * surfaces down with it.
 */
final class SiblingApps
{
	public const ARBEITSZEITCHECK = 'arbeitszeitcheck';
	public const DUTYCHECK = 'dutycheck';
	public const TICKETCHECK = 'ticketcheck';
	public const CIRCLES = 'circles';

	public function __construct(private readonly IAppManager $appManager)
	{
	}

	public function isEnabled(string $appId): bool
	{
		try {
			return $this->appManager->isEnabledForUser($appId);
		} catch (\Throwable) {
			return false;
		}
	}

	public function dutycheck(): bool
	{
		return $this->isEnabled(self::DUTYCHECK);
	}

	public function arbeitszeitcheck(): bool
	{
		return $this->isEnabled(self::ARBEITSZEITCHECK);
	}

	public function ticketcheck(): bool
	{
		return $this->isEnabled(self::TICKETCHECK);
	}

	public function circles(): bool
	{
		return $this->isEnabled(self::CIRCLES);
	}

	/**
	 * Shape of the `GET /integrations` payload (§10.9): booleans only,
	 * never exception details.
	 *
	 * @return array{azc:bool, dutycheck:bool, ticketcheck:bool}
	 */
	public function summary(): array
	{
		return [
			'azc' => $this->arbeitszeitcheck(),
			'dutycheck' => $this->dutycheck(),
			'ticketcheck' => $this->ticketcheck(),
		];
	}
}
