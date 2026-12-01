<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Cardstate;
use OCA\LearnCheck\Service\FsrsLiteScheduler;
use Test\TestCase;

final class FsrsLiteSchedulerTest extends TestCase
{
	public function testFirstCorrectBuildsStabilityAndSchedulesTomorrow(): void
	{
		$state = new Cardstate();
		$state->setBox(0);
		$r = (new FsrsLiteScheduler())->schedule($state, true, new \DateTime('2026-01-10 15:00'), new \DateTimeZone('UTC'));
		$this->assertSame(1, $r['reps']);
		$this->assertSame(4.75, $r['difficulty']);
		$this->assertSame(1.2, $r['stability']);
		$this->assertSame('2026-01-11', $r['due_at']->format('Y-m-d'));
		$this->assertSame(2, $r['box']);
	}

	public function testCorrectIncreasesStabilityAndLowersDifficulty(): void
	{
		$state = new Cardstate();
		$state->setBox(3);
		$state->setStability(10.0);
		$state->setDifficulty(5.0);
		$state->setReps(4);
		$r = (new FsrsLiteScheduler())->schedule($state, true, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(5, $r['reps']);
		$this->assertSame(4.75, $r['difficulty']);
		$this->assertGreaterThan(10.0, $r['stability']);
		$this->assertSame('2026-01-26', $r['due_at']->format('Y-m-d'));
	}

	public function testWrongCollapsesStabilityAndIsDueSameLocalDay(): void
	{
		$state = new Cardstate();
		$state->setBox(5);
		$state->setStability(10.0);
		$state->setDifficulty(5.0);
		$state->setReps(4);
		$r = (new FsrsLiteScheduler())->schedule($state, false, new \DateTime('2026-01-10 23:30', new \DateTimeZone('UTC')), new \DateTimeZone('Europe/Berlin'));
		$this->assertSame(5.6, $r['difficulty']);
		$this->assertSame(1.0, $r['stability']);
		$this->assertSame(1, $r['box']);
		$this->assertSame('00:00', $r['due_at']->format('H:i'));
		$this->assertSame('2026-01-11', $r['due_at']->format('Y-m-d'));
	}

	private function state(?float $stability, ?float $difficulty, ?int $reps): Cardstate
	{
		$state = new Cardstate();
		if ($stability !== null) {
			$state->setStability($stability);
		}
		if ($difficulty !== null) {
			$state->setDifficulty($difficulty);
		}
		if ($reps !== null) {
			$state->setReps($reps);
		}
		return $state;
	}

	public function testCorrectDoesNotIncrementRepsOnWrongAndRepsUnchanged(): void
	{
		// Wrong answer: reps must NOT grow — kills a mutated unconditional reps++.
		$r = (new FsrsLiteScheduler())->schedule($this->state(5.0, 5.0, 7), false, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(7, $r['reps']);
	}

	public function testCorrectDifficultyFloorAtOne(): void
	{
		// difficulty already 1.0: max(1.0, …) must clamp, not drift below 1.
		$r = (new FsrsLiteScheduler())->schedule($this->state(2.0, 1.0, 3), true, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(1.0, $r['difficulty']);
		// factor = 1.35 + (10 - 1.0)/20 = 1.8 → stability 3.6
		$this->assertSame(3.6, $r['stability']);
	}

	public function testCorrectStabilityCappedAt365(): void
	{
		// 300 * (1.35 + (10-4.75)/20) = 300 * 1.6125 = 483.75 → capped to 365.
		$r = (new FsrsLiteScheduler())->schedule($this->state(300.0, 5.0, 9), true, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(365.0, $r['stability']);
		$this->assertSame('2027-01-10', $r['due_at']->format('Y-m-d'));
		// box projection saturates at LeitnerScheduler::MAX_BOX.
		$this->assertSame(5, $r['box']);
	}

	public function testCorrectSecondRepUsesMultiplicativeGrowthNotFirstRepConstant(): void
	{
		// reps 1 → 2 after increment: must use stability*(…) not the 1.2 first-rep
		// constant. kills a mutated `reps === 1` boundary (e.g. reps <= 1 or reps === 2).
		$r = (new FsrsLiteScheduler())->schedule($this->state(1.0, 5.0, 1), true, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(2, $r['reps']);
		// difficulty 5.0 - 0.25 = 4.75 → factor 1.35 + 5.25/20 = 1.6125
		$this->assertSame(1.6125, $r['stability']);
		$this->assertNotSame(1.2, $r['stability']);
	}

	public function testCorrectDueAtLeastOneDayEvenWithTinyStability(): void
	{
		// stability 0.3, reps 3, difficulty 9.0 → after correct:
		// difficulty 8.75, factor 1.35 + 1.25/20 = 1.4125, stability 0.4238.
		// floor(0.4238) = 0 → max(1, 0) keeps the due date tomorrow, not today.
		$r = (new FsrsLiteScheduler())->schedule($this->state(0.3, 9.0, 3), true, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(0.4238, $r['stability']);
		$this->assertSame('2026-01-11', $r['due_at']->format('Y-m-d'));
		$this->assertSame('00:00', $r['due_at']->format('H:i'));
	}

	public function testCorrectLowStabilityProjectsBoxOne(): void
	{
		// stability < 1 after correct: log2(stability+1) < 1 → ceil 1 → box 1,
		// and max(1, …) can never go below 1 even for degenerate input.
		$r = (new FsrsLiteScheduler())->schedule($this->state(0.3, 9.0, 3), true, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(1, $r['box']);
	}

	public function testWrongDifficultyCeilingAtTen(): void
	{
		$r = (new FsrsLiteScheduler())->schedule($this->state(5.0, 9.9, 3), false, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(10.0, $r['difficulty']);
	}

	public function testWrongStabilityFloorAt025(): void
	{
		// 0.5 * 0.35 = 0.175 → min(1.0, 0.175) = 0.175 → max(0.25, …) = 0.25.
		$r = (new FsrsLiteScheduler())->schedule($this->state(0.5, 5.0, 3), false, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(0.25, $r['stability']);
		$this->assertSame(1, $r['box']);
	}

	public function testWrongStabilityMidrangePassesThrough(): void
	{
		// 2.0 * 0.35 = 0.7 — inside [0.25, 1.0], neither clamp must fire.
		// Kills mutations that swap min/max or drop one clamp entirely.
		$r = (new FsrsLiteScheduler())->schedule($this->state(2.0, 5.0, 3), false, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(0.7, $r['stability']);
	}

	public function testWrongIsDueSameDayNotTomorrow(): void
	{
		$r = (new FsrsLiteScheduler())->schedule($this->state(5.0, 5.0, 3), false, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame('2026-01-10', $r['due_at']->format('Y-m-d'));
	}

	public function testNullStoredValuesFallBackToDefaults(): void
	{
		// Wrong answer on a fresh card: defaults stability 1.0, difficulty 5.0, reps 0.
		$r = (new FsrsLiteScheduler())->schedule($this->state(null, null, null), false, new \DateTime('2026-01-10'), new \DateTimeZone('UTC'));
		$this->assertSame(5.6, $r['difficulty']);
		$this->assertSame(0.35, $r['stability']);
		$this->assertSame(0, $r['reps']);
	}

	public function testDueDateAnchorsToUserLocalMidnightAcrossTimezones(): void
	{
		// 2026-01-10 23:30 UTC is already 2026-01-11 00:30 in Europe/Berlin.
		// A correct answer with stability ≥ 1 must be due the day AFTER the
		// Berlin local date — proves the conversion happens before day math.
		$r = (new FsrsLiteScheduler())->schedule(
			$this->state(10.0, 5.0, 4),
			true,
			new \DateTime('2026-01-10 23:30', new \DateTimeZone('UTC')),
			new \DateTimeZone('Europe/Berlin')
		);
		// stability = 10 * 1.6125 = 16.125 → +16 days from 2026-01-11.
		$this->assertSame(16.125, $r['stability']);
		$this->assertSame('2026-01-27', $r['due_at']->format('Y-m-d'));
	}
}
