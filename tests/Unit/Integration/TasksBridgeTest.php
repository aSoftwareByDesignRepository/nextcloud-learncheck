<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Integration;

use OCA\LearnCheck\Integration\TasksBridge;
use OCP\App\IAppManager;
use OCP\Calendar\ICalendarIsWritable;
use OCP\Calendar\ICreateFromString;
use OCP\Calendar\IManager as ICalendarManager;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\NullLogger;
use Test\TestCase;

final class TasksBridgeTest extends TestCase
{
	private function writableCalendar(?string &$writtenName = null, ?string &$writtenIcs = null): ICreateFromString
	{
		return new class($writtenName, $writtenIcs) implements ICreateFromString, ICalendarIsWritable {
			public function __construct(private ?string &$nameRef, private ?string &$icsRef)
			{
			}
			public function getKey(): string { return '1'; }
			public function getUri(): string { return 'personal'; }
			public function getDisplayName(): ?string { return 'Personal'; }
			public function getDisplayColor(): ?string { return null; }
			public function search(string $pattern, array $searchProperties = [], array $options = [], ?int $limit = null, ?int $offset = null): array { return []; }
			public function getPermissions(): int { return 31; }
			public function isDeleted(): bool { return false; }
			public function isWritable(): bool { return true; }
			public function createFromString(string $name, string $calendarData): void
			{
				$this->createFromStringMinimal($name, $calendarData);
			}
			public function createFromStringMinimal(string $name, string $calendarData): void
			{
				$this->nameRef = $name;
				$this->icsRef = $calendarData;
			}
		};
	}

	private function bridge(IAppManager $apps, ICalendarManager $calendars, IUserManager $users): TasksBridge
	{
		return new TasksBridge($apps, $calendars, $users, new NullLogger());
	}

	private function userAwareMocks(bool $enabled, array $calendarList): array
	{
		$user = $this->createMock(IUser::class);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->with('alice')->willReturn($user);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->with('tasks', $user)->willReturn($enabled);
		$calendars = $this->createMock(ICalendarManager::class);
		$calendars->method('getCalendarsForPrincipal')->with('principals/users/alice')->willReturn($calendarList);
		return [$apps, $calendars, $users];
	}

	public function testTasksAppAbsentDegrades(): void
	{
		[$apps, $calendars, $users] = $this->userAwareMocks(false, []);
		$bridge = $this->bridge($apps, $calendars, $users);
		$this->assertSame([
			'app' => false,
			'writable_calendar' => false,
			'usable' => false,
			'reason' => 'disabled',
		], $bridge->status('alice'));
		$this->assertNull($bridge->createObligationTask('alice', 3, 'Fire safety', null));
	}

	public function testCreatesEscapedVtodoInWritableCalendar(): void
	{
		$name = null;
		$ics = null;
		$calendar = $this->writableCalendar($name, $ics);
		[$apps, $calendars, $users] = $this->userAwareMocks(true, [$calendar]);
		$bridge = $this->bridge($apps, $calendars, $users);

		$out = $bridge->createObligationTask(
			'alice',
			7,
			'Fire safety, part 1; evacuation',
			new \DateTimeImmutable('2026-02-03 12:00:00'),
			'https://nc.test/apps/learncheck/course/7',
		);

		$this->assertSame('personal/learncheck-obligation-7@learncheck.ics', $out);
		$this->assertSame('learncheck-obligation-7@learncheck.ics', $name);
		$this->assertNotNull($ics);
		$this->assertStringContainsString('BEGIN:VTODO', $ics);
		$this->assertStringContainsString('SUMMARY:Fire safety\\, part 1\\; evacuation', $ics);
		$this->assertStringContainsString('DUE;VALUE=DATE:20260203', $ics);
		$this->assertStringContainsString('URL:https://nc.test/apps/learncheck/course/7', $ics);
		$this->assertStringContainsString('STATUS:NEEDS-ACTION', $ics);
	}

	public function testNoWritableCalendarDegrades(): void
	{
		[$apps, $calendars, $users] = $this->userAwareMocks(true, []);
		$bridge = $this->bridge($apps, $calendars, $users);
		$status = $bridge->status('alice');
		$this->assertTrue($status['app']);
		$this->assertFalse($status['usable']);
		$this->assertSame('no_writable_calendar', $status['reason']);
	}
}
