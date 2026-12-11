<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

class RateLimitedException extends DomainException
{
	public function __construct(string $errorCode = 'rate_limited', string $message = '')
	{
		parent::__construct($errorCode, $message !== '' ? $message : $errorCode, 429);
	}
}
