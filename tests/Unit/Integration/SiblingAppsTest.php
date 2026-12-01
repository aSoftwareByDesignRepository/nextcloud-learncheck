<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Integration;

use OCA\LearnCheck\Integration\SiblingApps;
use OCP\App\IAppManager;
use Test\TestCase;

final class SiblingAppsTest extends TestCase
{
	public function testEnabledSibling(): void
	{
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->with('dutycheck')->willReturn(true);
		$this->assertTrue((new SiblingApps($apps))->dutycheck());
	}

	public function testDisabledSibling(): void
	{
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(false);
		$this->assertFalse((new SiblingApps($apps))->ticketcheck());
	}

	public function testManagerErrorDegradesToFalse(): void
	{
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')
			->willThrowException(new \RuntimeException('app manager broken'));
		$s = new SiblingApps($apps);
		$this->assertFalse($s->dutycheck());
		$this->assertSame(['azc' => false, 'dutycheck' => false, 'ticketcheck' => false], $s->summary());
	}
}
