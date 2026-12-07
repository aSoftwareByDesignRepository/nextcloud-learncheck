<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Append-only scheduler transition fact (§10.9g L1). Cardstate is the current
 * projection; this table preserves which engine produced every transition so
 * history remains interpretable after a learner switches engines.
 *
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method int getQuestionId()
 * @method void setQuestionId(int $v)
 * @method string getEngine()
 * @method void setEngine(string $v)
 * @method int getCorrect()
 * @method void setCorrect(int $v)
 * @method int getBox()
 * @method void setBox(int $v)
 * @method ?\DateTime getDueAt()
 * @method void setDueAt(?\DateTime $v)
 * @method int getLapses()
 * @method void setLapses(int $v)
 * @method ?float getStability()
 * @method void setStability(?float $v)
 * @method ?float getDifficulty()
 * @method void setDifficulty(?float $v)
 * @method int getReps()
 * @method void setReps(int $v)
 * @method \DateTime getOccurredAt()
 * @method void setOccurredAt(\DateTime $v)
 * @method \DateTime getCreatedAt()
 * @method void setCreatedAt(\DateTime $v)
 */
class Cardtransition extends Entity
{
	protected ?string $userId = null;
	protected ?int $questionId = null;
	protected ?string $engine = null;
	protected ?int $correct = null;
	protected ?int $box = null;
	protected ?\DateTime $dueAt = null;
	protected ?int $lapses = null;
	protected ?float $stability = null;
	protected ?float $difficulty = null;
	protected ?int $reps = null;
	protected ?\DateTime $occurredAt = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('userId', 'string');
		$this->addType('questionId', 'integer');
		$this->addType('engine', 'string');
		$this->addType('correct', 'integer');
		$this->addType('box', 'integer');
		$this->addType('dueAt', 'datetime');
		$this->addType('lapses', 'integer');
		$this->addType('stability', 'float');
		$this->addType('difficulty', 'float');
		$this->addType('reps', 'integer');
		$this->addType('occurredAt', 'datetime');
		$this->addType('createdAt', 'datetime');
	}
}
