<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getPoolId()
 * @method void setPoolId(int $v)
 * @method string getType()
 * @method void setType(string $v)
 * @method string getStem()
 * @method void setStem(string $v)
 * @method ?int getMediaFileId()
 * @method void setMediaFileId(?int $v)
 * @method string getPayload()
 * @method void setPayload(string $v)
 * @method ?string getExplanation()
 * @method void setExplanation(?string $v)
 * @method ?string getMnemonic()
 * @method void setMnemonic(?string $v)
 * @method ?string getTags()
 * @method void setTags(?string $v)
 * @method int getPosition()
 * @method void setPosition(int $v)
 * @method int getActive()
 * @method void setActive(int $v)
 * @method int getAiSourced()
 * @method void setAiSourced(int $v)
 * @method ?string getSourceRef()
 * @method void setSourceRef(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Question extends Entity
{
	protected ?int $poolId = null;
	protected ?string $type = null;
	protected ?string $stem = null;
	protected ?int $mediaFileId = null;
	protected ?string $payload = null;
	protected ?string $explanation = null;
	protected ?string $mnemonic = null;
	protected ?string $tags = null;
	protected ?int $position = null;
	protected ?int $active = null;
	protected ?int $aiSourced = null;
	protected ?string $sourceRef = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('poolId', 'integer');
		$this->addType('type', 'string');
		$this->addType('stem', 'string');
		$this->addType('mediaFileId', 'integer');
		$this->addType('payload', 'string');
		$this->addType('explanation', 'string');
		$this->addType('mnemonic', 'string');
		$this->addType('tags', 'string');
		$this->addType('position', 'integer');
		$this->addType('active', 'integer');
		$this->addType('aiSourced', 'integer');
		$this->addType('sourceRef', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
