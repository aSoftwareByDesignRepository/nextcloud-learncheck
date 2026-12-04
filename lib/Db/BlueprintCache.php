<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Cached course-level blueprint projection. Payload contains no user data and
 * is derived state; it may be regenerated from course configuration.
 *
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getPayloadJson()
 * @method void setPayloadJson(string $v)
 * @method \DateTime getGeneratedAt()
 * @method void setGeneratedAt(\DateTime $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class BlueprintCache extends Entity
{
	protected ?int $courseId = null;
	protected ?string $payloadJson = null;
	protected ?\DateTime $generatedAt = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('payloadJson', 'string');
		$this->addType('generatedAt', 'datetime');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
