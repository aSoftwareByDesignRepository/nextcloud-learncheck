<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Assignee;
use OCA\LearnCheck\Db\AssigneeMapper;
use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Integration\CirclesBridge;
use OCA\LearnCheck\Service\AssignmentAuthorizationService;
use OCA\LearnCheck\Service\AssignmentService;
use OCA\LearnCheck\Service\AssignmentTargetResolver;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ObligationService;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use Test\TestCase;

final class AssignmentServiceTest extends TestCase
{
	private AssignmentMapper $assignments;
	private AssigneeMapper $assignees;
	private CourseService $courses;
	private ObligationService $obligations;
	private AssignmentTargetResolver $targetResolver;
	private AssignmentAuthorizationService $authorization;
	private IUserManager $userManager;
	private IGroupManager $groupManager;
	private CirclesBridge $circles;
	private IDBConnection $db;
	private AssignmentService $s;

	protected function setUp(): void
	{
		$this->assignments = $this->createMock(AssignmentMapper::class);
		$this->assignees = $this->createMock(AssigneeMapper::class);
		$this->courses = $this->createMock(CourseService::class);
		$this->obligations = $this->createMock(ObligationService::class);
		$this->authorization = $this->createMock(AssignmentAuthorizationService::class);
		$this->authorization->method('canManage')->willReturn(true);
		$this->authorization->method('requireManageable')->willReturnCallback(function (string $uid, int $id): Assignment {
			$a = $this->assignments->findById($id);
			if ($a === null) {
				throw new NotFoundException();
			}
			return $a;
		});
		$this->userManager = $this->createMock(IUserManager::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->circles = $this->createMock(CirclesBridge::class);
		$this->targetResolver = new AssignmentTargetResolver($this->assignees, $this->userManager, $this->groupManager, $this->circles);
		$this->db = $this->createMock(IDBConnection::class);
		$this->s = new AssignmentService(
			$this->assignments,
			$this->assignees,
			$this->courses,
			$this->obligations,
			$this->targetResolver,
			$this->authorization,
			$this->userManager,
			$this->groupManager,
			$this->circles,
			$this->db,
		);
	}

	// ── create: target validation ─────────────────────────────────

	public function testEmptyTargetsRejectedNeverDefaultsToAll(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->create('manager', ['course_id' => 1]);
	}

	public function testMisspelledTargetsKeyRejected(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->create('manager', ['course_id' => 1, 'assignees' => [['type' => 'user']]]);
	}

	public function testUnknownTargetTypeRejected(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->create('manager', ['course_id' => 1, 'targets' => [['target_type' => 'ghost', 'target_id' => 'x']]]);
	}

	public function testScalarTargetRejected(): void
	{
		// Flat-string targets (the old JS contract) must not survive.
		$this->expectException(ValidationException::class);
		$this->s->create('manager', ['course_id' => 1, 'targets' => ['u1']]);
	}

	public function testUnknownUserRejected(): void
	{
		$this->userManager->method('userExists')->with('ghost')->willReturn(false);
		$this->expectException(ValidationException::class);
		$this->s->create('manager', ['course_id' => 1, 'targets' => [['target_type' => 'user', 'target_id' => 'ghost']]]);
	}

	public function testUnknownGroupRejected(): void
	{
		$this->groupManager->method('groupExists')->with('nogrp')->willReturn(false);
		$this->expectException(ValidationException::class);
		$this->s->create('manager', ['course_id' => 1, 'targets' => [['target_type' => 'group', 'target_id' => 'nogrp']]]);
	}

	public function testUnknownOrInaccessibleCircleRejected(): void
	{
		$this->circles->method('isActiveMember')->with('manager', 'missing-circle')->willReturn(false);
		try {
			$this->s->create('manager', ['course_id' => 1, 'targets' => [['target_type' => 'circle', 'target_id' => 'missing-circle']]]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('unknown or inaccessible circle', $e->getFields()['targets']);
		}
	}

	public function testUnknownGuestRejected(): void
	{
		$this->userManager->method('userExists')->with('ghost-guest')->willReturn(false);
		try {
			$this->s->create('manager', ['course_id' => 1, 'targets' => [['target_type' => 'guest', 'target_id' => 'ghost-guest']]]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('unknown user: ghost-guest', $e->getFields()['targets']);
		}
	}

	// ── create: happy path + transaction ─────────────────────────

	/** Stub the insert path; captured Assignee rows land in $this->rows. */
	private array $rows = [];
	private function stubInserts(): void
	{
		$this->userManager->method('userExists')->willReturn(true);
		$this->groupManager->method('groupExists')->willReturn(true);
		$this->circles->method('isActiveMember')->willReturn(true);
		$this->assignments->method('insert')->willReturnCallback(function (Assignment $a) {
			$a->setId(42);
			return $a;
		});
		$this->assignees->method('insert')->willReturnCallback(function (Assignee $r) {
			$this->rows[] = $r;
			return $r;
		});
	}

	public function testCreatePersistsAssignmentAndAssigneeRowsAtomically(): void
	{
		$this->stubInserts();
		$this->db->expects($this->once())->method('beginTransaction');
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');
		$this->obligations->expects($this->once())->method('fanOut')->with(42);

		$a = $this->s->create('manager', [
			'course_id' => 3,
			'title' => 'Onboarding',
			'targets' => [
				['target_type' => 'user', 'target_id' => 'u1'],
				['target_type' => 'group', 'target_id' => 'ops'],
				['target_type' => 'circle', 'target_id' => 'circle-1'],
				['target_type' => 'guest', 'target_id' => 'guest-1'],
				['target_type' => 'all', 'target_id' => ''],
			],
		]);
		$this->assertSame(42, $a->getId());
		$this->assertSame(3, $a->getCourseId());
		$this->assertSame('Onboarding', $a->getTitle());
		$this->assertSame(1, $a->getMandatory());
		$this->assertSame(1, $a->getActive());
		$this->assertSame(5, count($this->rows));
		$this->assertSame('user', $this->rows[0]->getTargetType());
		$this->assertSame('u1', $this->rows[0]->getTargetId());
		$this->assertSame('group', $this->rows[1]->getTargetType());
		$this->assertSame('circle', $this->rows[2]->getTargetType());
		$this->assertSame('circle-1', $this->rows[2]->getTargetId());
		$this->assertSame('guest', $this->rows[3]->getTargetType());
		$this->assertSame('guest-1', $this->rows[3]->getTargetId());
		$this->assertSame('all', $this->rows[4]->getTargetType());
	}

	public function testCreateRollsBackOnAssigneeFailure(): void
	{
		$this->userManager->method('userExists')->willReturn(true);
		$this->assignments->method('insert')->willReturnCallback(function (Assignment $a) {
			$a->setId(42);
			return $a;
		});
		$this->assignees->method('insert')->willThrowException(new \RuntimeException('db gone'));
		$this->db->expects($this->once())->method('rollBack');
		$this->db->expects($this->never())->method('commit');
		$this->obligations->expects($this->never())->method('fanOut');
		try {
			$this->s->create('manager', ['course_id' => 1, 'targets' => [['target_type' => 'user', 'target_id' => 'u1']]]);
			$this->fail('expected RuntimeException');
		} catch (\RuntimeException $e) {
			$this->assertSame('db gone', $e->getMessage());
		}
	}

	// ── create: window + recurrence ───────────────────────────────

	public function testCreateParsesDateWindows(): void
	{
		$this->stubInserts();
		$this->obligations->method('fanOut');
		$a = $this->s->create('manager', [
			'course_id' => 1,
			'targets' => [['target_type' => 'user', 'target_id' => 'u1']],
			'available_from' => '2026-02-01',
			'due_at' => '2026-03-15 18:00:00',
		]);
		$this->assertEquals(new \DateTime('2026-02-01'), $a->getAvailableFrom());
		$this->assertEquals(new \DateTime('2026-03-15 18:00:00'), $a->getDueAt());
	}

	public function testCreateRejectsBadDate(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->create('manager', [
			'course_id' => 1,
			'targets' => [['target_type' => 'all', 'target_id' => '']],
			'due_at' => 'next friday-ish',
		]);
	}

	public function testCreateRecurMonthsBounds(): void
	{
		$this->stubInserts();
		$this->obligations->method('fanOut');
		$base = ['course_id' => 1, 'targets' => [['target_type' => 'user', 'target_id' => 'u1']]];

		foreach ([-1, 121] as $bad) {
			try {
				$this->s->create('manager', $base + ['recur_months' => $bad]);
				$this->fail("recur_months {$bad} accepted");
			} catch (ValidationException) {
			}
		}
		$zero = $this->s->create('manager', $base + ['recur_months' => 0]);
		$this->assertNull($zero->getRecurMonths());
		$six = $this->s->create('manager', $base + ['recur_months' => 6]);
		$this->assertSame(6, $six->getRecurMonths());
	}

	public function testCreateFlagSetters(): void
	{
		$this->stubInserts();
		$this->obligations->method('fanOut');
		$a = $this->s->create('manager', [
			'course_id' => 1,
			'targets' => [['target_type' => 'all', 'target_id' => '']],
			'pass_required' => 0,
			'proof_mode' => 1,
			'gamification_off' => 1,
			'create_task' => 1,
			'mandatory' => false,
		]);
		$this->assertSame(0, $a->getPassRequired());
		$this->assertSame(1, $a->getProofMode());
		$this->assertSame(1, $a->getGamificationOff());
		$this->assertSame(1, $a->getCreateTask());
		$this->assertSame(0, $a->getMandatory());
	}

	// ── archive / requireEditable / listForCourse ────────────────

	public function testArchiveDeactivates(): void
	{
		$a = new Assignment();
		$a->setCourseId(9);
		$a->setActive(1);
		$this->assignments->method('findById')->willReturn($a);
		$this->assignments->expects($this->once())->method('update')->with($a);
		$this->s->archive('manager', 7);
		$this->assertSame(0, $a->getActive());
	}

	public function testRequireEditableMissingThrows(): void
	{
		$this->assignments->method('findById')->willReturn(null);
		$this->expectException(NotFoundException::class);
		$this->s->requireEditable('manager', 99);
	}

	public function testListForCourseChecksVisibility(): void
	{
		$rows = [new Assignment()];
		$this->courses->expects($this->once())->method('requireVisible')->with('viewer', 3);
		$this->assignments->method('findByCourse')->with(3)->willReturn($rows);
		$this->assertSame($rows, $this->s->listForCourse('viewer', 3));
	}


	public function testListManageableDelegatesToAuthorizationBoundary(): void
	{
		$rows = [new Assignment()];
		$this->authorization->expects($this->once())->method('listManageable')->with('mgr', true)->willReturn($rows);
		$this->assertSame($rows, $this->s->listManageable('mgr', true));
	}

	// ── resolveTargets ───────────────────────────────────────────

	private function assignee(string $type, string $id): Assignee
	{
		$r = new Assignee();
		$r->setTargetType($type);
		$r->setTargetId($id);
		return $r;
	}

	private function ncUser(string $uid): IUser
	{
		$u = $this->createMock(IUser::class);
		$u->method('getUID')->willReturn($uid);
		return $u;
	}

	public function testResolveTargetsUserRows(): void
	{
		$this->assignees->method('findByAssignment')->willReturn([
			$this->assignee('user', 'u1'),
			$this->assignee('user', 'u2'),
			$this->assignee('user', 'u1'), // dup collapses
		]);
		$uids = $this->s->resolveTargets(new Assignment());
		sort($uids);
		$this->assertSame(['u1', 'u2'], $uids);
	}

	public function testResolveTargetsAllExpandsEveryUser(): void
	{
		$this->assignees->method('findByAssignment')->willReturn([$this->assignee('all', '')]);
		$this->userManager->method('callForAllUsers')->willReturnCallback(function ($cb) {
			$cb($this->ncUser('a'));
			$cb($this->ncUser('b'));
		});
		$uids = $this->s->resolveTargets(new Assignment());
		sort($uids);
		$this->assertSame(['a', 'b'], $uids);
	}

	public function testResolveTargetsGroupExpandsMembers(): void
	{
		$this->assignees->method('findByAssignment')->willReturn([$this->assignee('group', 'ops')]);
		$g = $this->createMock(IGroup::class);
		$g->method('getUsers')->willReturn([$this->ncUser('g1'), $this->ncUser('g2')]);
		$this->groupManager->method('get')->with('ops')->willReturn($g);
		$uids = $this->s->resolveTargets(new Assignment());
		sort($uids);
		$this->assertSame(['g1', 'g2'], $uids);
	}

	public function testResolveTargetsCircleAndGuestRows(): void
	{
		$this->assignees->method('findByAssignment')->willReturn([
			$this->assignee('circle', 'circle-1'),
			$this->assignee('guest', 'guest-1'),
		]);
		$this->circles->method('memberUserIds')->with('circle-1')->willReturn(['circle-a', 'circle-b']);
		$uids = $this->s->resolveTargets(new Assignment());
		sort($uids);
		$this->assertSame(['circle-a', 'circle-b', 'guest-1'], $uids);
	}

	public function testResolveTargetsMissingCircleSkipped(): void
	{
		$this->assignees->method('findByAssignment')->willReturn([$this->assignee('circle', 'gone')]);
		$this->circles->method('memberUserIds')->with('gone')->willReturn(null);
		$this->assertSame([], $this->s->resolveTargets(new Assignment()));
	}

	public function testResolveTargetsMissingGroupAndUnknownTypeSkipped(): void
	{
		$this->assignees->method('findByAssignment')->willReturn([
			$this->assignee('group', 'gone'),
			$this->assignee('ghost', 'x'),
		]);
		$this->groupManager->method('get')->with('gone')->willReturn(null);
		$this->assertSame([], $this->s->resolveTargets(new Assignment()));
	}

	// ── mutant killers: coercion, field-map keys, boundaries ─────

	public function testCreateScalarTargetsStringRejected(): void
	{
		$this->expectException(ValidationException::class);
		try {
			$this->s->create('u', ['course_id' => 9, 'targets' => 'u1']);
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('targets', $e->getFields());
			throw $e;
		}
	}

	public function testCreateEmptyStringTargetFilteredOut(): void
	{
		try {
			$this->s->create('u', ['course_id' => 9, 'targets' => ['']]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('targets', $e->getFields());
		}
	}

	public function testUnknownUserErrorFieldNamesUid(): void
	{
		$this->userManager->method('userExists')->willReturn(false);
		try {
			$this->s->create('u', ['course_id' => 9, 'targets' => [['target_type' => 'user', 'target_id' => 'ghost']]]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('unknown user: ghost', $e->getFields()['targets']);
		}
	}

	public function testCreatePersistsCourseAndTitleCasts(): void
	{
		$this->userManager->method('userExists')->willReturn(true);
		$this->assignments->method('insert')->willReturnCallback(static function (Assignment $a): Assignment {
			$a->setId(1);
			return $a;
		});
		$a = $this->s->create('u', [
			'course_id' => '9',
			'title' => 123,
			'mandatory' => false,
			'targets' => [['target_type' => 'user', 'target_id' => 'u1']],
		]);
		$this->assertSame(9, $a->getCourseId());
		$this->assertSame('123', $a->getTitle());
		$this->assertSame(0, $a->getMandatory()); // (int)(bool)false = 0, never 1
		$this->assertSame(1, $a->getActive());
		$this->assertNotNull($a->getCreatedAt());
	}

	public function testCreateTrimsDateWhitespace(): void
	{
		$this->userManager->method('userExists')->willReturn(true);
		$this->assignments->method('insert')->willReturnCallback(static function (Assignment $a): Assignment {
			$a->setId(1);
			return $a;
		});
		$a = $this->s->create('u', [
			'course_id' => 9,
			'due_at' => '  2030-01-15 ',
			'targets' => [['target_type' => 'user', 'target_id' => 'u1']],
		]);
		$this->assertSame('2030-01-15', $a->getDueAt()->format('Y-m-d'));
	}

	public function testCreateDatetimeStringAccepted(): void
	{
		$this->userManager->method('userExists')->willReturn(true);
		$this->assignments->method('insert')->willReturnCallback(static function (Assignment $a): Assignment {
			$a->setId(1);
			return $a;
		});
		$a = $this->s->create('u', [
			'course_id' => 9,
			'available_from' => '2030-01-15 09:30:00',
			'targets' => [['target_type' => 'user', 'target_id' => 'u1']],
		]);
		$this->assertSame('2030-01-15 09:30:00', $a->getAvailableFrom()->format('Y-m-d H:i:s'));
	}

	public function testRecurMonthsUpperBound(): void
	{
		$this->userManager->method('userExists')->willReturn(true);
		$this->assignments->method('insert')->willReturnCallback(static function (Assignment $a): Assignment {
			$a->setId(1);
			return $a;
		});
		// 120 is the inclusive ceiling
		$a = $this->s->create('u', [
			'course_id' => 9, 'recur_months' => 120,
			'targets' => [['target_type' => 'user', 'target_id' => 'u1']],
		]);
		$this->assertSame(120, $a->getRecurMonths());
		// 121 blows the ceiling
		try {
			$this->s->create('u', [
				'course_id' => 9, 'recur_months' => 121,
				'targets' => [['target_type' => 'user', 'target_id' => 'u1']],
			]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('0..120', $e->getFields()['recur_months']);
		}
	}

	public function testRecurMonthsZeroMeansNoRecurrence(): void
	{
		$this->userManager->method('userExists')->willReturn(true);
		$this->assignments->method('insert')->willReturnCallback(static function (Assignment $a): Assignment {
			$a->setId(1);
			return $a;
		});
		$a = $this->s->create('u', [
			'course_id' => 9, 'recur_months' => 0,
			'targets' => [['target_type' => 'user', 'target_id' => 'u1']],
		]);
		$this->assertNull($a->getRecurMonths()); // 0 → null, not stored as 0
	}

	public function testAssigneeRowsCarryStringCasts(): void
	{
		$this->userManager->method('userExists')->willReturn(true);
		$this->assignments->method('insert')->willReturnCallback(static function (Assignment $a): Assignment {
			$a->setId(7);
			return $a;
		});
		$captured = null;
		$this->assignees->method('insert')->willReturnCallback(static function (Assignee $r) use (&$captured): Assignee {
			$captured = $r;
			return $r;
		});
		$this->s->create('u', [
			'course_id' => 9,
			'targets' => [['target_type' => 'user', 'target_id' => 42]],
		]);
		$this->assertSame(7, $captured->getAssignmentId());
		$this->assertSame('user', $captured->getTargetType());
		$this->assertSame('42', $captured->getTargetId()); // int → string cast
	}

	public function testArchiveDeactivatesAndStampsUpdate(): void
	{
		$a = new Assignment();
		$a->setId(5);
		$a->setCourseId(9);
		$a->setActive(1);
		$this->assignments->method('findById')->willReturn($a);
		$this->assignments->expects($this->once())->method('update')->with($a);
		$this->s->archive('u', 5);
		$this->assertSame(0, $a->getActive());
		$this->assertNotNull($a->getUpdatedAt());
	}
}