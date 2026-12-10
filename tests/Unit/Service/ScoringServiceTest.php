<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\ScoringService;
use Test\TestCase;

final class ScoringServiceTest extends TestCase
{
	private ScoringService $s;

	protected function setUp(): void
	{
		$this->s = new ScoringService();
	}

	// ── single ────────────────────────────────────────────────────

	public function testSingleCorrectOptionId(): void
	{
		$payload = ['options' => [
			['id' => 'a', 'correct' => true],
			['id' => 'b', 'correct' => false],
		]];
		$r = $this->s->score('single', $payload, ['option_id' => 'a']);
		$this->assertTrue($r['correct']);
		$this->assertFalse($r['needs_review']);
		$this->assertTrue($r['auto_scored']);
	}

	public function testSingleWrong(): void
	{
		$payload = ['options' => [['id' => 'a', 'correct' => true]]];
		$this->assertFalse($this->s->score('single', $payload, ['option_id' => 'b'])['correct']);
	}

	public function testSingleScalarAnswerShape(): void
	{
		$payload = ['options' => [['id' => 'a', 'correct' => true]]];
		$this->assertTrue($this->s->score('single', $payload, 'a')['correct']);
	}

	public function testSingleNoCorrectOptionScoresFalse(): void
	{
		// Degenerate payload: nothing flagged correct → nothing can be right.
		$payload = ['options' => [['id' => 'a'], ['id' => 'b']]];
		$this->assertFalse($this->s->score('single', $payload, 'a')['correct']);
	}

	public function testSingleListAnswerShape(): void
	{
		// $answer[0] fallback when no option_id key.
		$payload = ['options' => [['id' => 'a', 'correct' => true]]];
		$this->assertTrue($this->s->score('single', $payload, ['a'])['correct']);
		$this->assertFalse($this->s->score('single', $payload, ['b'])['correct']);
	}

	public function testSingleIntOptionIdMatchesStringAnswer(): void
	{
		// Kills CastString mutants: int id must compare as string.
		$payload = ['options' => [['id' => 7, 'correct' => true]]];
		$this->assertTrue($this->s->score('single', $payload, ['option_id' => '7'])['correct']);
		$this->assertFalse($this->s->score('single', $payload, ['option_id' => '07'])['correct']);
	}

	public function testSingleFirstCorrectOptionWins(): void
	{
		// Kills Break_ removal: with two flagged options the FIRST correct
		// is authoritative — a payload anomaly, but deterministic.
		$payload = ['options' => [
			['id' => 'a', 'correct' => true],
			['id' => 'b', 'correct' => true],
		]];
		$this->assertTrue($this->s->score('single', $payload, 'a')['correct']);
		$this->assertFalse($this->s->score('single', $payload, 'b')['correct']);
	}

	public function testSingleMissingAnswerIsWrong(): void
	{
		$payload = ['options' => [['id' => 'a', 'correct' => true]]];
		$this->assertFalse($this->s->score('single', $payload, [])['correct']);
		$this->assertFalse($this->s->score('single', $payload, null)['correct']);
	}

	// ── multi ─────────────────────────────────────────────────────

	public function testMultiExactSet(): void
	{
		$payload = ['options' => [
			['id' => 'a', 'correct' => true],
			['id' => 'b', 'correct' => false],
			['id' => 'c', 'correct' => true],
		]];
		// order-insensitive, mixed shapes
		$r = $this->s->score('multi', $payload, [['id' => 'c'], 'a']);
		$this->assertTrue($r['correct']);
	}

	public function testMultiPartialSelectionIsWrong(): void
	{
		$payload = ['options' => [
			['id' => 'a', 'correct' => true],
			['id' => 'c', 'correct' => true],
		]];
		$this->assertFalse($this->s->score('multi', $payload, ['a'])['correct']);
	}

	public function testMultiSupersetIsWrong(): void
	{
		$payload = ['options' => [['id' => 'a', 'correct' => true]]];
		$this->assertFalse($this->s->score('multi', $payload, ['a', 'b'])['correct']);
	}

	public function testMultiNoCorrectOptionsNeverTrue(): void
	{
		$this->assertFalse($this->s->score('multi', ['options' => [['id' => 'a']]], [])['correct']);
	}

	public function testMultiUnsortedCorrectSetStillMatches(): void
	{
		// Kills FunctionCallRemoval on sort($correctSet): options declared
		// out of id order must still match a sorted selection.
		$payload = ['options' => [
			['id' => 'c', 'correct' => true],
			['id' => 'a', 'correct' => true],
			['id' => 'b', 'correct' => false],
		]];
		$this->assertTrue($this->s->score('multi', $payload, ['a', 'c'])['correct']);
	}

	public function testMultiIntIdsAndOptionIdAlias(): void
	{
		// Kills cast/coalesce mutants on the selected[] normalization.
		$payload = ['options' => [
			['id' => 1, 'correct' => true],
			['id' => 2, 'correct' => true],
		]];
		$this->assertTrue($this->s->score('multi', $payload, [['option_id' => 2], 1])['correct']);
		$this->assertFalse($this->s->score('multi', $payload, [['option_id' => 'x'], 1])['correct']);
	}

	public function testMultiEmptySelectionIsWrong(): void
	{
		$payload = ['options' => [['id' => 'a', 'correct' => true]]];
		$this->assertFalse($this->s->score('multi', $payload, [])['correct']);
		$this->assertFalse($this->s->score('multi', $payload, null)['correct']);
	}

	// ── isPartial (first-run usability FM-02 badge truth) ──────────

	public function testIsPartialSubsetSelection(): void
	{
		$payload = ['options' => [
			['id' => 'a', 'correct' => true],
			['id' => 'b', 'correct' => false],
			['id' => 'c', 'correct' => true],
		]];
		$this->assertTrue($this->s->isPartial('multi', $payload, ['a']));
	}

	public function testIsPartialSupersetSelection(): void
	{
		$payload = ['options' => [
			['id' => 'a', 'correct' => true],
			['id' => 'b', 'correct' => false],
		]];
		$this->assertTrue($this->s->isPartial('multi', $payload, ['a', 'b']));
	}

	public function testIsPartialExactSetIsNotPartial(): void
	{
		$payload = ['options' => [
			['id' => 'a', 'correct' => true],
			['id' => 'b', 'correct' => false],
			['id' => 'c', 'correct' => true],
		]];
		$this->assertFalse($this->s->isPartial('multi', $payload, ['c', 'a']));
	}

	public function testIsPartialNoOverlapIsNotPartial(): void
	{
		$payload = ['options' => [
			['id' => 'a', 'correct' => true],
			['id' => 'b', 'correct' => false],
		]];
		$this->assertFalse($this->s->isPartial('multi', $payload, ['b']));
		$this->assertFalse($this->s->isPartial('multi', $payload, []));
		$this->assertFalse($this->s->isPartial('multi', $payload, null));
	}

	public function testIsPartialNeverForBinaryTypes(): void
	{
		$single = ['options' => [['id' => 'a', 'correct' => true], ['id' => 'b', 'correct' => false]]];
		$this->assertFalse($this->s->isPartial('single', $single, 'b'));
		$this->assertFalse($this->s->isPartial('truefalse', ['correct' => true], false));
		$this->assertFalse($this->s->isPartial('ordering', ['items' => ['x', 'y']], ['y', 'x']));
	}

	// ── truefalse ─────────────────────────────────────────────────

	public function testTrueFalse(): void
	{
		$this->assertTrue($this->s->score('truefalse', ['correct' => true], true)['correct']);
		$this->assertFalse($this->s->score('truefalse', ['correct' => true], false)['correct']);
		$this->assertTrue($this->s->score('truefalse', ['correct' => false], false)['correct']);
	}

	public function testTrueFalseStringCoercion(): void
	{
		$this->assertTrue($this->s->score('truefalse', ['correct' => true], 'yes')['correct']);
		$this->assertTrue($this->s->score('truefalse', ['correct' => true], 'TRUE')['correct']);
		$this->assertTrue($this->s->score('truefalse', ['correct' => false], 'no')['correct']);
		$this->assertFalse($this->s->score('truefalse', ['correct' => true], 'bogus')['correct']);
	}

	public function testTrueFalseNullIsWrong(): void
	{
		$this->assertFalse($this->s->score('truefalse', ['correct' => true], null)['correct']);
	}

	public function testTrueFalseNonBoolIsWrong(): void
	{
		// is_bool gate: int/other non-bool answers can never score.
		$this->assertFalse($this->s->score('truefalse', ['correct' => true], 1)['correct']);
		$this->assertFalse($this->s->score('truefalse', ['correct' => true], 2)['correct']);
		$this->assertFalse($this->s->score('truefalse', ['correct' => false], ['value' => null])['correct']);
	}

	public function testTrueFalseArrayShapeAndTruthyStrings(): void
	{
		$this->assertTrue($this->s->score('truefalse', ['correct' => true], ['value' => '1'])['correct']);
		$this->assertTrue($this->s->score('truefalse', ['correct' => false], ['value' => 'false'])['correct']);
		$this->assertFalse($this->s->score('truefalse', ['correct' => true], ['other' => true])['correct']);
	}

	// ── freetext ──────────────────────────────────────────────────

	public function testFreeTextExactAfterNormalize(): void
	{
		$payload = ['accepted' => ['Photosynthesis']];
		$r = $this->s->score('freetext', $payload, ['text' => '  photosynthesis  ']);
		$this->assertTrue($r['correct']);
		$this->assertSame('exact', $r['matched_rule']);
	}

	public function testFreeTextSimilarityThreshold(): void
	{
		$payload = ['accepted' => ['photosynthesis'], 'similarity' => 0.8];
		$r = $this->s->score('freetext', $payload, 'photosyntesis');
		$this->assertTrue($r['correct']);
		$this->assertSame('similarity', $r['matched_rule']);
	}

	public function testFreeTextUnmatchedGoesToReviewNotAutoFail(): void
	{
		$payload = ['accepted' => ['photosynthesis']];
		$r = $this->s->score('freetext', $payload, 'mitochondria');
		$this->assertNull($r['correct']);
		$this->assertTrue($r['needs_review']);
		$this->assertFalse($r['auto_scored']);
	}

	public function testFreeTextEmptyIsPlainWrong(): void
	{
		$r = $this->s->score('freetext', ['accepted' => ['x']], '   ');
		$this->assertFalse($r['correct']);
		$this->assertFalse($r['needs_review']);
	}

	public function testFreeTextSecondAcceptedMatches(): void
	{
		// Kills early-exit mutants on the accepted loop.
		$payload = ['accepted' => ['alpha', 'beta']];
		$this->assertTrue($this->s->score('freetext', $payload, 'beta')['correct']);
		$this->assertSame('exact', $this->s->score('freetext', $payload, ' beta ')['matched_rule']);
	}

	public function testFreeTextMatchRulesRespected(): void
	{
		// case=false → exact case must match.
		$payload = ['accepted' => ['Answer'], 'match' => ['case' => false]];
		$this->assertTrue($this->s->score('freetext', $payload, 'Answer')['correct']);
		$r = $this->s->score('freetext', $payload, 'answer');
		$this->assertNull($r['correct']);
		$this->assertTrue($r['needs_review']);
	}

	public function testFreeTextSimilarityBoundary(): void
	{
		// 'abcd' vs 'abce' → similarity 0.75 exactly. Kills >= → > mutant.
		$payload = ['accepted' => ['abcd'], 'similarity' => 0.75];
		$this->assertTrue($this->s->score('freetext', $payload, 'abce')['correct']);
		$this->assertSame('similarity', $this->s->score('freetext', $payload, 'abce')['matched_rule']);
		// Just below the threshold → review queue.
		$payload['similarity'] = 0.76;
		$this->assertNull($this->s->score('freetext', $payload, 'abce')['correct']);
	}

	public function testFreeTextNoAcceptedGoesToReview(): void
	{
		$r = $this->s->score('freetext', [], 'anything');
		$this->assertNull($r['correct']);
		$this->assertTrue($r['needs_review']);
		$this->assertFalse($r['auto_scored']);
		$this->assertNull($r['matched_rule']);
	}

	// ── numeric ───────────────────────────────────────────────────

	public function testNumericExactAndCommaDecimal(): void
	{
		$this->assertTrue($this->s->score('numeric', ['value' => 4], 4)['correct']);
		$this->assertTrue($this->s->score('numeric', ['value' => 1.5], '1,5')['correct']);
	}

	public function testNumericAbsTolerance(): void
	{
		$payload = ['value' => 100, 'tolerance' => ['mode' => 'abs', 'amount' => 5]];
		$this->assertTrue($this->s->score('numeric', $payload, 105)['correct']);
		$this->assertFalse($this->s->score('numeric', $payload, 106)['correct']);
	}

	public function testNumericPercentTolerance(): void
	{
		$payload = ['value' => 200, 'tolerance' => ['mode' => 'percent', 'amount' => 10]];
		$this->assertTrue($this->s->score('numeric', $payload, 219)['correct']);
		$this->assertFalse($this->s->score('numeric', $payload, 221)['correct']);
	}

	public function testNumericNonNumericIsWrong(): void
	{
		$this->assertFalse($this->s->score('numeric', ['value' => 1], 'abc')['correct']);
		$this->assertFalse($this->s->score('numeric', ['value' => 1], '')['correct']);
		$this->assertFalse($this->s->score('numeric', ['value' => 1], null)['correct']);
	}

	public function testNumericWhitespaceAndTextKey(): void
	{
		// Kills UnwrapTrim + value-??-text coalesce mutants.
		$this->assertTrue($this->s->score('numeric', ['value' => 5], ' 5 ')['correct']);
		$this->assertTrue($this->s->score('numeric', ['value' => 5], ['text' => '5'])['correct']);
		$this->assertTrue($this->s->score('numeric', ['value' => 5], ['value' => '5'])['correct']);
		$this->assertFalse($this->s->score('numeric', ['value' => 5], ['other' => '5'])['correct']);
	}

	public function testNumericToleranceEdgeExact(): void
	{
		// diff == limit must pass (<=).
		$payload = ['value' => 100, 'tolerance' => ['mode' => 'abs', 'amount' => 5]];
		$this->assertTrue($this->s->score('numeric', $payload, 95)['correct']);
		$this->assertTrue($this->s->score('numeric', $payload, 100)['correct']);
	}

	public function testNumericNegativeToleranceBehavior(): void
	{
		// No tolerance → exact match only.
		$this->assertFalse($this->s->score('numeric', ['value' => 10], 10.5)['correct']);
		$this->assertTrue($this->s->score('numeric', ['value' => 10], 10)['correct']);
	}

	// ── ordering ──────────────────────────────────────────────────

	public function testOrderingExact(): void
	{
		$payload = ['items' => ['a', 'b', 'c']];
		$this->assertTrue($this->s->score('ordering', $payload, ['a', 'b', 'c'])['correct']);
	}

	public function testOrderingWrongOrder(): void
	{
		$payload = ['items' => ['a', 'b', 'c']];
		$this->assertFalse($this->s->score('ordering', $payload, ['a', 'c', 'b'])['correct']);
	}

	public function testOrderingObjectShape(): void
	{
		$payload = ['items' => ['x', 'y']];
		$this->assertTrue($this->s->score('ordering', $payload, [['id' => 'x'], ['id' => 'y']])['correct']);
	}

	public function testOrderingItemAliasAndIntItems(): void
	{
		// 'item' key alias + int items coerced via strval.
		$payload = ['items' => [3, 1]];
		$this->assertTrue($this->s->score('ordering', $payload, [['item' => '3'], ['item' => '1']])['correct']);
		$this->assertFalse($this->s->score('ordering', $payload, [['item' => '1'], ['item' => '3']])['correct']);
	}

	public function testOrderingEmptyExpectedIsWrong(): void
	{
		$this->assertFalse($this->s->score('ordering', [], [])['correct']);
		$this->assertFalse($this->s->score('ordering', ['items' => ['a']], [])['correct']);
	}

	// ── dispatch + validation ─────────────────────────────────────

	public function testUnknownTypeThrows(): void
	{
		$this->expectException(DomainException::class);
		$this->s->score('hologram', [], null);
	}

	public function testValidatePayloadRejectsUnknownType(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('hologram', []);
	}

	public function testValidatePayloadRejectsZeroCorrectSingle(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('single', ['options' => [
			['id' => 'a', 'text' => 'A'], ['id' => 'b', 'text' => 'B'],
		]]);
	}

	public function testValidatePayloadAcceptsValidSingle(): void
	{
		$this->s->validatePayload('single', ['options' => [
			['id' => 'a', 'text' => 'A', 'correct' => true], ['id' => 'b', 'text' => 'B'],
		]]);
		$this->addToAssertionCount(1);
	}

	public function testValidateSingleNeedsTwoOptions(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('single', ['options' => [
			['id' => 'a', 'text' => 'A', 'correct' => true],
		]]);
	}

	public function testValidateSingleRejectsTwoCorrect(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('single', ['options' => [
			['id' => 'a', 'text' => 'A', 'correct' => true],
			['id' => 'b', 'text' => 'B', 'correct' => true],
		]]);
	}

	public function testValidateSingleStrictCorrectBool(): void
	{
		// 'correct' => 1 is not === true — single sees zero correct.
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('single', ['options' => [
			['id' => 'a', 'text' => 'A', 'correct' => 1],
			['id' => 'b', 'text' => 'B'],
		]]);
	}

	public function testValidateOptionNeedsTextOrMedia(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('single', ['options' => [
			['id' => 'a', 'text' => '  ', 'correct' => true],
			['id' => 'b', 'text' => 'B'],
		]]);
	}

	public function testValidateOptionMediaOnlyOk(): void
	{
		$this->s->validatePayload('single', ['options' => [
			['id' => 'a', 'media' => 'x.png', 'correct' => true],
			['id' => 'b', 'text' => 'B'],
		]]);
		$this->addToAssertionCount(1);
	}

	public function testValidateMultiNeedsOneCorrect(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('multi', ['options' => [
			['id' => 'a', 'text' => 'A'], ['id' => 'b', 'text' => 'B'],
		]]);
	}

	public function testValidateMultiMultipleCorrectOk(): void
	{
		$this->s->validatePayload('multi', ['options' => [
			['id' => 'a', 'text' => 'A', 'correct' => true],
			['id' => 'b', 'text' => 'B', 'correct' => true],
		]]);
		$this->addToAssertionCount(1);
	}

	public function testValidateTrueFalseNeedsCorrectKey(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('truefalse', []);
	}

	public function testValidateTrueFalseCorrectFalseOk(): void
	{
		// array_key_exists: 'correct' => false is a valid declaration.
		$this->s->validatePayload('truefalse', ['correct' => false]);
		$this->addToAssertionCount(1);
	}

	public function testValidateFreeTextNeedsAccepted(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('freetext', []);
	}

	public function testValidateFreeTextBlankAcceptedFiltered(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('freetext', ['accepted' => ['  ', '']]);
	}

	public function testValidateFreeTextSimilarityRange(): void
	{
		foreach ([-0.1, 1.1, 'high'] as $bad) {
			try {
				$this->s->validatePayload('freetext', ['accepted' => ['x'], 'similarity' => $bad]);
				$this->fail("similarity {$bad} accepted");
			} catch (ValidationException) {
			}
		}
		$this->s->validatePayload('freetext', ['accepted' => ['x'], 'similarity' => 0.5]);
		$this->addToAssertionCount(1);
	}

	public function testValidateNumericNeedsNumericValue(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('numeric', ['value' => 'abc']);
	}

	public function testValidateNumericMissingValue(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('numeric', []);
	}

	public function testValidateNumericToleranceRange(): void
	{
		foreach ([-1, 'wide'] as $bad) {
			try {
				$this->s->validatePayload('numeric', ['value' => 5, 'tolerance' => ['amount' => $bad]]);
				$this->fail("tolerance {$bad} accepted");
			} catch (ValidationException) {
			}
		}
		$this->s->validatePayload('numeric', ['value' => 5, 'tolerance' => ['amount' => 0]]);
		$this->addToAssertionCount(1);
	}

	public function testValidateOrderingNeedsTwoItems(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('ordering', ['items' => ['a']]);
	}

	public function testValidateOrderingBlankItemsFiltered(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->validatePayload('ordering', ['items' => ['a', ' ', '']]);
	}

	// ── mutant killers: field-map keys, cast edges, boundaries ────

	public function testUnknownTypeExceptionCarriesTypeAndCode(): void
	{
		try {
			$this->s->score('mystery', [], 'x');
			$this->fail('expected DomainException');
		} catch (DomainException $e) {
			$this->assertStringContainsString('mystery', $e->getMessage());
			$this->assertSame(422, $e->getCode());
			$this->assertSame('invalid_type', $e->getErrorCode());
			$this->assertSame(422, $e->getHttpStatus());
		}
	}

	public function testSingleMissingOptionsKeyIsWrong(): void
	{
		// no 'options' key at all — Coalesce [] → no correct → false
		$r = $this->s->score('single', [], 'a');
		$this->assertFalse($r['correct']);
	}

	public function testFreeTextIntAcceptedCastsToString(): void
	{
		$r = $this->s->score('freetext', ['accepted' => [42]], '42');
		$this->assertTrue($r['correct']);
		$this->assertSame('exact', $r['matched_rule']);
	}

	public function testNumericIntExpectedCastsToFloat(): void
	{
		$r = $this->s->score('numeric', ['value' => 10], '9.5');
		$this->assertFalse($r['correct']);
		$r2 = $this->s->score('numeric', ['value' => 10, 'tolerance' => ['mode' => 'abs', 'amount' => 0.5]], '9.5');
		$this->assertTrue($r2['correct']); // diff 0.5 <= limit 0.5 boundary
	}

	public function testNumericPercentBoundary(): void
	{
		// expected 200, amount 10% → limit 20 → 180 exactly on the line
		$r = $this->s->score('numeric', ['value' => 200, 'tolerance' => ['mode' => 'percent', 'amount' => 10]], '180');
		$this->assertTrue($r['correct']);
		$r2 = $this->s->score('numeric', ['value' => 200, 'tolerance' => ['mode' => 'percent', 'amount' => 10]], '179.99');
		$this->assertFalse($r2['correct']);
	}

	public function testNumericUnknownModeUsesAbsoluteAmount(): void
	{
		// mode is not 'percent' → limit = amount
		$r = $this->s->score('numeric', ['value' => 100, 'tolerance' => ['mode' => 'bogus', 'amount' => 5]], '104');
		$this->assertTrue($r['correct']);
		$r2 = $this->s->score('numeric', ['value' => 100, 'tolerance' => ['mode' => 'bogus', 'amount' => 5]], '94');
		$this->assertFalse($r2['correct']);
	}

	public function testNumericCommaWhitespaceCombined(): void
	{
		$r = $this->s->score('numeric', ['value' => 1.5], '  1,5  ');
		$this->assertTrue($r['correct']);
	}

	public function testOrderingScalarItemsAndScalarAnswer(): void
	{
		$r = $this->s->score('ordering', ['items' => ['a', 'b']], ['a', 'b']);
		$this->assertTrue($r['correct']);
		$r2 = $this->s->score('ordering', ['items' => ['a', 'b']], ['b', 'a']);
		$this->assertFalse($r2['correct']);
	}

	public function testResultShapeKeys(): void
	{
		$r = $this->s->score('single', [
			'options' => [['id' => 'a', 'text' => 'x', 'correct' => true], ['id' => 'b', 'text' => 'y']],
		], 'a');
		$this->assertSame(['correct' => true, 'needs_review' => false, 'auto_scored' => true, 'matched_rule' => null], $r);
	}

	// ── validatePayload field keys (ArrayItemRemoval killers) ────

	public function testValidateUnknownTypeFieldKey(): void
	{
		try {
			$this->s->validatePayload('bogus', []);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('unknown question type', $e->getFields()['type']);
		}
	}

	public function testValidateSingleFieldKeys(): void
	{
		try {
			$this->s->validatePayload('single', ['options' => [['id' => 'a', 'text' => 'x']]]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('options', $e->getFields());
		}
	}

	public function testValidateTrueFalseMissingCorrectFieldKey(): void
	{
		try {
			$this->s->validatePayload('truefalse', []);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('missing correct value', $e->getFields()['correct']);
		}
	}

	public function testValidateFreeTextAcceptedFieldKey(): void
	{
		try {
			$this->s->validatePayload('freetext', ['accepted' => []]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('at least one accepted answer required', $e->getFields()['accepted']);
		}
	}

	public function testValidateFreeTextSimilarityBoundaries(): void
	{
		// 0 and 1 are legal; -0.1 and 1.1 are not
		$this->s->validatePayload('freetext', ['accepted' => ['x'], 'similarity' => 0]);
		$this->s->validatePayload('freetext', ['accepted' => ['x'], 'similarity' => 1]);
		try {
			$this->s->validatePayload('freetext', ['accepted' => ['x'], 'similarity' => -0.1]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('threshold must be between 0 and 1', $e->getFields()['similarity']);
		}
		try {
			$this->s->validatePayload('freetext', ['accepted' => ['x'], 'similarity' => 1.1]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('threshold must be between 0 and 1', $e->getFields()['similarity']);
		}
	}

	public function testValidateNumericValueAndToleranceFieldKeys(): void
	{
		try {
			$this->s->validatePayload('numeric', ['value' => 'abc']);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('numeric expected value required', $e->getFields()['value']);
		}
		try {
			$this->s->validatePayload('numeric', ['value' => 5, 'tolerance' => ['amount' => -1]]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('tolerance must be >= 0', $e->getFields()['tolerance']);
		}
		// amount 0 is legal
		$this->s->validatePayload('numeric', ['value' => 5, 'tolerance' => ['amount' => 0]]);
	}

	public function testValidateOrderingItemCountBoundary(): void
	{
		$this->s->validatePayload('ordering', ['items' => ['a', 'b']]); // 2 is the floor
		try {
			$this->s->validatePayload('ordering', ['items' => ['a']]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('ordering needs at least two items', $e->getFields()['items']);
		}
	}

	public function testRequireOptionsMessageNamesMin(): void
	{
		try {
			$this->s->validatePayload('single', ['options' => [['id' => 'a', 'text' => 'x', 'correct' => true]]]);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame('at least 2 options required', $e->getFields()['options']);
		}
	}

	// ── mutant killers: numeric trim/or edges ─────────────────────

	public function testNumericBlankAndWhitespaceOnlyIsWrong(): void
	{
		$this->assertFalse($this->s->score('numeric', ['value' => 5], '')['correct']);
		$this->assertFalse($this->s->score('numeric', ['value' => 5], '   ')['correct']);
	}

	public function testNumericNonNumericAfterTrimIsWrong(): void
	{
		// '  abc  ' — trim required before the is_numeric gate
		$this->assertFalse($this->s->score('numeric', ['value' => 5], '  abc  ')['correct']);
	}

	public function testNumericCommaMultiDotIsWrong(): void
	{
		$this->assertFalse($this->s->score('numeric', ['value' => 5], '1,2,3')['correct']);
	}

	public function testLearnerPayloadStripsDistractorFeedbackAndMisconceptionMetadata(): void
	{
		$payload = [
			'options' => [
				['id' => 'a', 'text' => 'Right', 'correct' => true, 'feedback' => 'correct feedback', 'misconception_code' => 'none'],
				['id' => 'b', 'text' => 'Wrong', 'correct' => false, 'feedback' => 'distractor feedback', 'misconception_code' => 'x_vs_y'],
			],
			'remediation' => ['objective_id' => 12, 'lesson_module_id' => 34],
			'mnemonic' => 'secret until feedback',
		];
		$out = $this->s->learnerPayload('single', $payload, 'seed');
		$this->assertSame('a', $out['options'][0]['id']);
		$this->assertArrayNotHasKey('correct', $out['options'][0]);
		$this->assertArrayNotHasKey('feedback', $out['options'][1]);
		$this->assertArrayNotHasKey('misconception_code', $out['options'][1]);
		$this->assertArrayNotHasKey('remediation', $out);
		$this->assertArrayNotHasKey('mnemonic', $out);
	}
}
