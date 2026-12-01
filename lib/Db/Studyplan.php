<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method string getTargetDate()
 * @method void setTargetDate(string $v)
 * @method int getDailyTarget()
 * @method void setDailyTarget(int $v)
 * @method int getActive()
 * @method void setActive(int $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Studyplan extends Entity
{
	protected ?int $courseId = null;
	protected ?string $userId = null;
	protected ?string $targetDate = null;
	protected ?int $dailyTarget = null;
	protected ?int $active = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('targetDate', 'string');
		$this->addType('dailyTarget', 'integer');
		$this->addType('active', 'integer');
		$this->addType('createdAt', 'datetime');
	}
}
