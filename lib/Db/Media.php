<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method int getFileId()
 * @method void setFileId(int $v)
 * @method string getOwnerUid()
 * @method void setOwnerUid(string $v)
 * @method string getAltText()
 * @method void setAltText(string $v)
 * @method ?string getTranscript()
 * @method void setTranscript(?string $v)
 * @method string getMime()
 * @method void setMime(string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Media extends Entity
{
	protected ?int $fileId = null;
	protected ?string $ownerUid = null;
	protected ?string $altText = null;
	protected ?string $transcript = null;
	protected ?string $mime = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('fileId', 'integer');
		$this->addType('ownerUid', 'string');
		$this->addType('altText', 'string');
		$this->addType('transcript', 'string');
		$this->addType('mime', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
