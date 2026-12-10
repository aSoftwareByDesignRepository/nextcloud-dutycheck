<?php

declare(strict_types=1);

namespace OCA\DutyCheck\Controller;

use OCA\DutyCheck\AppInfo\Application;
use OCA\DutyCheck\Exception\AppAccessDeniedException;
use OCA\DutyCheck\Exception\ConflictAckRequiredException;
use OCA\DutyCheck\Exception\IntegrationLegacyConflictException;
use OCA\DutyCheck\Service\AccessControlService;
use OCP\AppFramework\Http\DataResponse;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Maps exceptions from access checks and roster validation to JSON {@see DataResponse} bodies.
 */
final class ApiJsonErrorResponse
{
	public static function fromThrowable(Throwable $e): DataResponse
	{
		if ($e instanceof AppAccessDeniedException) {
			$reason = $e->getDenialReason();
			$code = match ($reason) {
				AccessControlService::DENIAL_INSUFFICIENT_ROLE => 'INSUFFICIENT_ROLE',
				AccessControlService::DENIAL_EMPLOYEE_NOT_LINKED => 'EMPLOYEE_RECORD_LINK_REQUIRED',
				default => 'access_denied',
			};
			return new DataResponse(['ok' => false, 'error' => ['code' => $code]], 403);
		}
		if ($e instanceof ConflictAckRequiredException) {
			return new DataResponse([
				'ok' => false,
				'error' => [
					'code' => 'CONFLICT_ACK_REQUIRED',
					'conflicts' => $e->getConflicts(),
				],
			], 409);
		}
		if ($e instanceof IntegrationLegacyConflictException) {
			return new DataResponse([
				'ok' => false,
				'error' => [
					'code' => 'INTEGRATION_LEGACY_CONFLICT',
					'legacyAbsenceCount' => $e->getLegacyAbsenceCount(),
				],
			], 422);
		}
		if ($e instanceof \OCA\DutyCheck\Exception\PeriodOverlapException) {
			return new DataResponse([
				'ok' => false,
				'error' => [
					'code' => 'PERIOD_OVERLAP',
					'overlaps' => $e->getOverlaps(),
				],
			], 409);
		}
		if ($e instanceof \RuntimeException) {
			$msg = $e->getMessage();
			if ($msg === 'not_authenticated') {
				return new DataResponse(['ok' => false, 'error' => ['code' => 'NOT_AUTHENTICATED']], 401);
			}
			if ($msg === 'access_denied') {
				return new DataResponse(['ok' => false, 'error' => ['code' => 'access_denied']], 403);
			}
			// Do not map arbitrary RuntimeExceptions to a role error — that masks server faults.
			self::logUnexpected($e);
			return new DataResponse(['ok' => false, 'error' => ['code' => 'INTERNAL_ERROR']], 500);
		}
		if ($e instanceof \InvalidArgumentException) {
			$errorCode = $e->getMessage();
			$body = ['ok' => false, 'error' => ['code' => $errorCode]];
			// Field-level errors (api-security-patterns §5): the client maps
			// the field name to aria-invalid + an inline .dc-field-error.
			if ($errorCode === 'WEEKLY_TARGET_RANGE') {
				$body['error']['fields'] = ['weeklyTargetHours' => 'WEEKLY_TARGET_RANGE'];
			}
			return new DataResponse(
				$body,
				self::statusForInvalidArgument($errorCode),
			);
		}

		self::logUnexpected($e);
		return new DataResponse(['ok' => false, 'error' => ['code' => 'INTERNAL_ERROR']], 500);
	}

	public static function statusForInvalidArgument(string $errorCode): int
	{
		return match ($errorCode) {
			'SCHEMA_NOT_READY' => 503,
			'PERIOD_NOT_FOUND', 'ABSENCE_NOT_FOUND', 'EMPLOYEE_LINK_NOT_FOUND', 'CONFLICT_NOT_FOUND', 'EMPLOYEE_NOT_FOUND', 'ASSIGNMENT_NOT_FOUND', 'TEMPLATE_NOT_FOUND', 'SWAP_NOT_FOUND', 'OPEN_SHIFT_NOT_FOUND', 'PATTERN_NOT_FOUND', 'PREFERENCE_NOT_FOUND', 'BLACKOUT_NOT_FOUND', 'COMPANY_NOT_FOUND', 'LOCATION_NOT_FOUND', 'NOT_FOUND', 'QUALIFICATION_NOT_FOUND', 'EMPLOYEE_QUALIFICATION_NOT_FOUND', 'ROTATION_ASSIGNMENT_NOT_FOUND', 'STANDBY_CATEGORY_NOT_FOUND' => 404,
			'SNAPSHOT_HASH_MISMATCH' => 500,
			'PERIOD_NOT_OPEN', 'PERIOD_NOT_PUBLISHED', 'ASSIGNMENT_CANCELLED', 'ASSIGNMENT_OVERLAP', 'SWAP_CONFLICT', 'SWAP_ALREADY_PENDING', 'OPEN_SHIFT_CONFLICT', 'OPEN_SHIFT_NOT_OPEN', 'ASSIGNMENT_DUPLICATE_SLOT', 'ABSENCE_CONFLICT', 'PERIOD_HAS_HARD_CONFLICTS', 'ABSENCE_OVERLAP', 'EQUAL_DUTY_TIMES', 'INVALID_SHIFT_LENGTH', 'DATE_OUTSIDE_PERIOD', 'QUALIFICATION_MISSING', 'QUALIFICATION_NAME_INVALID', 'QUALIFICATION_NAME_EXISTS', 'INVALID_EXPIRY_DATE', 'INVALID_CONFLICT_POLICY', 'TEMPLATE_NAME_INVALID', 'HR_EXPORT_DISABLED',
			'STANDBY_DISABLED', 'STANDBY_ABSENCE_CONFLICT', 'STANDBY_SHIFT_COLLISION', 'STANDBY_BREAK_FORBIDDEN', 'STANDBY_CATEGORY_INVALID', 'INVALID_KIND', 'INVALID_RESPONSE_TIME', 'KIND_IMMUTABLE', 'STANDBY_CATEGORY_IN_USE', 'STANDBY_ACKNOWLEDGE_DISABLED',
			'CYCLE_WEEKS_UNSUPPORTED', 'PATTERN_NAME_CONFLICT', 'PATTERN_NAME_INVALID', 'PATTERN_INACTIVE', 'INVALID_BOOLEAN', 'SUGGEST_PERIOD_NOT_OPEN', 'SUGGEST_LOCATION_REQUIRED', 'PEER_VISIBILITY_DISABLED', 'PREFERENCE_CONFLICT', 'PREFERENCES_DISABLED', 'PREFERENCE_BAND_INVALID', 'PREFERENCE_MASK_INVALID', 'PREFERENCE_DATE_RANGE_INVALID', 'BLACKOUT_OVERLAP', 'BLACKOUT_PAST_READONLY', 'SWAP_ABSENCE_CONFLICT', 'SWAP_QUALIFICATION', 'SWAP_CROSS_LOCATION_FORBIDDEN', 'SWAP_NO_COUNTERPARTY', 'SWAP_SAME_EMPLOYEE', 'BLACKOUTS_DISABLED', 'BLACKOUT_CONFLICT', 'BLACKOUT_LABEL_INVALID', 'BLACKOUT_RANGE_INVALID', 'BLACKOUT_SPAN_EXCEEDED', 'BLACKOUT_HORIZON_EXCEEDED', 'BLACKOUT_DATETIME_INVALID', 'BLACKOUT_DATE_INVALID', 'ROTATION_DISABLED', 'INVALID_ANCHOR_DATE', 'TODAY_BOARD_DISABLED', 'INVALID_TEAM_WEEK_QUERY', 'WEEK_START_INVALID', 'INVALID_VALID_TO', 'INVALID_DATE_RANGE', 'PREFERENCE_DATE_INVALID', 'DATE_INVALID', 'REASON_TOO_LONG' => 422,
			'REASON_TOO_SHORT', 'CONFLICT_RESOLVED' => 422,
			'WEEKLY_TARGET_RANGE' => 422,
			'PERIOD_STATUS_CONFLICT', 'ABSENCE_STATUS_CONFLICT', 'STALE_VERSION', 'ASSIGNMENT_TRANSFER_STALE', 'CONFLICT_ACK_STALE', 'SUGGEST_IN_PROGRESS', 'SWAP_NOT_PENDING', 'SETTINGS_CONFLICT', 'STANDBY_OVERLAP', 'PERIOD_NOT_DELETABLE' => 409,
			'RATE_LIMITED' => 429,
			'EXPECTED_VERSION_REQUIRED' => 422,
			'FORBIDDEN', 'COMPANY_MISMATCH', 'COMPANY_MEMBERSHIP_REQUIRED', 'LOCATION_OUT_OF_SCOPE' => 403,
			'INTEGRATION_ABSENCE_READONLY' => 403,
			'INTEGRATION_LEGACY_CONFLICT' => 422,
			'INTEGRATION_AT_UNKNOWN_ENUM' => 422,
			'INTEGRATION_PURGE_BLOCKED' => 409,
			'INTEGRATION_DETECTION_FLAPPING' => 409,
			'INTEGRATION_PII_JUSTIFICATION_REQUIRED' => 400,
			'TCK_ROUND_ID_INVALID' => 422,
			'INTEGRATION_PEER_NOT_INSTALLED', 'INTEGRATION_PEER_DISABLED', 'INTEGRATION_PEER_VERSION' => 400,
			'INTEGRATION_PUBLISH_STALE' => 409,
			default => 400,
		};
	}

	private static function logUnexpected(Throwable $e): void
	{
		try {
			$logger = Server::get(LoggerInterface::class);
			$logger->error(
				'DutyCheck API unhandled error: ' . $e->getMessage(),
				[
					'app' => Application::APP_ID,
					'exception' => $e,
				],
			);
		} catch (Throwable) {
			// Logging must never break the JSON error response.
		}
	}
}
