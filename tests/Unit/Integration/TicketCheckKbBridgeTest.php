<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Integration;

use OCA\LearnCheck\Integration\FacadeProbe;
use OCA\LearnCheck\Integration\SiblingFacadeLocator;
use OCA\LearnCheck\Integration\TicketCheckKbBridge;
use Test\TestCase;

final class TicketCheckKbBridgeTest extends TestCase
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

	public function testTicketcheckAbsentMeansNoKbSourceAndNoFacadeResolution(): void
	{
		$probe = $this->createMock(FacadeProbe::class);
		$probe->method('probe')->willReturn($this->probeResult(false, false, 'disabled'));
		$locator = $this->createMock(SiblingFacadeLocator::class);
		$locator->expects($this->never())->method('get');

		$bridge = new TicketCheckKbBridge($probe, $locator);
		$this->assertSame([
			'app' => false,
			'kb_source' => false,
			'reason' => 'disabled',
		], $bridge->status());
		$this->assertNull($bridge->publishedArticle(5));
	}

	public function testContractualFacadeArticleIsAllowlisted(): void
	{
		$probe = $this->createMock(FacadeProbe::class);
		$probe->method('probe')->willReturn($this->probeResult(true, true, null));
		$facade = new class {
			public function getPublishedArticle(int $id): array
			{
				return ['id' => $id, 'title' => ' VPN setup ', 'content' => ' Use the company portal. ', 'internal_notes' => 'never cross the seam'];
			}
		};
		$locator = $this->createMock(SiblingFacadeLocator::class);
		$locator->method('get')->willReturn($facade);

		$bridge = new TicketCheckKbBridge($probe, $locator);
		$this->assertSame([
			'id' => 5,
			'title' => 'VPN setup',
			'content' => 'Use the company portal.',
		], $bridge->publishedArticle(5));
	}

	public function testFacadeFailureDegradesToNull(): void
	{
		$probe = $this->createMock(FacadeProbe::class);
		$probe->method('probe')->willReturn($this->probeResult(true, true, null));
		$facade = new class {
			public function getPublishedArticle(int $id): array
			{
				throw new \RuntimeException('tck schema changed');
			}
		};
		$locator = $this->createMock(SiblingFacadeLocator::class);
		$locator->method('get')->willReturn($facade);

		$bridge = new TicketCheckKbBridge($probe, $locator);
		$this->assertNull($bridge->publishedArticle(5));
	}
}
