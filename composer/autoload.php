<?php

declare(strict_types=1);

// Nextcloud only registers <app>/composer/autoload.php. Re-register the
// Composer loader APPENDED so dev-only nextcloud/ocp stubs can never shadow
// the server's real OCP classes.
$loader = require __DIR__ . '/../vendor/autoload.php';
if ($loader instanceof \Composer\Autoload\ClassLoader) {
	$loader->unregister();
	$loader->register(false);
}
