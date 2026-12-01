<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method ?int getCourseId()
 * @method void setCourseId(?int $v)
 * @method string getKind()
 * @method void setKind(string $v)
 * @method ?string getPayload()
 * @method void setPayload(?string $v)
 * @method int getPoints()
 * @method void setPoints(int $v)
 * @method string getDay()
 * @method void setDay(string $v)
 * @method ?string getClientUuid()
 * @method void setClientUuid(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Ledger extends Entity
{
	protected ?string $userId = null;
	protected ?int $courseId = null;
	protected ?string $kind = null;
	protected ?string $payload = null;
	protected ?int $points = null;
	protected ?string $day = null;
	protected ?string $clientUuid = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('userId', 'string');
		$this->addType('courseId', 'integer');
		$this->addType('kind', 'string');
		$this->addType('payload', 'string');
		$this->addType('points', 'integer');
		$this->addType('day', 'string');
		$this->addType('clientUuid', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
