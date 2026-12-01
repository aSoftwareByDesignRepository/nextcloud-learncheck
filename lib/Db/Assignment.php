<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getCreatorUid()
 * @method void setCreatorUid(string $v)
 * @method ?string getTitle()
 * @method void setTitle(?string $v)
 * @method int getMandatory()
 * @method void setMandatory(int $v)
 * @method ?\DateTime getAvailableFrom()
 * @method void setAvailableFrom(?\DateTime $v)
 * @method ?\DateTime getDueAt()
 * @method void setDueAt(?\DateTime $v)
 * @method ?int getRecurMonths()
 * @method void setRecurMonths(?int $v)
 * @method int getRenewalWindowDays()
 * @method void setRenewalWindowDays(int $v)
 * @method string getRecurMode()
 * @method void setRecurMode(string $v)
 * @method ?int getAnchorMonth()
 * @method void setAnchorMonth(?int $v)
 * @method int getPassRequired()
 * @method void setPassRequired(int $v)
 * @method int getProofMode()
 * @method void setProofMode(int $v)
 * @method int getGamificationOff()
 * @method void setGamificationOff(int $v)
 * @method int getCreateTask()
 * @method void setCreateTask(int $v)
 * @method int getActive()
 * @method void setActive(int $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Assignment extends Entity
{
	protected ?int $courseId = null;
	protected ?string $creatorUid = null;
	protected ?string $title = null;
	protected ?int $mandatory = null;
	protected ?\DateTime $availableFrom = null;
	protected ?\DateTime $dueAt = null;
	protected ?int $recurMonths = null;
	protected ?int $renewalWindowDays = null;
	protected ?string $recurMode = null;
	protected ?int $anchorMonth = null;
	protected ?int $passRequired = null;
	protected ?int $proofMode = null;
	protected ?int $gamificationOff = null;
	protected ?int $createTask = null;
	protected ?int $active = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('creatorUid', 'string');
		$this->addType('title', 'string');
		$this->addType('mandatory', 'integer');
		$this->addType('availableFrom', 'datetime');
		$this->addType('dueAt', 'datetime');
		$this->addType('recurMonths', 'integer');
		$this->addType('renewalWindowDays', 'integer');
		$this->addType('recurMode', 'string');
		$this->addType('anchorMonth', 'integer');
		$this->addType('passRequired', 'integer');
		$this->addType('proofMode', 'integer');
		$this->addType('gamificationOff', 'integer');
		$this->addType('createTask', 'integer');
		$this->addType('active', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
