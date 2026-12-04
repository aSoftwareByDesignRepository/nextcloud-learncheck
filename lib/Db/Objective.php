<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method string getLearnerStatement()
 * @method void setLearnerStatement(string $v)
 * @method ?string getDescription()
 * @method void setDescription(?string $v)
 * @method ?int getParentObjectiveId()
 * @method void setParentObjectiveId(?int $v)
 * @method int getPosition()
 * @method void setPosition(int $v)
 * @method int getMasteryThreshold()
 * @method void setMasteryThreshold(int $v)
 * @method ?int getBlueprintWeight()
 * @method void setBlueprintWeight(?int $v)
 * @method int getActive()
 * @method void setActive(int $v)
 * @method int getRevision()
 * @method void setRevision(int $v)
 * @method ?string getSourceRef()
 * @method void setSourceRef(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Objective extends Entity
{
	protected ?int $courseId = null;
	protected ?string $title = null;
	protected ?string $learnerStatement = null;
	protected ?string $description = null;
	protected ?int $parentObjectiveId = null;
	protected ?int $position = null;
	protected ?int $masteryThreshold = null;
	protected ?int $blueprintWeight = null;
	protected ?int $active = null;
	protected ?int $revision = null;
	protected ?string $sourceRef = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('title', 'string');
		$this->addType('learnerStatement', 'string');
		$this->addType('description', 'string');
		$this->addType('parentObjectiveId', 'integer');
		$this->addType('position', 'integer');
		$this->addType('masteryThreshold', 'integer');
		$this->addType('blueprintWeight', 'integer');
		$this->addType('active', 'integer');
		$this->addType('revision', 'integer');
		$this->addType('sourceRef', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
