<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use OCA\LearnCheck\Support\AdaptivePractice;
use Test\TestCase;

final class AdaptivePracticeTest extends TestCase
{
	public function testSpecWeightUsesCardMasteryPoolHealthAndUnseenBoost(): void
	{
		$this->assertSame(0.75, AdaptivePractice::weight(null, 0, 0));
		$this->assertSame(0.4, AdaptivePractice::weight(1, 20, 10));
		$this->assertSame(0.8, AdaptivePractice::weight(1, 20, 0));
		$this->assertSame(0.0, AdaptivePractice::weight(5, 20, 0));
		$this->assertSame(0.0, AdaptivePractice::weight(1, 20, 20));
	}

	public function testDifficultyFallsBackBelowEvidenceFloorAndClampsInput(): void
	{
		$this->assertSame(0.4, AdaptivePractice::weight(1, 19, 19));
		$this->assertSame(0.0, AdaptivePractice::weight(1, 20, 25));
		$this->assertSame(0.4, AdaptivePractice::weight(1, -3, 0));
	}
}
