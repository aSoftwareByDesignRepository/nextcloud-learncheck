<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getKind()
 * @method void setKind(string $v)
 * @method string getExtRef()
 * @method void setExtRef(string $v)
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method ?string getConfigJson()
 * @method void setConfigJson(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Extgate extends Entity
{
	protected ?string $kind = null;
	protected ?string $extRef = null;
	protected ?int $courseId = null;
	protected ?string $configJson = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('kind', 'string');
		$this->addType('extRef', 'string');
		$this->addType('courseId', 'integer');
		$this->addType('configJson', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
