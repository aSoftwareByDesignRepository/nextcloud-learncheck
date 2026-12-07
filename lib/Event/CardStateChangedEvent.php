<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Event;

use OCP\EventDispatcher\Event;

/** Emitted after a durable card-state write; carries the mastery boundary transition. */
class CardStateChangedEvent extends Event
{
	public function __construct(
		private readonly string $userId,
		private readonly int $questionId,
		private readonly int $previousBox,
		private readonly int $newBox,
	) {
		parent::__construct();
	}

	public function getUserId(): string
	{
		return $this->userId;
	}

	public function getQuestionId(): int
	{
		return $this->questionId;
	}

	public function getPreviousBox(): int
	{
		return $this->previousBox;
	}

	public function getNewBox(): int
	{
		return $this->newBox;
	}
}
