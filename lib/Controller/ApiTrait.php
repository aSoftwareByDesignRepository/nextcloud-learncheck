<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Exception\ValidationException;

/**
 * Request-boundary scalar coercion for controllers outside the ApiController
 * inheritance tree (the synced transfer controller). Arrays/objects must
 * never implode to "Array" or cast to forged scalars.
 */
trait ApiTrait
{
	protected function strParam(string $name, string $default = ''): string
	{
		$raw = $this->request->getParam($name, null);
		if ($raw === null) {
			return $default;
		}
		if (!is_string($raw)) {
			throw new ValidationException([$name => 'string expected']);
		}
		return $raw;
	}
}
