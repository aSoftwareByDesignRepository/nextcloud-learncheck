<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\BackgroundJob\RetentionPurgeJob;
use OCA\LearnCheck\Db\AiUsageMapper;
use OCA\LearnCheck\Service\AiAssistService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Real-database proof for the AI cap primitive: the bucket row is unique and
 * the conditional increment never crosses its ceiling, even as a repeat
 * caller observes the post-increment count. Runs against the configured
 * Nextcloud database (MariaDB in the development compose stack; the SQL uses
 * only the portable Nextcloud query builder/upsert APIs).
 */
final class AiUsageCounterIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private AiUsageMapper $usage;
	/** @var list<string> */
	private array $owners = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->usage = \OCP\Server::get(AiUsageMapper::class);
		if (!$this->db->tableExists('lrc_aiusage')) {
			self::markTestSkipped('lrc_aiusage is not present in this instance.');
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->owners as $owner) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('lrc_aiusage')
				->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($owner)))
				->executeStatement();
		}
		$this->owners = [];
		parent::tearDown();
	}

	public function testConditionalIncrementStopsExactlyAtCeiling(): void
	{
		$owner = $this->owner();
		$day = '2099-01-01';

		self::assertTrue($this->usage->incrementIfBelow(AiUsageMapper::SCOPE_USER, $owner, $day, 2));
		self::assertSame(1, $this->usage->used(AiUsageMapper::SCOPE_USER, $owner, $day));
		self::assertTrue($this->usage->incrementIfBelow(AiUsageMapper::SCOPE_USER, $owner, $day, 2));
		self::assertSame(2, $this->usage->used(AiUsageMapper::SCOPE_USER, $owner, $day));
		self::assertFalse($this->usage->incrementIfBelow(AiUsageMapper::SCOPE_USER, $owner, $day, 2));
		self::assertFalse($this->usage->incrementIfBelow(AiUsageMapper::SCOPE_USER, $owner, $day, 2));
		self::assertSame(2, $this->usage->used(AiUsageMapper::SCOPE_USER, $owner, $day),
			'a rejected reservation must not increment the counter');
	}

	public function testBucketIdentityIncludesScopeOwnerAndDay(): void
	{
		$owner = $this->owner();
		$day = '2099-01-02';
		self::assertTrue($this->usage->incrementIfBelow(AiUsageMapper::SCOPE_USER, $owner, $day, 1));
		self::assertSame(1, $this->usage->used(AiUsageMapper::SCOPE_USER, $owner, $day));
		self::assertSame(0, $this->usage->used(AiUsageMapper::SCOPE_INSTANCE, $owner, $day));
		self::assertSame(0, $this->usage->used(AiUsageMapper::SCOPE_USER, $owner . '_other', $day));
		self::assertSame(0, $this->usage->used(AiUsageMapper::SCOPE_USER, $owner, '2099-01-03'));
	}

	public function testContainerResolvesAtomicUsagePath(): void
	{
		self::assertInstanceOf(AiUsageMapper::class, \OCP\Server::get(AiUsageMapper::class));
		self::assertInstanceOf(SettingsService::class, \OCP\Server::get(SettingsService::class));
		self::assertInstanceOf(AiAssistService::class, \OCP\Server::get(AiAssistService::class));
		self::assertInstanceOf(RetentionPurgeJob::class, \OCP\Server::get(RetentionPurgeJob::class));
	}

	private function owner(): string
	{
		$owner = 'lrcaiu_' . bin2hex(random_bytes(6));
		$this->owners[] = $owner;
		return $owner;
	}
}
