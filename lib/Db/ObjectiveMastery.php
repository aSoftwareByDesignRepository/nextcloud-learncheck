<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * Current deterministic objective-mastery projection row (derived state).
 *
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method int getObjectiveId()
 * @method void setObjectiveId(int $v)
 * @method string getAlgorithmVersion()
 * @method void setAlgorithmVersion(string $v)
 * @method ?float getMasteryScore()
 * @method void setMasteryScore(?float $v)
 * @method int getEvidenceCount()
 * @method void setEvidenceCount(int $v)
 * @method float getWeightedCorrect()
 * @method void setWeightedCorrect(float $v)
 * @method float getWeightedTotal()
 * @method void setWeightedTotal(float $v)
 * @method float getUncertainty()
 * @method void setUncertainty(float $v)
 * @method string getState()
 * @method void setState(string $v)
 * @method ?\DateTime getLastEvidenceAt()
 * @method void setLastEvidenceAt(?\DateTime $v)
 * @method int getProjectionStale()
 * @method void setProjectionStale(int $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class ObjectiveMastery extends Entity
{
	protected ?string $userId = null;
	protected ?int $courseId = null;
	protected ?int $objectiveId = null;
	protected ?string $algorithmVersion = 'objmast_v1';
	protected ?float $masteryScore = null;
	protected ?int $evidenceCount = 0;
	protected ?float $weightedCorrect = 0.0;
	protected ?float $weightedTotal = 0.0;
	protected ?float $uncertainty = 1.0;
	protected ?string $state = 'not_started';
	protected ?\DateTime $lastEvidenceAt = null;
	protected ?int $projectionStale = 0;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('userId', 'string');
		$this->addType('courseId', 'integer');
		$this->addType('objectiveId', 'integer');
		$this->addType('algorithmVersion', 'string');
		$this->addType('masteryScore', 'float');
		$this->addType('evidenceCount', 'integer');
		$this->addType('weightedCorrect', 'float');
		$this->addType('weightedTotal', 'float');
		$this->addType('uncertainty', 'float');
		$this->addType('state', 'string');
		$this->addType('lastEvidenceAt', 'datetime');
		$this->addType('projectionStale', 'integer');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
