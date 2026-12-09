<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Controller;

use OCA\LearnCheck\Controller\IntegrationApiController;
use OCA\LearnCheck\Db\Extgate;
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
	public function testGetExtgateReturnsAdminGateDetail(): void
	{
		$request = $this->createMock(IRequest::class);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$access = $this->createMock(AccessControlService::class);
		$access->expects($this->once())->method('assertAppAdmin')->with('alice');

		$gate = new Extgate();
		$gate->setId(9);
		$gate->setKind('dc_dutytype');
		$gate->setExtRef('duty-42');
		$gate->setCourseId(7);
		$gate->setConfigJson(json_encode(['required' => true], JSON_THROW_ON_ERROR));
		$mapper = $this->createMock(ExtgateMapper::class);
		$mapper->method('findById')->with(9)->willReturn($gate);

		$controller = new IntegrationApiController(
			$request,
			$session,
			$access,
			$this->createMock(SiblingApps::class),
			$mapper,
			$this->createMock(CourseService::class),
			$this->createMock(AzcOrgBridge::class),
			$this->createMock(TicketCheckKbBridge::class),
			$this->createMock(TasksBridge::class),
		);

		$data = $controller->getExtgate(9)->getData();
		$this->assertSame(9, $data['extgate']['id']);
		$this->assertSame('dc_dutytype', $data['extgate']['kind']);
		$this->assertSame('duty-42', $data['extgate']['ext_ref']);
		$this->assertSame(7, $data['extgate']['course_id']);
		$this->assertSame(['required' => true], $data['extgate']['config']);
	}

}
