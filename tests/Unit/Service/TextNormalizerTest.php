<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Service\TextNormalizer;
use Test\TestCase;

final class TextNormalizerTest extends TestCase
{
	public function testCaseFolding(): void
	{
		$this->assertSame('photosynthesis', TextNormalizer::normalize('Photosynthesis'));
	}

	public function testWhitespaceCollapse(): void
	{
		$this->assertSame('a b', TextNormalizer::normalize("  a \t\n  b  "));
	}

	public function testDiacriticsStrip(): void
	{
		$this->assertSame('ecole', TextNormalizer::normalize('École'));
		$this->assertSame('ubung', TextNormalizer::normalize('Übung'));
	}

	public function testZeroWidthStripped(): void
	{
		$this->assertSame('ab', TextNormalizer::normalize("a\u{200B}b"));
		$this->assertSame('x', TextNormalizer::normalize("\u{FEFF}x"));
	}

	public function testCyrillicHomoglyphFolds(): void
	{
		// Cyrillic а (U+0430) must fold to latin a — answer-spoof guard.
		$this->assertSame('a', TextNormalizer::normalize("\u{0430}"));
		$this->assertSame('ace', TextNormalizer::normalize("\u{0430}\u{0441}\u{0435}"));
	}

	public function testRulesCanBeDisabled(): void
	{
		$this->assertSame('AbC', TextNormalizer::normalize('  AbC ', ['case' => false]));
		$this->assertSame('é', TextNormalizer::normalize('É', ['diacritics' => false])); // case fold still applies
	}

	public function testSimilarityBounds(): void
	{
		$this->assertSame(1.0, TextNormalizer::similarity('abc', 'abc'));
		$this->assertSame(0.0, TextNormalizer::similarity('', 'abc'));
		$mid = TextNormalizer::similarity('photosynthesis', 'photosyntesis');
		$this->assertGreaterThan(0.8, $mid);
		$this->assertLessThan(1.0, $mid);
	}

	public function testSimilarityExactValues(): void
	{
		// Exact floats pin every levenshtein op (cost, min, +1).
		$this->assertSame(0.75, TextNormalizer::similarity('abcd', 'abce')); // 1 subst / 4
		$this->assertSame(0.0, TextNormalizer::similarity('ab', 'ba'));      // 2 subst / 2
		$this->assertEqualsWithDelta(2 / 3, TextNormalizer::similarity('abc', 'adc'), 1e-9);
		$this->assertEqualsWithDelta(1 / 3, TextNormalizer::similarity('a', 'abc'), 1e-9); // 2 insert / 3
		$this->assertSame(0.75, TextNormalizer::similarity('abc', 'abcd'));  // 1 insert / 4
	}

	public function testSimilarityBothEmpty(): void
	{
		$this->assertSame(1.0, TextNormalizer::similarity('', ''));
	}

	public function testSimilarityIsLengthAsymmetricSafe(): void
	{
		// distance uses max(len) denominator — symmetric result.
		$this->assertSame(
			TextNormalizer::similarity('abc', 'a'),
			TextNormalizer::similarity('a', 'abc')
		);
	}

	public function testWhitespaceRuleOff(): void
	{
		$this->assertSame('a  b ', TextNormalizer::normalize('a  b ', ['whitespace' => false]));
	}

	public function testHomoglyphRuleOff(): void
	{
		// Cyrillic а must NOT fold when rule disabled.
		$this->assertSame("\u{0430}", TextNormalizer::normalize("\u{0430}", ['homoglyphs' => false, 'case' => false]));
	}

	public function testAllRulesOffOnlyZeroWidthStrip(): void
	{
		$in = " Ab\u{200B}C ";
		// Zero-width strip is unconditional; with whitespace off no trim.
		$this->assertSame(' AbC ', TextNormalizer::normalize(
			$in, ['case' => false, 'diacritics' => false, 'whitespace' => false, 'homoglyphs' => false]));
	}

	public function testEveryZeroWidthCharStripped(): void
	{
		foreach (["\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}", "\u{00AD}", "\u{2060}", "\u{180E}"] as $zw) {
			$this->assertSame('ab', TextNormalizer::normalize("a{$zw}b"), bin2hex($zw));
		}
	}

	public function testMultibyteLevenshteinNotByteDistance(): void
	{
		// é vs e is one codepoint edit, not a byte-sequence distance.
		$d = TextNormalizer::similarity('école', 'ecole');
		$this->assertGreaterThanOrEqual(0.8, $d);
		$this->assertLessThan(1.0, $d);
	}

	// ── mutant killers: similarity arithmetic + multibyte ────────

	public function testSimilarityOneEditOverThree(): void
	{
		// 1.0 - 1/3 = 2/3 — pins the arithmetic, kills FloatNegation/OneZeroFloat
		$this->assertEqualsWithDelta(0.6667, TextNormalizer::similarity('abc', 'axc'), 0.001);
	}

	public function testSimilarityTotalDifferenceIsZero(): void
	{
		$this->assertSame(0.0, TextNormalizer::similarity('ab', 'xy'));
	}

	public function testSimilarityTwoEdits(): void
	{
		// 'ab'→'cd' distance 2 over max 2 → 0.0
		$this->assertSame(0.0, TextNormalizer::similarity('ab', 'cd'));
	}

	public function testSimilarityMultibyteCountsCodepoints(): void
	{
		// 'äbc' vs 'abc': mb_strlen both 3, distance 1 → 2/3.
		// A byte-wise strlen (4 for 'äbc') would give 0.75.
		$this->assertEqualsWithDelta(0.6667, TextNormalizer::similarity('äbc', 'abc'), 0.001);
	}

	public function testDiacriticsUppercaseAndCombined(): void
	{
		// uppercase accents fold too (mb_strtoupper path / transliterator both)
		$this->assertSame('aeiou', TextNormalizer::normalize('ÀÉÏÖÜ', ['lowercase', 'strip_diacritics', 'collapse_ws', 'homoglyph']));
	}

	public function testSimilarityPrefixExtensionNotIdentity(): void
	{
		// 'abc' vs 'abcd': distance 1, max 4 → 0.75 — kills loop-bound decrements
		$this->assertEqualsWithDelta(0.75, TextNormalizer::similarity('abc', 'abcd'), 0.001);
	}
}