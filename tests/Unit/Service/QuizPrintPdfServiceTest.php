<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Service\QuizPrintPdfService;
use Test\TestCase;

final class QuizPrintPdfServiceTest extends TestCase
{
	private function questionSet(): array
	{
		return [
			[
				'number' => 1,
				'stem' => 'What is the capital of France?',
				'type' => 'single',
				'payload' => ['options' => [
					['id' => 'a', 'text' => 'London'],
					['id' => 'b', 'text' => 'Paris', 'correct' => true],
					['id' => 'c', 'text' => 'Berlin'],
				]],
				'explanation' => 'Paris is the capital.',
			],
			[
				'number' => 2,
				'stem' => 'Select all prime numbers.',
				'type' => 'multi',
				'payload' => ['options' => [
					['id' => 'a', 'text' => '2', 'correct' => true],
					['id' => 'b', 'text' => '4'],
					['id' => 'c', 'text' => '7', 'correct' => true],
				]],
				'explanation' => null,
			],
			[
				'number' => 3,
				'stem' => 'The earth is flat.',
				'type' => 'truefalse',
				'payload' => ['correct' => false],
				'explanation' => null,
			],
			[
				'number' => 4,
				'stem' => 'Name a primary color.',
				'type' => 'freetext',
				'payload' => ['accepted' => ['red', 'blue']],
				'explanation' => null,
			],
			[
				'number' => 5,
				'stem' => 'What is 2+2?',
				'type' => 'numeric',
				'payload' => ['value' => 4, 'tolerance' => ['mode' => 'abs', 'amount' => 0.5]],
				'explanation' => null,
			],
			[
				'number' => 6,
				'stem' => 'Order the steps.',
				'type' => 'ordering',
				'payload' => ['items' => ['wake', 'eat', 'sleep']],
				'explanation' => null,
			],
		];
	}

	public function testBuildProducesValidMultiPartPdf(): void
	{
		$pdf = (new QuizPrintPdfService())->build('Safety Quiz', $this->questionSet());
		$this->assertStringStartsWith("%PDF-1.4\n", $pdf);
		$this->assertStringEndsWith("%%EOF\n", $pdf);
		$this->assertStringContainsString('Safety Quiz', $pdf);
		$this->assertStringContainsString('ANSWER KEY', $pdf);
		// At least two pages: question sheet(s) + answer key page.
		$this->assertGreaterThanOrEqual(2, substr_count($pdf, '/Type /Page '));
	}

	public function testAnswerKeyMapsCorrectOptionIdsToPrintedLetters(): void
	{
		$pdf = (new QuizPrintPdfService())->build('Quiz', $this->questionSet());
		$this->assertStringContainsString('1. B', $pdf);        // single → letter of Paris
		$this->assertStringContainsString('2. A, C', $pdf);     // multi → both letters
		$this->assertStringContainsString('3. False', $pdf);    // truefalse
		$this->assertStringContainsString('red  /  blue', $pdf); // freetext accepted
		$this->assertStringContainsString('5. 4 +/- 0.5', $pdf);  // numeric with tolerance
		$this->assertStringContainsString('1. wake', $pdf);     // ordering numbered sequence
	}

	public function testQuestionSheetNeverLeaksCorrectFlags(): void
	{
		$pdf = (new QuizPrintPdfService())->build('Quiz', $this->questionSet());
		// The JSON payload correct flags must not appear as literals anywhere.
		$this->assertStringNotContainsString('"correct"', $pdf);
		$this->assertStringNotContainsString('correct":true', $pdf);
	}

	public function testOrderingPrintIsAlphabeticalNotCanonical(): void
	{
		// Canonical order sleep/wake/eat — printed order must be alphabetical
		// (eat/sleep/wake) so the sheet cannot leak the correct sequence.
		$q = [[
			'number' => 1,
			'stem' => 'Order.',
			'type' => 'ordering',
			'payload' => ['items' => ['zebra', 'apple', 'mango']],
			'explanation' => null,
		]];
		$pdf = (new QuizPrintPdfService())->build('Quiz', $q);
		$apple = strpos($pdf, 'apple');
		$mango = strpos($pdf, 'mango');
		$zebra = strpos($pdf, 'zebra');
		$this->assertNotFalse($apple);
		$this->assertLessThan($mango, $apple);
		$this->assertLessThan($zebra, $mango);
	}

	public function testInjectionCharsCannotBreakPdfStringSyntax(): void
	{
		$q = [[
			'number' => 1,
			'stem' => "Evil (paren) \\ backslash 💚\nnewline",
			'type' => 'truefalse',
			'payload' => ['correct' => true],
			'explanation' => 'x',
		]];
		$pdf = (new QuizPrintPdfService())->build('Q', $q);
		$this->assertStringStartsWith('%PDF-1.4', $pdf);
		$this->assertStringContainsString('Evil \\(paren\\) \\\\', $pdf);
	}

	public function testLongQuestionFlowsAcrossPagesWithoutLosingContent(): void
	{
		$qs = [];
		for ($i = 1; $i <= 60; $i++) {
			$qs[] = [
				'number' => $i,
				'stem' => str_repeat("Question {$i} with a fairly long stem. ", 4),
				'type' => 'single',
				'payload' => ['options' => [
					['id' => 'a', 'text' => 'One', 'correct' => true],
					['id' => 'b', 'text' => 'Two'],
				]],
				'explanation' => null,
			];
		}
		$pdf = (new QuizPrintPdfService())->build('Long Quiz', $qs);
		// Multiple question pages plus the key page.
		$this->assertGreaterThanOrEqual(3, substr_count($pdf, '/Type /Page '));
		$this->assertStringContainsString('60. A', $pdf); // last key entry survived pagination
		// xref must agree with object count: no truncated stream.
		$this->assertStringEndsWith("%%EOF\n", $pdf);
	}
}
