<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

class CompanionUnauthorizedException extends DomainException
{
	public function __construct(string $message = 'companion_unauthorized')
	{
		parent::__construct('companion_unauthorized', $message, 401);
	}
}
