<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Exception;

/**
 * Domain failure carrying a stable wire code + HTTP status. The API envelope
 * maps errorCode → `error_code` verbatim; controllers never translate.
 */
class DomainException extends \RuntimeException
{
	public function __construct(
		private readonly string $errorCode,
		string $message = '',
		private readonly int $httpStatus = 400,
		private readonly array $fields = [],
	) {
		parent::__construct($message !== '' ? $message : $errorCode, $httpStatus);
	}

	public function getErrorCode(): string
	{
		return $this->errorCode;
	}

	public function getHttpStatus(): int
	{
		return $this->httpStatus;
	}

	/** @return array<string,string> field → message map for inline errors */
	public function getFields(): array
	{
		return $this->fields;
	}
}
