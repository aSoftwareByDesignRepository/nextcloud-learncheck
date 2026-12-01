<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Mutable projection of the immutable attempt fact stream (NN-02).
 *
 * @method int getAttemptId()
 * @method void setAttemptId(int $v)
 * @method string getState()
 * @method void setState(string $v)
 * @method ?float getScore()
 * @method void setScore(?float $v)
 * @method ?int getPassed()
 * @method void setPassed(?int $v)
 * @method ?\DateTime getSubmittedAt()
 * @method void setSubmittedAt(?\DateTime $v)
 * @method ?string getOpenUserId()
 * @method void setOpenUserId(?string $v)
 * @method ?int getOpenModuleId()
 * @method void setOpenModuleId(?int $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class AttemptProjection extends Entity
{
	protected ?int $attemptId = null;
	protected ?string $state = null;
	protected ?float $score = null;
	protected ?int $passed = null;
	protected ?\DateTime $submittedAt = null;
	protected ?string $openUserId = null;
	protected ?int $openModuleId = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('attemptId', 'integer');
		$this->addType('state', 'string');
		$this->addType('score', 'float');
		$this->addType('passed', 'integer');
		$this->addType('submittedAt', 'datetime');
		$this->addType('openUserId', 'string');
		$this->addType('openModuleId', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
