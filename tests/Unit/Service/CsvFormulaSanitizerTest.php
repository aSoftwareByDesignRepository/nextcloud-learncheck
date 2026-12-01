<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Service\CsvFormulaSanitizer;
use Test\TestCase;

final class CsvFormulaSanitizerTest extends TestCase
{
	public function testFormulaPrefixesQuoted(): void
	{
		foreach (['=SUM(A1:A2)', '+1+1', '-2-2', '@cmd', "\t=x", "\r=y"] as $v) {
			// Exact output — a mutant returning just "'" or the raw cell
			// (ConcatOperandRemoval) must fail, not merely satisfy a prefix.
			$this->assertSame("'{$v}", CsvFormulaSanitizer::sanitize($v), $v);
		}
	}

	public function testLeadingSpaceBlocksPrefix(): void
	{
		// Only the literal first char triggers — " =x" is not prefixed.
		$this->assertSame(' =x', CsvFormulaSanitizer::sanitize(' =x'));
	}

	public function testPlainTextUntouched(): void
	{
		$this->assertSame('learncheck', CsvFormulaSanitizer::sanitize('learncheck'));
		$this->assertSame('a=b', CsvFormulaSanitizer::sanitize('a=b'));
		$this->assertSame('', CsvFormulaSanitizer::sanitize(''));
	}

	public function testNonScalarsCoerced(): void
	{
		$this->assertSame('42', CsvFormulaSanitizer::sanitize(42));
		$this->assertSame('1.5', CsvFormulaSanitizer::sanitize(1.5));
	}
}
