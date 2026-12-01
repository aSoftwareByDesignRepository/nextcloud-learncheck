<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

/**
 * Uniform 404 — the only answer for missing OR invisible resources
 * (no existence oracle, api-security-patterns §1).
 */
class NotFoundException extends DomainException
{
	public function __construct(string $message = 'not_found')
	{
		parent::__construct('not_found', $message, 404);
	}
}
