<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use OCA\LearnCheck\Support\CalibrationInsight;
use Test\TestCase;

final class CalibrationInsightTest extends TestCase
{
	public function testCurveAndSuppressedTagInsightBelowThirtyConfidenceAnswers(): void
	{
		$state = CalibrationInsight::init();
		for ($i = 0; $i < 29; $i++) {
			CalibrationInsight::add($state, 2, $i % 2, ['safety']);
		}
		$out = CalibrationInsight::finish($state);

		self::assertSame(29, $out['confidence_answers']);
		self::assertSame(30, $out['required_confidence_answers']);
		self::assertFalse($out['sufficient_data']);
		self::assertSame([], $out['overconfident_tags']);
		self::assertSame(29, $out['buckets'][2]['answers']);
		self::assertSame(round(14 / 29, 4), $out['buckets'][2]['accuracy']);
	}

	public function testTagInsightAtThirtyAnswersUsesEffectiveCorrectnessAndDeterministicOrder(): void
	{
		$state = CalibrationInsight::init();
		for ($i = 0; $i < 28; $i++) {
			CalibrationInsight::add($state, 1, 1, ['foundation']);
		}
		CalibrationInsight::add($state, 2, 0, ['safety', 'safety', ' fire ']);
		CalibrationInsight::add($state, 2, 0, ['fire']);
		$out = CalibrationInsight::finish($state);

		self::assertTrue($out['sufficient_data']);
		self::assertSame('fire', $out['overconfident_tags'][0]['tag']);
		self::assertSame(2, $out['overconfident_tags'][0]['confident_wrong']);
		self::assertSame(0.0, $out['overconfident_tags'][0]['high_confidence_accuracy']);
		self::assertSame('safety', $out['overconfident_tags'][1]['tag']);
		self::assertSame(1, $out['overconfident_tags'][1]['confident_wrong']);
	}

	public function testTagsFromJsonIgnoresMalformedAndNonScalarValues(): void
	{
		self::assertSame(['safety', '7'], CalibrationInsight::tagsFromJson('["safety",7,{"nested":true},null]'));
		self::assertSame([], CalibrationInsight::tagsFromJson(null));
		self::assertSame([], CalibrationInsight::tagsFromJson('not-json'));
	}

	public function testNullOrInvalidRowsDoNotCountAsEvidence(): void
	{
		$state = CalibrationInsight::init();
		CalibrationInsight::add($state, null, 1, ['x']);
		CalibrationInsight::add($state, 2, null, ['x']);
		CalibrationInsight::add($state, 3, 0, ['x']);
		$out = CalibrationInsight::finish($state);
		self::assertSame(0, $out['confidence_answers']);
		self::assertSame([], $out['overconfident_tags']);
	}
}
