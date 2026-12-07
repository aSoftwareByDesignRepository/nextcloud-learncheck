<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method string getKind()
 * @method void setKind(string $v)
 * @method ?int getRefPoolId()
 * @method void setRefPoolId(?int $v)
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method int getPosition()
 * @method void setPosition(int $v)
 * @method ?string getPayloadJson()
 * @method void setPayloadJson(?string $v)
 * @method ?int getMinDwellSeconds()
 * @method void setMinDwellSeconds(?int $v)
 * @method int getRequired()
 * @method void setRequired(int $v)
 * @method int getPretest()
 * @method void setPretest(int $v)
 * @method ?string getSourceRef()
 * @method void setSourceRef(?string $v)
 * @method ?string getLastEditedMode()
 * @method void setLastEditedMode(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Module extends Entity
{
	protected ?int $courseId = null;
	protected ?string $kind = null;
	protected ?int $refPoolId = null;
	protected ?string $title = null;
	protected ?int $position = null;
	protected ?string $payloadJson = null;
	protected ?int $minDwellSeconds = null;
	protected ?int $required = null;
	protected ?int $pretest = null;
	protected ?string $sourceRef = null;
	protected ?string $lastEditedMode = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('courseId', 'integer');
		$this->addType('kind', 'string');
		$this->addType('refPoolId', 'integer');
		$this->addType('title', 'string');
		$this->addType('position', 'integer');
		$this->addType('payloadJson', 'string');
		$this->addType('minDwellSeconds', 'integer');
		$this->addType('required', 'integer');
		$this->addType('pretest', 'integer');
		$this->addType('sourceRef', 'string');
		$this->addType('lastEditedMode', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
