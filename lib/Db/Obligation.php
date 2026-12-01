<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getAssignmentId()
 * @method void setAssignmentId(int $v)
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method ?\DateTime getWindowStart()
 * @method void setWindowStart(?\DateTime $v)
 * @method ?\DateTime getWindowDue()
 * @method void setWindowDue(?\DateTime $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method ?\DateTime getCompletedAt()
 * @method void setCompletedAt(?\DateTime $v)
 * @method ?int getCompletionId()
 * @method void setCompletionId(?int $v)
 * @method int getCycle()
 * @method void setCycle(int $v)
 * @method ?\DateTime getRemindT30At()
 * @method void setRemindT30At(?\DateTime $v)
 * @method ?\DateTime getRemindT7At()
 * @method void setRemindT7At(?\DateTime $v)
 * @method ?\DateTime getRemindDueAt()
 * @method void setRemindDueAt(?\DateTime $v)
 * @method ?\DateTime getEscalatedAt()
 * @method void setEscalatedAt(?\DateTime $v)
 * @method ?\DateTime getRenewalNotifiedAt()
 * @method void setRenewalNotifiedAt(?\DateTime $v)
 * @method ?\DateTime getDeclinedAt()
 * @method void setDeclinedAt(?\DateTime $v)
 * @method ?string getWaivedBy()
 * @method void setWaivedBy(?string $v)
 * @method ?\DateTime getWaivedAt()
 * @method void setWaivedAt(?\DateTime $v)
 * @method ?string getWaiverReason()
 * @method void setWaiverReason(?string $v)
 * @method ?string getRemovedFromStatus()
 * @method void setRemovedFromStatus(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Obligation extends Entity
{
	protected ?int $assignmentId = null;
	protected ?string $userId = null;
	protected ?\DateTime $windowStart = null;
	protected ?\DateTime $windowDue = null;
	protected ?string $status = null;
	protected ?\DateTime $completedAt = null;
	protected ?int $completionId = null;
	protected ?int $cycle = null;
	protected ?\DateTime $remindT30At = null;
	protected ?\DateTime $remindT7At = null;
	protected ?\DateTime $remindDueAt = null;
	protected ?\DateTime $escalatedAt = null;
	protected ?\DateTime $renewalNotifiedAt = null;
	protected ?\DateTime $declinedAt = null;
	protected ?string $waivedBy = null;
	protected ?\DateTime $waivedAt = null;
	protected ?string $waiverReason = null;
	protected ?string $removedFromStatus = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('assignmentId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('windowStart', 'datetime');
		$this->addType('windowDue', 'datetime');
		$this->addType('status', 'string');
		$this->addType('completedAt', 'datetime');
		$this->addType('completionId', 'integer');
		$this->addType('cycle', 'integer');
		$this->addType('remindT30At', 'datetime');
		$this->addType('remindT7At', 'datetime');
		$this->addType('remindDueAt', 'datetime');
		$this->addType('escalatedAt', 'datetime');
		$this->addType('renewalNotifiedAt', 'datetime');
		$this->addType('declinedAt', 'datetime');
		$this->addType('waivedBy', 'string');
		$this->addType('waivedAt', 'datetime');
		$this->addType('waiverReason', 'string');
		$this->addType('removedFromStatus', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
