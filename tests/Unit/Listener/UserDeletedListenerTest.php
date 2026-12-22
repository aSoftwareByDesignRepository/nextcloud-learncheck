<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Listener;

use OCA\LearnCheck\BackgroundJob\ErasureRetryJob;
use OCA\LearnCheck\Listener\UserDeletedListener;
use OCA\LearnCheck\Service\ErasureService;
use OCP\BackgroundJob\IJobList;
use OCP\IUser;
use OCP\User\Events\UserDeletedEvent;
use Test\TestCase;

final class UserDeletedListenerTest extends TestCase
{
	public function testSecondPassIsQueuedBeforeTheSweep(): void
	{
		$order = [];
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->once())->method('add')
			->with(ErasureRetryJob::class, ['uid' => 'gone1'])
			->willReturnCallback(function () use (&$order): void {
				$order[] = 'job';
			});
		$erasure = $this->createMock(ErasureService::class);
		$erasure->expects($this->once())->method('eraseUser')->with('gone1')
			->willReturnCallback(function () use (&$order): void {
				$order[] = 'erase';
			});
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('gone1');

		(new UserDeletedListener($erasure, $jobs))->handle(new UserDeletedEvent($user));

		self::assertSame(['job', 'erase'], $order);
	}

	public function testOtherEventsAreIgnored(): void
	{
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->never())->method('add');
		$erasure = $this->createMock(ErasureService::class);
		$erasure->expects($this->never())->method('eraseUser');

		(new UserDeletedListener($erasure, $jobs))->handle(new class extends \OCP\EventDispatcher\Event {
		});
	}
}
