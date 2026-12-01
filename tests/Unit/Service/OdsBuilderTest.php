<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Service\OdsBuilder;
use Test\TestCase;

final class OdsBuilderTest extends TestCase
{
	/** @return array<string,string> */
	private function unzip(string $binary): array
	{
		$tmp = tempnam(sys_get_temp_dir(), 'odstest-');
		file_put_contents($tmp, $binary);
		$zip = new \ZipArchive();
		$zip->open($tmp);
		$out = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
		}
		$zip->close();
		unlink($tmp);
		return $out;
	}

	public function testBuildProducesValidOdsPackage(): void
	{
		$ods = (new OdsBuilder())->build([
			['name' => 'Matrix', 'columns' => ['user', 'status'], 'rows' => [['alice', 'done'], ['bob', null]]],
		]);
		$this->assertStringStartsWith('PK', $ods);
		$files = $this->unzip($ods);
		// ODF sniffing contract: mimetype entry present with the spreadsheet type.
		$this->assertSame('application/vnd.oasis.opendocument.spreadsheet', $files['mimetype']);
		$content = $files['content.xml'];
		$this->assertStringContainsString('alice', $content);
		$this->assertStringContainsString('table:name="Matrix"', $content);
	}

	public function testXmlInjectionIsEscaped(): void
	{
		$ods = (new OdsBuilder())->build([
			['name' => 'S', 'columns' => ['a'], 'rows' => [['<script>alert(1)</script> & "quotes"']]],
		]);
		$content = $this->unzip($ods)['content.xml'];
		$this->assertStringNotContainsString('<script>', $content);
		$this->assertStringContainsString('&lt;script&gt;', $content);
	}

	public function testCellTypesAreTypedNotFormulaInferred(): void
	{
		$ods = (new OdsBuilder())->build([
			['name' => 'S', 'columns' => ['a', 'b', 'c'], 'rows' => [['=1+1', 42, true]]],
		]);
		$content = $this->unzip($ods)['content.xml'];
		// A leading "=" stays an inert string cell — ODS never infers formulas
		// from text, and nothing here declares table:formula.
		$this->assertStringNotContainsString('table:formula', $content);
		$this->assertStringContainsString('office:value="42"', $content);
		$this->assertStringContainsString('office:boolean-value="true"', $content);
	}
}
