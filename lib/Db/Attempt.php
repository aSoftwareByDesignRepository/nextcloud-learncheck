<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getQuizKind()
 * @method void setQuizKind(string $v)
 * @method int getPoolId()
 * @method void setPoolId(int $v)
 * @method ?int getModuleId()
 * @method void setModuleId(?int $v)
 * @method ?int getAssignmentId()
 * @method void setAssignmentId(?int $v)
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method string getState()
 * @method void setState(string $v)
 * @method ?float getScore()
 * @method void setScore(?float $v)
 * @method ?int getPassed()
 * @method void setPassed(?int $v)
 * @method ?\DateTime getStartedAt()
 * @method void setStartedAt(?\DateTime $v)
 * @method ?\DateTime getSubmittedAt()
 * @method void setSubmittedAt(?\DateTime $v)
 * @method ?\DateTime getExpiresAt()
 * @method void setExpiresAt(?\DateTime $v)
 * @method string getSeed()
 * @method void setSeed(string $v)
 * @method ?string getQuestionIds()
 * @method void setQuestionIds(?string $v)
 * @method ?string getConfigJson()
 * @method void setConfigJson(?string $v)
 * @method ?string getRequestId()
 * @method void setRequestId(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Attempt extends Entity
{
	protected ?string $quizKind = null;
	protected ?int $poolId = null;
	protected ?int $moduleId = null;
	protected ?int $assignmentId = null;
	protected ?string $userId = null;
	protected ?string $state = null;
	protected ?float $score = null;
	protected ?int $passed = null;
	protected ?\DateTime $startedAt = null;
	protected ?\DateTime $submittedAt = null;
	protected ?\DateTime $expiresAt = null;
	protected ?string $seed = null;
	protected ?string $questionIds = null;
	protected ?string $configJson = null;
	protected ?string $requestId = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('quizKind', 'string');
		$this->addType('poolId', 'integer');
		$this->addType('moduleId', 'integer');
		$this->addType('assignmentId', 'integer');
		$this->addType('userId', 'string');
		$this->addType('state', 'string');
		$this->addType('score', 'float');
		$this->addType('passed', 'integer');
		$this->addType('startedAt', 'datetime');
		$this->addType('submittedAt', 'datetime');
		$this->addType('expiresAt', 'datetime');
		$this->addType('seed', 'string');
		$this->addType('questionIds', 'string');
		$this->addType('configJson', 'string');
		$this->addType('requestId', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
