<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LearnCheck\Tests\Unit\License;

use OCA\LearnCheck\Config\VendorPublicKey;
use OCA\LearnCheck\License\Lrc2Codec;
use PHPUnit\Framework\TestCase;

final class Lrc2CodecTest extends TestCase
{
	private string $secretKey;

	protected function setUp(): void
	{
		parent::setUp();
		// Shared Check-family test seed → VendorPublicKey::TEST_PUBLIC_KEY_B64
		$seed = hash('sha256', 'projectcheck-pc2-test-signing-v1', true);
		$kp = sodium_crypto_sign_seed_keypair($seed);
		$this->secretKey = sodium_crypto_sign_secretkey($kp);
		$pub = sodium_crypto_sign_publickey($kp);
		putenv('LRC_VENDOR_PUBLIC_KEY_B64=' . VendorPublicKey::base64urlEncode($pub));
		putenv('LRC_ALLOW_VENDOR_KEY_OVERRIDE=1');
		if (!defined('PHPUNIT_RUNNING')) {
			define('PHPUNIT_RUNNING', true);
		}
	}

	protected function tearDown(): void
	{
		putenv('LRC_VENDOR_PUBLIC_KEY_B64');
		putenv('LRC_ALLOW_VENDOR_KEY_OVERRIDE');
		parent::tearDown();
	}

	private function mint(int $seats, string $validUntil, string $tier = Lrc2Codec::TIER_ORG): string
	{
		$payload = [
			'v' => Lrc2Codec::VERSION,
			'product' => Lrc2Codec::PRODUCT,
			'customerId' => 'acme-corp',
			'issuedAt' => '2026-01-01',
			'validUntil' => $validUntil,
			'mobileSeats' => $seats,
			'tier' => $tier,
		];
		$bytes = Lrc2Codec::canonicalJson($payload);
		$sig = sodium_crypto_sign_detached($bytes, $this->secretKey);
		return 'LRC2.' . VendorPublicKey::base64urlEncode($bytes) . '.' . VendorPublicKey::base64urlEncode($sig);
	}

	public function testValidKeyRoundTrip(): void
	{
		$wire = $this->mint(40, '2099-12-31');
		self::assertSame('', Lrc2Codec::classifyError($wire));
		$parsed = Lrc2Codec::parseAndVerify($wire);
		self::assertNotNull($parsed);
		self::assertSame('learncheck', $parsed['payload']['product']);
		self::assertSame(40, $parsed['payload']['mobileSeats']);
		self::assertSame('org', $parsed['payload']['tier']);
	}

	public function testTamperedPayloadFailsSignature(): void
	{
		$wire = $this->mint(10, '2099-01-01');
		$parts = explode('.', $wire);
		$payload = json_decode(VendorPublicKey::base64urlDecode($parts[1]), true);
		$payload['mobileSeats'] = 9999;
		$parts[1] = VendorPublicKey::base64urlEncode(Lrc2Codec::canonicalJson($payload));
		self::assertSame(Lrc2Codec::ERROR_INVALID_SIGNATURE, Lrc2Codec::classifyError(implode('.', $parts)));
	}

	public function testReorderedEquivalentJsonRejected(): void
	{
		// Byte-equality: a signature over non-canonical byte order must not pass.
		$payloadJson = '{"mobileSeats":5,"tier":"org","validUntil":"2099-01-01","issuedAt":"2026-01-01","customerId":"acme-corp","product":"learncheck","v":2}';
		$sig = sodium_crypto_sign_detached($payloadJson, $this->secretKey);
		$wire = 'LRC2.' . VendorPublicKey::base64urlEncode($payloadJson) . '.' . VendorPublicKey::base64urlEncode($sig);
		self::assertSame(Lrc2Codec::ERROR_INVALID_PAYLOAD, Lrc2Codec::classifyError($wire));
	}

	public function testWrongProductRejected(): void
	{
		$payload = [
			'v' => 2, 'product' => 'ticketcheck', 'customerId' => 'acme-corp',
			'issuedAt' => '2026-01-01', 'validUntil' => '2099-01-01', 'mobileSeats' => 5, 'tier' => 'org',
		];
		$bytes = Lrc2Codec::canonicalJson($payload);
		$sig = sodium_crypto_sign_detached($bytes, $this->secretKey);
		$wire = 'LRC2.' . VendorPublicKey::base64urlEncode($bytes) . '.' . VendorPublicKey::base64urlEncode($sig);
		self::assertSame(Lrc2Codec::ERROR_INVALID_PAYLOAD, Lrc2Codec::classifyError($wire));
	}

	public function testForeignPrefixRejected(): void
	{
		$wire = $this->mint(5, '2099-01-01');
		$wire = 'AZC2' . substr($wire, 4);
		self::assertSame(Lrc2Codec::ERROR_INVALID_FORMAT, Lrc2Codec::classifyError($wire));
	}

	public function testWhitespaceStrippedBeforeParsing(): void
	{
		$wire = $this->mint(5, '2099-01-01');
		$wrapped = substr($wire, 0, 20) . " \n" . substr($wire, 20, 40) . "\r\n\t" . substr($wire, 60);
		self::assertSame('', Lrc2Codec::classifyError($wrapped));
	}

	public function testEduTierAccepted(): void
	{
		self::assertSame('', Lrc2Codec::classifyError($this->mint(500, '2099-01-01', Lrc2Codec::TIER_EDU)));
	}

	public function testUnknownTierRejected(): void
	{
		$payload = [
			'v' => 2, 'product' => 'learncheck', 'customerId' => 'acme-corp',
			'issuedAt' => '2026-01-01', 'validUntil' => '2099-01-01', 'mobileSeats' => 5, 'tier' => 'enterprise',
		];
		self::assertFalse(Lrc2Codec::validatePayloadFields($payload));
	}

	public function testZeroSeatsRejected(): void
	{
		$payload = [
			'v' => 2, 'product' => 'learncheck', 'customerId' => 'acme-corp',
			'issuedAt' => '2026-01-01', 'validUntil' => '2099-01-01', 'mobileSeats' => 0, 'tier' => 'org',
		];
		self::assertFalse(Lrc2Codec::validatePayloadFields($payload));
	}

	public function testValidUntilBeforeIssuedRejected(): void
	{
		$payload = [
			'v' => 2, 'product' => 'learncheck', 'customerId' => 'acme-corp',
			'issuedAt' => '2027-01-01', 'validUntil' => '2026-01-01', 'mobileSeats' => 5, 'tier' => 'org',
		];
		self::assertFalse(Lrc2Codec::validatePayloadFields($payload));
	}

	public function testIsValidOnInclusive(): void
	{
		self::assertTrue(Lrc2Codec::isValidOn('2026-07-26', '2026-07-26'));
		self::assertFalse(Lrc2Codec::isValidOn('2026-07-25', '2026-07-26'));
		self::assertTrue(Lrc2Codec::isValidOn('2026-07-27', '2026-07-26'));
	}
}
