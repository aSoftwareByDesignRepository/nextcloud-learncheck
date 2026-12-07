<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Db\Ledger;
use OCA\LearnCheck\Db\LedgerMapper;
use OCA\LearnCheck\Db\Modprog;
use OCA\LearnCheck\Db\ModprogMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\StudyTeamService;
use OCA\LearnCheck\Service\UserClock;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use Test\TestCase;

/**
 * Real-DB E6 proof: Circles membership gates visibility, completion is an
 * aggregate ratio, team streak uses every member's qualifying days, and no
 * per-member identifiers or scores cross the API service boundary.
 */
final class StudyTeamIntegrationTest extends TestCase
{
	private const OWNER = 'admin';

	private IDBConnection $db;
	private IUserManager $users;
	private CourseService $courses;
	private StudyTeamService $studyTeams;
	private ModuleMapper $modules;
	private ModprogMapper $progress;
	private LedgerMapper $ledger;
	private UserClock $clock;
	private IConfig $config;
	private string $ownerTimezoneBackup = '';
	private bool $timezonePinned = false;
	private string $token = '';
	private string $memberUid = '';
	private string $outsiderUid = '';
	private string $circleId = '';
	private int $courseId = 0;
	/** @var list<int> */
	private array $moduleIds = [];
	/** @var list<int> */
	private array $ledgerIds = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker).');
		}
		$this->db = \OCP\Server::get(IDBConnection::class);
		foreach (['lrc_course', 'lrc_module', 'lrc_modprog', 'lrc_ledger', 'circles_circle', 'circles_member'] as $table) {
			if (!$this->db->tableExists($table)) {
				$this->markTestSkipped($table . ' not present; schema repair/Circles install required.');
			}
		}
		$this->users = \OCP\Server::get(IUserManager::class);
		$this->courses = \OCP\Server::get(CourseService::class);
		$this->studyTeams = \OCP\Server::get(StudyTeamService::class);
		$this->modules = \OCP\Server::get(ModuleMapper::class);
		$this->progress = \OCP\Server::get(ModprogMapper::class);
		$this->ledger = \OCP\Server::get(LedgerMapper::class);
		$this->clock = \OCP\Server::get(UserClock::class);
		$this->config = \OCP\Server::get(IConfig::class);
		$this->token = bin2hex(random_bytes(6));
		$this->memberUid = 'lrcstb' . $this->token;
		$this->outsiderUid = 'lrcsto' . $this->token;
		$this->circleId = substr('it' . $this->token, 0, 31);
		$this->users->createUser($this->memberUid, 'Lrc-study-' . bin2hex(random_bytes(8)));
		$this->users->createUser($this->outsiderUid, 'Lrc-study-' . bin2hex(random_bytes(8)));
		// Kiritimati and Midway are 25 hours apart, so their current local
		// calendar dates are never identical. This fixture deliberately proves
		// team streak offsets are per-member local days rather than one global
		// Y-m-d date.
		$this->ownerTimezoneBackup = $this->config->getUserValue(self::OWNER, 'core', 'timezone', '');
		$this->config->setUserValue(self::OWNER, 'core', 'timezone', 'Pacific/Kiritimati');
		$this->config->setUserValue($this->memberUid, 'core', 'timezone', 'Pacific/Midway');
		$this->timezonePinned = true;
		$this->insertCircle();
	}

	protected function tearDown(): void
	{
		if ($this->timezonePinned && isset($this->config)) {
			if ($this->ownerTimezoneBackup === '') {
				$this->config->deleteUserValue(self::OWNER, 'core', 'timezone');
			} else {
				$this->config->setUserValue(self::OWNER, 'core', 'timezone', $this->ownerTimezoneBackup);
			}
		}
		foreach ($this->ledgerIds as $id) {
			$this->deleteWhere('lrc_ledger', 'id', $id);
		}
		foreach ($this->moduleIds as $id) {
			$this->deleteWhere('lrc_modprog', 'module_id', $id);
			$this->deleteWhere('lrc_module', 'id', $id);
		}
		if ($this->courseId > 0) {
			$this->deleteWhere('lrc_course', 'id', $this->courseId);
		}
		if ($this->circleId !== '') {
			$this->deleteWhere('circles_member', 'circle_id', $this->circleId);
			$this->deleteWhere('circles_circle', 'unique_id', $this->circleId);
		}
		foreach ([$this->memberUid, $this->outsiderUid] as $uid) {
			try {
				$this->users->get($uid)?->delete();
			} catch (\Throwable) {
			}
		}
		parent::tearDown();
	}

	private function deleteWhere(string $table, string $column, int|string $value): void
	{
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)->where($qb->expr()->eq($column, $qb->createNamedParameter($value)))->executeStatement();
		} catch (\Throwable) {
		}
	}

	private function insertCircle(): void
	{
		$qb = $this->db->getQueryBuilder();
		$qb->insert('circles_circle')->values([
			'unique_id' => $qb->createNamedParameter($this->circleId),
			'name' => $qb->createNamedParameter('lrc-study-' . $this->token),
			'display_name' => $qb->createNamedParameter('Study team ' . $this->token),
			'creation' => $qb->createNamedParameter(new \DateTime(), 'datetime'),
		])->executeStatement();
		foreach ([self::OWNER, $this->memberUid] as $uid) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('circles_member')->values([
				'circle_id' => $qb->createNamedParameter($this->circleId),
				'member_id' => $qb->createNamedParameter(substr('m' . bin2hex(random_bytes(8)), 0, 31)),
				'user_id' => $qb->createNamedParameter($uid),
				'user_type' => $qb->createNamedParameter(1),
				'level' => $qb->createNamedParameter(1),
				'status' => $qb->createNamedParameter('Member'),
				'joined' => $qb->createNamedParameter(new \DateTime(), 'datetime'),
			])->executeStatement();
		}
	}

	private function module(int $position): int
	{
		$m = new Module();
		$m->setCourseId($this->courseId);
		$m->setKind('lesson');
		$m->setRefPoolId(null);
		$m->setTitle('Required lesson ' . $position . ' ' . $this->token);
		$m->setPosition($position);
		$m->setPayloadJson('{}');
		$m->setMinDwellSeconds(0);
		$m->setRequired(1);
		$m->setPretest(0);
		$m->setCreatedAt(new \DateTime());
		$m->setUpdatedAt(new \DateTime());
		$m = $this->modules->insert($m);
		$id = (int)$m->getId();
		$this->moduleIds[] = $id;
		return $id;
	}

	private function done(string $uid, int $moduleId): void
	{
		$p = new Modprog();
		$p->setModuleId($moduleId);
		$p->setUserId($uid);
		$p->setStatus('done');
		$p->setDwellSeconds(10);
		$p->setCompletedAt(new \DateTime());
		$p->setCreatedAt(new \DateTime());
		$p->setUpdatedAt(new \DateTime());
		$this->progress->insert($p);
	}

	private function qualifyingDay(string $uid, string $day): void
	{
		$e = new Ledger();
		$e->setUserId($uid);
		$e->setCourseId($this->courseId);
		$e->setKind('daily_goal');
		$e->setPayload(null);
		$e->setPoints(5);
		$e->setDay($day);
		$e->setClientUuid('it-study-' . $this->token . '-' . substr(hash('sha256', $uid . $day), 0, 12));
		$e->setCreatedAt(new \DateTime());
		$e = $this->ledger->insert($e);
		$this->ledgerIds[] = (int)$e->getId();
	}

	public function testStudyTeamCardIsAggregateMemberOnlyAndComputesProgressAndStreak(): void
	{
		$course = $this->courses->create(self::OWNER, [
			'title' => 'Study team integration ' . $this->token,
			'visibility' => 'instance',
			'published' => 1,
			'team_circle_id' => $this->circleId,
		]);
		$this->courseId = (int)$course->getId();
		$first = $this->module(1);
		$second = $this->module(2);
		// admin: 2/2, member: 1/2 → mean aggregate completion 75%.
		$this->done(self::OWNER, $first);
		$this->done(self::OWNER, $second);
		$this->done($this->memberUid, $first);

		$todayOwner = $this->clock->dayFor(self::OWNER);
		$yesterdayOwner = (new \DateTimeImmutable($todayOwner . ' 00:00:00', new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
		$todayMember = $this->clock->dayFor($this->memberUid);
		$yesterdayMember = (new \DateTimeImmutable($todayMember . ' 00:00:00', new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
		foreach ([$todayOwner, $yesterdayOwner] as $day) {
			$this->qualifyingDay(self::OWNER, $day);
		}
		foreach ([$todayMember, $yesterdayMember] as $day) {
			$this->qualifyingDay($this->memberUid, $day);
		}

		$card = $this->studyTeams->cardFor(self::OWNER, $this->courseId);
		self::assertSame('active', $card['state']);
		self::assertSame(2, $card['member_count']);
		self::assertSame(75.0, $card['progress']['percent']);
		self::assertSame(3, $card['progress']['completed_required_assignments']);
		self::assertSame(4, $card['progress']['total_required_assignments']);
		self::assertSame(2, $card['team_streak']['days']);
		self::assertTrue($card['team_streak']['all_members_met_today']);
		self::assertSame('aggregate_only', $card['privacy']);
		$encoded = json_encode($card);
		self::assertIsString($encoded);
		self::assertStringNotContainsString($this->memberUid, $encoded);
		self::assertStringNotContainsString('member_user_ids', $encoded);

		$outsiderCard = $this->studyTeams->cardFor($this->outsiderUid, $this->courseId);
		self::assertSame('not_member', $outsiderCard['state']);
		self::assertArrayNotHasKey('progress', $outsiderCard);
		self::assertArrayNotHasKey('team_streak', $outsiderCard);
	}
}
