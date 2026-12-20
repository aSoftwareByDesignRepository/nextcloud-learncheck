<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\Modprog;
use OCA\LearnCheck\Db\ModprogMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\SettingsService;
use Test\TestCase;

/**
 * Concurrency guard on lrc_modprog: a dwell heartbeat may not resurrect a
 * done module into in_progress, and markDone is idempotent under a raced
 * first insert.
 */
final class ModuleProgressRaceTest extends TestCase
{
	private ModprogMapper $progress;
	private ModuleService $service;

	protected function setUp(): void
	{
		parent::setUp();
		$modules = $this->createMock(ModuleMapper::class);
		$modules->method('findById')->with(5)->willReturn($this->lessonModule());
		$this->progress = $this->createMock(ModprogMapper::class);
		$courses = $this->createMock(CourseService::class);
		$courses->method('requireVisible')->willReturn(new \OCA\LearnCheck\Db\Course());
		$courses->method('get')->willReturn(null); // no sequential path -> unlocked
		$settings = $this->createMock(SettingsService::class);
		$settings->method('isExternalMediaAllowed')->willReturn(false);
		$this->service = new ModuleService(
			$modules,
			$this->progress,
			$courses,
			$this->createMock(PoolMapper::class),
			$this->createMock(QuestionMapper::class),
			$settings,
			$this->createMock(MediaMapper::class),
		);
	}

	private function lessonModule(): Module
	{
		$m = new Module();
		$m->setId(5);
		$m->setCourseId(7);
		$m->setKind('lesson');
		$m->setMinDwellSeconds(3);
		$m->setPayloadJson('{}');
		return $m;
	}

	private function progressRow(int $id, string $status, int $dwell): Modprog
	{
		$p = new Modprog();
		$p->setId($id);
		$p->setUserId('u1');
		$p->setModuleId(5);
		$p->setStatus($status);
		$p->setDwellSeconds($dwell);
		return $p;
	}

	public function testHeartbeatCannotOverwriteDone(): void
	{
		$done = $this->progressRow(3, 'done', 10);
		$this->progress->method('findForUserModule')->willReturn($done);
		$this->progress->expects($this->once())
			->method('updateDwellCas')
			->with(3, 10, 'done', 12, 'done')
			->willReturn(1);

		$out = $this->service->recordDwell('u1', 5, 5);
		self::assertSame('done', $out->getStatus());
		self::assertSame(12, $out->getDwellSeconds());
	}

	public function testHeartbeatMovesOpenToInProgress(): void
	{
		$this->progress->method('findForUserModule')->willReturn($this->progressRow(3, 'open', 0));
		$this->progress->expects($this->once())
			->method('updateDwellCas')
			->with(3, 0, 'open', 5, 'in_progress')
			->willReturn(1);

		$out = $this->service->recordDwell('u1', 5, 5);
		self::assertSame('in_progress', $out->getStatus());
	}

	public function testMarkDoneOnAlreadyDoneRowIsANoOp(): void
	{
		$done = $this->progressRow(3, 'done', 10);
		$this->progress->method('findForUserModule')->willReturn($done);
		$this->progress->expects($this->never())->method('markDoneCas');

		self::assertSame($done, $this->service->markDone('u1', 5));
	}

	public function testMarkDoneSurvivesARacedFirstInsert(): void
	{
		$open = $this->progressRow(4, 'open', 0);
		$done = $this->progressRow(4, 'done', 0);
		$this->progress->method('findForUserModule')
			->willReturnOnConsecutiveCalls(null, $open, $done);
		$this->progress->method('insert')->willThrowException(new \RuntimeException('unique violation'));
		$this->progress->expects($this->once())->method('markDoneCas')->with(4)->willReturn(1);

		self::assertSame($done, $this->service->markDone('u1', 5));
	}
}
