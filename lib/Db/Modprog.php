<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getModuleId()
 * @method void setModuleId(int $v)
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method int getDwellSeconds()
 * @method void setDwellSeconds(int $v)
 * @method ?\DateTime getCompletedAt()
 * @method void setCompletedAt(?\DateTime $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Modprog extends Entity
{
	protected ?int $moduleId = null;
	protected ?string $userId = null;
	protected ?string $status = null;
	protected ?int $dwellSeconds = null;
	protected ?\DateTime $completedAt = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('moduleId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('status', 'string');
		$this->addType('dwellSeconds', 'integer');
		$this->addType('completedAt', 'datetime');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
