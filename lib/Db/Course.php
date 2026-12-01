<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getTitle()
 * @method void setTitle(string $v)
 * @method ?string getDescription()
 * @method void setDescription(?string $v)
 * @method string getOwnerUid()
 * @method void setOwnerUid(string $v)
 * @method string getVisibility()
 * @method void setVisibility(string $v)
 * @method ?int getMediaFileId()
 * @method void setMediaFileId(?int $v)
 * @method string getPathMode()
 * @method void setPathMode(string $v)
 * @method int getCertTrack()
 * @method void setCertTrack(int $v)
 * @method ?int getCertValidityMonths()
 * @method void setCertValidityMonths(?int $v)
 * @method int getPublished()
 * @method void setPublished(int $v)
 * @method int getAdaptivePractice()
 * @method void setAdaptivePractice(int $v)
 * @method int getInterleave()
 * @method void setInterleave(int $v)
 * @method int getGamificationOff()
 * @method void setGamificationOff(int $v)
 * @method int getLeaderboardOn()
 * @method void setLeaderboardOn(int $v)
 * @method ?string getTeamCircleId()
 * @method void setTeamCircleId(?string $v)
 * @method ?string getSourceRef()
 * @method void setSourceRef(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getUpdatedAt()
 * @method void setUpdatedAt(?\DateTime $v)
 */
class Course extends Entity
{
	protected ?string $title = null;
	protected ?string $description = null;
	protected ?string $ownerUid = null;
	protected ?string $visibility = null;
	protected ?int $mediaFileId = null;
	protected ?string $pathMode = null;
	protected ?int $certTrack = null;
	protected ?int $certValidityMonths = null;
	protected ?int $published = null;
	protected ?int $adaptivePractice = null;
	protected ?int $interleave = null;
	protected ?int $gamificationOff = null;
	protected ?int $leaderboardOn = null;
	protected ?string $teamCircleId = null;
	protected ?string $sourceRef = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $updatedAt = null;

	public function __construct()
	{
		$this->addType('title', 'string');
		$this->addType('description', 'string');
		$this->addType('ownerUid', 'string');
		$this->addType('visibility', 'string');
		$this->addType('mediaFileId', 'integer');
		$this->addType('pathMode', 'string');
		$this->addType('certTrack', 'integer');
		$this->addType('certValidityMonths', 'integer');
		$this->addType('published', 'integer');
		$this->addType('adaptivePractice', 'integer');
		$this->addType('interleave', 'integer');
		$this->addType('gamificationOff', 'integer');
		$this->addType('leaderboardOn', 'integer');
		$this->addType('teamCircleId', 'string');
		$this->addType('sourceRef', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('updatedAt', 'datetime');
	}
}
