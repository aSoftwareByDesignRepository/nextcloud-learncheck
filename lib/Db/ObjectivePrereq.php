<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method int getObjectiveId()
 * @method void setObjectiveId(int $v)
 * @method int getPrereqObjectiveId()
 * @method void setPrereqObjectiveId(int $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class ObjectivePrereq extends Entity
{
	protected ?int $courseId = null;
	protected ?int $objectiveId = null;
	protected ?int $prereqObjectiveId = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('objectiveId', 'integer');
		$this->addType('prereqObjectiveId', 'integer');
		$this->addType('createdAt', 'datetime');
	}
}
