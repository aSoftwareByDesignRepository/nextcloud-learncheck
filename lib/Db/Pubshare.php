<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getTokenHash()
 * @method void setTokenHash(string $v)
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method ?int getPoolId()
 * @method void setPoolId(?int $v)
 * @method string getCreatorUid()
 * @method void setCreatorUid(string $v)
 * @method ?string getLabel()
 * @method void setLabel(?string $v)
 * @method int getActive()
 * @method void setActive(int $v)
 * @method ?\DateTime getExpiresAt()
 * @method void setExpiresAt(?\DateTime $v)
 * @method int getStartsCount()
 * @method void setStartsCount(int $v)
 * @method int getSubmitsCount()
 * @method void setSubmitsCount(int $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Pubshare extends Entity
{
	protected ?string $tokenHash = null;
	protected ?int $courseId = null;
	protected ?int $poolId = null;
	protected ?string $creatorUid = null;
	protected ?string $label = null;
	protected ?int $active = null;
	protected ?\DateTime $expiresAt = null;
	protected ?int $startsCount = null;
	protected ?int $submitsCount = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('tokenHash', 'string');
		$this->addType('courseId', 'integer');
		$this->addType('poolId', 'integer');
		$this->addType('creatorUid', 'string');
		$this->addType('label', 'string');
		$this->addType('active', 'integer');
		$this->addType('expiresAt', 'datetime');
		$this->addType('startsCount', 'integer');
		$this->addType('submitsCount', 'integer');
		$this->addType('createdAt', 'datetime');
	}
}
