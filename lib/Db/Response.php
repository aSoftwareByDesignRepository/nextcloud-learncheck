<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method ?int getAttemptId()
 * @method void setAttemptId(?int $v)
 * @method int getQuestionId()
 * @method void setQuestionId(int $v)
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method string getPayload()
 * @method void setPayload(string $v)
 * @method ?int getCorrect()
 * @method void setCorrect(?int $v)
 * @method int getAutoScored()
 * @method void setAutoScored(int $v)
 * @method int getNeedsReview()
 * @method void setNeedsReview(int $v)
 * @method ?\DateTime getRespondedAt()
 * @method void setRespondedAt(?\DateTime $v)
 * @method ?string getClientUuid()
 * @method void setClientUuid(?string $v)
 * @method ?int getConfidence()
 * @method void setConfidence(?int $v)
 * @method ?string getRecall()
 * @method void setRecall(?string $v)
 * @method ?int getElapsedMs()
 * @method void setElapsedMs(?int $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Response extends Entity
{
	protected ?int $attemptId = null;
	protected ?int $questionId = null;
	protected ?string $userId = null;
	protected ?string $payload = null;
	protected ?int $correct = null;
	protected ?int $autoScored = null;
	protected ?int $needsReview = null;
	protected ?\DateTime $respondedAt = null;
	protected ?string $clientUuid = null;
	protected ?int $confidence = null;
	protected ?string $recall = null;
	protected ?int $elapsedMs = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('attemptId', 'integer');
		$this->addType('questionId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('payload', 'string');
		$this->addType('correct', 'integer');
		$this->addType('autoScored', 'integer');
		$this->addType('needsReview', 'integer');
		$this->addType('respondedAt', 'datetime');
		$this->addType('clientUuid', 'string');
		$this->addType('confidence', 'integer');
		$this->addType('recall', 'string');
		$this->addType('elapsedMs', 'integer');
		$this->addType('createdAt', 'datetime');
	}
}
