<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getTargetType()
 * @method void setTargetType(string $v)
 * @method string getTargetId()
 * @method void setTargetId(string $v)
 * @method string getRole()
 * @method void setRole(string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Share extends Entity
{
	protected ?int $courseId = null;
	protected ?string $targetType = null;
	protected ?string $targetId = null;
	protected ?string $role = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('targetType', 'string');
		$this->addType('targetId', 'string');
		$this->addType('role', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
