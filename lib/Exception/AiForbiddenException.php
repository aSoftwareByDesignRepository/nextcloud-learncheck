<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

/**
 * Refusal on the /ai/* surface — NN-11/BQ-6 gate failures (role, master,
 * feature, license: 403), provider/capacity failures (503/429) and the
 * summary privacy floor (422). One exception type keeps the contract
 * test simple: every AI refusal is an AiForbiddenException.
 */
class AiForbiddenException extends DomainException
{
	public function __construct(string $errorCode = 'ai_forbidden', int $httpStatus = 403)
	{
		parent::__construct($errorCode, $errorCode, $httpStatus);
	}
}
