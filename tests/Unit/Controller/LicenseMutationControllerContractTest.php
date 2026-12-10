<?php

declare(strict_types=1);

namespace OCA\DutyCheck\Tests\Unit\Controller;

use OCA\DutyCheck\Controller\LicenseController;
use OCA\DutyCheck\Exception\LicenseException;
use OCA\DutyCheck\Service\AccessControlService;
use OCA\DutyCheck\Service\LicenseService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Controller-level mutation contract: admins receive the shared success
 * envelope verbatim after committed writes, while validation failures stay
 * actionable and never masquerade as successful saves.
 */
final class LicenseMutationControllerContractTest extends TestCase
{
	private function controller(LicenseService $license, array $params): LicenseController
	{
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $key, $default = null) => $params[$key] ?? $default
		);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('admin');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$access = $this->createMock(AccessControlService::class);
		$access->method('isAppAdmin')->with('admin')->willReturn(true);
		return new LicenseController('dutycheck', $request, $access, $license, $session);
	}

	public function testApplyReturnsCommittedSharedSuccessEnvelope(): void
	{
		$payload = [
			'ok' => true,
			'license' => ['state' => 'valid', 'valid' => true, 'customerId' => 'acme-corp'],
			'licenseStatus' => ['state' => 'valid', 'valid' => true, 'customerId' => 'acme-corp'],
			'state' => ['customerId' => 'acme-corp', 'valid' => true],
			'seats' => ['assigned' => 0, 'limit' => 5],
			'envelope' => ['format' => 'DTY2', 'payloadB64' => 'x', 'signatureB64' => 'y'],
			'mobileAppStatus' => 'available',
		];
		$license = $this->createMock(LicenseService::class);
		$license->expects(self::once())->method('apply')->with('admin', 'DTY2.good')->willReturn($payload);

		$res = $this->controller($license, ['key' => 'DTY2.good'])->apply();
		self::assertSame(200, $res->getStatus());
		self::assertSame($payload, $res->getData());
		self::assertTrue($res->getData()['ok']);
		self::assertSame('valid', $res->getData()['license']['state']);
	}

	public function testApplyExpiredCommittedLicenseKeepsExpiredStateActionable(): void
	{
		$payload = [
			'ok' => true,
			'license' => ['state' => 'expired', 'valid' => false, 'validUntil' => '2026-01-02'],
			'licenseStatus' => ['state' => 'expired', 'valid' => false, 'validUntil' => '2026-01-02'],
			'state' => ['valid' => false, 'validUntil' => '2026-01-02'],
			'seats' => ['assigned' => 0, 'limit' => 5],
			'envelope' => null,
			'mobileAppStatus' => 'available',
		];
		$license = $this->createMock(LicenseService::class);
		$license->method('apply')->willReturn($payload);

		$res = $this->controller($license, ['key' => 'DTY2.expired'])->apply();
		self::assertSame(200, $res->getStatus());
		self::assertTrue($res->getData()['ok']);
		self::assertSame('expired', $res->getData()['license']['state']);
		self::assertFalse($res->getData()['license']['valid']);
	}

	public function testInvalidKeyErrorIsExplicitActionableAndNotSuccess(): void
	{
		$license = $this->createMock(LicenseService::class);
		$license->expects(self::once())->method('apply')
			->willThrowException(new LicenseException('license_invalid', 'License key is invalid or corrupted', 422));

		$res = $this->controller($license, ['key' => 'garbage'])->apply();
		self::assertSame(422, $res->getStatus());
		$data = $res->getData();
		self::assertFalse($data['ok']);
		self::assertSame('license_invalid', $data['error']);
		self::assertSame('License key is invalid or corrupted', $data['message']);
		self::assertArrayNotHasKey('license', $data);
	}

	public function testBlankKeyIsRejectedBeforeServiceMutation(): void
	{
		$license = $this->createMock(LicenseService::class);
		$license->expects(self::never())->method('apply');
		$res = $this->controller($license, ['key' => '   '])->apply();
		self::assertSame(422, $res->getStatus());
		self::assertFalse($res->getData()['ok']);
		self::assertSame('license_invalid', $res->getData()['error']);
	}
}
