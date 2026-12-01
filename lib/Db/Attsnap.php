<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getAttemptId()
 * @method void setAttemptId(int $v)
 * @method int getQuestionId()
 * @method void setQuestionId(int $v)
 * @method int getPosition()
 * @method void setPosition(int $v)
 * @method string getSnapshotJson()
 * @method void setSnapshotJson(string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Attsnap extends Entity
{
	protected ?int $attemptId = null;
	protected ?int $questionId = null;
	protected ?int $position = null;
	protected ?string $snapshotJson = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('attemptId', 'integer');
		$this->addType('questionId', 'integer');
		$this->addType('position', 'integer');
		$this->addType('snapshotJson', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
