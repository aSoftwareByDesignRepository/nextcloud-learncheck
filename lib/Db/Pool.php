<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method ?string getDescription()
 * @method void setDescription(?string $v)
 * @method int getPosition()
 * @method void setPosition(int $v)
 * @method int getRecallFirst()
 * @method void setRecallFirst(int $v)
 * @method string getFeedback()
 * @method void setFeedback(string $v)
 * @method ?int getSessionCap()
 * @method void setSessionCap(?int $v)
 * @method ?string getSourceRef()
 * @method void setSourceRef(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Pool extends Entity
{
	protected ?int $courseId = null;
	protected ?string $title = null;
	protected ?string $description = null;
	protected ?int $position = null;
	protected ?int $recallFirst = null;
	protected ?string $feedback = null;
	protected ?int $sessionCap = null;
	protected ?string $sourceRef = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('title', 'string');
		$this->addType('description', 'string');
		$this->addType('position', 'integer');
		$this->addType('recallFirst', 'integer');
		$this->addType('feedback', 'string');
		$this->addType('sessionCap', 'integer');
		$this->addType('sourceRef', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
