<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\LicenseException;
use OCA\LearnCheck\License\Lrc2Codec;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;

/**
 * LRC2 license state + gates (spec §13.4).
 *
 * - Companion access requires an active license (any tier).
 * - AI routes require an active license (BQ-6) — any tier.
 * - Seat meter: a seat is a distinct user with ≥1 active obligation or
 *   assignment in the license period. Exceeding the org cap surfaces a
 *   warning — never a hard block mid-obligation (contractual enforcement).
 * - `edu` tier: unlimited seats (flat site license).
 */
class LicenseService
{
	public const KEY_LICENSE_KEY = 'license_key';

	public function __construct(
		private readonly SettingsService $settings,
		private readonly ITimeFactory $timeFactory,
		private readonly IDBConnection $db,
	) {
	}

	private function storedKey(): string
	{
		return $this->settings->get(self::KEY_LICENSE_KEY);
	}

	/**
	 * Verified license state, or null when no/invalid key is stored.
	 * @return array{payload:array<string,mixed>,valid:bool,validUntil:string,mobileSeats:int,tier:string,customerId:string}|null
	 */
	public function state(): ?array
	{
		$key = $this->storedKey();
		if ($key === '') {
			return null;
		}
		$verified = Lrc2Codec::parseAndVerify($key);
		if ($verified === null) {
			return null;
		}
		$p = $verified['payload'];
		$today = $this->timeFactory->getDateTime()->format('Y-m-d');
		return [
			'payload' => $p,
			'valid' => Lrc2Codec::isValidOn((string)$p['validUntil'], $today),
			'validUntil' => (string)$p['validUntil'],
			'mobileSeats' => (int)$p['mobileSeats'],
			'tier' => (string)$p['tier'],
			'customerId' => (string)$p['customerId'],
		];
	}

	public function isActive(): bool
	{
		$state = $this->state();
		return $state !== null && $state['valid'];
	}

	/**
	 * Apply a new wire key. Verifies BEFORE persisting — a bad key never
	 * reaches storage.
	 */
	public function apply(string $wireKey, string $actor): array
	{
		$error = Lrc2Codec::classifyError($wireKey);
		if ($error !== '') {
			throw new DomainException('license_invalid', match ($error) {
				Lrc2Codec::ERROR_INVALID_FORMAT => 'The key does not have the expected LRC2.<payload>.<signature> shape.',
				Lrc2Codec::ERROR_INVALID_SIGNATURE => 'The signature does not match — the key was altered or not issued for LearnCheck.',
				default => 'The license payload is invalid.',
			}, 422);
		}
		$this->settings->set(self::KEY_LICENSE_KEY, Lrc2Codec::normalizeWireKey($wireKey));
		return $this->state();
	}

	public function remove(string $actor): void
	{
		$this->settings->set(self::KEY_LICENSE_KEY, '');
	}

	/**
	 * Companion gate: valid license required. Seat overage is a warning —
	 * never blocks a learner mid-obligation.
	 */
	public function assertCompanionAccess(): void
	{
		$state = $this->state();
		if ($state === null) {
			throw new LicenseException('license_required');
		}
		if (!$state['valid']) {
			throw new LicenseException('license_expired');
		}
	}

	/** AI gate (BQ-6): any valid LRC2 tier unlocks AI assist. */
	public function assertAiAccess(): void
	{
		$this->assertCompanionAccess();
	}

	/**
	 * Statuses whose obligation keeps the seat occupied: anything the
	 * learner still has to act on, plus scheduled future obligations.
	 * Terminal states (done/waived/removed/declined) release the seat —
	 * a user who completed last year's training must not consume one
	 * forever (spec §13.4: a seat is an ACTIVE obligation).
	 */
	private const SEAT_ACTIVE_STATUSES = [
		ObligationService::STATUS_SCHEDULED,
		ObligationService::STATUS_OPEN,
		ObligationService::STATUS_IN_PROGRESS,
		ObligationService::STATUS_OVERDUE,
		ObligationService::STATUS_EXPIRED_RENEWAL,
	];

	/**
	 * Live seat count: distinct users holding at least one active
	 * obligation right now. Free web learners without assignments do
	 * not consume seats (spec §13.4).
	 */
	public function seatsInUse(): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->createFunction('COUNT(DISTINCT user_id)'))
			->from('lrc_obligation')
			->where($qb->expr()->in('status', $qb->createNamedParameter(self::SEAT_ACTIVE_STATUSES, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
		return (int)$qb->executeQuery()->fetchOne();
	}

	/**
	 * Seat meter for the license page: {used, cap, tier, over}.
	 */
	public function seatMeter(): array
	{
		$state = $this->state();
		$used = $this->seatsInUse();
		if ($state === null) {
			return ['used' => $used, 'cap' => null, 'tier' => null, 'over' => false, 'licensed' => false];
		}
		$cap = $state['tier'] === 'edu' ? null : $state['mobileSeats'];
		return [
			'used' => $used,
			'cap' => $cap,
			'tier' => $state['tier'],
			'over' => $cap !== null && $used > $cap,
			'licensed' => $state['valid'],
			'validUntil' => $state['validUntil'],
			'customerId' => $state['customerId'],
		];
	}
}
