<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use OCA\LearnCheck\Support\TfLabels;
use OCP\IL10N;
use OCP\L10N\IFactory;
use Test\TestCase;

/**
 * FM-04 roster contract: the rendered label must equal what the shipped
 * l10n catalog produces for the question's content language — not a
 * hardcoded copy of it. The factory stub below resolves t() against the
 * real l10n/*.json files so this test fails the moment catalogs and code
 * drift apart.
 */
final class TfLabelsTest extends TestCase
{
	private function factoryFromCatalogs(): IFactory
	{
		$factory = $this->createMock(IFactory::class);
		$factory->method('get')->willReturnCallback(function (string $app, ?string $lang = null): IL10N {
			$catalog = json_decode(
				(string)file_get_contents(dirname(__DIR__, 3) . '/l10n/' . $lang . '.json'),
				true
			);
			$l10n = $this->createMock(IL10N::class);
			$l10n->method('t')->willReturnCallback(
				static fn (string $text, array $parameters = []): string =>
					$catalog['translations'][$text] ?? $text
			);
			return $l10n;
		});
		return $factory;
	}

	public function testGermanContentYieldsGermanLabelsFromCatalog(): void
	{
		$labels = new TfLabels($this->factoryFromCatalogs());
		$out = $labels->forPayload('truefalse', ['correct' => true, 'lang' => 'de']);
		$catalog = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/l10n/de.json'), true);
		$this->assertSame($catalog['translations']['True'], $out['true']);
		$this->assertSame($catalog['translations']['False'], $out['false']);
	}

	public function testEnglishContentYieldsEnglishLabelsFromCatalog(): void
	{
		$labels = new TfLabels($this->factoryFromCatalogs());
		$out = $labels->forPayload('truefalse', ['correct' => false, 'lang' => 'en']);
		$catalog = json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/l10n/en.json'), true);
		$this->assertSame($catalog['translations']['True'], $out['true']);
		$this->assertSame($catalog['translations']['False'], $out['false']);
	}

	public function testNonTruefalseNeverCarriesLabels(): void
	{
		$labels = new TfLabels($this->factoryFromCatalogs());
		$this->assertNull($labels->forPayload('single', ['lang' => 'de', 'options' => []]));
	}

	public function testAbsentOrUnsupportedLangEmitsNoLabels(): void
	{
		$labels = new TfLabels($this->factoryFromCatalogs());
		$this->assertNull($labels->forPayload('truefalse', ['correct' => true]));
		$this->assertNull($labels->forPayload('truefalse', ['correct' => true, 'lang' => 'fr']));
		$this->assertNull($labels->forPayload('truefalse', ['correct' => true, 'lang' => 'klingon']));
		$this->assertNull($labels->forPayload('truefalse', ['correct' => true, 'lang' => 42]));
	}

	public function testNormalizeLangRoster(): void
	{
		$this->assertSame('de', TfLabels::normalizeLang('de'));
		$this->assertSame('de', TfLabels::normalizeLang('de-DE'));
		$this->assertSame('en', TfLabels::normalizeLang('en_US'));
		$this->assertNull(TfLabels::normalizeLang('fr'));
		$this->assertNull(TfLabels::normalizeLang(''));
		$this->assertNull(TfLabels::normalizeLang('   '));
		$this->assertNull(TfLabels::normalizeLang(null));
		$this->assertNull(TfLabels::normalizeLang(7));
	}
}
