<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use Test\TestCase;

final class L10nRegisterContractTest extends TestCase
{
	private function runLint(string $root, ?int &$rc = null): string
	{
		$script = dirname(__DIR__, 3) . '/scripts/check-l10n-register.php';
		$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($root) . ' 2>&1';
		$output = [];
		exec($cmd, $output, $rc);
		return implode("\n", $output);
	}

	public function testCurrentCatalogSatisfiesSurfaceRegisterMapping(): void
	{
		$out = $this->runLint(dirname(__DIR__, 3), $rc);
		$this->assertSame(0, $rc, $out);
		$this->assertStringContainsString('OK l10n-register:', $out);
	}

	public function testRegisterViolationsAreRejectedBySurface(): void
	{
		$cases = [
			['js/pages/dashboard.js', 'Wählen Sie eine Antwort', '[learner/formal]'],
			['js/pages/author-course.js', 'Wähle eine Antwort', '[admin/informal]'],
			['js/app.js', 'Wählen Sie eine Antwort', '[shared/formal]'],
		];
		foreach ($cases as [$file, $translation, $needle]) {
			$root = sys_get_temp_dir() . '/lrc-register-fixture-' . bin2hex(random_bytes(6));
			mkdir($root . '/' . dirname($file), 0777, true);
			mkdir($root . '/l10n', 0777, true);
			file_put_contents($root . '/' . $file, "t('Choose one answer');\n");
			file_put_contents($root . '/l10n/de.json', json_encode([
				'translations' => ['Choose one answer' => $translation],
			], JSON_UNESCAPED_UNICODE));

			try {
				$out = $this->runLint($root, $rc);
				$this->assertSame(1, $rc, $out);
				$this->assertStringContainsString($needle, $out);
			} finally {
				@unlink($root . '/' . $file);
				@unlink($root . '/l10n/de.json');
				$parts = explode('/', dirname($file));
				while ($parts) {
					@rmdir($root . '/' . implode('/', $parts));
					array_pop($parts);
				}
				@rmdir($root . '/l10n');
				@rmdir($root);
			}
		}
	}

}
