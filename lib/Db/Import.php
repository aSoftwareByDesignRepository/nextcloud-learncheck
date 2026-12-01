<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Db;

use OCP\AppFramework\Db\Entity;

/**
 * @method string getAdminUid()
 * @method void setAdminUid(string $v)
 * @method string getSource()
 * @method void setSource(string $v)
 * @method string getSourceHash()
 * @method void setSourceHash(string $v)
 * @method int getDryRun()
 * @method void setDryRun(int $v)
 * @method ?string getReportJson()
 * @method void setReportJson(?string $v)
 * @method ?\DateTime getCreatedAt()
 * @method void setCreatedAt(?\DateTime $v)
 */
class Import extends Entity
{
	protected ?string $adminUid = null;
	protected ?string $source = null;
	protected ?string $sourceHash = null;
	protected ?int $dryRun = null;
	protected ?string $reportJson = null;
	protected ?\DateTime $createdAt = null;

	public function __construct()
	{
		$this->addType('adminUid', 'string');
		$this->addType('source', 'string');
		$this->addType('sourceHash', 'string');
		$this->addType('dryRun', 'integer');
		$this->addType('reportJson', 'string');
		$this->addType('createdAt', 'datetime');
	}
}
