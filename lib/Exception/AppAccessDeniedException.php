<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

class AppAccessDeniedException extends DomainException
{
	public function __construct()
	{
		parent::__construct('app_access_denied', 'app_access_denied', 403);
	}
}
