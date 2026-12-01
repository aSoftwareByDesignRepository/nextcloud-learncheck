<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getQuestionId()
 * @method void setQuestionId(int $v)
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method string getReason()
 * @method void setReason(string $v)
 * @method ?string getComment()
 * @method void setComment(?string $v)
 * @method ?int getResponseId()
 * @method void setResponseId(?int $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method ?string getDismissReason()
 * @method void setDismissReason(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getResolvedAt()
 * @method void setResolvedAt(?\DateTime $v)
 */
class Qflag extends Entity
{
	protected ?int $questionId = null;
	protected ?string $userId = null;
	protected ?string $reason = null;
	protected ?string $comment = null;
	protected ?int $responseId = null;
	protected ?string $status = null;
	protected ?string $dismissReason = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $resolvedAt = null;

	public function __construct()
	{
		$this->addType('questionId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('reason', 'string');
		$this->addType('comment', 'string');
		$this->addType('responseId', 'integer');
		$this->addType('status', 'string');
		$this->addType('dismissReason', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('resolvedAt', 'datetime');
	}
}
