<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getScope()
 * @method void setScope(string $v)
 * @method string getOwnerUid()
 * @method void setOwnerUid(string $v)
 * @method string getDay()
 * @method void setDay(string $v)
 * @method int getUsedCount()
 * @method void setUsedCount(int $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class AiUsage extends Entity
{
	protected ?string $scope = null;
	protected ?string $ownerUid = null;
	protected ?string $day = null;
	protected ?int $usedCount = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('scope', 'string');
		$this->addType('ownerUid', 'string');
		$this->addType('day', 'string');
		$this->addType('usedCount', 'integer');
		$this->addType('updatedAt', 'datetime');
	}
}
