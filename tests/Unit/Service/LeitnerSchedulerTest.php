<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Service\LeitnerScheduler;
use Test\TestCase;

final class LeitnerSchedulerTest extends TestCase
{
	private LeitnerScheduler $s;

	protected function setUp(): void
	{
		$this->s = new LeitnerScheduler();
	}

	private function state(int $box): Cardstate
	{
		$c = new Cardstate();
		$c->setBox($box);
		return $c;
	}

	public function testCorrectAdvancesBox(): void
	{
		$r = $this->s->schedule($this->state(1), true, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(2, $r['box']);
		$this->assertSame('2026-01-13', $r['due_at']->format('Y-m-d')); // box2 = +3d
	}

	public function testWrongResetsToBoxOne(): void
	{
		$r = $this->s->schedule($this->state(4), false, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(1, $r['box']);
		$this->assertSame('2026-01-10', $r['due_at']->format('Y-m-d')); // wrong = due again today (§10.4)
	}

	public function testMaxBoxClampsAtFive(): void
	{
		$r = $this->s->schedule($this->state(5), true, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(5, $r['box']);
		$this->assertSame('2026-02-09', $r['due_at']->format('Y-m-d')); // box5 = +30d
	}

	public function testInitialDueIsImmediate(): void
	{
		$due = $this->s->initialDue(new \DateTime('2026-01-10 15:00'), new \DateTimeZone('UTC'));
		$this->assertSame('2026-01-10 15:00', $due->format('Y-m-d H:i'));
	}

	public function testDueLandsOnLocalDayBoundary(): void
	{
		// 23:30 UTC same-day in Berlin → local midnight + interval.
		$r = $this->s->schedule($this->state(2), true,
			new \DateTime('2026-01-10 23:30:00', new \DateTimeZone('UTC')),
			new \DateTimeZone('Europe/Berlin'));
		$this->assertSame('00:00', $r['due_at']->format('H:i'));
	}

	public function testSelfGradeWrongCloseRightMapToHonestBoxes(): void
	{
		$now = new \DateTime('2026-01-10 15:00');
		$tz = new \DateTimeZone('UTC');
		$wrong = $this->s->scheduleSelfGrade($this->state(4), 'wrong', $now, $tz);
		$close = $this->s->scheduleSelfGrade($this->state(4), 'close', $now, $tz);
		$right = $this->s->scheduleSelfGrade($this->state(1), 'right', $now, $tz);

		$this->assertSame(1, $wrong['box']);
		$this->assertSame('2026-01-10', $wrong['due_at']->format('Y-m-d'));
		$this->assertSame(2, $close['box']);
		$this->assertSame('2026-01-13', $close['due_at']->format('Y-m-d'));
		$this->assertSame(3, $right['box']);
		$this->assertSame('2026-01-17', $right['due_at']->format('Y-m-d'));
	}

	public function testSelfGradeRightNeverDemotesStrongCard(): void
	{
		$r = $this->s->scheduleSelfGrade($this->state(4), 'right', new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(5, $r['box']);
	}
}
