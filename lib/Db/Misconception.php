<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getCode()
 * @method void setCode(string $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method ?string getDescription()
 * @method void setDescription(?string $v)
 * @method ?int getObjectiveId()
 * @method void setObjectiveId(?int $v)
 * @method int getRevision()
 * @method void setRevision(int $v)
 * @method int getActive()
 * @method void setActive(int $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Misconception extends Entity
{
	protected ?int $courseId = null;
	protected ?string $code = null;
	protected ?string $title = null;
	protected ?string $description = null;
	protected ?int $objectiveId = null;
	protected ?int $revision = null;
	protected ?int $active = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('code', 'string');
		$this->addType('title', 'string');
		$this->addType('description', 'string');
		$this->addType('objectiveId', 'integer');
		$this->addType('revision', 'integer');
		$this->addType('active', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
