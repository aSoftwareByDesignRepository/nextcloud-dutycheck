<?php

declare(strict_types=1);

namespace OCA\DutyCheck\Tests\Unit\Service;

use OCA\DutyCheck\Config\VendorPublicKey;
use OCA\DutyCheck\Db\LicenseState;
use OCA\DutyCheck\Db\LicenseStateMapper;
use OCA\DutyCheck\Db\MobileSeatMapper;
use OCA\DutyCheck\License\Dty2Codec;
use OCA\DutyCheck\Service\LicenseService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;

/**
 * The shared license page accepts only an explicit success flag. These
 * service-level proofs pin the mutation envelope plus the durable-write
 * ordering: apply/remove commit first, then answer ok=true with a compatible
 * license-state wrapper. Expired genuine keys persist but are labelled
 * expired; malformed keys still fail before any write.
 */
final class LicenseMutationResponseContractTest extends TestCase
{
	private string $secretKey;

	protected function setUp(): void
	{
		parent::setUp();
		$seed = hash('sha256', 'projectcheck-pc2-test-signing-v1', true);
		$kp = sodium_crypto_sign_seed_keypair($seed);
		$this->secretKey = sodium_crypto_sign_secretkey($kp);
		putenv('DC_VENDOR_PUBLIC_KEY_B64=' . VendorPublicKey::base64urlEncode(sodium_crypto_sign_publickey($kp)));
		putenv('DC_ALLOW_VENDOR_KEY_OVERRIDE=1');
		if (!defined('PHPUNIT_RUNNING')) {
			define('PHPUNIT_RUNNING', true);
		}
	}

	protected function tearDown(): void
	{
		putenv('DC_VENDOR_PUBLIC_KEY_B64');
		putenv('DC_ALLOW_VENDOR_KEY_OVERRIDE');
		parent::tearDown();
	}

	/** @param array{states?: ?LicenseState&\stdClass} $capture */
	private function service(
		IDBConnection $db,
		LicenseStateMapper $states,
		MobileSeatMapper $seats,
	): LicenseService {
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_765_000_000);
		$time->method('getDateTime')->willReturn(new \DateTime('2026-12-10T00:00:00Z'));
		$locking = $this->createMock(ILockingProvider::class);
		return new LicenseService(
			$db,
			$states,
			$seats,
			$time,
			$this->createMock(IUserManager::class),
			$locking,
		);
	}

	private function mint(string $validUntil): string
	{
		$payload = [
			'v' => 2,
			'product' => 'dutycheck',
			'customerId' => 'acme-corp',
			'issuedAt' => '2026-01-01',
			'validUntil' => $validUntil,
			'mobileSeats' => 5,
		];
		$bytes = Dty2Codec::canonicalJson($payload);
		$sig = sodium_crypto_sign_detached($bytes, $this->secretKey);
		return 'DTY2.' . VendorPublicKey::base64urlEncode($bytes) . '.' . VendorPublicKey::base64urlEncode($sig);
	}

	/**
	 * @return array{0: LicenseService, 1: callable(): ?LicenseState}
	 */
	private function applyHarness(bool $expectInsert): array
	{
		$persisted = null;
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('beginTransaction');
		$db->expects(self::once())->method('commit');
		$db->expects(self::never())->method('rollBack');
		$states = $this->createMock(LicenseStateMapper::class);
		$states->expects($expectInsert ? self::once() : self::never())->method('deleteAll');
		if ($expectInsert) {
			$states->expects(self::once())->method('insert')->willReturnCallback(
				static function (LicenseState $state) use (&$persisted): LicenseState {
					$persisted = $state;
					return $state;
				},
			);
		}
		$states->method('findSingleton')->willReturnCallback(static function () use (&$persisted): ?LicenseState {
			return $persisted;
		});
		$seats = $this->createMock(MobileSeatMapper::class);
		$seats->method('countAll')->willReturn(0);
		return [
			$this->service($db, $states, $seats),
			static function () use (&$persisted): ?LicenseState {
				return $persisted;
			},
		];
	}

	public function testApplyValidLicenseReturnsSharedSuccessEnvelopeAfterPersisting(): void
	{
		[$service, $persisted] = $this->applyHarness(true);
		$out = $service->apply('admin', $this->mint('2099-12-31'));

		self::assertTrue($out['ok'], 'shared license-page success predicate');
		self::assertSame('valid', $out['license']['state']);
		self::assertTrue($out['license']['valid']);
		self::assertSame($out['license'], $out['licenseStatus']);
		self::assertSame('acme-corp', $persisted()?->getCustomerId(), 'durable row captured for insert');
		self::assertSame('acme-corp', $out['state']['customerId']);
		self::assertNotEmpty($out['envelope']['payloadB64']);
	}

	public function testApplyExpiredGenuineLicensePersistsAndLabelsExpired(): void
	{
		[$service, $persisted] = $this->applyHarness(true);
		$out = $service->apply('admin', $this->mint('2026-01-02'));

		self::assertTrue($out['ok']);
		self::assertSame('expired', $out['license']['state']);
		self::assertFalse($out['license']['valid']);
		self::assertFalse($out['state']['valid']);
		self::assertSame('2026-01-02', $persisted()?->getValidUntil(), 'expired genuine key is still the persisted truth');
	}

	public function testRemoveReturnsSharedSuccessEnvelopeAfterDeletingLicenseAndSeats(): void
	{
		$db = $this->createMock(IDBConnection::class);
		$db->expects(self::once())->method('beginTransaction');
		$db->expects(self::once())->method('commit');
		$states = $this->createMock(LicenseStateMapper::class);
		$states->expects(self::once())->method('deleteAll');
		$states->method('findSingleton')->willReturn(null);
		$seats = $this->createMock(MobileSeatMapper::class);
		$seats->expects(self::once())->method('deleteAll');
		$seats->method('countAll')->willReturn(0);

		$out = $this->service($db, $states, $seats)->remove();
		self::assertTrue($out['ok']);
		self::assertSame('missing', $out['license']['state']);
		self::assertNull($out['state']);
		self::assertNull($out['envelope']);
	}
}
