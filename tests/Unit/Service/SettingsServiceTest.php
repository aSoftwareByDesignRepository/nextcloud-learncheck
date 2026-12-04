<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\AiUsageMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\SettingsService;
use OCP\IConfig;
use Test\TestCase;

final class SettingsServiceTest extends TestCase
{
	public function testSaveTogglesRejectsInvalidEditorDefaultWithoutWriting(): void
	{
		$config = $this->createMock(IConfig::class);
		$config->expects($this->never())->method('setAppValue');
		$s = new SettingsService($config, $this->createMock(AiUsageMapper::class));
		try {
			$s->saveToggles(['editor_default' => 'bogus'], 'admin');
			$this->fail('expected validation failure');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('editor_default', $e->getFields());
		}
	}

	public function testSaveTogglesRejectsNonBooleanWithoutPartialWrites(): void
	{
		$config = $this->createMock(IConfig::class);
		$config->expects($this->never())->method('setAppValue');
		$s = new SettingsService($config, $this->createMock(AiUsageMapper::class));
		try {
			$s->saveToggles(['gamification_enabled' => 'not-a-bool', 'media_max_mb' => 20], 'admin');
			$this->fail('expected validation failure');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('gamification_enabled', $e->getFields());
		}
	}

	public function testSaveTogglesAcceptsFormBooleanStringsAndEnum(): void
	{
		$config = $this->createMock(IConfig::class);
		$writes = [];
		$config->method('setAppValue')->willReturnCallback(static function (string $app, string $key, string $value) use (&$writes): void {
			$writes[$key] = $value;
		});
		$config->method('getAppValue')->willReturn('0');
		$s = new SettingsService($config, $this->createMock(AiUsageMapper::class));
		$s->saveToggles(['gamification_enabled' => '1', 'leaderboards_enabled' => '0', 'media_max_mb' => '20', 'editor_default' => 'markdown'], 'admin');
		$this->assertSame('1', $writes['gamification_enabled']);
		$this->assertSame('0', $writes['leaderboards_enabled']);
		$this->assertSame('20', $writes['media_max_mb']);
		$this->assertSame('markdown', $writes['editor_default']);
	}
}
