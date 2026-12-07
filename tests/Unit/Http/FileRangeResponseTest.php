<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Http;

use OCA\LearnCheck\Http\FileRangeResponse;
use Test\TestCase;

final class FileRangeResponseTest extends TestCase
{
	public function testOpenEndedRangeIsClampedToFileEnd(): void
	{
		self::assertSame(['start' => 10, 'end' => 99], FileRangeResponse::parseRange('bytes=10-', 100));
	}

	public function testSuffixRangeUsesTailBytes(): void
	{
		self::assertSame(['start' => 90, 'end' => 99], FileRangeResponse::parseRange('bytes=-10', 100));
	}

	public function testMultiRangeIsRejected(): void
	{
		self::assertFalse(FileRangeResponse::parseRange('bytes=0-1,4-5', 100));
	}

	public function testRangeBeyondEndIsUnsatisfiable(): void
	{
		self::assertFalse(FileRangeResponse::parseRange('bytes=100-101', 100));
	}

	public function testEmptyHeaderMeansFullBody(): void
	{
		self::assertNull(FileRangeResponse::parseRange('', 100));
	}
}
