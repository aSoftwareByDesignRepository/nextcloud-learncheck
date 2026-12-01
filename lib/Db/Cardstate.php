<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method int getQuestionId()
 * @method void setQuestionId(int $v)
 * @method int getBox()
 * @method void setBox(int $v)
 * @method ?\DateTime getDueAt()
 * @method void setDueAt(?\DateTime $v)
 * @method int getLapses()
 * @method void setLapses(int $v)
 * @method ?\DateTime getLastEventAt()
 * @method void setLastEventAt(?\DateTime $v)
 * @method string getEngine()
 * @method void setEngine(string $v)
 * @method ?float getStability()
 * @method void setStability(?float $v)
 * @method ?float getDifficulty()
 * @method void setDifficulty(?float $v)
 * @method int getReps()
 * @method void setReps(int $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Cardstate extends Entity
{
	protected ?string $userId = null;
	protected ?int $questionId = null;
	protected ?int $box = null;
	protected ?\DateTime $dueAt = null;
	protected ?int $lapses = null;
	protected ?\DateTime $lastEventAt = null;
	protected ?string $engine = null;
	protected ?float $stability = null;
	protected ?float $difficulty = null;
	protected ?int $reps = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('userId', 'string');
		$this->addType('questionId', 'integer');
		$this->addType('box', 'integer');
		$this->addType('dueAt', 'datetime');
		$this->addType('lapses', 'integer');
		$this->addType('lastEventAt', 'datetime');
		$this->addType('engine', 'string');
		$this->addType('stability', 'float');
		$this->addType('difficulty', 'float');
		$this->addType('reps', 'integer');
		$this->addType('updatedAt', 'datetime');
	}
}
