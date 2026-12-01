<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method string getKey()
 * @method void setKey(string $v)
 * @method ?string getValue()
 * @method void setValue(?string $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Pref extends Entity
{
	protected ?string $userId = null;
	protected ?string $key = null;
	protected ?string $value = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('userId', 'string');
		$this->addType('key', 'string');
		$this->addType('value', 'string');
		$this->addType('updatedAt', 'datetime');
	}
}
