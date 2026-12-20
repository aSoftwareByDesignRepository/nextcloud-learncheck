<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\CourseApiController;
use OCA\LearnCheck\Db\ImportMapper;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\MarkdownRenderer;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCA\LearnCheck\Service\PoolMaintenanceService;
use OCA\LearnCheck\Service\QuestionImportService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Test\TestCase;

final class CourseApiControllerReadTest extends TestCase
{
	public function testGetPoolReturnsSinglePoolReadContract(): void
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('author1');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$pool = new Pool();
		$pool->setId(10);
		$pool->setCourseId(7);
		$pool->setTitle('Safety basics');
		$pool->setDescription('Core protective equipment');
		$pool->setRecallFirst(1);
		$pool->setFeedback('deferred');
		$pool->setSessionCap(5);
		$questions = $this->createMock(QuestionService::class);
		$questions->method('requirePool')->with('author1', 10)->willReturn($pool);

		$controller = new CourseApiController(
			$this->createMock(IRequest::class),
			$session,
			$this->createMock(AccessControlService::class),
			$this->createMock(CourseService::class),
			$questions,
			$this->createMock(QuestionImportService::class),
			$this->createMock(ImportMapper::class),
			$this->createMock(ModuleService::class),
			$this->createMock(MarkdownRenderer::class),
			$this->createMock(SettingsService::class),
			$this->createMock(PoolMaintenanceService::class),
			$this->createMock(IDBConnection::class),
			$this->createMock(MediaMapper::class),
			$this->createMock(ObjectiveService::class),
			$this->createMock(ResponseMapper::class),
			$this->createMock(QuestionMapper::class),
			$this->createMock(\OCA\LearnCheck\Db\AttemptProjectionMapper::class),
		);

		$data = $controller->getPool(10)->getData();
		$this->assertSame(10, $data['pool']['id']);
		$this->assertSame(7, $data['pool']['course_id']);
		$this->assertSame('Safety basics', $data['pool']['title']);
		$this->assertTrue($data['pool']['recall_first']);
		$this->assertSame('deferred', $data['pool']['feedback']);
		$this->assertSame(5, $data['pool']['session_cap']);
	}
}
