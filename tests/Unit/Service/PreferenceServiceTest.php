<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Pref;
use OCA\LearnCheck\Db\PrefMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\PreferenceService;
use Test\TestCase;

final class PreferenceServiceTest extends TestCase
{
	private PrefMapper $prefs;
	private PreferenceService $s;

	protected function setUp(): void
	{
		$this->prefs = $this->createMock(PrefMapper::class);
		$this->s = new PreferenceService($this->prefs);
	}

	// ── all() / get() ─────────────────────────────────────────────

	public function testAllReturnsDefaultsWhenNothingStored(): void
	{
		$this->prefs->method('valuesForUser')->with('u1')->willReturn([]);
		$this->assertSame(PreferenceService::DEFAULTS, $this->s->all('u1'));
	}

	public function testAllMergesStoredValuesOverDefaults(): void
	{
		$this->prefs->method('valuesForUser')->willReturn(['srs_engine' => 'fsrs', 'daily_goal' => '30']);
		$all = $this->s->all('u1');
		$this->assertSame('fsrs', $all['srs_engine']);
		$this->assertSame('30', $all['daily_goal']);
		$this->assertSame('auto', $all['editor_mode']);
		$this->assertSame('0', $all['xp_opt_out']);
	}

	public function testGetReturnsStoredValueAndDefault(): void
	{
		$this->prefs->method('valuesForUser')->willReturn(['editor_mode' => 'markdown']);
		$this->assertSame('markdown', $this->s->get('u1', 'editor_mode'));
		$this->assertSame('leitner', $this->s->get('u1', 'srs_engine'));
	}

	public function testGetUnknownKeyReturnsEmptyString(): void
	{
		$this->prefs->method('valuesForUser')->willReturn([]);
		$this->assertSame('', $this->s->get('u1', 'does_not_exist'));
	}

	public function testConfidenceCapturePreferenceDefaultsOnAndAcceptsOff(): void
	{
		$this->assertSame('1', PreferenceService::DEFAULTS['confidence_capture']);
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('insert')->willReturnArgument(0);
		$this->prefs->method('valuesForUser')->willReturn(['confidence_capture' => '0']);
		$result = $this->s->update('u1', ['confidence_capture' => '0']);
		$this->assertSame('0', $result['confidence_capture']);
	}

	public function testLowLoadDefaultsOffAndSuppressesConfidenceCapture(): void
	{
		$this->assertSame('0', PreferenceService::DEFAULTS['low_load']);

		$this->prefs->method('valuesForUser')->willReturnCallback(
			static fn (string $uid): array => $uid === 'low' ? ['low_load' => '1'] : []
		);
		$this->assertFalse($this->s->lowLoadEnabled('normal'));
		$this->assertTrue($this->s->lowLoadEnabled('low'));
		$this->assertTrue($this->s->confidenceCaptureEnabled('normal'));
		$this->assertFalse($this->s->confidenceCaptureEnabled('low'));
	}

	// ── update() persistence shape ────────────────────────────────

	public function testUpdateInsertsNewRowForFirstWrite(): void
	{
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('valuesForUser')->willReturn([]);
		$inserted = null;
		$this->prefs->expects($this->once())
			->method('insert')
			->willReturnCallback(function (Pref $row) use (&$inserted) {
				$inserted = $row;
				return $row;
			});
		$this->prefs->expects($this->never())->method('update');
		$this->s->update('u1', ['srs_engine' => 'fsrs']);
		$this->assertSame('u1', $inserted->getUserId());
		$this->assertSame('srs_engine', $inserted->getKey());
		$this->assertSame('fsrs', $inserted->getValue());
		$this->assertNotNull($inserted->getUpdatedAt());
	}

	public function testUpdateUpdatesExistingRowInsteadOfInserting(): void
	{
		$existing = new Pref();
		$existing->setId(42);
		$existing->setUserId('u1');
		$existing->setKey('editor_mode');
		$existing->setValue('auto');
		$this->prefs->method('findForUserKey')->willReturn($existing);
		$this->prefs->method('valuesForUser')->willReturn([]);
		$this->prefs->expects($this->never())->method('insert');
		$this->prefs->expects($this->once())
			->method('update')
			->with($this->identicalTo($existing))
			->willReturnArgument(0);
		$this->s->update('u1', ['editor_mode' => 'markdown']);
		$this->assertSame('markdown', $existing->getValue());
	}

	public function testConcurrentFirstWriteAdoptsTheWinnerRowInsteadOfFailing(): void
	{
		$winner = new Pref();
		$winner->setId(9);
		$winner->setUserId('u1');
		$winner->setKey('editor_mode');
		$winner->setValue('auto');
		$this->prefs->method('findForUserKey')->willReturnOnConsecutiveCalls(null, $winner);
		$this->prefs->method('insert')->willThrowException(new \RuntimeException('unique violation'));
		$this->prefs->method('valuesForUser')->willReturn([]);
		$this->prefs->expects($this->once())->method('update')->with($this->identicalTo($winner))->willReturnArgument(0);

		$this->s->update('u1', ['editor_mode' => 'markdown']);
		$this->assertSame('markdown', $winner->getValue());
	}

	public function testUpdateRejectsUnknownKeyBeforeTouchingStorage(): void
	{
		$this->prefs->expects($this->never())->method('insert');
		$this->prefs->expects($this->never())->method('update');
		$this->prefs->expects($this->never())->method('findForUserKey');
		try {
			$this->s->update('u1', ['evil_key' => 'x']);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertArrayHasKey('preferences', $e->getFields());
			$this->assertStringContainsString('evil_key', $e->getFields()['preferences']);
		}
	}

	public function testUpdateValidatesEntirePayloadBeforeWritingAnyPreference(): void
	{
		$this->prefs->expects($this->never())->method('insert');
		$this->prefs->expects($this->never())->method('update');
		$this->prefs->expects($this->never())->method('findForUserKey');
		try {
			$this->s->update('u1', ['srs_engine' => 'fsrs', 'reminder_time' => '24:00']);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(['reminder_time' => 'HH:MM or empty'], $e->getFields());
		}
	}

	public function testUpdateReturnsMergedState(): void
	{
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('insert')->willReturnArgument(0);
		$this->prefs->method('valuesForUser')->willReturn(['xp_opt_out' => '1']);
		$result = $this->s->update('u1', ['daily_goal' => '5']);
		$this->assertSame('1', $result['xp_opt_out']);
		$this->assertSame('auto', $result['editor_mode']);
	}

	// ── validate() domain rules ───────────────────────────────────

	public function testEditorModeRejectsInvalidValue(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->update('u1', ['editor_mode' => 'wizard']);
	}

	public function testSrsEngineRejectsInvalidValue(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->update('u1', ['srs_engine' => 'sm2']);
	}

	/**
	 * @dataProvider booleanCoercionProvider
	 */
	public function testBooleanPrefsCoerceToCanonicalString(string $input, string $expected): void
	{
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('valuesForUser')->willReturn([]);
		$inserted = null;
		$this->prefs->method('insert')->willReturnCallback(function (Pref $row) use (&$inserted) {
			$inserted = $row;
			return $row;
		});
		$this->s->update('u1', ['xp_opt_out' => $input]);
		$this->assertSame($expected, $inserted->getValue());
	}

	public static function booleanCoercionProvider(): array
	{
		return [
			'canonical one' => ['1', '1'],
			'true word' => ['true', '1'],
			'yes word' => ['yes', '1'],
			'on word' => ['on', '1'],
			'canonical zero' => ['0', '0'],
			'false word' => ['false', '0'],
			'empty' => ['', '0'],
			// form-encoded surprise values must collapse to off, never on —
			// privacy-relevant toggles fail closed.
			'arbitrary truthy-ish garbage' => ['2', '0'],
		];
	}

	/**
	 * @dataProvider dailyGoalClampProvider
	 */
	public function testDailyGoalClampsIntoRange(string $input, string $expected): void
	{
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('valuesForUser')->willReturn([]);
		$inserted = null;
		$this->prefs->method('insert')->willReturnCallback(function (Pref $row) use (&$inserted) {
			$inserted = $row;
			return $row;
		});
		$this->s->update('u1', ['daily_goal' => $input]);
		$this->assertSame($expected, $inserted->getValue());
	}

	public static function dailyGoalClampProvider(): array
	{
		return [
			'zero clamps to one' => ['0', '1'],
			'negative clamps to one' => ['-50', '1'],
			'lower boundary passes' => ['1', '1'],
			'mid passes' => ['10', '10'],
			'upper boundary passes' => ['200', '200'],
			'over clamps to 200' => ['201', '200'],
			'huge clamps to 200' => ['9999', '200'],
		];
	}

	/**
	 * @dataProvider reminderTimeProvider
	 */
	public function testReminderTimeValidation(string $input, bool $valid): void
	{
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('insert')->willReturnArgument(0);
		$this->prefs->method('valuesForUser')->willReturn([]);
		if (!$valid) {
			$this->expectException(ValidationException::class);
		}
		$result = $this->s->update('u1', ['reminder_time' => $input]);
		if ($valid) {
			$this->assertArrayHasKey('reminder_time', $result);
		}
	}

	public static function reminderTimeProvider(): array
	{
		return [
			'empty allowed (no reminder)' => ['', true],
			'midnight' => ['00:00', true],
			'morning' => ['07:30', true],
			'last valid minute of day' => ['23:59', true],
			'hour 24 rejected' => ['24:00', false],
			'minute 60 rejected' => ['12:60', false],
			'no leading zero hour' => ['7:30', false],
			'missing minutes' => ['12', false],
			'seconds not allowed' => ['12:30:00', false],
			'letters rejected' => ['ab:cd', false],
		];
	}

	public function testValuesAreTrimmedBeforeValidation(): void
	{
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('valuesForUser')->willReturn([]);
		$inserted = null;
		$this->prefs->method('insert')->willReturnCallback(function (Pref $row) use (&$inserted) {
			$inserted = $row;
			return $row;
		});
		$this->s->update('u1', ['editor_mode' => '  markdown  ']);
		$this->assertSame('markdown', $inserted->getValue());
	}

	/** Every boolean key has its own match arm; testing only one hides arm removal. */
	public function testEveryBooleanPreferenceCoercesIndependently(): void
	{
		foreach (['gamification_off', 'streaks_opt_out', 'xp_opt_out', 'leaderboard_opt_out', 'accessibility_large_text', 'accessibility_reduced_motion'] as $key) {
			$prefs = $this->createMock(PrefMapper::class);
			$prefs->method('findForUserKey')->willReturn(null);
			$prefs->method('valuesForUser')->willReturn([]);
			$inserted = null;
			$prefs->method('insert')->willReturnCallback(function (Pref $row) use (&$inserted) {
				$inserted = $row;
				return $row;
			});
			(new PreferenceService($prefs))->update('u1', [$key => 'true']);
			$this->assertSame($key, $inserted->getKey());
			$this->assertSame('1', $inserted->getValue());
		}
	}

	public function testCanonicalEnumValuesAreAccepted(): void
	{
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('insert')->willReturnArgument(0);
		$this->prefs->method('valuesForUser')->willReturn([]);
		$this->s->update('u1', ['editor_mode' => 'auto']);
		$this->s->update('u1', ['srs_engine' => 'leitner']);
		$this->addToAssertionCount(2);
	}

	public function testUnknownPreferenceErrorNamesTheExactRejectedKey(): void
	{
		try {
			$this->s->update('u1', ['evil_key' => 'x']);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(['preferences' => 'unknown preference: evil_key'], $e->getFields());
		}
	}

	public function testInvalidEnumErrorsExposeTheirConcreteFieldKeys(): void
	{
		try {
			$this->s->update('u1', ['editor_mode' => 'wizard']);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(['editor_mode' => 'auto, rich or markdown'], $e->getFields());
		}
		try {
			$this->s->update('u1', ['srs_engine' => 'sm2']);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(['srs_engine' => 'leitner or fsrs'], $e->getFields());
		}
	}

	public function testNonNumericDailyGoalCastsToZeroThenClampsToOne(): void
	{
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('valuesForUser')->willReturn([]);
		$inserted = null;
		$this->prefs->method('insert')->willReturnCallback(function (Pref $row) use (&$inserted) {
			$inserted = $row;
			return $row;
		});
		$this->s->update('u1', ['daily_goal' => 'abc']);
		$this->assertSame('1', $inserted->getValue());
	}

	public function testReminderTimeMustStartAtStringBeginning(): void
	{
		$this->expectException(ValidationException::class);
		$this->s->update('u1', ['reminder_time' => 'x07:30']);
	}

	public function testInvalidReminderErrorExposesConcreteFieldKey(): void
	{
		try {
			$this->s->update('u1', ['reminder_time' => '24:00']);
			$this->fail('expected ValidationException');
		} catch (ValidationException $e) {
			$this->assertSame(['reminder_time' => 'HH:MM or empty'], $e->getFields());
		}
	}
}
