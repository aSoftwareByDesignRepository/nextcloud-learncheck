<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getPubshareId()
 * @method void setPubshareId(int $v)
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
 * @method string getSeed()
 * @method void setSeed(string $v)
 * @method ?string getQuestionIds()
 * @method void setQuestionIds(?string $v)
 * @method ?string getClientUuid()
 * @method void setClientUuid(?string $v)
 */
class Anonattempt extends Entity
{
	protected ?int $pubshareId = null;
	protected ?string $state = null;
	protected ?float $score = null;
	protected ?int $passed = null;
	protected ?\DateTime $startedAt = null;
	protected ?\DateTime $submittedAt = null;
	protected ?string $seed = null;
	protected ?string $questionIds = null;
	protected ?string $clientUuid = null;

	public function __construct()
	{
		$this->addType('pubshareId', 'integer');
		$this->addType('state', 'string');
		$this->addType('score', 'float');
		$this->addType('passed', 'integer');
		$this->addType('startedAt', 'datetime');
		$this->addType('submittedAt', 'datetime');
		$this->addType('seed', 'string');
		$this->addType('questionIds', 'string');
		$this->addType('clientUuid', 'string');
	}
}
