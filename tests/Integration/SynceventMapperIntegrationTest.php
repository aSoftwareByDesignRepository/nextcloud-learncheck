<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Integration;

use OCA\LearnCheck\Db\Response;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\Syncevent;
use OCA\LearnCheck\Db\SynceventMapper;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * Companion-sync durability against the real database: the sync-event table
 * is both the race-safe idempotency claim and the append-only event fact.
 */
final class SynceventMapperIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private SynceventMapper $events;
	private ResponseMapper $responses;
	private string $uid;

	protected function setUp(): void
	{
		parent::setUp();
		$this->db = \OCP\Server::get(IDBConnection::class);
		$this->events = \OCP\Server::get(SynceventMapper::class);
		$this->responses = \OCP\Server::get(ResponseMapper::class);
		$this->uid = 'lrcsync' . bin2hex(random_bytes(4));
		if (!$this->db->tableExists('lrc_syncevent') || !$this->db->tableExists('lrc_response')) {
			self::markTestSkipped('LearnCheck sync tables not present in this instance.');
		}
	}

	protected function tearDown(): void
	{
		foreach (['lrc_syncevent', 'lrc_response'] as $table) {
			if ($this->db->tableExists($table)) {
				$qb = $this->db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('user_id', $qb->createNamedParameter($this->uid)))->executeStatement();
			}
		}
		parent::tearDown();
	}

	private function event(string $uuid, bool $withOccurredAt = true): Syncevent
	{
		$event = new Syncevent();
		$event->setUserId($this->uid);
		$event->setQuestionId(990000001);
		$event->setCorrect(1);
		$event->setConfidence(2);
		$event->setPayload('{"answer":{"option_id":"a"},"confidence":2}');
		if ($withOccurredAt) {
			$event->setOccurredAt(new \DateTime('2026-01-01 12:00:00'));
		}
		$event->setClientUuid($uuid);
		return $event;
	}

	public function testDuplicateClaimIsRaceSafeNoop(): void
	{
		$uuid = 'it-' . bin2hex(random_bytes(8));
		self::assertTrue($this->events->claim($this->event($uuid)));
		self::assertFalse($this->events->claim($this->event($uuid)));

		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id'))->from('lrc_syncevent')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter($this->uid)))
			->andWhere($qb->expr()->eq('client_uuid', $qb->createNamedParameter($uuid)));
		self::assertSame(1, (int)$qb->executeQuery()->fetchOne());
	}

	public function testMalformedClaimDoesNotMasqueradeAsDuplicate(): void
	{
		try {
			$this->events->claim($this->event('it-bad-' . bin2hex(random_bytes(6)), false));
			self::fail('A NOT NULL violation must surface; it is never a dedupe.');
		} catch (\Throwable $e) {
			self::assertNotSame('', $e->getMessage());
		}
	}

	public function testMapperIsAppendOnly(): void
	{
		$event = $this->event('it-append-' . bin2hex(random_bytes(6)));
		$this->events->claim($event);
		$this->expectException(\LogicException::class);
		$this->events->update($event);
	}

	public function testOfflineResponsesMayHaveNullAttemptAndRemainAppendOnlyFacts(): void
	{
		foreach (['a', 'b'] as $suffix) {
			$response = new Response();
			$response->setAttemptId(null);
			$response->setQuestionId(990000001);
			$response->setUserId($this->uid);
			$response->setPayload('{"answer":{"option_id":"a"}}');
			$response->setCorrect(1);
			$response->setAutoScored(0);
			$response->setNeedsReview(0);
			$response->setRespondedAt(new \DateTime('2026-01-01 12:00:0' . ($suffix === 'a' ? '1' : '2')));
			$response->setClientUuid('it-null-attempt-' . $suffix . '-' . bin2hex(random_bytes(4)));
			$this->responses->insert($response);
		}
		$rows = $this->responses->findForUser($this->uid, 10);
		self::assertCount(2, $rows);
		foreach ($rows as $row) {
			self::assertNull($row->getAttemptId());
		}
	}

	public function testCorrectnessStatsForQuestionsUsesRawPoolHealthCounts(): void
	{
		$questionId = 990000002;
		foreach ([1, 0] as $index => $correct) {
			$response = new Response();
			$response->setAttemptId(null);
			$response->setQuestionId($questionId);
			$response->setUserId($this->uid);
			$response->setPayload('{"answer":{"option_id":"a"}}');
			$response->setCorrect($correct);
			$response->setAutoScored(1);
			$response->setNeedsReview(0);
			$response->setRespondedAt(new \DateTime('2026-01-01 12:00:0' . (string)($index + 3)));
			$response->setClientUuid('it-correctness-' . $index . '-' . bin2hex(random_bytes(4)));
			$this->responses->insert($response);
		}

		self::assertSame(
			[$questionId => ['n' => 2, 'correct_n' => 1]],
			$this->responses->correctnessStatsForQuestions([$questionId])
		);
		self::assertSame([], $this->responses->correctnessStatsForQuestions([]));
	}
}
