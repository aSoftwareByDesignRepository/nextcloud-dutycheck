<?php

declare(strict_types=1);

namespace OCA\DutyCheck\Controller;

use OCA\DutyCheck\Exception\LicenseException;
use OCA\DutyCheck\Service\AccessControlService;
use OCA\DutyCheck\Service\LicenseService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\L10N\IFactory;

class LicenseController extends Controller
{
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly AccessControlService $access,
		private readonly LicenseService $license,
		private readonly IUserSession $userSession,
		private readonly ?IFactory $l10nFactory = null,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function show(): JSONResponse
	{
		try {
			$this->requireAppAdmin();
			return new JSONResponse($this->license->status());
		} catch (LicenseException $e) {
			return $this->fromLicenseException($e);
		}
	}

	#[NoAdminRequired]
	public function apply(): JSONResponse
	{
		try {
			$uid = $this->requireAppAdmin();
			$key = $this->request->getParam('key');
			if (!is_string($key) || trim($key) === '') {
				return new JSONResponse([
					'ok' => false,
					'error' => 'license_invalid',
					'message' => $this->t('A license key is required.'),
				], Http::STATUS_UNPROCESSABLE_ENTITY);
			}
			return new JSONResponse($this->license->apply($uid, $key));
		} catch (LicenseException $e) {
			return $this->fromLicenseException($e);
		}
	}

	#[NoAdminRequired]
	public function remove(): JSONResponse
	{
		try {
			$this->requireAppAdmin();
			return new JSONResponse($this->license->remove());
		} catch (LicenseException $e) {
			return $this->fromLicenseException($e);
		}
	}

	#[NoAdminRequired]
	public function seats(): JSONResponse
	{
		try {
			$this->requireAppAdmin();
			$limit = (int)$this->request->getParam('limit', 50);
			$offset = (int)$this->request->getParam('offset', 0);
			return new JSONResponse($this->license->listSeats($limit, $offset));
		} catch (LicenseException $e) {
			return $this->fromLicenseException($e);
		}
	}

	#[NoAdminRequired]
	public function assignSeat(): JSONResponse
	{
		try {
			$uid = $this->requireAppAdmin();
			$result = $this->license->assignSeat($uid, $this->request->getParam('userId'));
			return new JSONResponse(
				['ok' => true, 'seat' => $result['seat'], 'created' => !empty($result['created'])],
				$result['created'] ? Http::STATUS_CREATED : Http::STATUS_OK,
			);
		} catch (LicenseException $e) {
			return $this->fromLicenseException($e);
		}
	}

	#[NoAdminRequired]
	public function removeSeat(string $uid): JSONResponse
	{
		try {
			$this->requireAppAdmin();
			$this->license->removeSeat($uid);
			return new JSONResponse(['deleted' => true]);
		} catch (LicenseException $e) {
			return $this->fromLicenseException($e);
		}
	}

	/**
	 * POST form of removeSeat for clients that cannot send DELETE
	 * (the shared license page posts {userId} to /api/license/seats/remove).
	 */
	#[NoAdminRequired]
	public function removeSeatPost(): JSONResponse
	{
		try {
			$this->requireAppAdmin();
			$uid = (string)$this->request->getParam('userId', '');
			$this->license->removeSeat($uid);
			return new JSONResponse(['ok' => true, 'deleted' => true]);
		} catch (LicenseException $e) {
			return $this->fromLicenseException($e);
		}
	}

	/**
	 * Directory search for seat assignment (app admins only).
	 * Returns `{ ok: true, items: [...] }` — the contract the shared license page expects.
	 */
	#[NoAdminRequired]
	public function searchUsers(): JSONResponse
	{
		try {
			$this->requireAppAdmin();
			$q = trim((string)$this->request->getParam('q', $this->request->getParam('query', '')));
			$limit = (int)$this->request->getParam('limit', 25);
			return new JSONResponse([
				'ok' => true,
				'items' => $this->license->searchUsersForSeats($q, $limit),
			]);
		} catch (LicenseException $e) {
			return $this->fromLicenseException($e);
		}
	}

	private function requireAppAdmin(): string
	{
		$user = $this->userSession->getUser();
		$uid = $user?->getUID() ?? '';
		if ($uid === '' || !$this->access->isAppAdmin($uid)) {
			throw new LicenseException('access_denied', 'App admin required.', 403);
		}
		return $uid;
	}

	private function l10n(): ?IL10N
	{
		return $this->l10nFactory?->get('dutycheck');
	}

	/**
	 * Catalog msgid → request-locale text, English fallback when the factory
	 * is unavailable (test stubs, older wiring).
	 *
	 * @param list<string> $params
	 */
	private function t(string $msgid, array $params = []): string
	{
		$l = $this->l10n();
		if ($l !== null) {
			return $l->t($msgid, $params);
		}
		return $params === [] ? $msgid : vsprintf($msgid, $params);
	}

	private function fromLicenseException(LicenseException $e): JSONResponse
	{
		return new JSONResponse([
			'ok' => false,
			'error' => $e->getErrorCode(),
			'message' => $this->t($e->getMessage()),
		], $e->getHttpStatus());
	}
}
