<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\BackgroundJob;

use OCA\LearnCheck\BackgroundJob\ReminderJob;
use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Db\ObligationMapper;
use OCA\LearnCheck\Integration\AzcOrgBridge;
use OCA\LearnCheck\Service\NotificationService;
use OCP\AppFramework\Utility\ITimeFactory;
use Test\TestCase;

final class ReminderJobTest extends TestCase
{
	private function fixture(): array
	{
		$assignment = new Assignment();
		$assignment->setId(11);
		$assignment->setCourseId(7);
		$assignment->setCreatorUid('creator');
		$assignment->setTitle('Safety training');
		$assignment->setMandatory(1);

		$obligation = new Obligation();
		$obligation->setId(21);
		$obligation->setAssignmentId(11);
		$obligation->setUserId('learner');
		$obligation->setStatus('overdue');
		$obligation->setCycle(1);
		$obligation->setWindowDue(new \DateTime('-1 day'));
		$obligation->setRemindDueAt(new \DateTime('-2 hours'));

		return [$assignment, $obligation];
	}

	private function runJob(ReminderJob $job): void
	{
		$method = new \ReflectionMethod(ReminderJob::class, 'run');
		$method->setAccessible(true);
		$method->invoke($job, null);
	}

	private function job(AssignmentMapper $assignments, ObligationMapper $obligations, NotificationService $notifications, AzcOrgBridge $azcOrg): ReminderJob
	{
		return new ReminderJob(
			$this->createMock(ITimeFactory::class),
			$obligations,
			$assignments,
			$notifications,
			$azcOrg,
		);
	}

	public function testEscalationReachesCreatorAndAzcManagersOnceEach(): void
	{
		[$assignment, $obligation] = $this->fixture();
		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('findActive')->willReturn([$assignment]);
		$obligations = $this->createMock(ObligationMapper::class);
		$obligations->method('findByAssignment')->with(11)->willReturn([$obligation]);
		$obligations->expects($this->once())->method('update')->with($obligation);

		$azc = $this->createMock(AzcOrgBridge::class);
		$azc->expects($this->once())->method('managersFor')->with('learner')->willReturn(['azc-manager', 'creator', '']);
		$notifications = $this->createMock(NotificationService::class);
		$escalations = [];
		$notifications->method('send')->willReturnCallback(function (string $uid, string $subject) use (&$escalations): bool {
			if ($subject === 'obligation_escalated') {
				$escalations[] = $uid;
			}
			return true;
		});

		$this->runJob($this->job($assignments, $obligations, $notifications, $azc));

		$this->assertSame(['creator', 'azc-manager'], $escalations);
		$this->assertNotNull($obligation->getEscalatedAt());
	}

	public function testEscalationFallsBackToCreatorWhenAzcIsUnavailable(): void
	{
		[$assignment, $obligation] = $this->fixture();
		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('findActive')->willReturn([$assignment]);
		$obligations = $this->createMock(ObligationMapper::class);
		$obligations->method('findByAssignment')->willReturn([$obligation]);
		$obligations->expects($this->once())->method('update')->with($obligation);

		$azc = $this->createMock(AzcOrgBridge::class);
		$azc->method('managersFor')->with('learner')->willReturn([]);
		$notifications = $this->createMock(NotificationService::class);
		$escalations = [];
		$notifications->method('send')->willReturnCallback(function (string $uid, string $subject) use (&$escalations): bool {
			if ($subject === 'obligation_escalated') {
				$escalations[] = $uid;
			}
			return true;
		});

		$this->runJob($this->job($assignments, $obligations, $notifications, $azc));

		$this->assertSame(['creator'], $escalations);
		$this->assertNotNull($obligation->getEscalatedAt());
	}

	public function testEscalationIsNotClaimedWhenAnyRecipientDispatchFails(): void
	{
		[$assignment, $obligation] = $this->fixture();
		$assignments = $this->createMock(AssignmentMapper::class);
		$assignments->method('findActive')->willReturn([$assignment]);
		$obligations = $this->createMock(ObligationMapper::class);
		$obligations->method('findByAssignment')->willReturn([$obligation]);
		$obligations->expects($this->never())->method('update');

		$azc = $this->createMock(AzcOrgBridge::class);
		$azc->method('managersFor')->willReturn(['azc-manager']);
		$notifications = $this->createMock(NotificationService::class);
		$escalations = [];
		$notifications->method('send')->willReturnCallback(function (string $uid, string $subject) use (&$escalations): bool {
			if ($subject !== 'obligation_escalated') {
				return true;
			}
			$escalations[] = $uid;
			return $uid !== 'azc-manager';
		});

		$this->runJob($this->job($assignments, $obligations, $notifications, $azc));

		$this->assertSame(['creator', 'azc-manager'], $escalations);
		$this->assertNull($obligation->getEscalatedAt());
	}
}
