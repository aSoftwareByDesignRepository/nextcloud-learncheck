<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Db\ObligationMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Integration\TasksBridge;
use OCP\IURLGenerator;
use OCA\LearnCheck\Service\AssignmentAuthorizationService;
use OCA\LearnCheck\Service\AssignmentTargetResolver;
use OCA\LearnCheck\Service\ObligationService;
use Test\TestCase;

final class ObligationServiceTest extends TestCase
{
	private ObligationMapper $obligations;
	private AssignmentMapper $assignments;
	private CompletionMapper $completions;
	private AssignmentTargetResolver $targetResolver;
	private AssignmentAuthorizationService $assignmentAuthorization;
	private TasksBridge $tasks;
	private IURLGenerator $urlGenerator;
	private ObligationService $s;

	protected function setUp(): void
	{
		$this->obligations = $this->createMock(ObligationMapper::class);
		$this->assignments = $this->createMock(AssignmentMapper::class);
		$this->completions = $this->createMock(CompletionMapper::class);
		$this->targetResolver = $this->createMock(AssignmentTargetResolver::class);
		$this->assignmentAuthorization = $this->createMock(AssignmentAuthorizationService::class);
		$this->tasks = $this->createMock(TasksBridge::class);
		$this->urlGenerator = $this->createMock(IURLGenerator::class);
		$this->s = new ObligationService(
			$this->obligations,
			$this->assignments,
			$this->completions,
			$this->targetResolver,
			$this->assignmentAuthorization,
			$this->tasks,
			$this->urlGenerator,
		);
	}

	private function activeAssignment(): Assignment
	{
		$a = new Assignment();
		$a->setId(5);
		$a->setCourseId(9);
		$a->setActive(1);
		$a->setMandatory(1);
		return $a;
	}

	// ── fanOut ────────────────────────────────────────────────────

	public function testFanOutMarksDoneWhenPriorCompletionExists(): void
	{
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->targetResolver->method('resolve')->willReturn(['u1']);
		$this->obligations->method('findForUser')->willReturn(null);
		$done = new Completion();
		$done->setId(77);
		$done->setValidUntil(null);
		$this->completions->method('findForUserCourse')->with('u1', 9)->willReturn($done);

		$inserted = null;
		$this->obligations->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Obligation $o) use (&$inserted) {
				$inserted = $o;
				return $o;
			});
		$this->assertSame(1, $this->s->fanOut(5));
		$this->assertSame('done', $inserted->getStatus());
		$this->assertSame(77, $inserted->getCompletionId());
	}

	public function testFanOutLeavesOpenWithoutCompletion(): void
	{
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->targetResolver->method('resolve')->willReturn(['u1']);
		$this->obligations->method('findForUser')->willReturn(null);
		$this->completions->method('findForUserCourse')->willReturn(null);

		$inserted = null;
		$this->obligations->method('insert')->willReturnCallback(function (Obligation $o) use (&$inserted) {
			$inserted = $o;
			return $o;
		});
		$this->s->fanOut(5);
		$this->assertSame('open', $inserted->getStatus());
		$this->assertNull($inserted->getCompletionId());
	}

	public function testFanOutCreatesTasksEntryWithDueDateAndCourseLinkWhenEnabled(): void
	{
		$assignment = $this->activeAssignment();
		$assignment->setTitle('Safety training');
		$assignment->setCreateTask(1);
		$assignment->setDueAt(new \DateTime('2030-01-15'));
		$this->assignments->method('findById')->willReturn($assignment);
		$this->targetResolver->method('resolve')->willReturn(['u1']);
		$this->obligations->method('findForUserWindow')->willReturn(null);
		$this->completions->method('findForUserCourse')->willReturn(null);
		$this->urlGenerator->expects($this->once())
			->method('linkToRouteAbsolute')
			->with('learncheck.page.course', ['courseId' => 9])
			->willReturn('https://cloud.example/apps/learncheck/course/9');
		$this->obligations->method('insert')->willReturnCallback(function (Obligation $o) {
			$o->setId(44);
			return $o;
		});
		$this->tasks->expects($this->once())
			->method('createObligationTask')
			->with(
				'u1',
				44,
				'Safety training',
				$this->callback(fn ($due) => $due instanceof \DateTimeInterface && $due->format('Y-m-d') === '2030-01-15'),
				'https://cloud.example/apps/learncheck/course/9',
			)
			->willReturn('tasks/learncheck-obligation-44@learncheck.ics');

		$this->assertSame(1, $this->s->fanOut(5));
	}

	public function testFanOutDoesNotCreateTasksEntryForAlreadyCompletedObligation(): void
	{
		$assignment = $this->activeAssignment();
		$assignment->setCreateTask(1);
		$this->assignments->method('findById')->willReturn($assignment);
		$this->targetResolver->method('resolve')->willReturn(['u1']);
		$this->obligations->method('findForUserWindow')->willReturn(null);
		$done = new Completion();
		$done->setId(77);
		$done->setValidUntil(null);
		$this->completions->method('findForUserCourse')->willReturn($done);
		$this->obligations->method('insert')->willReturnCallback(function (Obligation $o) {
			$o->setId(44);
			return $o;
		});
		$this->tasks->expects($this->never())->method('createObligationTask');

		$this->assertSame(1, $this->s->fanOut(5));
	}

	public function testFanOutSkipsDuplicateObligation(): void
	{
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->targetResolver->method('resolve')->willReturn(['u1']);
		$this->obligations->method('findForUserWindow')->willReturn(new Obligation());
		$this->obligations->expects($this->never())->method('insert');
		$this->assertSame(0, $this->s->fanOut(5));
	}

	public function testFanOutInactiveAssignmentCreatesNothing(): void
	{
		$a = $this->activeAssignment();
		$a->setActive(0);
		$this->assignments->method('findById')->willReturn($a);
		$this->obligations->expects($this->never())->method('insert');
		$this->assertSame(0, $this->s->fanOut(5));
	}

	public function testFanOutMissingAssignmentCreatesNothing(): void
	{
		$this->assignments->method('findById')->willReturn(null);
		$this->targetResolver->expects($this->never())->method('resolve');
		$this->assertSame(0, $this->s->fanOut(99));
	}

	public function testFanOutExpiredCompletionLeavesOpen(): void
	{
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->targetResolver->method('resolve')->willReturn(['u1']);
		$this->obligations->method('findForUser')->willReturn(null);
		$stale = new Completion();
		$stale->setValidUntil(new \DateTime('-1 day'));
		$this->completions->method('findForUserCourse')->willReturn($stale);

		$inserted = null;
		$this->obligations->method('insert')->willReturnCallback(function (Obligation $o) use (&$inserted) {
			$inserted = $o;
			return $o;
		});
		$this->s->fanOut(5);
		$this->assertSame('open', $inserted->getStatus());
	}

	public function testFanOutFutureWindowStaysOpenDespiteCompletion(): void
	{
		$a = $this->activeAssignment();
		$a->setAvailableFrom(new \DateTime('+7 days'));
		$this->assignments->method('findById')->willReturn($a);
		$this->targetResolver->method('resolve')->willReturn(['u1']);
		$this->obligations->method('findForUser')->willReturn(null);
		$done = new Completion();
		$done->setId(77);
		$this->completions->method('findForUserCourse')->willReturn($done);

		$inserted = null;
		$this->obligations->method('insert')->willReturnCallback(function (Obligation $o) use (&$inserted) {
			$inserted = $o;
			return $o;
		});
		$this->s->fanOut(5);
		// Duty window hasn't opened yet — completion doesn't pre-satisfy.
		$this->assertSame('scheduled', $inserted->getStatus());
	}

	public function testFanOutCopiesDueWindow(): void
	{
		$a = $this->activeAssignment();
		$due = new \DateTime('2026-06-01 12:00:00');
		$a->setDueAt($due);
		$this->assignments->method('findById')->willReturn($a);
		$this->targetResolver->method('resolve')->willReturn(['u1']);
		$this->obligations->method('findForUser')->willReturn(null);
		$this->completions->method('findForUserCourse')->willReturn(null);

		$inserted = null;
		$this->obligations->method('insert')->willReturnCallback(function (Obligation $o) use (&$inserted) {
			$inserted = $o;
			return $o;
		});
		$this->s->fanOut(5);
		$this->assertSame(1, $inserted->getCycle());
		$this->assertEquals($due, $inserted->getWindowDue());
	}

	// ── reconcile ─────────────────────────────────────────────────

	public function testReconcileRemovesUsersWhoLeftTargetSet(): void
	{
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->targetResolver->method('resolve')->willReturn(['stay']);
		$left = new Obligation();
		$left->setUserId('left');
		$left->setStatus('open');
		$stay = new Obligation();
		$stay->setUserId('stay');
		$stay->setStatus('open');
		$this->obligations->method('findByAssignment')->willReturn([$left, $stay]);
		$this->obligations->method('findForUser')->willReturn(new Obligation());

		$updated = [];
		$this->obligations->method('update')->willReturnCallback(function (Obligation $o) use (&$updated) {
			$updated[] = $o;
			return $o;
		});
		$this->s->reconcile(5);
		$this->assertCount(1, $updated);
		$this->assertSame('removed', $left->getStatus());
		$this->assertSame('open', $stay->getStatus());
	}

	public function testReconcileMissingAssignmentIsNoop(): void
	{
		$this->assignments->method('findById')->willReturn(null);
		$this->obligations->expects($this->never())->method('update');
		$this->s->reconcile(99);
	}

	public function testReconcileDoesNotTouchAlreadyRemoved(): void
	{
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->targetResolver->method('resolve')->willReturn([]);
		$gone = new Obligation();
		$gone->setUserId('u1');
		$gone->setStatus('removed');
		$this->obligations->method('findByAssignment')->willReturn([$gone]);
		$this->obligations->expects($this->never())->method('update');
		$this->s->reconcile(5);
	}

	// ── onCourseCompleted ─────────────────────────────────────────

	private function obligationIn(string $status): Obligation
	{
		$o = new Obligation();
		$o->setStatus($status);
		$o->setWindowStart(new \DateTime('-1 day'));
		return $o;
	}

	public function testOnCourseCompletedMarksOpenDone(): void
	{
		$this->assignments->method('findByCourse')->willReturn([$this->activeAssignment()]);
		$o = $this->obligationIn('open');
		$this->obligations->method('findForUser')->with('u1', 5)->willReturn($o);
		$this->obligations->expects($this->once())->method('update')->with($o);
		$this->s->onCourseCompleted('u1', 9, 42);
		$this->assertSame('done', $o->getStatus());
		$this->assertSame(42, $o->getCompletionId());
		$this->assertNotNull($o->getCompletedAt());
	}

	public function testOnCourseCompletedSkipsTerminalStatuses(): void
	{
		$this->assignments->method('findByCourse')->willReturn([$this->activeAssignment()]);
		foreach (['waived', 'done', 'removed'] as $status) {
			$o = $this->obligationIn($status);
			$this->obligations->method('findForUser')->willReturn($o);
			$this->s->onCourseCompleted('u1', 9);
			$this->assertSame($status, $o->getStatus());
		}
	}

	public function testOnCourseCompletedFutureWindowSkipped(): void
	{
		$this->assignments->method('findByCourse')->willReturn([$this->activeAssignment()]);
		$o = $this->obligationIn('open');
		$o->setWindowStart(new \DateTime('+7 days'));
		$this->obligations->method('findForUser')->willReturn($o);
		$this->obligations->expects($this->never())->method('update');
		$this->s->onCourseCompleted('u1', 9);
		$this->assertSame('open', $o->getStatus());
	}

	public function testOnCourseCompletedMissingRowSkipped(): void
	{
		$this->assignments->method('findByCourse')->willReturn([$this->activeAssignment()]);
		$this->obligations->method('findForUser')->willReturn(null);
		$this->obligations->expects($this->never())->method('update');
		$this->s->onCourseCompleted('u1', 9);
	}

	// ── sweep ─────────────────────────────────────────────────────

	public function testSweepFlipsDueRowsToOverdue(): void
	{
		$o1 = new Obligation();
		$o1->setAssignmentId(5);
		$o1->setCycle(1);
		$o1->setStatus('open');
		$o2 = new Obligation();
		$o2->setAssignmentId(5);
		$o2->setCycle(1);
		$o2->setStatus('open');
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->obligations->method('findDueBefore')->willReturn([$o1, $o2]);
		$this->assignments->method('findActive')->willReturn([]);
		$this->obligations->expects($this->exactly(2))->method('update');
		$r = $this->s->sweep();
		$this->assertSame(2, $r['overdue']);
		$this->assertSame('overdue', $o1->getStatus());
		$this->assertSame('overdue', $o2->getStatus());
	}

	public function testSweepRenewsRecurringDoneObligation(): void
	{
		$a = $this->activeAssignment();
		$a->setRecurMonths(6);
		$a->setRenewalWindowDays(60);
		$this->obligations->method('findDueBefore')->willReturn([]);
		$this->assignments->method('findActive')->willReturn([$a]);
		$completedAt = new \DateTime('-5 months');
		$done = new Obligation();
		$done->setAssignmentId(5);
		$done->setUserId('u1');
		$done->setStatus('done');
		$done->setCompletedAt($completedAt);
		$done->setCycle(2);
		$done->setCompletionId(55);
		$done->setRemindT30At(new \DateTime());
		$completion = new Completion();
		$completion->setId(55);
		$completion->setUserId('u1');
		$completion->setCourseId(9);
		$completion->setIssuedAt(clone $completedAt);
		$this->completions->method('findById')->with(55)->willReturn($completion);
		$this->obligations->method('findByAssignment')->with(5)->willReturn([$done]);
		$this->obligations->method('findForUserWindow')->willReturn(null);

		$renewal = null;
		$this->obligations->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Obligation $o) use (&$renewal): Obligation {
				$renewal = $o;
				return $o;
			});

		$r = $this->s->sweep();
		$this->assertSame(1, $r['renewed']);
		// The completed cycle remains untouched; renewal is a new obligation row.
		$this->assertSame('done', $done->getStatus());
		$this->assertNotNull($done->getCompletedAt());
		$this->assertSame(55, $done->getCompletionId());
		$this->assertNotNull($done->getRemindT30At());
		$this->assertSame('open', $renewal->getStatus());
		$this->assertSame('u1', $renewal->getUserId());
		$this->assertSame(5, $renewal->getAssignmentId());
		$this->assertSame(3, $renewal->getCycle());
		$this->assertNull($renewal->getCompletedAt());
		$this->assertNull($renewal->getCompletionId());
		$this->assertNotNull($renewal->getWindowStart());
		$this->assertNotNull($renewal->getWindowDue());
		$this->assertGreaterThan(new \DateTime(), $renewal->getWindowDue());
	}

	public function testSweepSkipsRenewalBeforeDue(): void
	{
		$a = $this->activeAssignment();
		$a->setRecurMonths(12);
		$this->obligations->method('findDueBefore')->willReturn([]);
		$this->assignments->method('findActive')->willReturn([$a]);
		$done = new Obligation();
		$done->setAssignmentId(5);
		$done->setUserId('u1');
		$done->setStatus('done');
		$done->setCompletedAt(new \DateTime('-1 month')); // renewal window is months away
		$this->obligations->method('findByAssignment')->willReturn([$done]);
		$this->completions->method('findForUserCourse')->willReturn(null);
		$this->obligations->expects($this->never())->method('insert');
		$this->obligations->expects($this->never())->method('update');
		$r = $this->s->sweep();
		$this->assertSame(0, $r['renewed']);
		$this->assertSame('done', $done->getStatus());
	}

	public function testSweepSkipsNonRecurringAndNonDone(): void
	{
		$noRecur = $this->activeAssignment();
		$recur = new Assignment();
		$recur->setId(6);
		$recur->setCourseId(9);
		$recur->setRecurMonths(6);
		$this->obligations->method('findDueBefore')->willReturn([]);
		$this->assignments->method('findActive')->willReturn([$noRecur, $recur]);
		$open = new Obligation();
		$open->setUserId('u1');
		$open->setStatus('open'); // not done → not renewable
		$doneNoTs = new Obligation();
		$doneNoTs->setUserId('u2');
		$doneNoTs->setStatus('done'); // no completion evidence → not renewable
		$this->obligations->method('findByAssignment')->willReturn([$open, $doneNoTs]);
		$this->completions->method('findForUserCourse')->willReturn(null);
		$this->obligations->expects($this->never())->method('insert');
		$this->obligations->expects($this->never())->method('update');
		$r = $this->s->sweep();
		$this->assertSame(0, $r['renewed']);
	}

	// ── reads / waive ─────────────────────────────────────────────

	public function testOpenForAndByAssignmentPassThrough(): void
	{
		$rows = [new Obligation()];
		$this->obligations->method('findOpenForUser')->with('u1')->willReturn($rows);
		$this->assertSame($rows, $this->s->openFor('u1'));
		$this->obligations->method('findByAssignment')->with(5)->willReturn($rows);
		$this->assertSame($rows, $this->s->byAssignment(5));
	}

	public function testWaiveMissingThrowsNotFound(): void
	{
		$this->obligations->method('findById')->willReturn(null);
		$this->expectException(NotFoundException::class);
		$this->s->waive('manager', 99);
	}

	public function testWaiveSetsStatus(): void
	{
		$o = new Obligation();
		$o->setStatus('open');
		$this->obligations->method('findById')->willReturn($o);
		$this->obligations->expects($this->once())->method('update')->with($o);
		$this->assertSame($o, $this->s->waive('manager', 3));
		$this->assertSame('waived', $o->getStatus());
	}

	// ── mutant killers: fan-out fields, boundaries, loop flow ────

	public function testFanOutSkipsDupeButStillCreatesOthers(): void
	{
		// continue→break mutant: a dupe user must not stop the loop
		$existing = new Obligation();
		$existing->setUserId('u1');
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->targetResolver->method('resolve')->willReturn(['u1', 'u2']);
		$this->obligations->method('findForUserWindow')->willReturnCallback(
			static fn(string $uid, int $assignmentId, \DateTimeInterface $windowStart): ?Obligation => $uid === 'u1' ? $existing : null
		);
		$this->obligations->expects($this->once())->method('insert');
		$this->assertSame(1, $this->s->fanOut(5));
	}

	public function testFanOutNewObligationCarriesAllFields(): void
	{
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->targetResolver->method('resolve')->willReturn(['u1']);
		$this->obligations->method('findForUser')->willReturn(null);
		$this->completions->method('findForUserCourse')->willReturn(null);
		$captured = null;
		$this->obligations->method('insert')->willReturnCallback(static function (Obligation $o) use (&$captured): Obligation {
			$captured = $o;
			return $o;
		});
		$this->s->fanOut(5);
		$this->assertSame(5, $captured->getAssignmentId());
		$this->assertSame('u1', $captured->getUserId());
		$this->assertSame('open', $captured->getStatus());
		$this->assertSame(1, $captured->getCycle());
		$this->assertNotNull($captured->getWindowStart());
		$this->assertNotNull($captured->getCreatedAt());
		$this->assertNotNull($captured->getUpdatedAt());
	}

	public function testReconcileMarksStrayRowsRemoved(): void
	{
		$gone = new Obligation();
		$gone->setUserId('left');
		$gone->setStatus('open');
		$this->assignments->method('findById')->willReturn($this->activeAssignment());
		$this->targetResolver->method('resolve')->willReturn([]);
		$this->obligations->method('findByAssignment')->willReturn([$gone]);
		$this->obligations->expects($this->once())->method('update')->with($gone);
		$this->s->reconcile(5);
		$this->assertSame('removed', $gone->getStatus());
		$this->assertNotNull($gone->getUpdatedAt());
	}

	public function testOnCourseCompletedContinuesPastNonOpenRows(): void
	{
		// first assignment's row is 'done' (continue), second is 'open'
		// and must still be completed — continue→break would skip it
		$a1 = $this->activeAssignment();
		$a1->setId(5);
		$a2 = $this->activeAssignment();
		$a2->setId(6);
		$done = new Obligation();
		$done->setStatus('done');
		$open = new Obligation();
		$open->setStatus('open');
		$this->assignments->method('findByCourse')->willReturn([$a1, $a2]);
		$this->obligations->method('findForUser')->willReturnCallback(
			static fn(string $uid, int $aid): Obligation => $aid === 5 ? $done : $open
		);
		$this->obligations->expects($this->once())->method('update')->with($open);
		$this->s->onCourseCompleted('u1', 9, 33);
		$this->assertSame('done', $open->getStatus());
		$this->assertSame(33, $open->getCompletionId());
		$this->assertNotNull($open->getCompletedAt());
	}

	public function testSweepRecurMonthsZeroNeverRenews(): void
	{
		$a = $this->activeAssignment();
		$a->setRecurMonths(0);
		$this->obligations->method('findDueBefore')->willReturn([]);
		$this->assignments->method('findActive')->willReturn([$a]);
		$done = new Obligation();
		$done->setUserId('u1');
		$done->setStatus('done');
		$done->setCompletedAt(new \DateTime('-1 year'));
		$this->obligations->method('findByAssignment')->willReturn([$done]);
		$this->completions->method('findForUserCourse')->willReturn(null);
		$this->obligations->expects($this->never())->method('insert');
		$res = $this->s->sweep();
		$this->assertSame(0, $res['renewed']);
	}

	public function testSweepRenewsInsideRenewalWindow(): void
	{
		$a = $this->activeAssignment();
		$a->setRecurMonths(2);
		$a->setRenewalWindowDays(30);
		$completedAt = (new \DateTime())->modify('-1 month');
		$done = new Obligation();
		$done->setAssignmentId(5);
		$done->setUserId('u1');
		$done->setStatus('done');
		$done->setCycle(1);
		$done->setCompletedAt($completedAt);
		$completion = new Completion();
		$completion->setUserId('u1');
		$completion->setCourseId(9);
		$completion->setIssuedAt(clone $completedAt);
		$completion->setValidUntil((new \DateTime())->modify('+29 days'));
		$this->completions->method('findForUserCourse')->with('u1', 9)->willReturn($completion);
		$this->obligations->method('findDueBefore')->willReturn([]);
		$this->assignments->method('findActive')->willReturn([$a]);
		$this->obligations->method('findByAssignment')->willReturn([$done]);
		$this->obligations->method('findForUserWindow')->willReturn(null);

		$renewal = null;
		$this->obligations->expects($this->once())
			->method('insert')
			->willReturnCallback(static function (Obligation $o) use (&$renewal): Obligation {
				$renewal = $o;
				return $o;
			});
		$res = $this->s->sweep();
		$this->assertSame(1, $res['renewed']);
		$this->assertSame('open', $renewal->getStatus());
		$this->assertSame(2, $renewal->getCycle());
		$this->assertNull($renewal->getCompletedAt());
		$this->assertNull($renewal->getRemindT30At());
		$this->assertNull($renewal->getEscalatedAt());
		$this->assertNotNull($renewal->getWindowStart());
		$this->assertSame('done', $done->getStatus());
	}

	public function testSweepRenewalSkipsFutureCycles(): void
	{
		// completed last week with 3-month recurrence → renewal window not open yet
		$a = $this->activeAssignment();
		$a->setRecurMonths(3);
		$done = new Obligation();
		$done->setUserId('u1');
		$done->setStatus('done');
		$done->setCompletedAt((new \DateTime())->modify('-1 week'));
		$this->obligations->method('findDueBefore')->willReturn([]);
		$this->assignments->method('findActive')->willReturn([$a]);
		$this->obligations->method('findByAssignment')->willReturn([$done]);
		$this->completions->method('findForUserCourse')->willReturn(null);
		$this->obligations->expects($this->never())->method('insert');
		$this->assertSame(0, $this->s->sweep()['renewed']);
		$this->assertSame('done', $done->getStatus());
	}
}