<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Integration;

/**
 * Edge-25 facade probe: detect an absent sibling, a missing facade, an
 * older facade contract, or a contract-method loss before any integration
 * touches the sibling. Probing never throws into a user-facing surface.
 */
final class FacadeProbe
{
	public function __construct(private readonly SiblingApps $siblings)
	{
	}

	/**
	 * @param list<string> $requiredMethods
	 * @return array{app:bool,usable:bool,reason:?string,facade_version:int,missing_methods:list<string>}
	 */
	public function probe(string $appId, string $facadeClass, int $minVersion, array $requiredMethods = []): array
	{
		$base = [
			'app' => false,
			'usable' => false,
			'reason' => null,
			'facade_version' => 0,
			'missing_methods' => [],
		];

		if (!$this->siblings->isEnabled($appId)) {
			$base['reason'] = 'disabled';
			return $base;
		}
		$base['app'] = true;

		try {
			$exists = class_exists($facadeClass);
		} catch (\Throwable) {
			$exists = false;
		}
		if (!$exists) {
			$base['reason'] = 'facade_missing';
			return $base;
		}

		try {
			$version = defined($facadeClass . '::FACADE_VERSION')
				? (int)constant($facadeClass . '::FACADE_VERSION')
				: 0;
		} catch (\Throwable) {
			$version = 0;
		}
		$base['facade_version'] = $version;
		if ($version < $minVersion) {
			$base['reason'] = 'facade_too_old';
			return $base;
		}

		$missing = [];
		foreach ($requiredMethods as $method) {
			if (!method_exists($facadeClass, $method)) {
				$missing[] = $method;
			}
		}
		if ($missing !== []) {
			$base['reason'] = 'methods_missing';
			$base['missing_methods'] = $missing;
			return $base;
		}

		$base['usable'] = true;
		return $base;
	}
}
