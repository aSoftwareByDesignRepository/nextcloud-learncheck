<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

/**
 * Input validation failure. `fields` maps request field name → human message
 * and renders inline via .lrc-field-error (ui-api-client-contract).
 */
class ValidationException extends DomainException
{
	public function __construct(array $fields, string $errorCode = 'validation_failed')
	{
		parent::__construct($errorCode, 'validation_failed', 422, $fields);
	}
}
