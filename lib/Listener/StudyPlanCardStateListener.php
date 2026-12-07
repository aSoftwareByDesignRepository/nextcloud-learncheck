<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Listener;

use OCA\LearnCheck\Event\CardStateChangedEvent;
use OCA\LearnCheck\Db\PoolMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Service\LeitnerScheduler;
use OCA\LearnCheck\Service\StudyPlannerService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;

/**
 * Keeps the durable study-plan pace fresh when a review crosses the box-5
 * mastery boundary in either direction. Recompute failure is logged but never
 * vetoes the already committed append-only learning write.
 * @implements IEventListener<CardStateChangedEvent>
 */
class StudyPlanCardStateListener implements IEventListener
{
	public function __construct(
		private readonly StudyPlannerService $planner,
		private readonly QuestionMapper $questions,
		private readonly PoolMapper $pools,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void
	{
		if (!$event instanceof CardStateChangedEvent) {
			return;
		}
		$wasMastered = $event->getPreviousBox() >= LeitnerScheduler::MAX_BOX;
		$isMastered = $event->getNewBox() >= LeitnerScheduler::MAX_BOX;
		if ($wasMastered === $isMastered) {
			return;
		}
		try {
			$question = $this->questions->findById($event->getQuestionId());
			$pool = $question !== null ? $this->pools->findById((int)$question->getPoolId()) : null;
			if ($pool !== null) {
				$this->planner->recomputeForUserCourse($event->getUserId(), (int)$pool->getCourseId());
			}
		} catch (\Throwable $e) {
			$this->logger->warning('LearnCheck study-plan recompute failed after card-state transition', ['exception' => $e]);
		}
	}
}
