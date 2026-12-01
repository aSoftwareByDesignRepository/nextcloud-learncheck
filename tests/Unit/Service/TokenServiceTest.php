<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Service\TokenService;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class TokenServiceTest extends TestCase
{
	public function testMintIsUrlSafeBase64(): void
	{
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn(random_bytes(16));
		$s = new TokenService($random);
		$token = $s->mint();
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $token);
		$this->assertGreaterThanOrEqual(21, strlen($token)); // 16 bytes → 22 chars
	}

	public function testHashIsSha256(): void
	{
		$random = $this->createMock(ISecureRandom::class);
		$s = new TokenService($random);
		$this->assertSame(hash('sha256', 'abc'), $s->hash('abc'));
	}

	public function testMintExactLengthFrom16Bytes(): void
	{
		// Kills IncrementInteger/DecrementInteger on generate(16):
		// 16 bytes → ceil(128/6)=22 base64 chars, no padding.
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->with(16)->willReturn(str_repeat("\xAB", 16));
		$s = new TokenService($random);
		$token = $s->mint();
		$this->assertSame(22, strlen($token));
		$this->assertSame(base64_encode(str_repeat("\xAB", 16)), strtr($token . '==', '-_', '+/'));
		$this->assertStringNotContainsStringAnyOf($token, ['+', '/', '=']);
	}

	public function testMintUsesUrlSafeAlphabet(): void
	{
		// Bytes producing +/ in standard base64 must appear as -_ on the wire.
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->willReturn("\xFB\xFF\xBF" . str_repeat("\xFF", 13));
		$s = new TokenService($random);
		$token = $s->mint();
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/', $token);
	}

	public function testVerify(): void
	{
		$random = $this->createMock(ISecureRandom::class);
		$s = new TokenService($random);
		$this->assertTrue($s->verify('tok', $s->hash('tok')));
		$this->assertFalse($s->verify('tok', $s->hash('other')));
		$this->assertFalse($s->verify('', $s->hash('x')));
	}

	public function testMintCertIdFormat(): void
	{
		// Kills UnwrapStrToUpper/Concat/hex-length mutants.
		$random = $this->createMock(ISecureRandom::class);
		$random->method('generate')->with(8)->willReturn("\x0a\xbc\xde\xf0\x12\x34\x56\x78");
		$s = new TokenService($random);
		$this->assertSame('LRC-0ABCDEF012345678', $s->mintCertId());
	}

	private function assertStringNotContainsStringAnyOf(string $haystack, array $needles): void
	{
		foreach ($needles as $n) {
			$this->assertStringNotContainsString($n, $haystack);
		}
	}
}
