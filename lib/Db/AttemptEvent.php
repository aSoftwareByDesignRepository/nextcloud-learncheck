<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Append-only lifecycle event for an attempt (submit/expire/rescore).
 *
 * @method int getAttemptId()
 * @method void setAttemptId(int $v)
 * @method string getKind()
 * @method void setKind(string $v)
 * @method ?string getPayloadJson()
 * @method void setPayloadJson(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class AttemptEvent extends Entity
{
	protected ?int $attemptId = null;
	protected ?string $kind = null;
	protected ?string $payloadJson = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('attemptId', 'integer');
		$this->addType('kind', 'string');
		$this->addType('payloadJson', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
