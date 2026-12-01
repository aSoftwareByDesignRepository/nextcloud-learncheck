<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

class SessionCsrfException extends DomainException
{
	public function __construct()
	{
		parent::__construct('csrf_failed', 'csrf_failed', 403);
	}
}
