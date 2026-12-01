<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\IntegrationApiController;
use OCA\LearnCheck\Db\ExtgateMapper;
use OCA\LearnCheck\Integration\AzcOrgBridge;
use OCA\LearnCheck\Integration\SiblingApps;
use OCA\LearnCheck\Integration\TasksBridge;
use OCA\LearnCheck\Integration\TicketCheckKbBridge;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use Test\TestCase;

final class IntegrationApiControllerTest extends TestCase
{
	public function testStatusKeepsBooleanSummaryAndAddsDegradationDetails(): void
	{
		$request = $this->createMock(IRequest::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$access = $this->createMock(AccessControlService::class);

		$siblings = $this->createMock(SiblingApps::class);
		$siblings->method('summary')->willReturn(['azc' => false, 'dutycheck' => true, 'ticketcheck' => false]);
		$siblings->method('dutycheck')->willReturn(true);

		$azc = $this->createMock(AzcOrgBridge::class);
		$azc->method('status')->willReturn([
			'app' => false,
			'org_read' => false,
			'reason' => 'disabled',
			'team_targeting' => false,
			'team_targeting_reason' => 'disabled',
		]);
		$tck = $this->createMock(TicketCheckKbBridge::class);
		$tck->method('status')->willReturn(['app' => false, 'kb_source' => false, 'reason' => 'disabled']);
		$tasks = $this->createMock(TasksBridge::class);
		$tasks->method('status')->with('alice')->willReturn([
			'app' => false,
			'writable_calendar' => false,
			'usable' => false,
			'reason' => 'disabled',
		]);

		$controller = new IntegrationApiController(
			$request,
			$session,
			$access,
			$siblings,
			$this->createMock(ExtgateMapper::class),
			$this->createMock(CourseService::class),
			$azc,
			$tck,
			$tasks,
		);

		$data = $controller->status()->getData();
		$this->assertSame(['azc' => false, 'dutycheck' => true, 'ticketcheck' => false], $data['integrations']);
		$this->assertFalse($data['details']['azc']['org_read']);
		$this->assertSame('disabled', $data['details']['azc']['reason']);
		$this->assertTrue($data['details']['dutycheck']['completion_read']);
		$this->assertTrue($data['details']['dutycheck']['duty_gate_read']);
		$this->assertFalse($data['details']['ticketcheck']['kb_source']);
		$this->assertFalse($data['details']['tasks']['usable']);
	}
}
