<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getAssignmentId()
 * @method void setAssignmentId(int $v)
 * @method string getTargetType()
 * @method void setTargetType(string $v)
 * @method string getTargetId()
 * @method void setTargetId(string $v)
 */
class Assignee extends Entity
{
	protected ?int $assignmentId = null;
	protected ?string $targetType = null;
	protected ?string $targetId = null;

	public function __construct()
	{
		$this->addType('assignmentId', 'integer');
		$this->addType('targetType', 'string');
		$this->addType('targetId', 'string');
	}
}
