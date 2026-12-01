<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Integration;

use OCA\LearnCheck\Integration\FacadeProbe;
use OCA\LearnCheck\Integration\SiblingApps;
use Test\TestCase;

final class FacadeProbeTest extends TestCase
{
	private const FAKE_CLASS = 'OCA\\LearnCheck\\Tests\\Unit\\Integration\\FakeSiblingFacadeForProbe';
	private const FAKE_OLD_CLASS = 'OCA\\LearnCheck\\Tests\\Unit\\Integration\\FakeOldSiblingFacadeForProbe';

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(self::FAKE_CLASS, false)) {
			eval('namespace OCA\\LearnCheck\\Tests\\Unit\\Integration; class FakeSiblingFacadeForProbe { public const FACADE_VERSION = 1; public function managersFor(string $uid): array { return []; } public function teamIdsFor(string $uid): array { return []; } }');
		}
		if (!class_exists(self::FAKE_OLD_CLASS, false)) {
			eval('namespace OCA\\LearnCheck\\Tests\\Unit\\Integration; class FakeOldSiblingFacadeForProbe { public const FACADE_VERSION = 0; }');
		}
	}

	private function probe(bool $enabled): FacadeProbe
	{
		$siblings = $this->createMock(SiblingApps::class);
		$siblings->method('isEnabled')->willReturn($enabled);
		return new FacadeProbe($siblings);
	}

	public function testDisabledAppDegradesBeforeClassProbe(): void
	{
		$out = $this->probe(false)->probe('missing', 'No\\Such\\Facade', 1);
		$this->assertFalse($out['app']);
		$this->assertFalse($out['usable']);
		$this->assertSame('disabled', $out['reason']);
	}

	public function testMissingFacadeIsDetected(): void
	{
		$out = $this->probe(true)->probe('sibling', 'No\\Such\\Facade', 1);
		$this->assertTrue($out['app']);
		$this->assertFalse($out['usable']);
		$this->assertSame('facade_missing', $out['reason']);
	}

	public function testOldFacadeIsDetected(): void
	{
		$out = $this->probe(true)->probe('sibling', self::FAKE_OLD_CLASS, 1);
		$this->assertFalse($out['usable']);
		$this->assertSame('facade_too_old', $out['reason']);
	}

	public function testMethodLossIsDetectedAsContractBreak(): void
	{
		$out = $this->probe(true)->probe('sibling', self::FAKE_CLASS, 1, ['managersFor', 'membersForTeam']);
		$this->assertFalse($out['usable']);
		$this->assertSame('methods_missing', $out['reason']);
		$this->assertSame(['membersForTeam'], $out['missing_methods']);
	}

	public function testVersionedFacadeWithRequiredMethodsIsUsable(): void
	{
		$out = $this->probe(true)->probe('sibling', self::FAKE_CLASS, 1, ['managersFor', 'teamIdsFor']);
		$this->assertTrue($out['usable']);
		$this->assertNull($out['reason']);
		$this->assertSame(1, $out['facade_version']);
	}
}
