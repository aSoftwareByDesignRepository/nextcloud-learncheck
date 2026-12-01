<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getDay()
 * @method void setDay(string $v)
 * @method string getQuestionIds()
 * @method void setQuestionIds(string $v)
 * @method string getSeed()
 * @method void setSeed(string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Daily extends Entity
{
	protected ?int $courseId = null;
	protected ?string $day = null;
	protected ?string $questionIds = null;
	protected ?string $seed = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('day', 'string');
		$this->addType('questionIds', 'string');
		$this->addType('seed', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
