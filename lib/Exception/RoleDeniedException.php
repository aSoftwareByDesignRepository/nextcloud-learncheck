<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

class RoleDeniedException extends DomainException
{
	public function __construct(string $errorCode = 'role_denied', string $message = '')
	{
		parent::__construct($errorCode, $message !== '' ? $message : $errorCode, 403);
	}
}
