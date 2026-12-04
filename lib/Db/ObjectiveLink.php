<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method int getObjectiveId()
 * @method void setObjectiveId(int $v)
 * @method string getTargetType()
 * @method void setTargetType(string $v)
 * @method int getTargetId()
 * @method void setTargetId(int $v)
 * @method int getWeight()
 * @method void setWeight(int $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class ObjectiveLink extends Entity
{
	protected ?int $courseId = null;
	protected ?int $objectiveId = null;
	protected ?string $targetType = null;
	protected ?int $targetId = null;
	protected ?int $weight = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('objectiveId', 'integer');
		$this->addType('targetType', 'string');
		$this->addType('targetId', 'integer');
		$this->addType('weight', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
