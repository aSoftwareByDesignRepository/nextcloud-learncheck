<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\AttemptMapper;
use OCA\LearnCheck\Db\CardstateMapper;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\PubshareMapper;
use OCA\LearnCheck\Db\QflagMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\SynceventMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\PoolMaintenanceService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\IDBConnection;
use Test\TestCase;

final class PoolMaintenanceServiceTest extends TestCase
{
	private QuestionService $questions;
	private PoolMapper $pools;
	private QuestionMapper $questionRows;
	private ModuleMapper $modules;
	private AttemptMapper $attempts;
	private PubshareMapper $pubshares;
	private CardstateMapper $cardstates;
	private QflagMapper $flags;
	private ResponseMapper $responses;
	private SynceventMapper $syncEvents;
	private IDBConnection $db;
	private PoolMaintenanceService $service;

	protected function setUp(): void
	{
		$this->questions = $this->createMock(QuestionService::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->questionRows = $this->createMock(QuestionMapper::class);
		$this->modules = $this->createMock(ModuleMapper::class);
		$this->attempts = $this->createMock(AttemptMapper::class);
		$this->pubshares = $this->createMock(PubshareMapper::class);
		$this->cardstates = $this->createMock(CardstateMapper::class);
		$this->flags = $this->createMock(QflagMapper::class);
		$this->responses = $this->createMock(ResponseMapper::class);
		$this->syncEvents = $this->createMock(SynceventMapper::class);
		$this->db = $this->createMock(IDBConnection::class);
		$this->service = new PoolMaintenanceService(
			$this->questions,
			$this->pools,
			$this->questionRows,
			$this->modules,
			$this->attempts,
			$this->pubshares,
			$this->cardstates,
			$this->flags,
			$this->responses,
			$this->syncEvents,
			$this->db,
		);
	}

	private function pool(): Pool
	{
		$pool = new Pool();
		$pool->setId(11);
		$pool->setCourseId(7);
		return $pool;
	}

	private function unusedReferences(): void
	{
		$this->modules->method('countByRefPool')->with(11)->willReturn(0);
		$this->attempts->method('countByPool')->with(11)->willReturn(0);
		$this->pubshares->method('countByPool')->with(11)->willReturn(0);
		$this->cardstates->method('countByPool')->with(11)->willReturn(0);
		$this->flags->method('countByPool')->with(11)->willReturn(0);
		$this->responses->method('countByPool')->with(11)->willReturn(0);
		$this->syncEvents->method('countByPool')->with(11)->willReturn(0);
	}

	public function testDeleteUnusedPoolDeletesQuestionsAndPoolInTransaction(): void
	{
		$pool = $this->pool();
		$question = new Question();
		$question->setId(31);
		$this->questions->method('requirePool')->with('author1', 11, true)->willReturn($pool);
		$this->unusedReferences();
		$this->questionRows->method('findByPool')->with(11)->willReturn([$question]);
		$this->db->expects($this->once())->method('beginTransaction');
		$this->questionRows->expects($this->once())->method('delete')->with($question);
		$this->pools->expects($this->once())->method('delete')->with($pool);
		$this->db->expects($this->once())->method('commit');
		$this->db->expects($this->never())->method('rollBack');

		$this->service->deletePool('author1', 11);
	}

	public function testDeletePoolWithLearnerHistoryIsConflictAndWritesNothing(): void
	{
		$this->questions->method('requirePool')->with('author1', 11, true)->willReturn($this->pool());
		$this->modules->method('countByRefPool')->with(11)->willReturn(0);
		$this->attempts->method('countByPool')->with(11)->willReturn(1);
		$this->pubshares->method('countByPool')->with(11)->willReturn(0);
		$this->cardstates->method('countByPool')->with(11)->willReturn(0);
		$this->flags->method('countByPool')->with(11)->willReturn(0);
		$this->responses->method('countByPool')->with(11)->willReturn(0);
		$this->syncEvents->method('countByPool')->with(11)->willReturn(0);
		$this->questionRows->expects($this->never())->method('delete');
		$this->pools->expects($this->never())->method('delete');
		$this->db->expects($this->never())->method('beginTransaction');

		try {
			$this->service->deletePool('author1', 11);
			$this->fail('expected pool_in_use conflict');
		} catch (DomainException $e) {
			$this->assertSame('pool_in_use', $e->getErrorCode());
			$this->assertSame(409, $e->getHttpStatus());
		}
	}

	public function testDeletePoolWithCompanionSyncHistoryIsConflictAndWritesNothing(): void
	{
		$this->questions->method('requirePool')->with('author1', 11, true)->willReturn($this->pool());
		$this->modules->method('countByRefPool')->with(11)->willReturn(0);
		$this->attempts->method('countByPool')->with(11)->willReturn(0);
		$this->pubshares->method('countByPool')->with(11)->willReturn(0);
		$this->cardstates->method('countByPool')->with(11)->willReturn(0);
		$this->flags->method('countByPool')->with(11)->willReturn(0);
		$this->responses->method('countByPool')->with(11)->willReturn(0);
		$this->syncEvents->method('countByPool')->with(11)->willReturn(1);
		$this->questionRows->expects($this->never())->method('delete');
		$this->pools->expects($this->never())->method('delete');

		$this->expectException(DomainException::class);
		$this->service->deletePool('author1', 11);
	}
}
