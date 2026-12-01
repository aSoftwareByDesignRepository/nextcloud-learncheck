<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getRequesterUid()
 * @method void setRequesterUid(string $v)
 * @method string getKind()
 * @method void setKind(string $v)
 * @method string getStatus()
 * @method void setStatus(string $v)
 * @method string getInputHash()
 * @method void setInputHash(string $v)
 * @method ?string getInputJson()
 * @method void setInputJson(?string $v)
 * @method ?string getResultJson()
 * @method void setResultJson(?string $v)
 * @method ?string getProviderTaskId()
 * @method void setProviderTaskId(?string $v)
 * @method ?string getError()
 * @method void setError(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 * @method ?\DateTime getCompletedAt()
 * @method void setCompletedAt(?\DateTime $v)
 */
class Aijob extends Entity
{
	protected ?string $requesterUid = null;
	protected ?string $kind = null;
	protected ?string $status = null;
	protected ?string $inputHash = null;
	protected ?string $inputJson = null;
	protected ?string $resultJson = null;
	protected ?string $providerTaskId = null;
	protected ?string $error = null;
	protected ?\DateTime $createdAt = null;
	protected ?\DateTime $completedAt = null;

	public function __construct()
	{
		$this->addType('requesterUid', 'string');
		$this->addType('kind', 'string');
		$this->addType('status', 'string');
		$this->addType('inputHash', 'string');
		$this->addType('inputJson', 'string');
		$this->addType('resultJson', 'string');
		$this->addType('providerTaskId', 'string');
		$this->addType('error', 'string');
		$this->addType('createdAt', 'datetime');
		$this->addType('completedAt', 'datetime');
	}
}
