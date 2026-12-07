<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Media;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\MediaService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class MediaServiceAuthorizationTest extends TestCase
{
	private MediaMapper&MockObject $media;
	private IRootFolder&MockObject $root;
	private ModuleMapper&MockObject $modules;
	private CourseService&MockObject $courses;
	private MediaService $service;

	protected function setUp(): void
	{
		parent::setUp();
		$this->media = $this->createMock(MediaMapper::class);
		$this->root = $this->createMock(IRootFolder::class);
		$this->modules = $this->createMock(ModuleMapper::class);
		$this->courses = $this->createMock(CourseService::class);
		$this->service = new MediaService(
			$this->media,
			$this->root,
			$this->createMock(SettingsService::class),
			$this->modules,
			$this->courses,
		);
	}

	private function registeredMedia(string $owner = 'author'): Media
	{
		$media = new Media();
		$media->setFileId(42);
		$media->setOwnerUid($owner);
		$media->setMime('image/png');
		return $media;
	}

	public function testUnreferencedMediaIsUniformNotFoundForNonOwner(): void
	{
		$this->media->method('findByFileId')->with(42)->willReturn($this->registeredMedia());
		$this->modules->method('findByPayloadNeedle')->with('nc:file/42')->willReturn([]);
		$this->expectException(NotFoundException::class);
		$this->service->fileForViewer('learner', 42);
	}

	public function testNumericPrefixDoesNotAuthorizeDifferentFileId(): void
	{
		$this->media->method('findByFileId')->with(42)->willReturn($this->registeredMedia());
		$module = new Module();
		$module->setCourseId(9);
		$module->setPayloadJson(json_encode(['body_markdown' => '![x](nc:file/421)']));
		$this->modules->method('findByPayloadNeedle')->willReturn([$module]);
		$this->courses->expects(self::never())->method('get');
		$this->expectException(NotFoundException::class);
		$this->service->fileForViewer('learner', 42);
	}

	public function testViewerOfReferencingCourseCanResolveOwnerFile(): void
	{
		$this->media->method('findByFileId')->with(42)->willReturn($this->registeredMedia());
		$module = new Module();
		$module->setCourseId(9);
		$module->setPayloadJson(json_encode(['body_markdown' => '![x](nc:file/42)']));
		$this->modules->method('findByPayloadNeedle')->with('nc:file/42')->willReturn([$module]);
		$course = new Course();
		$this->courses->method('get')->with(9)->willReturn($course);
		$this->courses->method('canView')->with('learner', $course)->willReturn(true);
		$file = $this->createMock(File::class);
		$folder = $this->createMock(Folder::class);
		$folder->method('getById')->with(42)->willReturn([$file]);
		$this->root->method('getUserFolder')->with('author')->willReturn($folder);

		self::assertSame($file, $this->service->fileForViewer('learner', 42));
	}

	public function testViewerWithoutCourseAccessIsDeniedEvenWhenTokenMatches(): void
	{
		$this->media->method('findByFileId')->with(42)->willReturn($this->registeredMedia());
		$module = new Module();
		$module->setCourseId(9);
		$module->setPayloadJson(json_encode(['body_markdown' => '![x](nc:file/42)']));
		$this->modules->method('findByPayloadNeedle')->willReturn([$module]);
		$course = new Course();
		$this->courses->method('get')->willReturn($course);
		$this->courses->method('canView')->willReturn(false);
		$this->expectException(NotFoundException::class);
		$this->service->fileForViewer('outsider', 42);
	}
}
