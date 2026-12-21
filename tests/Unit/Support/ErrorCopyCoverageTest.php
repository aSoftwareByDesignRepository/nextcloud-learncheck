<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use Test\TestCase;

/**
 * §9.2 contract guard for the attempt-lifecycle error codes introduced by the
 * Test-V2 slice: each code the server can emit on these surfaces must have a
 * localized client sentence + recovery in js/common/error-copy.js. A renamed
 * server code or a deleted copy entry fails here instead of leaking raw
 * English server text into the German UI.
 */
final class ErrorCopyCoverageTest extends TestCase
{
	/** Codes whose user-facing copy this slice owns. */
	private const REQUIRED = ['restart_limit', 'restart_not_allowed', 'attempt_closed', 'preview_readonly'];

	public function testEveryAttemptLifecycleCodeHasCopy(): void
	{
		$app = \dirname(__DIR__, 3);
		$emitted = [];
		foreach ([
			$app . '/lib/Service/AttemptService.php',
			$app . '/lib/Controller/LearnApiController.php',
			$app . '/lib/Controller/CourseApiController.php',
		] as $file) {
			$src = file_get_contents($file);
			$this->assertNotFalse($src, $file);
			// Matches both `new DomainException(` and the FQCN form
			// `new \OCA\LearnCheck\Exception\DomainException(`.
			preg_match_all("/DomainException\\('([a-z_]+)'/", $src, $m);
			$emitted += array_flip($m[1]);
		}

		$js = file_get_contents($app . '/js/common/error-copy.js');
		$this->assertNotFalse($js);
		preg_match_all("/^\\t\\t([a-z_]+): \\[/m", $js, $m);
		$copy = array_flip($m[1]);

		foreach (self::REQUIRED as $code) {
			$this->assertArrayHasKey($code, $emitted, $code . ' is no longer emitted server-side - update this test and the copy');
			$this->assertArrayHasKey($code, $copy, $code . ' is emitted without localized client copy');
		}
	}
}
