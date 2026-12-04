<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\DemoSeedService;
use OCA\LearnCheck\Service\ModuleService;
use OCA\LearnCheck\Service\QuestionService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;
use Test\TestCase;

/**
 * Demo seeding: once-only, flag-gated, never re-seeds over existing content,
 * picks a real owner (requester → app admin → NC admin), retries later when
 * nobody can own content yet.
 */
final class DemoSeedServiceTest extends TestCase
{
	private CourseService $courses;
	private CourseMapper $courseMapper;
	private QuestionService $questions;
	private ModuleService $modules;
	private SettingsService $settings;
	private AccessControlService $access;
	private IUserManager $userManager;
	private IGroupManager $groupManager;
	private IL10N $l;
	private DemoSeedService $s;

	protected function setUp(): void
	{
		$this->courses = $this->createMock(CourseService::class);
		$this->courseMapper = $this->createMock(CourseMapper::class);
		$this->questions = $this->createMock(QuestionService::class);
		$this->modules = $this->createMock(ModuleService::class);
		$this->settings = $this->createMock(SettingsService::class);
		$this->access = $this->createMock(AccessControlService::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->l = $this->createMock(IL10N::class);
		$this->l->method('t')->willReturnCallback(static fn(string $s): string => $s);
		$this->s = new DemoSeedService(
			$this->courses, $this->courseMapper, $this->questions, $this->modules,
			$this->settings, $this->access, $this->userManager, $this->groupManager, $this->l
		);
	}

	private function courseFixture(int $id = 11): Course
	{
		$course = new Course();
		$course->setId($id);
		return $course;
	}

	// ── seedIfNeeded gates ───────────────────────────────────────

	public function testSeedIfNeededDisabledFlagDoesNothing(): void
	{
		$this->settings->method('isSeedDemoEnabled')->willReturn(false);
		$this->courseMapper->expects($this->never())->method('findBySourceRef');
		$this->assertNull($this->s->seedIfNeeded('u1'));
	}

	public function testSeedIfNeededAlreadySeededDoesNothing(): void
	{
		$this->settings->method('isSeedDemoEnabled')->willReturn(true);
		$this->settings->method('wasDemoSeeded')->willReturn(true);
		$this->courseMapper->expects($this->never())->method('findBySourceRef');
		$this->assertNull($this->s->seedIfNeeded('u1'));
	}

	public function testSeedIfNeededHealsFlagWhenDemoExists(): void
	{
		// flag lost (backup restore / tamper) but demo course present →
		// re-mark, never double-seed
		$this->settings->method('isSeedDemoEnabled')->willReturn(true);
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn($this->courseFixture());
		$this->settings->expects($this->once())->method('markDemoSeeded');
		$this->courses->expects($this->never())->method('create');
		$this->assertNull($this->s->seedIfNeeded('u1'));
	}

	public function testSeedIfNeededAuthorOwnsDemo(): void
	{
		$this->settings->method('isSeedDemoEnabled')->willReturn(true);
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn(null);
		$this->access->method('isAuthor')->with('u1')->willReturn(true);
		$this->courses->expects($this->once())
			->method('create')
			->with('u1', $this->callback(static fn(array $a): bool => $a['source_ref'] === DemoSeedService::SOURCE_REF && $a['published'] === true))
			->willReturn($this->courseFixture());
		$this->seededCalls();
		$this->assertSame(11, $this->s->seedIfNeeded('u1')?->getId());
	}

	public function testSeedIfNeededFallsBackToAppAdmin(): void
	{
		$this->settings->method('isSeedDemoEnabled')->willReturn(true);
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn(null);
		$this->access->method('isAuthor')->willReturn(false);
		$this->access->method('isAppAdmin')->willReturn(false);
		$this->settings->method('getAppAdminUserIds')->willReturn(['ghost', 'admin1']);
		$this->userManager->method('userExists')->willReturnCallback(
			static fn(string $uid): bool => $uid === 'admin1'
		);
		$this->courses->expects($this->once())
			->method('create')
			->with('admin1', $this->anything())
			->willReturn($this->courseFixture());
		$this->seededCalls();
		$this->assertNotNull($this->s->seedIfNeeded('u1'));
	}

	public function testSeedIfNeededFallsBackToNcAdmin(): void
	{
		$this->settings->method('isSeedDemoEnabled')->willReturn(true);
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn(null);
		$this->settings->method('getAppAdminUserIds')->willReturn([]);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('ncadmin');
		$group = $this->createMock(IGroup::class);
		$group->method('getUsers')->willReturn([$user]);
		$this->groupManager->method('get')->with('admin')->willReturn($group);
		$this->courses->expects($this->once())->method('create')->with('ncadmin', $this->anything())->willReturn($this->courseFixture());
		$this->seededCalls();
		$this->assertNotNull($this->s->seedIfNeeded('u1'));
	}

	public function testSeedIfNeededNoOwnerRetriesLater(): void
	{
		// nobody can own content yet → null, no seed, flag stays unset so a
		// later request can succeed
		$this->settings->method('isSeedDemoEnabled')->willReturn(true);
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn(null);
		$this->settings->method('getAppAdminUserIds')->willReturn([]);
		$this->groupManager->method('get')->with('admin')->willReturn(null);
		$this->courses->expects($this->never())->method('create');
		$this->settings->expects($this->never())->method('markDemoSeeded');
		$this->assertNull($this->s->seedIfNeeded('u1'));
	}

	// ── seed() once-only ─────────────────────────────────────────

	public function testSeedReturnsNullWhenAlreadySeeded(): void
	{
		$this->settings->method('wasDemoSeeded')->willReturn(true);
		$this->courses->expects($this->never())->method('create');
		$this->assertNull($this->s->seed('owner'));
	}

	public function testSeedReturnsNullWhenSourceRefExists(): void
	{
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn($this->courseFixture());
		$this->courses->expects($this->never())->method('create');
		$this->assertNull($this->s->seed('owner'));
	}

	public function testSeedCreatesFullDemoPath(): void
	{
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn(null);
		$this->courses->method('create')->willReturn($this->courseFixture());
		$pool = new Pool();
		$pool->setId(77);
		$examPool = new Pool();
		$examPool->setId(78);
		$this->questions->method('createPool')->willReturnOnConsecutiveCalls($pool, $examPool);

		$created = [];
		$this->questions->expects($this->exactly(12))
			->method('createQuestion')
			->willReturnCallback(static function (string $uid, int $pid, array $data) use (&$created): \OCA\LearnCheck\Db\Question {
				$created[] = $data + ['_pool_id' => $pid];
				return new \OCA\LearnCheck\Db\Question();
			});
		$this->modules->expects($this->exactly(4))
			->method('create')
			->withConsecutive(
				['owner', 11, $this->callback(static fn(array $a): bool => $a['kind'] === 'lesson')],
				['owner', 11, $this->callback(static fn(array $a): bool => $a['kind'] === 'quiz' && $a['payload']['pool_id'] === 77)],
				['owner', 11, $this->callback(static fn(array $a): bool => $a['kind'] === 'exam' && $a['payload']['pool_id'] === 78 && $a['payload']['pass_percent'] === 60)],
				['owner', 11, $this->callback(static fn(array $a): bool => $a['kind'] === 'ack' && trim((string)$a['payload']['statement']) !== '')],
			);
		$this->settings->expects($this->once())->method('markDemoSeeded');
		$this->assertSame(11, $this->s->seed('owner')?->getId());

		// one of each supported type, in order 1..6 — every payload field matters
		$this->assertSame(['single', 'multi', 'truefalse', 'freetext', 'numeric', 'ordering'], array_column(array_slice($created, 0, 6), 'type'));
		$this->assertSame([1, 2, 3, 4, 5, 6], array_column(array_slice($created, 0, 6), 'position'));
		$this->assertSame(array_fill(0, 6, 77), array_column(array_slice($created, 0, 6), '_pool_id'));
		$this->assertSame(array_fill(0, 6, 78), array_column(array_slice($created, 6, 6), '_pool_id'));
		foreach ($created as $q) {
			$this->assertNotSame('', (string)$q['stem']);
			$this->assertNotSame('', (string)$q['explanation']);
			$this->assertContains('tour', $q['tags']);
			$this->assertContains($q['type'], $q['tags']);
		}
		// single: exactly one correct option, 3 options
		$single = $created[0]['payload'];
		$this->assertCount(3, $single['options']);
		$this->assertSame(1, count(array_filter($single['options'], static fn($o): bool => $o['correct'])));
		$this->assertTrue($single['options'][0]['correct']);
		// multi: several correct
		$multi = $created[1]['payload'];
		$this->assertGreaterThanOrEqual(2, count(array_filter($multi['options'], static fn($o): bool => $o['correct'])));
		// truefalse
		$this->assertTrue($created[2]['payload']['correct']);
		// freetext: non-empty accepted answers + similarity for fuzzy match
		$this->assertNotEmpty($created[3]['payload']['accepted']);
		$this->assertSame(0.8, $created[3]['payload']['similarity']);
		// numeric: value + zero tolerance
		$this->assertSame(6, $created[4]['payload']['value']);
		$this->assertSame(0, $created[4]['payload']['tolerance']['amount']);
		// ordering: 4 items in didactic order
		$items = $created[5]['payload']['items'];
		$this->assertCount(4, $items);
		$this->assertStringContainsString('lesson', strtolower((string)$items[0]));
		$this->assertStringContainsString('certificate', strtolower((string)$items[3]));
	}

	public function testSeedWelcomeModuleCarriesBodyMarkdown(): void
	{
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn(null);
		$this->courses->method('create')->willReturn($this->courseFixture());
		$pool = new Pool();
		$pool->setId(77);
		$this->questions->method('createPool')->willReturn($pool);

		$modules = [];
		$this->modules->method('create')->willReturnCallback(static function (string $uid, int $cid, array $data) use (&$modules): \OCA\LearnCheck\Db\Module {
			$modules[] = $data;
			return new \OCA\LearnCheck\Db\Module();
		});
		$this->s->seed('owner');

		$this->assertSame('Welcome', $modules[0]['title']);
		$this->assertStringContainsString('LearnCheck', (string)$modules[0]['payload']['body_markdown']);
		// practice module teaches (no gate), exam module certifies
		$this->assertSame(0, $modules[1]['payload']['pass_percent']);
		$this->assertSame(6, $modules[1]['payload']['question_count']);
		$this->assertSame(60, $modules[2]['payload']['pass_percent']);
		$this->assertSame(10, $modules[2]['payload']['duration_minutes']);
		$this->assertSame(5, $modules[2]['payload']['question_count']);
	}

	public function testSeedCourseFlags(): void
	{
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn(null);
		$courseData = null;
		$this->courses->method('create')->willReturnCallback(function (string $uid, array $data) use (&$courseData): Course {
			$courseData = $data;
			return $this->courseFixture();
		});
		$pool = new Pool();
		$pool->setId(77);
		$this->questions->method('createPool')->willReturn($pool);
		$this->s->seed('owner');

		$this->assertSame('Explore LearnCheck', $courseData['title']);
		$this->assertSame('instance', $courseData['visibility']);
		$this->assertTrue($courseData['published']);
		$this->assertSame('sequential', $courseData['path_mode']);
		$this->assertTrue($courseData['cert_track']);
		$this->assertSame(DemoSeedService::SOURCE_REF, $courseData['source_ref']);
	}

	/** Minimal wiring shared by the happy-path tests (pool + 6 questions + 3 modules). */
	private function seededCalls(): void
	{
		$pool = new Pool();
		$pool->setId(77);
		$this->questions->method('createPool')->willReturn($pool);
	}

	// ── mutant killers: option-level + body-fragment asserts ──────

	public function testSeedSingleOptionsEach(): void
	{
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn(null);
		$this->courses->method('create')->willReturn($this->courseFixture());
		$pool = new Pool();
		$pool->setId(77);
		$this->questions->method('createPool')->willReturn($pool);
		$created = [];
		$this->questions->method('createQuestion')->willReturnCallback(static function (string $u, int $p, array $d) use (&$created): \OCA\LearnCheck\Db\Question {
			$created[] = $d;
			return new \OCA\LearnCheck\Db\Question();
		});
		$this->modules->method('create')->willReturn(new \OCA\LearnCheck\Db\Module());
		$this->s->seed('owner');

		$single = $created[0]['payload']['options'];
		$this->assertSame('a', $single[0]['id']);
		$this->assertTrue($single[0]['correct']);
		$this->assertSame('b', $single[1]['id']);
		$this->assertFalse($single[1]['correct']);
		$this->assertSame('c', $single[2]['id']);
		$this->assertFalse($single[2]['correct']);
		$this->assertStringContainsString('Nextcloud', $single[0]['text']);

		// multi: first three correct, 'Video calls' explicitly wrong —
		// TrueValue/FalseValue flips must be detected per option
		$multi = $created[1]['payload']['options'];
		$this->assertCount(4, $multi);
		$this->assertSame(['a', 'b', 'c', 'd'], array_column($multi, 'id'));
		$this->assertTrue($multi[0]['correct']);
		$this->assertTrue($multi[1]['correct']);
		$this->assertTrue($multi[2]['correct']);
		$this->assertFalse($multi[3]['correct']);
		$this->assertSame('Video calls', $multi[3]['text']);
		$this->assertSame(['tour', 'multi'], $created[1]['tags']);
		$this->assertStringContainsString('learning activities', $created[1]['stem']);
	}

	public function testSeedWelcomeBodyCarriesAllSentences(): void
	{
		$this->settings->method('wasDemoSeeded')->willReturn(false);
		$this->courseMapper->method('findBySourceRef')->willReturn(null);
		$this->courses->method('create')->willReturn($this->courseFixture());
		$pool = new Pool();
		$pool->setId(77);
		$this->questions->method('createPool')->willReturn($pool);
		$modules = [];
		$this->modules->method('create')->willReturnCallback(static function (string $u, int $c, array $d) use (&$modules): \OCA\LearnCheck\Db\Module {
			$modules[] = $d;
			return new \OCA\LearnCheck\Db\Module();
		});
		$this->s->seed('owner');

		$body = (string)$modules[0]['payload']['body_markdown'];
		// every concat operand of the welcome copy — dropping any silently
		// truncates the product tour
		foreach (['learning platform', '**paths**', 'instant feedback', 'verifiable certificate', 'markdown'] as $frag) {
			$this->assertStringContainsString($frag, $body);
		}
	}
}