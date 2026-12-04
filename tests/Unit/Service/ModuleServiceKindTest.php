<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\ModprogMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class ModuleServiceKindTest extends TestCase
{
	private ModuleMapper&MockObject $modules;
	private ModuleService $service;

	protected function setUp(): void
	{
		parent::setUp();
		$this->modules = $this->createMock(ModuleMapper::class);
		$courses = $this->createMock(CourseService::class);
		$this->service = new ModuleService(
			$this->modules,
			$this->createMock(ModprogMapper::class),
			$courses,
			$this->createMock(PoolMapper::class),
		);
	}

	public function testCanonicalLessonIsAcceptedAndStored(): void
	{
		$this->modules->method('findByCourse')->willReturn([]);
		$this->modules->expects(self::once())->method('insert')->willReturnCallback(
			static function (Module $module): Module {
				self::assertSame('lesson', $module->getKind());
				return $module;
			}
		);
		$this->service->create('author', 7, ['kind' => 'lesson', 'title' => 'Read me', 'payload' => []]);
	}

	public function testLegacyContentKindIsNormalizedNarrowly(): void
	{
		$this->modules->method('findByCourse')->willReturn([]);
		$this->modules->expects(self::once())->method('insert')->willReturnCallback(
			static function (Module $module): Module {
				self::assertSame('lesson', $module->getKind());
				return $module;
			}
		);
		$this->service->create('author', 7, ['kind' => 'content', 'title' => 'Legacy', 'payload' => []]);
	}

	public function testUnknownKindStillFailsClosed(): void
	{
		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->service->create('author', 7, ['kind' => 'html', 'title' => 'Bad', 'payload' => []]);
	}
}
