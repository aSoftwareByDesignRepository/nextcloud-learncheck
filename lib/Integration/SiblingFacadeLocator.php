<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Integration;

use OCP\Server;

/**
 * Testable seam around the server container for optional sibling facades.
 * The facade class is always passed as a string: LearnCheck must autoload
 * and run unchanged when the sibling app is absent.
 */
class SiblingFacadeLocator
{
	public function get(string $facadeClass): ?object
	{
		try {
			if (!class_exists($facadeClass)) {
				return null;
			}
			$facade = Server::get($facadeClass);
			return is_object($facade) ? $facade : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
