<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

class LicenseException extends DomainException
{
	public function __construct(string $errorCode = 'license_required')
	{
		parent::__construct($errorCode, $errorCode, 402);
	}
}
