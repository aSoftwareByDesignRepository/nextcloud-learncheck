<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Integration;

/**
 * Consumer-side bridge to ArbeitszeitCheck's public org facade.
 *
 * No sibling class is imported or loaded statically. When AZC is absent,
 * disabled for this user, too old, or contract-broken, every read degrades
 * to an empty result and status() carries the probe reason.
 *
 * Currently contract-backed: manager/approver resolution and team ids for
 * one user. AZC v1 does not expose a team directory/membership read needed
 * for assignment targeting; that remains producer-contract work in AZC.
 */
class AzcOrgBridge
{
	public const APP_ID = 'arbeitszeitcheck';
	public const FACADE_CLASS = 'OCA\\ArbeitszeitCheck\\Public\\AzcOrgReadFacade';
	public const MIN_FACADE_VERSION = 1;

	/** @var list<string> */
	private const REQUIRED_METHODS = ['managersFor', 'teamIdsFor'];

	public function __construct(
		private readonly FacadeProbe $probe,
		private readonly SiblingFacadeLocator $locator,
	) {
	}

	/** @return array{app:bool,org_read:bool,reason:?string,team_targeting:bool,team_targeting_reason:string} */
	public function status(): array
	{
		$probe = $this->probe->probe(
			self::APP_ID,
			self::FACADE_CLASS,
			self::MIN_FACADE_VERSION,
			self::REQUIRED_METHODS,
		);

		$facadeResolvable = $probe['usable'] && $this->locator->get(self::FACADE_CLASS) !== null;
		$reason = $probe['reason'];
		if ($probe['usable'] && !$facadeResolvable) {
			$reason = 'facade_unresolvable';
		}

		return [
			'app' => $probe['app'],
			'org_read' => $probe['usable'] && $facadeResolvable,
			'reason' => $reason,
			// The v1 facade has teamIdsFor(uid), but no team directory or
			// members-of-team read. Do not pretend assignment targeting is
			// available until AZC versions that producer contract.
			'team_targeting' => false,
			'team_targeting_reason' => $probe['usable'] && $facadeResolvable ? 'producer_contract_missing' : (string)$reason,
		];
	}

	/** @return list<string> */
	public function managersFor(string $uid): array
	{
		$facade = $this->facade();
		if ($facade === null || trim($uid) === '') {
			return [];
		}
		try {
			$out = [];
			foreach ((array)$facade->managersFor($uid) as $manager) {
				$manager = trim((string)$manager);
				if ($manager !== '') {
					$out[$manager] = true;
				}
			}
			return array_keys($out);
		} catch (\Throwable) {
			return [];
		}
	}

	/** @return list<int> */
	public function teamIdsFor(string $uid): array
	{
		$facade = $this->facade();
		if ($facade === null || trim($uid) === '') {
			return [];
		}
		try {
			$out = [];
			foreach ((array)$facade->teamIdsFor($uid) as $teamId) {
				$teamId = (int)$teamId;
				if ($teamId > 0) {
					$out[$teamId] = true;
				}
			}
			return array_map('intval', array_keys($out));
		} catch (\Throwable) {
			return [];
		}
	}

	private function facade(): ?object
	{
		$probe = $this->probe->probe(
			self::APP_ID,
			self::FACADE_CLASS,
			self::MIN_FACADE_VERSION,
			self::REQUIRED_METHODS,
		);
		if (!$probe['usable']) {
			return null;
		}
		return $this->locator->get(self::FACADE_CLASS);
	}
}
