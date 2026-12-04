<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\ModprogMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class ModuleServiceKindTest extends TestCase
{
	private ModuleMapper&MockObject $modules;
	private PoolMapper&MockObject $pools;
	private ModuleService $service;

	protected function setUp(): void
	{
		parent::setUp();
		$this->modules = $this->createMock(ModuleMapper::class);
		$courses = $this->createMock(CourseService::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->service = new ModuleService(
			$this->modules,
			$this->createMock(ModprogMapper::class),
			$courses,
			$this->pools,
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
	public function testExamModuleMayNotReusePracticePool(): void
	{
		$existing = new Module();
		$existing->setId(11);
		$existing->setKind('quiz');
		$existing->setRefPoolId(5);
		$this->modules->method('findByCourse')->willReturn([$existing]);
		$pool = new Pool();
		$pool->setId(5);
		$pool->setCourseId(7);
		$this->pools->method('findById')->with(5)->willReturn($pool);

		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->service->create('author', 7, [
			'kind' => 'exam',
			'title' => 'Final',
			'payload' => ['pool_id' => 5, 'pass_percent' => 80, 'duration_minutes' => 30],
		]);
	}

	public function testPracticeModuleMayNotReuseExamPool(): void
	{
		$existing = new Module();
		$existing->setId(11);
		$existing->setKind('exam');
		$existing->setRefPoolId(5);
		$this->modules->method('findByCourse')->willReturn([$existing]);
		$pool = new Pool();
		$pool->setId(5);
		$pool->setCourseId(7);
		$this->pools->method('findById')->with(5)->willReturn($pool);

		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->service->create('author', 7, [
			'kind' => 'quiz',
			'title' => 'Practice',
			'payload' => ['pool_id' => 5],
		]);
	}

}
