<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\CourseApiController;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\ImportMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\MarkdownRenderer;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\PoolMaintenanceService;
use OCA\LearnCheck\Service\QuestionImportService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserSession;
use Test\TestCase;

final class CourseApiControllerLessonPreviewTest extends TestCase
{
	private function controller(IRequest $request, MarkdownRenderer $renderer, SettingsService $settings): CourseApiController
	{
		return new CourseApiController(
			$request,
			$this->createMock(IUserSession::class),
			$this->createMock(AccessControlService::class),
			$this->createMock(CourseService::class),
			$this->createMock(QuestionService::class),
			$this->createMock(QuestionImportService::class),
			$this->createMock(ImportMapper::class),
			$this->createMock(ModuleService::class),
			$renderer,
			$settings,
			$this->createMock(PoolMaintenanceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(\OCA\LearnCheck\Service\ObjectiveService::class),
			$this->createMock(\OCA\LearnCheck\Db\ResponseMapper::class),
			$this->createMock(\OCA\LearnCheck\Db\QuestionMapper::class),
			$this->createMock(\OCA\LearnCheck\Db\AttemptProjectionMapper::class),
		);
	}

	public function testPreviewUsesLearnerRendererAndExternalMediaPolicyWithoutPersisting(): void
	{
		$markdown = "# Title\n\nSafe **markdown**";
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('markdown', null)->willReturn($markdown);
		$renderer = $this->createMock(MarkdownRenderer::class);
		$renderer->expects($this->once())->method('render')->with($markdown, false)->willReturn('<h2>Title</h2>');
		$settings = $this->createMock(SettingsService::class);
		$settings->method('isExternalMediaAllowed')->willReturn(false);

		$data = $this->controller($request, $renderer, $settings)->lessonPreview()->getData();
		$this->assertSame(['html' => '<h2>Title</h2>'], $data);
	}

	public function testPreviewRejectsOversizedMarkdownBeforeRendering(): void
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->with('markdown', null)->willReturn(str_repeat('x', 1024 * 1024 + 1));
		$renderer = $this->createMock(MarkdownRenderer::class);
		$renderer->expects($this->never())->method('render');
		$settings = $this->createMock(SettingsService::class);

		$this->expectException(ValidationException::class);
		$this->controller($request, $renderer, $settings)->lessonPreview();
	}
}
