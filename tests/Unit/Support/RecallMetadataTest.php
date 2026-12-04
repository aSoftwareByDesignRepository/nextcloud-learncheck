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
}
