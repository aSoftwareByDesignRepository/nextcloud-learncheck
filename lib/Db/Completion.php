<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getUserId()
 * @method void setUserId(string $v)
 * @method ?int getAssignmentId()
 * @method void setAssignmentId(?int $v)
 * @method int getCourseId()
 * @method void setCourseId(int $v)
 * @method ?float getScore()
 * @method void setScore(?float $v)
 * @method string getContentHash()
 * @method void setContentHash(string $v)
 * @method ?string getCourseTitle()
 * @method void setCourseTitle(?string $v)
 * @method ?string getHolderName()
 * @method void setHolderName(?string $v)
 * @method ?string getCertSignature()
 * @method void setCertSignature(?string $v)
 * @method ?string getCertPublicKey()
 * @method void setCertPublicKey(?string $v)
 * @method string getCertId()
 * @method void setCertId(string $v)
 * @method string getVerifyTokenHash()
 * @method void setVerifyTokenHash(string $v)
 * @method ?\DateTime getAcknowledgedAt()
 * @method void setAcknowledgedAt(?\DateTime $v)
 * @method ?string getAckTextVersion()
 * @method void setAckTextVersion(?string $v)
 * @method ?\DateTime getValidUntil()
 * @method void setValidUntil(?\DateTime $v)
 * @method int getLateCompletion()
 * @method void setLateCompletion(int $v)
 * @method ?string getPrevHash()
 * @method void setPrevHash(?string $v)
 * @method ?string getEntryHash()
 * @method void setEntryHash(?string $v)
 * @method ?\DateTime getIssuedAt()
 * @method void setIssuedAt(?\DateTime $v)
 */
class Completion extends Entity
{
	protected ?string $userId = null;
	protected ?int $assignmentId = null;
	protected ?int $courseId = null;
	protected ?float $score = null;
	protected ?string $contentHash = null;
	protected ?string $courseTitle = null;
	protected ?string $holderName = null;
	protected ?string $certSignature = null;
	protected ?string $certPublicKey = null;
	protected ?string $certId = null;
	protected ?string $verifyTokenHash = null;
	protected ?\DateTime $acknowledgedAt = null;
	protected ?string $ackTextVersion = null;
	protected ?\DateTime $validUntil = null;
	protected ?int $lateCompletion = null;
	protected ?string $prevHash = null;
	protected ?string $entryHash = null;
	protected ?\DateTime $issuedAt = null;

	public function __construct()
	{
		$this->addType('userId', 'string');
		$this->addType('assignmentId', 'integer');
		$this->addType('courseId', 'integer');
		$this->addType('score', 'float');
		$this->addType('contentHash', 'string');
		$this->addType('courseTitle', 'string');
		$this->addType('holderName', 'string');	
		$this->addType('certSignature', 'string');
		$this->addType('certPublicKey', 'string');
		$this->addType('certId', 'string');
		$this->addType('verifyTokenHash', 'string');
		$this->addType('acknowledgedAt', 'datetime');
		$this->addType('ackTextVersion', 'string');
		$this->addType('validUntil', 'datetime');
		$this->addType('lateCompletion', 'integer');
		$this->addType('prevHash', 'string');
		$this->addType('entryHash', 'string');
		$this->addType('issuedAt', 'datetime');
	}
}
