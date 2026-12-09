<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\ModprogMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Media;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\SettingsService;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class ModuleServiceKindTest extends TestCase
{
	private ModuleMapper&MockObject $modules;
	private PoolMapper&MockObject $pools;
	private SettingsService&MockObject $settings;
	private MediaMapper&MockObject $media;
	private ModuleService $service;

	protected function setUp(): void
	{
		parent::setUp();
		$this->modules = $this->createMock(ModuleMapper::class);
		$courses = $this->createMock(CourseService::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->settings = $this->createMock(SettingsService::class);
		$this->settings->method('isExternalMediaAllowed')->willReturn(false);
		$this->media = $this->createMock(MediaMapper::class);
		$this->service = new ModuleService(
			$this->modules,
			$this->createMock(ModprogMapper::class),
			$courses,
			$this->pools,
			$this->createMock(\OCA\LearnCheck\Db\QuestionMapper::class),
			$this->settings,
			$this->media,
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


	public function testLessonEditorModeIsPersistedWithinSpecVocabulary(): void
	{
		$this->modules->method('findByCourse')->willReturn([]);
		$this->modules->expects(self::once())->method('insert')->willReturnCallback(
			static function (Module $module): Module {
				self::assertSame('rich', $module->getLastEditedMode());
				return $module;
			}
		);
		$this->service->create('author', 7, [
			'kind' => 'lesson', 'title' => 'Editor', 'last_edited_mode' => 'rich', 'payload' => ['body_markdown' => 'hello'],
		]);
	}

	public function testLessonEditorModeRejectsNonSpecValueBeforeInsert(): void
	{
		$this->modules->method('findByCourse')->willReturn([]);
		$this->modules->expects(self::never())->method('insert');
		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->service->create('author', 7, [
			'kind' => 'lesson', 'title' => 'Editor', 'last_edited_mode' => 'guided', 'payload' => [],
		]);
	}

	public function testExternalLessonMediaIsRejectedWhenInstancePolicyIsOff(): void
	{
		$this->modules->method('findByCourse')->willReturn([]);
		$this->modules->expects(self::never())->method('insert');
		try {
			$this->service->create('author', 7, [
				'kind' => 'lesson', 'title' => 'Media', 'payload' => ['body_markdown' => '![x](https://example.com/x.png)'],
			]);
			self::fail('expected validation failure');
		} catch (\OCA\LearnCheck\Exception\ValidationException $e) {
			self::assertStringContainsString('external media is disabled', $e->getFields()['payload.body_markdown']);
		}
	}

	public function testUnregisteredNextcloudMediaReferenceIsRejectedBeforeInsert(): void
	{
		$this->modules->method('findByCourse')->willReturn([]);
		$this->media->method('findByFileId')->with(42)->willReturn(null);
		$this->modules->expects(self::never())->method('insert');
		$this->expectException(\OCA\LearnCheck\Exception\ValidationException::class);
		$this->service->create('author', 7, [
			'kind' => 'lesson', 'title' => 'Media', 'payload' => ['body_markdown' => '![x](nc:file/42)'],
		]);
	}

	public function testRegisteredOwnedNextcloudMediaReferenceIsAccepted(): void
	{
		$media = new Media();
		$media->setOwnerUid('author');
		$media->setMime('image/png');
		$this->modules->method('findByCourse')->willReturn([]);
		$this->media->method('findByFileId')->with(42)->willReturn($media);
		$this->modules->expects(self::once())->method('insert')->willReturnArgument(0);
		$this->service->create('author', 7, [
			'kind' => 'lesson', 'title' => 'Media', 'payload' => ['body_markdown' => '![x](nc:file/42)'],
		]);
	}

	public function testFiftyFirstExternalImageEmbedIsRejectedBeforeInsertWhenExternalMediaIsEnabled(): void
	{
		$settings = $this->createMock(SettingsService::class);
		$settings->method('isExternalMediaAllowed')->willReturn(true);
		$service = new ModuleService(
			$this->modules,
			$this->createMock(ModprogMapper::class),
			$this->createMock(CourseService::class),
			$this->pools,
			$this->createMock(\OCA\LearnCheck\Db\QuestionMapper::class),
			$settings,
			$this->media,
		);
		$this->modules->method('findByCourse')->willReturn([]);
		$this->modules->expects(self::never())->method('insert');
		$markdown = str_repeat('![remote](https://example.com/pixel.png)\n\n', 51);
		try {
			$service->create('author', 7, [
				'kind' => 'lesson', 'title' => 'Media', 'payload' => ['body_markdown' => $markdown],
			]);
			self::fail('expected validation failure');
		} catch (\OCA\LearnCheck\Exception\ValidationException $e) {
			self::assertStringContainsString('at most 50 media embeds', $e->getFields()['payload.body_markdown']);
		}
	}

	public function testEleventhVideoEmbedIsRejectedBeforeInsert(): void
	{
		$media = new Media();
		$media->setOwnerUid('author');
		$media->setMime('video/mp4');
		$this->modules->method('findByCourse')->willReturn([]);
		$this->media->method('findByFileId')->willReturn($media);
		$this->modules->expects(self::never())->method('insert');
		$markdown = str_repeat("[video: demo](nc:file/42)\n\n", 11);
		try {
			$this->service->create('author', 7, [
				'kind' => 'lesson', 'title' => 'Media', 'payload' => ['body_markdown' => $markdown],
			]);
			self::fail('expected validation failure');
		} catch (\OCA\LearnCheck\Exception\ValidationException $e) {
			self::assertStringContainsString('at most 10 video embeds', $e->getFields()['payload.body_markdown']);
		}
	}

	public function testOversizedLessonMarkdownIsRejectedBeforeInsert(): void
	{
		$this->modules->method('findByCourse')->willReturn([]);
		$this->modules->expects(self::never())->method('insert');
		try {
			$this->service->create('author', 7, [
				'kind' => 'lesson', 'title' => 'Large', 'payload' => ['body_markdown' => str_repeat('x', 1024 * 1024 + 1)],
			]);
			self::fail('expected validation failure');
		} catch (\OCA\LearnCheck\Exception\ValidationException $e) {
			self::assertStringContainsString('at most 1 MB', $e->getFields()['payload.body_markdown']);
		}
	}
}
