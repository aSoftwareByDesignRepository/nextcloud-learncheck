<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Append-only companion sync event: the idempotency claim and the durable
 * offline-review fact are the same row, independent of XP ledger semantics.
 *
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method int getQuestionId()
 * @method void setQuestionId(int $v)
 * @method int getCorrect()
 * @method void setCorrect(int $v)
 * @method ?int getConfidence()
 * @method void setConfidence(?int $v)
 * @method ?string getRecall()
 * @method void setRecall(?string $v)
 * @method ?string getPayload()
 * @method void setPayload(?string $v)
 * @method \DateTime getOccurredAt()
 * @method void setOccurredAt(\DateTime $v)
 * @method string getClientUuid()
 * @method void setClientUuid(string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Syncevent extends Entity
{
	protected ?string $userId = null;
	protected ?int $questionId = null;
	protected ?int $correct = null;
	protected ?int $confidence = null;
	protected ?string $recall = null;
	protected ?string $payload = null;
	protected ?\DateTime $occurredAt = null;
	protected ?string $clientUuid = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('userId', 'string');
		$this->addType('questionId', 'integer');
		$this->addType('correct', 'integer');
		$this->addType('confidence', 'integer');
		$this->addType('recall', 'string');
		$this->addType('payload', 'string');
		$this->addType('occurredAt', 'datetime');
		$this->addType('clientUuid', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
