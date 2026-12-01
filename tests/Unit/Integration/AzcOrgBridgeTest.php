<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Integration;

use OCA\LearnCheck\Integration\AzcOrgBridge;
use OCA\LearnCheck\Integration\FacadeProbe;
use OCA\LearnCheck\Integration\SiblingFacadeLocator;
use Test\TestCase;

final class AzcOrgBridgeTest extends TestCase
{
	private function probeResult(bool $app, bool $usable, ?string $reason): array
	{
		return [
			'app' => $app,
			'usable' => $usable,
			'reason' => $reason,
			'facade_version' => $usable ? 1 : 0,
			'missing_methods' => [],
		];
	}

	public function testAbsentAzcDegradesAndNeverResolvesFacade(): void
	{
		$probe = $this->createMock(FacadeProbe::class);
		$probe->method('probe')->willReturn($this->probeResult(false, false, 'disabled'));
		$locator = $this->createMock(SiblingFacadeLocator::class);
		$locator->expects($this->never())->method('get');

		$bridge = new AzcOrgBridge($probe, $locator);
		$this->assertSame([], $bridge->managersFor('alice'));
		$this->assertSame([], $bridge->teamIdsFor('alice'));
		$status = $bridge->status();
		$this->assertFalse($status['app']);
		$this->assertFalse($status['org_read']);
		$this->assertSame('disabled', $status['reason']);
	}

	public function testFacadeReadsAreNormalizedAndDeduplicated(): void
	{
		$probe = $this->createMock(FacadeProbe::class);
		$probe->method('probe')->willReturn($this->probeResult(true, true, null));
		$facade = new class {
			public function managersFor(string $uid): array
			{
				return [' boss ', 'boss', '', 'backup'];
			}
			public function teamIdsFor(string $uid): array
			{
				return [3, '3', 0, 7];
			}
		};
		$locator = $this->createMock(SiblingFacadeLocator::class);
		$locator->method('get')->willReturn($facade);

		$bridge = new AzcOrgBridge($probe, $locator);
		$this->assertSame(['boss', 'backup'], $bridge->managersFor('alice'));
		$this->assertSame([3, 7], $bridge->teamIdsFor('alice'));
	}

	public function testFacadeThrowableDegradesToEmptyRead(): void
	{
		$probe = $this->createMock(FacadeProbe::class);
		$probe->method('probe')->willReturn($this->probeResult(true, true, null));
		$facade = new class {
			public function managersFor(string $uid): array
			{
				throw new \RuntimeException('azc half-upgraded');
			}
			public function teamIdsFor(string $uid): array
			{
				throw new \RuntimeException('azc half-upgraded');
			}
		};
		$locator = $this->createMock(SiblingFacadeLocator::class);
		$locator->method('get')->willReturn($facade);

		$bridge = new AzcOrgBridge($probe, $locator);
		$this->assertSame([], $bridge->managersFor('alice'));
		$this->assertSame([], $bridge->teamIdsFor('alice'));
	}

	public function testTeamTargetingIsHonestlyUnavailableWithoutProducerContract(): void
	{
		$probe = $this->createMock(FacadeProbe::class);
		$probe->method('probe')->willReturn($this->probeResult(true, true, null));
		$locator = $this->createMock(SiblingFacadeLocator::class);
		$locator->method('get')->willReturn(new \stdClass());
		$bridge = new AzcOrgBridge($probe, $locator);
		$status = $bridge->status();
		$this->assertTrue($status['org_read']);
		$this->assertFalse($status['team_targeting']);
		$this->assertSame('producer_contract_missing', $status['team_targeting_reason']);
	}
}
