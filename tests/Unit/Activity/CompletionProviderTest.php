<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Activity;

use OCA\LearnCheck\Activity\CompletionProvider;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\IL10N;
use OCP\IURLGenerator;
use Test\TestCase;

final class CompletionProviderTest extends TestCase
{
	private function provider(): CompletionProvider
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $text, array $params = []) => vsprintf(str_replace('%s', '%s', $text), $params));
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://nc.test/x');
		$urls->method('getAbsoluteURL')->willReturnArgument(0);
		$urls->method('imagePath')->willReturn('/img/app-dark.svg');
		return new CompletionProvider($l10n, $urls);
	}

	public function testRejectsForeignApp(): void
	{
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn('other');
		$this->expectException(UnknownActivityException::class);
		$this->provider()->parse('en', $event);
	}

	public function testCompletionSubjectIsParsed(): void
	{
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn('learncheck');
		$event->method('getSubject')->willReturn('completion_issued');
		$event->method('getSubjectParameters')->willReturn(['course_title' => 'Fire safety']);
		$event->expects($this->once())->method('setParsedSubject')->with('You completed the training Fire safety')->willReturnSelf();
		$event->method('setLink')->willReturnSelf();
		$event->method('setIcon')->willReturnSelf();
		$this->assertSame($event, $this->provider()->parse('en', $event));
	}

	public function testUnknownSubjectIsRejected(): void
	{
		$event = $this->createMock(IEvent::class);
		$event->method('getApp')->willReturn('learncheck');
		$event->method('getSubject')->willReturn('unknown');
		$event->method('getSubjectParameters')->willReturn([]);
		$this->expectException(UnknownActivityException::class);
		$this->provider()->parse('en', $event);
	}
}
