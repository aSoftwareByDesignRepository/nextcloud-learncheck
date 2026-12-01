<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getPseudonym()
 * @method void setPseudonym(string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Leaderoptin extends Entity
{
	protected ?string $userId = null;
	protected ?int $courseId = null;
	protected ?string $pseudonym = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('userId', 'string');
		$this->addType('courseId', 'integer');
		$this->addType('pseudonym', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
