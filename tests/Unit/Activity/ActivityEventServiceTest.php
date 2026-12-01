<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Activity;

use OCA\LearnCheck\Activity\ActivityEventService;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\NullLogger;
use Test\TestCase;

final class ActivityEventServiceTest extends TestCase
{
	private function service(IManager $activity, IAppManager $apps, IUserManager $users): ActivityEventService
	{
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturn('https://nc.test/apps/learncheck/course/7');
		return new ActivityEventService($activity, $apps, $urls, $users, new NullLogger());
	}

	private function enabledUser(IAppManager $apps, IUserManager $users, bool $enabled): void
	{
		$user = $this->createMock(IUser::class);
		$users->method('get')->with('alice')->willReturn($user);
		$apps->method('isEnabledForUser')->with('activity', $user)->willReturn($enabled);
	}

	public function testActivityAppAbsentMeansNoEventAndFalse(): void
	{
		$activity = $this->createMock(IManager::class);
		$activity->expects($this->never())->method('generateEvent');
		$apps = $this->createMock(IAppManager::class);
		$users = $this->createMock(IUserManager::class);
		$this->enabledUser($apps, $users, false);

		$this->assertFalse($this->service($activity, $apps, $users)->completionIssued('alice', 7, 'Fire safety'));
	}

	public function testCompletionEventPublishesWithProviderContract(): void
	{
		$event = $this->createMock(IEvent::class);
		foreach (['setApp', 'setType', 'setAffectedUser', 'setAuthor', 'setTimestamp', 'setObject', 'setLink', 'setGenerateNotification'] as $method) {
			$event->method($method)->willReturnSelf();
		}
		$event->expects($this->once())->method('setSubject')->with('completion_issued', ['course_title' => 'Fire safety'])->willReturnSelf();

		$activity = $this->createMock(IManager::class);
		$activity->method('generateEvent')->willReturn($event);
		$activity->expects($this->once())->method('publish')->with($event);
		$apps = $this->createMock(IAppManager::class);
		$users = $this->createMock(IUserManager::class);
		$this->enabledUser($apps, $users, true);

		$this->assertTrue($this->service($activity, $apps, $users)->completionIssued('alice', 7, 'Fire safety'));
	}

	public function testPublishFailureIsFailOpenFalse(): void
	{
		$activity = $this->createMock(IManager::class);
		$activity->method('generateEvent')->willThrowException(new \RuntimeException('activity schema missing'));
		$apps = $this->createMock(IAppManager::class);
		$users = $this->createMock(IUserManager::class);
		$this->enabledUser($apps, $users, true);

		$this->assertFalse($this->service($activity, $apps, $users)->certificateIssued('alice', 7, 'Fire safety', 'CERT-1'));
	}
}
