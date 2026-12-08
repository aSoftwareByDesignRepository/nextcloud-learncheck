<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Support\RecallMetadata;
use Test\TestCase;

final class RecallMetadataTest extends TestCase
{
	public function testSupportedQuestionTypes(): void
	{
		$this->assertTrue(RecallMetadata::supports('single'));
		$this->assertTrue(RecallMetadata::supports('multi'));
		$this->assertTrue(RecallMetadata::supports('truefalse'));
		$this->assertFalse(RecallMetadata::supports('numeric'));
		$this->assertFalse(RecallMetadata::supports('freetext'));
		$this->assertFalse(RecallMetadata::supports('ordering'));
	}

	public function testOmittedMetadataStaysNull(): void
	{
		$this->assertNull(RecallMetadata::normalize(null, 'single', false));
	}

	public function testMentalCommitNormalizes(): void
	{
		$this->assertSame(
			['mode' => 'mental_commit', 'committed' => true, 'options_revealed' => true],
			RecallMetadata::normalize([
				'mode' => 'mental_commit',
				'committed' => true,
				'options_revealed' => true,
			], 'single', false)
		);
	}

	public function testTypedRecallNeverPersistsRawText(): void
	{
		$out = RecallMetadata::normalize([
			'mode' => 'typed_recall',
			'committed' => true,
			'options_revealed' => true,
			'recall_text' => 'my private attempt',
		], 'single', false);

		$this->assertSame(['mode' => 'typed_recall', 'committed' => true, 'options_revealed' => true], $out);
		$this->assertArrayNotHasKey('recall_text', $out);
	}

	public function testNotApplicableIsDropped(): void
	{
		$this->assertNull(RecallMetadata::normalize([
			'mode' => 'not_applicable',
			'committed' => false,
			'options_revealed' => true,
		], 'single', false));
	}

	public function testExamRejectsRecallMetadata(): void
	{
		$this->expectException(ValidationException::class);
		RecallMetadata::normalize([
			'mode' => 'mental_commit',
			'committed' => true,
			'options_revealed' => true,
		], 'single', true);
	}

	public function testUnknownModeIsRejected(): void
	{
		$this->expectException(ValidationException::class);
		RecallMetadata::normalize(['mode' => 'peek'], 'single', false);
	}

	public function testCommitModeRequiresCommittedTrue(): void
	{
		$this->expectException(ValidationException::class);
		RecallMetadata::normalize([
			'mode' => 'mental_commit',
			'committed' => false,
			'options_revealed' => true,
		], 'single', false);
	}

	public function testRevealWithoutCommitRequiresCommittedFalse(): void
	{
		$this->expectException(ValidationException::class);
		RecallMetadata::normalize([
			'mode' => 'reveal_without_commit',
			'committed' => true,
			'options_revealed' => true,
		], 'single', false);
	}

	public function testNonBooleanFlagsAreRejected(): void
	{
		$this->expectException(ValidationException::class);
		RecallMetadata::normalize([
			'mode' => 'mental_commit',
			'committed' => 'yes',
			'options_revealed' => true,
		], 'single', false);
	}

	public function testSelfGradeAcceptsThreeWayGrade(): void
	{
		$out = RecallMetadata::normalize([
			'mode' => 'self_grade',
			'committed' => true,
			'options_revealed' => true,
			'grade' => 'close',
		], 'single', false);

		$this->assertSame(['mode' => 'self_grade', 'committed' => true, 'options_revealed' => true, 'grade' => 'close'], $out);
	}

	public function testGradeOutsideSelfGradeIsRejected(): void
	{
		$this->expectException(ValidationException::class);
		RecallMetadata::normalize([
			'mode' => 'mental_commit',
			'committed' => true,
			'options_revealed' => true,
			'grade' => 'right',
		], 'single', false);
	}

	public function testUnknownGradeIsRejected(): void
	{
		$this->expectException(ValidationException::class);
		RecallMetadata::normalize([
			'mode' => 'self_grade',
			'committed' => true,
			'options_revealed' => true,
			'grade' => 'almost',
		], 'single', false);
	}

	public function testFinalRecallAnswerRequiresReveal(): void
	{
		$this->expectException(ValidationException::class);
		RecallMetadata::normalize([
			'mode' => 'typed_recall',
			'committed' => true,
			'options_revealed' => false,
		], 'single', false);
	}

	public function testSelfGradeConsistencyIsStrictBinaryTruth(): void
	{
		$close = ['mode' => 'self_grade', 'committed' => true, 'options_revealed' => true, 'grade' => 'close'];
		RecallMetadata::assertSelfGradeConsistency($close, false);
		$this->assertSame('close', RecallMetadata::selfGradeOutcome($close));

		$this->expectException(ValidationException::class);
		RecallMetadata::assertSelfGradeConsistency($close, true);
	}

	public function testOnlyRightCanBeCorrect(): void
	{
		$right = ['mode' => 'self_grade', 'committed' => true, 'options_revealed' => true, 'grade' => 'right'];
		RecallMetadata::assertSelfGradeConsistency($right, true);
		$this->assertSame('right', RecallMetadata::selfGradeOutcome($right));

		$this->expectException(ValidationException::class);
		RecallMetadata::assertSelfGradeConsistency($right, false);
	}

	public function testLegacySelfGradeWithoutGradeStaysOnBinarySchedulerPath(): void
	{
		$legacy = ['mode' => 'self_grade', 'committed' => true, 'options_revealed' => true];
		$this->assertNull(RecallMetadata::selfGradeOutcome($legacy));
	}
}
