<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Public;

use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\Extgate;
use OCA\LearnCheck\Db\ExtgateMapper;
use OCA\LearnCheck\Db\Ledger;
use OCA\LearnCheck\Db\LedgerMapper;
use OCA\LearnCheck\Public\DutyTypeGateReadFacade;
use OCA\LearnCheck\Public\LrcCompletionReadFacade;
use Psr\Log\NullLogger;
use Test\TestCase;

final class DutyTypeGateReadFacadeTest extends TestCase
{
	private ExtgateMapper $extgates;
	private CourseMapper $courses;
	private LrcCompletionReadFacade $completions;
	private LedgerMapper $ledger;
	private DutyTypeGateReadFacade $facade;

	protected function setUp(): void
	{
		$this->extgates = $this->createMock(ExtgateMapper::class);
		$this->courses = $this->createMock(CourseMapper::class);
		$this->completions = $this->createMock(LrcCompletionReadFacade::class);
		$this->ledger = $this->createMock(LedgerMapper::class);
		$this->facade = new DutyTypeGateReadFacade(
			$this->extgates,
			$this->courses,
			$this->completions,
			$this->ledger,
			new NullLogger(),
		);
	}

	private function gate(int $courseId): Extgate
	{
		$g = new Extgate();
		$g->setKind(DutyTypeGateReadFacade::GATE_KIND);
		$g->setExtRef('dt-5');
		$g->setCourseId($courseId);
		return $g;
	}

	private function course(int $id): Course
	{
		$c = new Course();
		$c->setId($id);
		$c->setTitle('Course ' . $id);
		return $c;
	}

	public function testNoGateConfigured(): void
	{
		$this->extgates->method('findByKindRef')->willReturn([]);
		$v = $this->facade->verdictFor('alice', 'dt-5');
		$this->assertFalse($v['required']);
		$this->assertFalse($v['bypassed']);
		$this->assertSame('no_gate', $v['reason']);
	}

	public function testSatisfiedWhenAllCoursesCompleted(): void
	{
		$this->extgates->method('findByKindRef')->willReturn([$this->gate(7)]);
		$this->courses->method('findById')->willReturn($this->course(7));
		$this->completions->method('hasCompleted')->with('alice', 7)->willReturn(true);
		$v = $this->facade->verdictFor('alice', 'dt-5');
		$this->assertTrue($v['required']);
		$this->assertTrue($v['completed']);
		$this->assertFalse($v['bypassed']);
		$this->assertSame('satisfied', $v['reason']);
	}

	public function testBlockedWhenCompletionMissing(): void
	{
		$this->extgates->method('findByKindRef')->willReturn([$this->gate(7)]);
		$this->courses->method('findById')->willReturn($this->course(7));
		$this->completions->method('hasCompleted')->willReturn(false);
		$v = $this->facade->verdictFor('alice', 'dt-5');
		$this->assertFalse($v['completed']);
		$this->assertSame('blocked', $v['reason']);
		$this->assertSame([7], $v['pendingCourseIds']);
	}

	public function testDeletedCourseBypassesWithAuditRow(): void
	{
		$this->extgates->method('findByKindRef')->willReturn([$this->gate(7)]);
		$this->courses->method('findById')->willReturn(null);

		$audit = null;
		$this->ledger->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Ledger $entry) use (&$audit) {
				$audit = $entry;
				return $entry;
			});

		$v = $this->facade->verdictFor('alice', 'dt-5');
		// fail-open: the missing course must not block scheduling
		$this->assertTrue($v['completed']);
		$this->assertTrue($v['bypassed']);
		$this->assertSame('bypassed_course_missing', $v['reason']);
		$this->assertSame([7], $v['missingCourseIds']);

		$this->assertNotNull($audit);
		$this->assertSame(DutyTypeGateReadFacade::LEDGER_KIND_BYPASS, $audit->getKind());
		$this->assertSame(0, $audit->getPoints());
		$this->assertSame('alice', $audit->getUserId());
		$this->assertSame(7, $audit->getCourseId());
		$this->assertStringContainsString('bypassed_course_missing', (string)$audit->getPayload());
	}

	public function testGateTableErrorFailsOpenWithAudit(): void
	{
		$this->extgates->method('findByKindRef')
			->willThrowException(new \RuntimeException('table missing'));
		$this->ledger->expects($this->once())->method('insert')->willReturnArgument(0);
		$v = $this->facade->verdictFor('alice', 'dt-5');
		$this->assertTrue($v['completed']);
		$this->assertTrue($v['bypassed']);
		$this->assertSame('bypassed_error', $v['reason']);
	}

	public function testAuditWriteFailureDoesNotChangeVerdict(): void
	{
		$this->extgates->method('findByKindRef')->willReturn([$this->gate(7)]);
		$this->courses->method('findById')->willReturn(null);
		$this->ledger->method('insert')->willThrowException(new \RuntimeException('ledger down'));
		$v = $this->facade->verdictFor('alice', 'dt-5');
		$this->assertTrue($v['bypassed']);
		$this->assertSame('bypassed_course_missing', $v['reason']);
	}

	public function testMixedGateSurvivingCourseStillEvaluated(): void
	{
		$this->extgates->method('findByKindRef')->willReturn([$this->gate(7), $this->gate(8)]);
		$this->courses->method('findById')->willReturnCallback(
			fn (int $id) => $id === 7 ? null : $this->course(8)
		);
		$this->completions->method('hasCompleted')->with('alice', 8)->willReturn(false);
		$v = $this->facade->verdictFor('alice', 'dt-5');
		// deleted course bypassed, but the surviving course still blocks
		$this->assertSame('blocked', $v['reason']);
		$this->assertSame([8], $v['pendingCourseIds']);
		$this->assertSame([7], $v['missingCourseIds']);
	}

	public function testEmptyArgsNeverQuery(): void
	{
		$this->extgates->expects($this->never())->method('findByKindRef');
		$this->assertSame('no_gate', $this->facade->verdictFor('', 'dt-5')['reason']);
		$this->assertSame('no_gate', $this->facade->verdictFor('alice', '  ')['reason']);
	}
}
