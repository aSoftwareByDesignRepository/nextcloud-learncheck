<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Config\VendorPublicKey;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\LicenseException;
use OCA\LearnCheck\License\Lrc2Codec;
use OCA\LearnCheck\Service\LicenseService;
use OCA\LearnCheck\Service\SettingsService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

final class LicenseServiceTest extends TestCase
{
	private string $secretKey;
	private SettingsService $settings;
	private ITimeFactory $timeFactory;
	private IDBConnection $db;

	protected function setUp(): void
	{
		parent::setUp();
		$seed = hash('sha256', 'projectcheck-pc2-test-signing-v1', true);
		$kp = sodium_crypto_sign_seed_keypair($seed);
		$this->secretKey = sodium_crypto_sign_secretkey($kp);
		putenv('LRC_VENDOR_PUBLIC_KEY_B64=' . VendorPublicKey::base64urlEncode(sodium_crypto_sign_publickey($kp)));
		putenv('LRC_ALLOW_VENDOR_KEY_OVERRIDE=1');
		if (!defined('PHPUNIT_RUNNING')) {
			define('PHPUNIT_RUNNING', true);
		}
		$this->settings = $this->createMock(SettingsService::class);
		$this->timeFactory = $this->createMock(ITimeFactory::class);
		$this->timeFactory->method('getDateTime')->willReturn(new \DateTime('2026-06-15'));
		$this->db = $this->createMock(IDBConnection::class);
	}

	protected function tearDown(): void
	{
		putenv('LRC_VENDOR_PUBLIC_KEY_B64');
		putenv('LRC_ALLOW_VENDOR_KEY_OVERRIDE');
		parent::tearDown();
	}

	private function service(int $seatsInUse = 0): LicenseService
	{
		$svc = $this->getMockBuilder(LicenseService::class)
			->setConstructorArgs([$this->settings, $this->timeFactory, $this->db])
			->onlyMethods(['seatsInUse'])
			->getMock();
		$svc->method('seatsInUse')->willReturn($seatsInUse);
		return $svc;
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

	// ── state() ─────────────────────────────────────────────────

	public function testStateIsNullWithoutKey(): void
	{
		$this->settings->method('get')->willReturn('');
		self::assertNull($this->service()->state());
	}

	public function testStateIsNullForForgedKey(): void
	{
		$this->settings->method('get')->willReturn('LRC2.forged.forged');
		self::assertNull($this->service()->state());
	}

	public function testStateParsesValidKey(): void
	{
		$this->settings->method('get')->willReturn($this->mint(25, '2099-12-31'));
		$state = $this->service()->state();
		self::assertNotNull($state);
		self::assertTrue($state['valid']);
		self::assertSame(25, $state['mobileSeats']);
		self::assertSame('org', $state['tier']);
		self::assertSame('acme-corp', $state['customerId']);
	}

	public function testStateMarksExpiredKeyInvalid(): void
	{
		$this->settings->method('get')->willReturn($this->mint(25, '2026-01-31'));
		$state = $this->service()->state();
		self::assertNotNull($state);
		self::assertFalse($state['valid']);
	}

	// ── apply() / remove() ──────────────────────────────────────

	public function testApplyRejectsGarbageBeforePersisting(): void
	{
		$this->settings->expects($this->never())->method('set');
		$this->expectException(DomainException::class);
		$this->service()->apply('not-a-license-key', 'admin');
	}

	public function testApplyPersistsNormalizedValidKey(): void
	{
		$wire = $this->mint(10, '2099-01-01');
		$withWhitespace = substr($wire, 0, 30) . " \n" . substr($wire, 30);
		$stored = null;
		$this->settings->expects($this->once())
			->method('set')
			->with(LicenseService::KEY_LICENSE_KEY, $this->callback(function ($v) use (&$stored) {
				$stored = $v;
				return true;
			}));
		// After persisting, state() re-reads — return the normalized key.
		$this->settings->method('get')->willReturnCallback(function () use (&$stored, $wire) {
			return $stored ?? $wire;
		});
		$result = $this->service()->apply($withWhitespace, 'admin');
		self::assertSame($wire, $stored);
		self::assertNotNull($result);
	}

	public function testRemoveClearsKey(): void
	{
		$this->settings->expects($this->once())->method('set')->with(LicenseService::KEY_LICENSE_KEY, '');
		$this->service()->remove('admin');
	}

	// ── gates ───────────────────────────────────────────────────

	public function testCompanionGateThrowsWithoutLicense(): void
	{
		$this->settings->method('get')->willReturn('');
		try {
			$this->service()->assertCompanionAccess();
			self::fail('expected LicenseException');
		} catch (LicenseException $e) {
			self::assertSame('license_required', $e->getErrorCode());
			self::assertSame(402, $e->getHttpStatus());
		}
	}

	public function testCompanionGateThrowsOnExpired(): void
	{
		$this->settings->method('get')->willReturn($this->mint(10, '2026-06-14'));
		try {
			$this->service()->assertCompanionAccess();
			self::fail('expected LicenseException');
		} catch (LicenseException $e) {
			self::assertSame('license_expired', $e->getErrorCode());
			self::assertSame(402, $e->getHttpStatus());
		}
	}

	public function testCompanionGatePassesWithValidLicense(): void
	{
		$this->settings->method('get')->willReturn($this->mint(10, '2099-01-01'));
		$this->service()->assertCompanionAccess();
		$this->addToAssertionCount(1);
	}

	// ── seatMeter() ─────────────────────────────────────────────

	public function testSeatMeterUnlicensed(): void
	{
		$this->settings->method('get')->willReturn('');
		$meter = $this->service(7)->seatMeter();
		self::assertSame(7, $meter['used']);
		self::assertNull($meter['cap']);
		self::assertFalse($meter['licensed']);
		self::assertFalse($meter['over']);
	}

	public function testSeatMeterOrgCapAndOverage(): void
	{
		$this->settings->method('get')->willReturn($this->mint(5, '2099-01-01'));
		$meter = $this->service(8)->seatMeter();
		self::assertSame(5, $meter['cap']);
		self::assertTrue($meter['over']);
		self::assertTrue($meter['licensed']);
	}

	public function testSeatMeterOrgNotOverAtCap(): void
	{
		$this->settings->method('get')->willReturn($this->mint(5, '2099-01-01'));
		$meter = $this->service(5)->seatMeter();
		self::assertFalse($meter['over']);
	}

	public function testSeatMeterEduIsUnlimited(): void
	{
		$this->settings->method('get')->willReturn($this->mint(100, '2099-01-01', Lrc2Codec::TIER_EDU));
		$meter = $this->service(9999)->seatMeter();
		self::assertNull($meter['cap']);
		self::assertFalse($meter['over']);
		self::assertSame('edu', $meter['tier']);
	}
}
