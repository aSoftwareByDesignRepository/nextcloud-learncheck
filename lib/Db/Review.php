<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getResponseId()
 * @method void setResponseId(int $v)
 * @method ?string getReviewerUid()
 * @method void setReviewerUid(?string $v)
 * @method ?string getVerdict()
 * @method void setVerdict(?string $v)
 * @method ?string getAiVerdict()
 * @method void setAiVerdict(?string $v)
 * @method ?\DateTime getResolvedAt()
 * @method void setResolvedAt(?\DateTime $v)
 */
class Review extends Entity
{
	protected ?int $responseId = null;
	protected ?string $reviewerUid = null;
	protected ?string $verdict = null;
	protected ?string $aiVerdict = null;
	protected ?\DateTime $resolvedAt = null;

	public function __construct()
	{
		$this->addType('responseId', 'integer');
		$this->addType('reviewerUid', 'string');
		$this->addType('verdict', 'string');
		$this->addType('aiVerdict', 'string');
		$this->addType('resolvedAt', 'datetime');
	}
}
