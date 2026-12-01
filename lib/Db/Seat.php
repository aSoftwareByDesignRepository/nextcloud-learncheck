<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $userId)
 * @method int getKind()
 * @method void setKind(int $kind)
 * @method string getGrantJson()
 * @method void setGrantJson(string $grantJson)
 * @method \DateTime getGrantedAt()
 * @method void setGrantedAt(\DateTime $grantedAt)
 * @method \DateTime|null getExpiresAt()
 * @method void setExpiresAt(?\DateTime $expiresAt)
 */
class Seat extends Entity
{
	protected $userId;
	protected $kind;
	protected $grantJson;
	protected $grantedAt;
	protected $expiresAt;
}
