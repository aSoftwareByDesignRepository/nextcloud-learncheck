<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Completion;
use OCA\LearnCheck\Service\CertificatePdfService;
use Test\TestCase;

final class CertificatePdfServiceTest extends TestCase
{
	public function testBuildReturnsSinglePagePdfWithCertificateDataAndVectorQr(): void
	{
		$c = new Completion();
		$c->setUserId('learner1');
		$c->setCourseId(7);
		$c->setCertId('LRC-0123456789ABCDEF');
		$c->setCourseTitle('Safety Training');
		$c->setHolderName('Ada Lovelace');
		$c->setContentHash(str_repeat('a', 64));
		$c->setIssuedAt(new \DateTime('2026-01-02 10:00:00'));
		$c->setCertSignature('signature');

		$pdf = (new CertificatePdfService())->build($c, 'https://cloud.example/apps/learncheck/verify/LRC-0123456789ABCDEF');
		$this->assertStringStartsWith("%PDF-1.4\n", $pdf);
		$this->assertStringEndsWith("%%EOF\n", $pdf);
		$this->assertStringContainsString('/MediaBox [0 0 841.89 595.28]', $pdf);
		$this->assertStringContainsString('CERTIFICATE OF COMPLETION', $pdf);
		$this->assertStringContainsString('Ada Lovelace', $pdf);
		$this->assertStringContainsString('Safety Training', $pdf);
		$this->assertStringContainsString('LRC-0123456789ABCDEF', $pdf);
		$this->assertStringContainsString(' re f', $pdf); // vector QR modules, not an external image
	}

	public function testNonWinAnsiTextCannotBreakPdfStringSyntax(): void
	{
		$c = new Completion();
		$c->setUserId('u');
		$c->setCourseId(1);
		$c->setCertId('LRC-0123456789ABCDEF');
		$c->setCourseTitle("Injection (test) \\ 💚\nnewline");
		$c->setHolderName('Zoë');
		$c->setContentHash(str_repeat('b', 64));
		$c->setIssuedAt(new \DateTime('2026-01-02'));

		$pdf = (new CertificatePdfService())->build($c, 'https://example.test/v');
		$this->assertStringStartsWith('%PDF-1.4', $pdf);
		$this->assertStringContainsString('Injection \\(test\\) \\\\', $pdf);
	}
}
