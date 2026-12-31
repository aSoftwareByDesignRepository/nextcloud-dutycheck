<?php

declare(strict_types=1);

namespace OCA\DutyCheck\AppInfo;

use OCP\Lock\ILockingProvider;
use OCP\Files\IRootFolder;
use OCP\App\IAppManager;
use OCA\DutyCheck\Service\UpgradeBackupService;
use OCA\DutyCheck\Repair\BackupBeforeUpdate;
use OCA\DutyCheck\Integration\ArbeitszeitCheckAbsenceReader;
use OCA\DutyCheck\Listener\TourCheckRoundLinkListener;
use OCA\DutyCheck\Listener\UserDeletedListener;
use OCA\DutyCheck\Integration\ArbeitszeitCheckIntegrationService;
use OCA\DutyCheck\Integration\IArbeitszeitCheckAbsenceReader;
use OCA\DutyCheck\Integration\IArbeitszeitCheckIntegration;
use OCA\DutyCheck\Integration\IntegrationSyncRateLimiter;
use OCA\DutyCheck\Command\ReconcileArbeitszeitCheckMirrorCommand;
use OCA\DutyCheck\Repair\EnsureDutyCheckSchema;
use OCA\DutyCheck\Repair\UninstallDropTables;
use OCA\DutyCheck\Repair\EnsureAgentTables;
use OCA\DutyCheck\Repair\UninstallAgentTables;
use OCA\DutyCheck\Middleware\AppAccessMiddleware;
use OCA\DutyCheck\Middleware\ClientLicenseMiddleware;
use OCA\DutyCheck\Middleware\SessionCsrfMiddleware;
use OCA\DutyCheck\Service\AccessControlService;
use OCA\DutyCheck\Support\NavGate;
use OCA\DutyCheck\Service\ApiRateLimitService;
use OCA\DutyCheck\Service\ConflictPolicyService;
use OCA\DutyCheck\Service\CsrfTokenValidator;
use OCA\DutyCheck\Service\IconCatalog;
use OCA\DutyCheck\Service\InstanceBrandService;
use OCA\DutyCheck\Service\LicenseService;
use OCA\DutyCheck\Service\LocaleFormatService;
use OCA\DutyCheck\Service\MobileGateService;
use OCA\DutyCheck\Service\OpenShiftService;
use OCA\DutyCheck\Service\PlanningDefaultsService;
use OCA\DutyCheck\Service\PlannerLocationScopeService;
use OCA\DutyCheck\Service\PublishNotificationService;
use OCA\DutyCheck\Integration\MaintenanceCheckOnDutyReader;
use OCA\DutyCheck\Service\QualificationService;
use OCA\DutyCheck\Service\RosterCsvFormatter;
use OCA\DutyCheck\Service\RosterService;
use OCA\DutyCheck\Service\ShiftTemplateService;
use OCA\DutyCheck\Service\SnapshotRetentionService;
use OCA\DutyCheck\Service\AvailabilityBlackoutService;
use OCA\DutyCheck\Service\Contract\EffectiveTargetHoursFacade;
use OCA\DutyCheck\Service\EffectiveTargetHoursFacadeService;
use OCA\DutyCheck\Service\PeerRosterService;
use OCA\DutyCheck\Service\PeriodLockService;
use OCA\DutyCheck\Service\PushQuietHoursService;
use OCA\DutyCheck\Service\RotationAnchorService;
use OCA\DutyCheck\Service\RotationPatternService;
use OCA\DutyCheck\Service\RotationSuggestService;
use OCA\DutyCheck\Service\SelfServiceSettingsService;
use OCA\DutyCheck\Service\ShiftPreferenceService;
use OCA\DutyCheck\Service\SollDiagnosticsService;
use OCA\DutyCheck\Service\SwapService;
use OCA\DutyCheck\Service\ThresholdApproachNotifier;
use OCA\DutyCheck\Service\TimezoneCatalog;
use OCA\DutyCheck\Service\TodayBoardService;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\INavigationManager;
use OCP\L10N\IFactory;
use OCP\User\Events\UserDeletedEvent;
use OCA\DutyCheck\Repair\VerifyDeployedTree;

class Application extends App implements IBootstrap
{
	public const APP_ID = 'dutycheck';

	public function __construct()
	{
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void
	{
		$context->registerService(VerifyDeployedTree::class, function ($c): VerifyDeployedTree {
			return new VerifyDeployedTree();
		});
		$context->registerService(AccessControlService::class, function ($c): AccessControlService {
			return new AccessControlService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\OCP\IUserSession::class),
			);
		});
		$context->registerService(InstanceBrandService::class, function ($c): InstanceBrandService {
			return new InstanceBrandService($c->query(\OCP\IConfig::class));
		});
		$context->registerService(AppAccessMiddleware::class, function ($c): AppAccessMiddleware {
			return new AppAccessMiddleware(
				$c->query(\OCP\IUserSession::class),
				$c->query(AccessControlService::class),
				$c->query(\OCP\IRequest::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\OCP\L10N\IFactory::class),
				$c->query(InstanceBrandService::class),
			);
		});
		$context->registerService(LocaleFormatService::class, function ($c): LocaleFormatService {
			return new LocaleFormatService(
				$c->query(\OCP\L10N\IFactory::class),
				$c->query(\OCP\IDateTimeFormatter::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(\OCP\IDateTimeZone::class),
			);
		});
		$context->registerService(TimezoneCatalog::class, fn () => new TimezoneCatalog());
		$context->registerService(IconCatalog::class, fn () => new IconCatalog());
		$context->registerService(ArbeitszeitCheckAbsenceReader::class, function ($c): ArbeitszeitCheckAbsenceReader {
			return new ArbeitszeitCheckAbsenceReader(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerServiceAlias(IArbeitszeitCheckAbsenceReader::class, ArbeitszeitCheckAbsenceReader::class);
		$context->registerService(ArbeitszeitCheckIntegrationService::class, function ($c): ArbeitszeitCheckIntegrationService {
			return new ArbeitszeitCheckIntegrationService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\App\IAppManager::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(IArbeitszeitCheckAbsenceReader::class),
				$c->query(ILockingProvider::class),
			);
		});
		$context->registerServiceAlias(IArbeitszeitCheckIntegration::class, ArbeitszeitCheckIntegrationService::class);
		$context->registerService(IntegrationSyncRateLimiter::class, function ($c): IntegrationSyncRateLimiter {
			return new IntegrationSyncRateLimiter(
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(ILockingProvider::class),
			);
		});
		$context->registerService(ReconcileArbeitszeitCheckMirrorCommand::class, function ($c): ReconcileArbeitszeitCheckMirrorCommand {
			return new ReconcileArbeitszeitCheckMirrorCommand(
				$c->query(IArbeitszeitCheckIntegration::class),
				$c->query(IntegrationSyncRateLimiter::class),
			);
		});
		$context->registerService(PlanningDefaultsService::class, function ($c): PlanningDefaultsService {
			return new PlanningDefaultsService(
				$c->query(\OCP\IConfig::class),
			);
		});
		$context->registerService(ConflictPolicyService::class, function ($c): ConflictPolicyService {
			return new ConflictPolicyService(
				$c->query(\OCP\IDBConnection::class),
			);
		});
		$context->registerService(\OCA\DutyCheck\Db\LicenseStateMapper::class, function ($c): \OCA\DutyCheck\Db\LicenseStateMapper {
			return new \OCA\DutyCheck\Db\LicenseStateMapper($c->query(\OCP\IDBConnection::class));
		});
		$context->registerService(\OCA\DutyCheck\Db\MobileSeatMapper::class, function ($c): \OCA\DutyCheck\Db\MobileSeatMapper {
			return new \OCA\DutyCheck\Db\MobileSeatMapper($c->query(\OCP\IDBConnection::class));
		});
		$context->registerService(LicenseService::class, function ($c): LicenseService {
			return new LicenseService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Db\LicenseStateMapper::class),
				$c->query(\OCA\DutyCheck\Db\MobileSeatMapper::class),
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(ILockingProvider::class),
			);
		});
		$context->registerService(MobileGateService::class, function ($c): MobileGateService {
			return new MobileGateService(
				$c->query(LicenseService::class),
				$c->query(IArbeitszeitCheckIntegration::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(IAppManager::class),
			);
		});
		$context->registerService(\OCA\DutyCheck\Activity\Provider::class, function ($c): \OCA\DutyCheck\Activity\Provider {
			return new \OCA\DutyCheck\Activity\Provider(
				$c->query(IFactory::class),
				$c->query(\OCP\IURLGenerator::class),
			);
		});
		$context->registerService(PublishNotificationService::class, function ($c): PublishNotificationService {
			return new PublishNotificationService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\Notification\IManager::class),
				$c->query(\OCP\Activity\IManager::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(IFactory::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(PushQuietHoursService::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
			);
		});
		$context->registerService(\OCA\DutyCheck\Service\LateChangeNotificationService::class, function ($c): \OCA\DutyCheck\Service\LateChangeNotificationService {
			return new \OCA\DutyCheck\Service\LateChangeNotificationService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\Notification\IManager::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(PushQuietHoursService::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
			);
		});
		$context->registerService(\OCA\DutyCheck\Service\CompanyService::class, function ($c): \OCA\DutyCheck\Service\CompanyService {
			return new \OCA\DutyCheck\Service\CompanyService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(ShiftTemplateService::class, function ($c): ShiftTemplateService {
			return new ShiftTemplateService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
			);
		});
		$context->registerService(QualificationService::class, function ($c): QualificationService {
			return new QualificationService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
			);
		});
		$context->registerService(ThresholdApproachNotifier::class, function ($c): ThresholdApproachNotifier {
			return new ThresholdApproachNotifier(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(ConflictPolicyService::class),
				$c->query(\OCP\Notification\IManager::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(SnapshotRetentionService::class, function ($c): SnapshotRetentionService {
			return new SnapshotRetentionService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\DutyCheck\Service\RosterMinutesExportService::class, function ($c): \OCA\DutyCheck\Service\RosterMinutesExportService {
			return new \OCA\DutyCheck\Service\RosterMinutesExportService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
			);
		});
		$context->registerService(MaintenanceCheckOnDutyReader::class, function ($c): MaintenanceCheckOnDutyReader {
			return new MaintenanceCheckOnDutyReader(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(IAppManager::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
			);
		});
		$context->registerService(RosterService::class, function ($c): RosterService {
			return new RosterService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(IArbeitszeitCheckIntegration::class),
				$c->query(TimezoneCatalog::class),
				$c->query(PlanningDefaultsService::class),
				$c->query(ConflictPolicyService::class),
				$c->query(PublishNotificationService::class),
				$c->query(QualificationService::class),
				$c->query(ThresholdApproachNotifier::class),
				$c->query(\OCA\DutyCheck\Service\LateChangeNotificationService::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(AvailabilityBlackoutService::class),
				$c->query(PlannerLocationScopeService::class),
				$c->query(ApiRateLimitService::class),
				$c->query(PeriodLockService::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(\OCA\DutyCheck\Service\StandbyCategoryService::class),
				$c->query(\OCA\DutyCheck\Service\TckRoundLinkService::class),
			);
		});
		$context->registerService(\OCA\DutyCheck\Service\StandbyCategoryService::class, function ($c): \OCA\DutyCheck\Service\StandbyCategoryService {
			return new \OCA\DutyCheck\Service\StandbyCategoryService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
			);
		});
		$context->registerService(SwapService::class, function ($c): SwapService {
			return new SwapService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(RosterService::class),
				$c->query(\OCP\Notification\IManager::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(QualificationService::class),
				$c->query(PushQuietHoursService::class),
				$c->query(PeriodLockService::class),
				$c->query(PlannerLocationScopeService::class),
			);
		});
		$context->registerService(SelfServiceSettingsService::class, function ($c): SelfServiceSettingsService {
			return new SelfServiceSettingsService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(AccessControlService::class),
			);
		});
		$context->registerService(RotationAnchorService::class, fn (): RotationAnchorService => new RotationAnchorService());
		$context->registerService(\OCA\DutyCheck\Service\WeekOverviewService::class, function ($c): \OCA\DutyCheck\Service\WeekOverviewService {
			return new \OCA\DutyCheck\Service\WeekOverviewService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(ApiRateLimitService::class),
				$c->query(RotationAnchorService::class),
				$c->query(\OCP\IL10N::class),
			);
		});
		$context->registerService(PeriodLockService::class, function ($c): PeriodLockService {
			return new PeriodLockService($c->query(\OCP\IDBConnection::class));
		});
		$context->registerService(ApiRateLimitService::class, function ($c): ApiRateLimitService {
			return new ApiRateLimitService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(PeriodLockService::class),
			);
		});
		$context->registerService(RotationPatternService::class, function ($c): RotationPatternService {
			return new RotationPatternService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(RotationAnchorService::class),
				$c->query(PeriodLockService::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(RotationSuggestService::class, function ($c): RotationSuggestService {
			return new RotationSuggestService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(RosterService::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(RotationAnchorService::class),
				$c->query(RotationPatternService::class),
				$c->query(PeriodLockService::class),
				$c->query(AvailabilityBlackoutService::class),
				$c->query(ApiRateLimitService::class),
				$c->query(PlanningDefaultsService::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(ShiftPreferenceService::class, function ($c): ShiftPreferenceService {
			return new ShiftPreferenceService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(AccessControlService::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(PeriodLockService::class),
			);
		});
		$context->registerService(AvailabilityBlackoutService::class, function ($c): AvailabilityBlackoutService {
			return new AvailabilityBlackoutService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(AccessControlService::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(PeriodLockService::class),
				$c->query(PlannerLocationScopeService::class),
				$c->query(IFactory::class),
			);
		});
		$context->registerService(PeerRosterService::class, function ($c): PeerRosterService {
			return new PeerRosterService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(SelfServiceSettingsService::class),
			);
		});
		$context->registerService(TodayBoardService::class, function ($c): TodayBoardService {
			return new TodayBoardService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(AccessControlService::class),
				$c->query(PlannerLocationScopeService::class),
				$c->query(SelfServiceSettingsService::class),
			);
		});
		$context->registerService(EffectiveTargetHoursFacadeService::class, function ($c): EffectiveTargetHoursFacadeService {
			return new EffectiveTargetHoursFacadeService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(RotationAnchorService::class),
			);
		});
		$context->registerServiceAlias(EffectiveTargetHoursFacade::class, EffectiveTargetHoursFacadeService::class);
		$context->registerService('dutycheck.effective_target_hours_facade', function ($c): EffectiveTargetHoursFacade {
			return $c->query(EffectiveTargetHoursFacade::class);
		});
		$context->registerService(PushQuietHoursService::class, function ($c): PushQuietHoursService {
			return new PushQuietHoursService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(\OCP\Notification\IManager::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(SollDiagnosticsService::class, function ($c): SollDiagnosticsService {
			return new SollDiagnosticsService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(AccessControlService::class),
				$c->query(RotationAnchorService::class),
				$c->query(EffectiveTargetHoursFacade::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
			);
		});
		$context->registerService(OpenShiftService::class, function ($c): OpenShiftService {
			return new OpenShiftService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(RosterService::class),
				$c->query(\OCA\DutyCheck\Service\CompanyService::class),
				$c->query(SelfServiceSettingsService::class),
				$c->query(PlanningDefaultsService::class),
			);
		});
		$context->registerService(PlannerLocationScopeService::class, function ($c): PlannerLocationScopeService {
			return new PlannerLocationScopeService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(AccessControlService::class),
			);
		});
		$context->registerService(RosterCsvFormatter::class, function ($c): RosterCsvFormatter {
			return new RosterCsvFormatter(
				$c->query(IFactory::class)->get(self::APP_ID),
			);
		});
		$context->registerService(ClientLicenseMiddleware::class, function ($c): ClientLicenseMiddleware {
			return new ClientLicenseMiddleware(
				$c->query(\OCP\IRequest::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(LicenseService::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(CsrfTokenValidator::class, function ($c): CsrfTokenValidator {
			return new CsrfTokenValidator(
				$c->query(\OC\Security\CSRF\CsrfTokenManager::class),
			);
		});
		$context->registerService(SessionCsrfMiddleware::class, function ($c): SessionCsrfMiddleware {
			return new SessionCsrfMiddleware(
				$c->query(\OCP\IRequest::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(CsrfTokenValidator::class),
			);
		});

		// ── Config & data transfer (test → production) ──────────────────
		$context->registerService(\OCA\DutyCheck\ConfigTransfer\TransferManifest::class, fn () => new \OCA\DutyCheck\ConfigTransfer\TransferManifest());
		$context->registerService(\OCA\DutyCheck\ConfigTransfer\TransferHooks::class, function ($c): \OCA\DutyCheck\ConfigTransfer\TransferHooks {
			return new \OCA\DutyCheck\ConfigTransfer\TransferHooks(
				$c->query(AccessControlService::class),
				$c->query(PlanningDefaultsService::class),
				$c->query(UpgradeBackupService::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\DutyCheck\ConfigTransfer\TransferPendingStore::class, fn ($c) => new \OCA\DutyCheck\ConfigTransfer\TransferPendingStore($c->query(IRootFolder::class), $c->query(\OCP\IConfig::class), 'dutycheck', $c->query(\Psr\Log\LoggerInterface::class)));
		$context->registerService(\OCA\DutyCheck\ConfigTransfer\TransferReceiptStore::class, fn ($c) => new \OCA\DutyCheck\ConfigTransfer\TransferReceiptStore($c->query(\OCP\IConfig::class), 'dutycheck'));
		$context->registerService(\OCA\DutyCheck\ConfigTransfer\TransferService::class, function ($c): \OCA\DutyCheck\ConfigTransfer\TransferService {
			return new \OCA\DutyCheck\ConfigTransfer\TransferService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(\OCP\IUserManager::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(IRootFolder::class),
				$c->query(IAppManager::class),
				$c->query(ILockingProvider::class),
				$c->query(\OCP\IURLGenerator::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				$c->query(\OCA\DutyCheck\ConfigTransfer\TransferManifest::class),
				$c->query(\OCA\DutyCheck\ConfigTransfer\TransferHooks::class),
				$c->query(\OCA\DutyCheck\ConfigTransfer\TransferPendingStore::class),
				$c->query(\OCA\DutyCheck\ConfigTransfer\TransferReceiptStore::class),
				'dutycheck',
				$c->query(\OCP\IAppConfig::class),
			);
		});
		$context->registerService(\OCA\DutyCheck\BackgroundJob\TransferApplyJob::class, function ($c): \OCA\DutyCheck\BackgroundJob\TransferApplyJob {
			return new \OCA\DutyCheck\BackgroundJob\TransferApplyJob(
				$c->query(\OCP\AppFramework\Utility\ITimeFactory::class),
				$c->query(\OCA\DutyCheck\ConfigTransfer\TransferService::class),
				$c->query(ILockingProvider::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});
		$context->registerService(\OCA\DutyCheck\Controller\TransferApiController::class, function ($c): \OCA\DutyCheck\Controller\TransferApiController {
			return new \OCA\DutyCheck\Controller\TransferApiController(
				'dutycheck',
				$c->query(\OCP\IRequest::class),
				$c->query(\OCA\DutyCheck\ConfigTransfer\TransferHooks::class),
				$c->query(\OCA\DutyCheck\ConfigTransfer\TransferService::class),
				$c->query(\OCP\BackgroundJob\IJobList::class),
				$c->query(\OCP\Security\Bruteforce\IThrottler::class),
				$c->query(\OCP\IGroupManager::class),
				$c->query(\OCP\IUserSession::class),
				$c->query(\OCP\L10N\IFactory::class),
			);
		});

		$context->registerMiddleware(AppAccessMiddleware::class);
		$context->registerMiddleware(ClientLicenseMiddleware::class);
		$context->registerMiddleware(SessionCsrfMiddleware::class);

		// _shared/agent-auth pack — scoped AI-agent tokens (suite MCP contract)
		$context->registerService(\OCA\DutyCheck\Agent\AgentManifest::class, function ($c) {
			return new \OCA\DutyCheck\Agent\AgentManifest(
				'dutycheck',
				\dirname(__DIR__, 2) . '/appinfo/agent-manifest.json'
			);
		});
		$context->registerService(\OCA\DutyCheck\Agent\AgentSeatGate::class, function ($c) {
			return new \OCA\DutyCheck\Agent\DutyCheckAgentSeatGate(
				$c->query(\OCA\DutyCheck\Service\LicenseService::class)
			);
		});
		$context->registerService(\OCA\DutyCheck\Agent\AgentAccessGate::class, function ($c) {
			return new \OCA\DutyCheck\Agent\DutyCheckAgentAccessGate(
				$c->query(\OCA\DutyCheck\Service\AccessControlService::class),
				$c->query(\OCP\IGroupManager::class)
			);
		});
		$context->registerService(\OCA\DutyCheck\Middleware\AgentAuthMiddleware::class, function ($c) {
			return new \OCA\DutyCheck\Middleware\AgentAuthMiddleware(
				$c->query(\OCP\IRequest::class),
				$c->query(\OCA\DutyCheck\Agent\AgentContext::class),
				$c->query(\OCA\DutyCheck\Agent\AgentTokenService::class),
				$c->query(\OCA\DutyCheck\Agent\AgentManifest::class),
				$c->query(\OCA\DutyCheck\Agent\AgentSeatGate::class),
				$c->query(\OCA\DutyCheck\Agent\AgentAuditMapper::class),
				$c->query(\Psr\Log\LoggerInterface::class),
				'dutycheck',
				$c->query(\OCA\DutyCheck\Agent\AgentWebhookDispatcher::class),
				$c->query(\OCA\DutyCheck\Agent\AgentAccessGate::class),
				$c->query(\OCP\L10N\IFactory::class)
			);
		});
		$context->registerMiddleware(\OCA\DutyCheck\Middleware\AgentAuthMiddleware::class);

		$context->registerEventListener(UserDeletedEvent::class, UserDeletedListener::class);
		$context->registerEventListener(UserDeletedEvent::class, \OCA\DutyCheck\Listener\AgentUserDeletedListener::class);
		// F17: TourCheck round status transitions mark linked periods
		// conflicts_dirty; the drain job recomputes the coverage gap.
		$context->registerEventListener('OCA\TourCheck::roundMissed', TourCheckRoundLinkListener::class);
		$context->registerEventListener('OCA\TourCheck::roundCompleted', TourCheckRoundLinkListener::class);
		$context->registerEventListener('OCA\TourCheck::roundSkipped', TourCheckRoundLinkListener::class);
		// F17 producer half: TourCheck annotates missed rounds with the
		// shifts linked to them.
		$context->registerService(\OCA\DutyCheck\Public\ShiftRoundLinkReadFacade::class, function ($c): \OCA\DutyCheck\Public\ShiftRoundLinkReadFacade {
			return new \OCA\DutyCheck\Public\ShiftRoundLinkReadFacade(
				$c->query(\OCP\IDBConnection::class),
			);
		});
		$context->registerNotifierService(\OCA\DutyCheck\Notification\Notifier::class);

		$context->registerService(EnsureDutyCheckSchema::class, function ($c): EnsureDutyCheckSchema {
			return new EnsureDutyCheckSchema(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
			);
		});
		$context->registerService(EnsureAgentTables::class, function ($c): EnsureAgentTables {
			return new EnsureAgentTables(
				$c->query(\OCP\IDBConnection::class),
			);
		});
		$context->registerService(UninstallAgentTables::class, function ($c): UninstallAgentTables {
			return new UninstallAgentTables(
				$c->query(\OCP\IDBConnection::class),
			);
		});

		$context->registerService(UninstallDropTables::class, function ($c): UninstallDropTables {
			return new UninstallDropTables(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(IRootFolder::class),
			);
		});
		$context->registerService(UpgradeBackupService::class, function ($c): UpgradeBackupService {
			return new UpgradeBackupService(
				$c->query(\OCP\IDBConnection::class),
				$c->query(\OCP\IConfig::class),
				$c->query(IRootFolder::class),
				$c->query(IAppManager::class),
				$c->query(ILockingProvider::class),
				$c->query(\Psr\Log\LoggerInterface::class),
			);
		});

		$context->registerService(BackupBeforeUpdate::class, function ($c): BackupBeforeUpdate {
			return new BackupBeforeUpdate(
				$c->query(UpgradeBackupService::class),
			);
		});

		// F17: advertise check.on-duty so compatible Check-family apps
		// (MaintenanceCheck pickers, TourCheck planner chip) capability-
		// detect the feed instead of blind-probing routes.
		$context->registerCapability(\OCA\DutyCheck\Capabilities::class);

	}

	public function boot(IBootContext $context): void
	{
		$app = $context->getAppContainer();
		// Menu entry only for users with app access — the predicate runs lazily
		// inside NavigationManager::init(), i.e. after basic-auth login on OCS
		// requests. An eager check here sees no user and strips the entry.
		NavGate::register(
			$app,
			'dutycheck.page.index',
			'app.svg',
			'DutyCheck',
			12,
			static fn(string $uid): bool => $app->get(AccessControlService::class)->canUseApp($uid),
		);
	}
}
