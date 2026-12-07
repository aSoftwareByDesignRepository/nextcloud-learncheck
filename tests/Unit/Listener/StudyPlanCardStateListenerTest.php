<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Listener;

use OCA\LearnCheck\Db\Pool;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\Question;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Event\CardStateChangedEvent;
use OCA\LearnCheck\Listener\StudyPlanCardStateListener;
use OCA\LearnCheck\Service\StudyPlannerService;
use Psr\Log\LoggerInterface;
use Test\TestCase;

final class StudyPlanCardStateListenerTest extends TestCase
{
	private StudyPlannerService $planner;
	private QuestionMapper $questions;
	private PoolMapper $pools;
	private LoggerInterface $logger;
	private StudyPlanCardStateListener $listener;

	protected function setUp(): void
	{
		$this->planner = $this->createMock(StudyPlannerService::class);
		$this->questions = $this->createMock(QuestionMapper::class);
		$this->pools = $this->createMock(PoolMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->listener = new StudyPlanCardStateListener($this->planner, $this->questions, $this->pools, $this->logger);
	}

	private function fixture(): void
	{
		$question = new Question();
		$question->setId(42);
		$question->setPoolId(5);
		$pool = new Pool();
		$pool->setId(5);
		$pool->setCourseId(7);
		$this->questions->method('findById')->with(42)->willReturn($question);
		$this->pools->method('findById')->with(5)->willReturn($pool);
	}

	public function testMasteryPromotionRecomputesCoursePlan(): void
	{
		$this->fixture();
		$this->planner->expects($this->once())->method('recomputeForUserCourse')->with('u1', 7);
		$this->listener->handle(new CardStateChangedEvent('u1', 42, 4, 5));
	}

	public function testMasteryRegressionRecomputesCoursePlan(): void
	{
		$this->fixture();
		$this->planner->expects($this->once())->method('recomputeForUserCourse')->with('u1', 7);
		$this->listener->handle(new CardStateChangedEvent('u1', 42, 5, 0));
	}

	public function testNonBoundaryTransitionDoesNoWork(): void
	{
		$this->planner->expects($this->never())->method('recomputeForUserCourse');
		$this->questions->expects($this->never())->method('findById');
		$this->listener->handle(new CardStateChangedEvent('u1', 42, 0, 1));
		$this->listener->handle(new CardStateChangedEvent('u1', 42, 5, 5));
	}

	public function testPlannerFailureIsLoggedNotRethrown(): void
	{
		$this->fixture();
		$this->planner->method('recomputeForUserCourse')->willThrowException(new \RuntimeException('db down'));
		$this->logger->expects($this->once())->method('warning');
		$this->listener->handle(new CardStateChangedEvent('u1', 42, 4, 5));
	}
}
