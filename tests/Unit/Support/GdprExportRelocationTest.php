<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

/**
 * FM-01 + FM-05 invariants (test-v2 slice), executable form.
 *
 * FM-01: brand icon is `graduation-cap` on every nav-chrome page.
 * FM-05: the GDPR export card moved from Certificates to the privacy
 * settings section; the section stays reachable for learners (NN-04 —
 * export must not become unreachable) while the admin form stays gated.
 */
final class GdprExportRelocationTest extends TestCase
{
	private function src(string $relative): string
	{
		$path = dirname(__DIR__, 3) . '/' . $relative;
		$content = file_get_contents($path);
		self::assertNotFalse($content, 'Missing source file: ' . $relative);
		return $content;
	}

	public function testBrandIconIsGraduationCap(): void
	{
		$page = $this->src('lib/Controller/PageController.php');
		self::assertStringContainsString("'brandIcon' => 'graduation-cap'", $page);
		self::assertStringNotContainsString("'brandIcon' => 'shield'", $page);
	}

	public function testCertificatesPageNoLongerRendersExportCard(): void
	{
		$tpl = $this->src('templates/certificates.php');
		self::assertStringNotContainsString('lrc-cert-export-card', $tpl);
		self::assertStringNotContainsString('lrc-cert-transcript-csv', $tpl);
		self::assertStringNotContainsString('lrc-cert-gdpr-export', $tpl);
		self::assertStringNotContainsString('Download personal data export', $tpl);
		// …and points learners at the new location instead.
		self::assertStringContainsString('privacySettingsUrl', $tpl);
		self::assertStringContainsString('Settings → Privacy', $tpl);

		$js = $this->src('js/pages/certificates.js');
		self::assertStringNotContainsString('/me/transcript.csv', $js);
		self::assertStringNotContainsString('/me/export', $js);
	}

	public function testPrivacySectionRendersExportCardForEveryone(): void
	{
		$tpl = $this->src('templates/settings-privacy.php');
		self::assertStringContainsString('gdpr-export-card.php', $tpl);
		// Admin settings form mount is gated server-side, not just in JS.
		self::assertStringContainsString('privacyAdmin', $tpl);
		self::assertStringContainsString('!empty(', $tpl);

		$card = $this->src('templates/parts/gdpr-export-card.php');
		self::assertStringContainsString('lrc-privacy-export-card', $card);
		self::assertStringContainsString('lrc-privacy-transcript-csv', $card);
		self::assertStringContainsString('lrc-privacy-gdpr-export', $card);
	}

	public function testExportActionsKeepIdenticalEndpoints(): void
	{
		$js = $this->src('js/pages/settings.js');
		self::assertStringContainsString("wireDownload('lrc-privacy-transcript-csv', '/me/transcript.csv'", $js);
		self::assertStringContainsString("wireDownload('lrc-privacy-gdpr-export', '/me/export'", $js);
		// Export wiring runs before the admin-root early return, so learners
		// without the admin mount still get working buttons.
		$wirePos = strpos($js, "wireDownload('lrc-privacy-transcript-csv'");
		$earlyReturnPos = strpos($js, 'if (!root) return');
		self::assertNotFalse($wirePos);
		self::assertNotFalse($earlyReturnPos);
		self::assertLessThan($earlyReturnPos, $wirePos);
	}

	public function testPrivacySectionIsReachableForNonAdmin(): void
	{
		$page = $this->src('lib/Controller/PageController.php');
		// The gate must exempt only the privacy section — everything else
		// still redirects to the denied page for non-admins.
		self::assertStringContainsString('(!$isAdmin && $section !== \'privacy\')', $page);
		self::assertStringContainsString('privacySettingsUrl', $page);
	}
}
