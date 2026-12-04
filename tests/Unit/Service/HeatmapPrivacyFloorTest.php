<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Service\HeatmapService;
use PHPUnit\Framework\TestCase;

final class HeatmapPrivacyFloorTest extends TestCase
{
	public function testBoundarySuppressesBelowTenAndAllowsTen(): void
	{
		self::assertTrue(HeatmapService::privacyFloorSuppressed(0));
		self::assertTrue(HeatmapService::privacyFloorSuppressed(1));
		self::assertTrue(HeatmapService::privacyFloorSuppressed(9));
		self::assertFalse(HeatmapService::privacyFloorSuppressed(10));
		self::assertFalse(HeatmapService::privacyFloorSuppressed(11));
	}
}
