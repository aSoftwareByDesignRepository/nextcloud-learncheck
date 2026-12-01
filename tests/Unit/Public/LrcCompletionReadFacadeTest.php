<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Public;

use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Db\CompletionMapper;
use OCA\LearnCheck\Public\LrcCompletionReadFacade;
use Test\TestCase;

final class LrcCompletionReadFacadeTest extends TestCase
{
	private CompletionMapper $completions;
	private LrcCompletionReadFacade $facade;

	protected function setUp(): void
	{
		$this->completions = $this->createMock(CompletionMapper::class);
		$this->facade = new LrcCompletionReadFacade($this->completions);
	}

	private function completion(?\DateTime $validUntil): Completion
	{
		$c = new Completion();
		$c->setId(11);
		$c->setCourseId(7);
		$c->setCourseTitle('Fire safety');
		$c->setScore(0.9);
		$c->setCertId('CERT-1');
		$c->setIssuedAt(new \DateTime('2026-01-10T10:00:00+00:00'));
		$c->setValidUntil($validUntil);
		$c->setLateCompletion(0);
		return $c;
	}

	public function testHasCompletedTrueWhenValid(): void
	{
		$this->completions->method('findForUserCourse')->willReturn($this->completion(null));
		$this->assertTrue($this->facade->hasCompleted('alice', 7));
	}

	public function testHasCompletedFalseWhenNone(): void
	{
		$this->completions->method('findForUserCourse')->willReturn(null);
		$this->assertFalse($this->facade->hasCompleted('alice', 7));
	}

	public function testHasCompletedFalseWhenExpired(): void
	{
		$this->completions->method('findForUserCourse')
			->willReturn($this->completion(new \DateTime('2020-01-01')));
		$this->assertFalse($this->facade->hasCompleted('alice', 7));
	}

	public function testHasCompletedTrueWhenValidUntilFuture(): void
	{
		$this->completions->method('findForUserCourse')
			->willReturn($this->completion(new \DateTime('+1 year')));
		$this->assertTrue($this->facade->hasCompleted('alice', 7));
	}

	public function testHasCompletedFailsClosedOnError(): void
	{
		$this->completions->method('findForUserCourse')
			->willThrowException(new \RuntimeException('table missing'));
		$this->assertFalse($this->facade->hasCompleted('alice', 7));
	}

	public function testHasCompletedRejectsEmptyArgs(): void
	{
		$this->assertFalse($this->facade->hasCompleted('', 7));
		$this->assertFalse($this->facade->hasCompleted('alice', 0));
	}

	public function testCompletionForReturnsAllowlistedFields(): void
	{
		$this->completions->method('findForUserCourse')->willReturn($this->completion(null));
		$out = $this->facade->completionFor('alice', 7);
		$this->assertNotNull($out);
		$this->assertSame(11, $out['completionId']);
		$this->assertSame(7, $out['courseId']);
		$this->assertSame('Fire safety', $out['courseTitle']);
		$this->assertSame('CERT-1', $out['certId']);
		$this->assertTrue($out['valid']);
		$this->assertFalse($out['lateCompletion']);
		// never leak secret material across the seam
		$this->assertArrayNotHasKey('verifyTokenHash', $out);
		$this->assertArrayNotHasKey('certSignature', $out);
		$this->assertArrayNotHasKey('certPublicKey', $out);
	}

	public function testCompletionForMarksExpiredInvalid(): void
	{
		$this->completions->method('findForUserCourse')
			->willReturn($this->completion(new \DateTime('2020-01-01')));
		$out = $this->facade->completionFor('alice', 7);
		$this->assertNotNull($out);
		$this->assertFalse($out['valid']);
	}

	public function testCompletionForNullOnError(): void
	{
		$this->completions->method('findForUserCourse')
			->willThrowException(new \RuntimeException('boom'));
		$this->assertNull($this->facade->completionFor('alice', 7));
	}
}
