<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

class RateLimitedException extends DomainException
{
	public function __construct(string $errorCode = 'rate_limited')
	{
		parent::__construct($errorCode, $errorCode, 429);
	}
}
