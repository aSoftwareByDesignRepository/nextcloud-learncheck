<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Completion;
use splitbrain\phpQRCode\QRCode;

/**
 * Certificate PDF artifact (MH-24): A4 landscape, self-contained PDF 1.4,
 * vector QR to the public verify URL. No external PDF/QR service ever sees
 * learner data. Text uses WinAnsi-compatible core fonts; machine-verifiable
 * proof data is ASCII-safe.
 */
final class CertificatePdfService
{
	public function build(Completion $completion, string $verifyUrl): string
	{
		$w = 841.89;
		$h = 595.28;
		$ops = '';
		// Border + restrained family-slate accent.
		$ops .= "0.12 0.16 0.24 rg 20 20 " . ($w - 40) . " " . ($h - 40) . " re f\n";
		$ops .= "1 1 1 rg 28 28 " . ($w - 56) . " " . ($h - 56) . " re f\n";
		$ops .= "0.12 0.16 0.24 RG 2 w 28 28 " . ($w - 56) . " " . ($h - 56) . " re S\n";
		$ops .= "0.25 0.45 0.72 rg 28 " . ($h - 92) . " " . ($w - 56) . " 8 re f\n";

		$y = $h - 125;
		$ops .= $this->text(72, $y, 'CERTIFICATE OF COMPLETION', 26, true, [0.12, 0.16, 0.24]);
		$ops .= $this->text(72, $y - 28, 'LearnCheck verified training record', 12, false, [0.35, 0.39, 0.48]);
		$y -= 82;
		$ops .= $this->text(72, $y, 'This certifies that', 12, false, [0.35, 0.39, 0.48]);
		$ops .= $this->text(72, $y - 34, (string)($completion->getHolderName() ?? $completion->getUserId()), 24, true, [0.12, 0.16, 0.24]);
		$ops .= $this->text(72, $y - 66, 'has successfully completed', 12, false, [0.35, 0.39, 0.48]);
		$ops .= $this->text(72, $y - 98, (string)($completion->getCourseTitle() ?? ('Course #' . $completion->getCourseId())), 20, true, [0.12, 0.16, 0.24]);

		$metaY = 210;
		$rows = [
			['Certificate ID', (string)$completion->getCertId()],
			['Issued', (string)($completion->getIssuedAt()?->format('Y-m-d') ?? '')],
			['Valid until', $completion->getValidUntil()?->format('Y-m-d') ?? 'No expiry'],
			['Content hash', substr((string)$completion->getContentHash(), 0, 32) . '…'],
			['Signature', $completion->getCertSignature() !== null ? 'Ed25519 signed' : 'Unsigned legacy record'],
		];
		foreach ($rows as $i => [$label, $value]) {
			$yy = $metaY - ($i * 22);
			$ops .= $this->text(72, $yy, $label, 9, true, [0.35, 0.39, 0.48]);
			$ops .= $this->text(190, $yy, $value, 10, false, [0.12, 0.16, 0.24]);
		}

		$ops .= $this->qrVector($verifyUrl, 650, 82, 118.0);
		$ops .= $this->text(650, 62, 'Scan to verify', 9, true, [0.35, 0.39, 0.48]);
		$ops .= $this->text(72, 62, 'Verify publicly at: ' . $verifyUrl, 8, false, [0.35, 0.39, 0.48]);

		return $this->pdf($ops, $w, $h);
	}

	private function qrVector(string $payload, float $x, float $y, float $size): string
	{
		$svg = QRCode::svg($payload, ['s' => 'qrm']);
		if (!preg_match('/viewBox="0 0 (\d+) (\d+)"/', $svg, $m)) {
			return '';
		}
		$modules = max(1, (int)$m[1]);
		$scale = $size / $modules;
		preg_match_all('/<rect x="(\d+)" y="(\d+)" width="1" height="1" \/>/', $svg, $matches, PREG_SET_ORDER);
		$ops = "0.12 0.16 0.24 rg\n";
		foreach ($matches as $rect) {
			$rx = $x + ((int)$rect[1] * $scale);
			// SVG y grows down; PDF y grows up.
			$ry = $y + $size - (((int)$rect[2] + 1) * $scale);
			$ops .= sprintf('%.3F %.3F %.3F %.3F re f', $rx, $ry, $scale, $scale) . "\n";
		}
		// Quiet-zone backing improves scanner reliability.
		return "1 1 1 rg " . sprintf('%.3F %.3F %.3F %.3F re f', $x - 8, $y - 8, $size + 16, $size + 16) . "\n" . $ops;
	}

	/** @param array{0:float,1:float,2:float} $rgb */
	private function text(float $x, float $y, string $text, int $size, bool $bold, array $rgb): string
	{
		$font = $bold ? '/F2' : '/F1';
		$encoded = $this->winAnsi($text);
		return sprintf('%.3F %.3F %.3F rg BT %s %d Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET', $rgb[0], $rgb[1], $rgb[2], $font, $size, $x, $y, $this->escape($encoded)) . "\n";
	}

	private function winAnsi(string $text): string
	{
		$out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
		if ($out === false) {
			$out = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
		}
		return $out;
	}

	private function escape(string $text): string
	{
		return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $text);
	}

	private function pdf(string $ops, float $w, float $h): string
	{
		$objects = [
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			3 => sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>', $w, $h),
			4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
			5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
			6 => '<< /Length ' . strlen($ops) . " >>\nstream\n" . $ops . "endstream",
		];
		$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = [0];
		foreach ($objects as $id => $body) {
			$offsets[$id] = strlen($pdf);
			$pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen($pdf);
		$pdf .= "xref\n0 7\n0000000000 65535 f \n";
		for ($i = 1; $i <= 6; $i++) {
			$pdf .= sprintf('%010d 00000 n ', $offsets[$i]) . "\n";
		}
		$pdf .= "trailer\n<< /Size 7 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
		return $pdf;
	}
}
