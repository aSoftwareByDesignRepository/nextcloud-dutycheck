<?php

declare(strict_types=1);

namespace OCA\DutyCheck\Tests\Integration;

use OCA\DutyCheck\Db\SchemaProbe;
use OCA\DutyCheck\Service\CompanyService;
use OCA\DutyCheck\Service\RosterService;
use OCA\DutyCheck\Service\WeekOverviewService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Test\TestCase;

/**
 * FM-01/FM-02 against the live docker database (MariaDB):
 * migration column, employee weekly-target round-trip, company isolation
 * with uniform PERIOD_NOT_FOUND, and sealed-period aggregation.
 */
final class WeekOverviewIntegrationTest extends TestCase
{
	private IDBConnection $db;
	private string $runId;
	/** @var list<int> */
	private array $companyIds = [];
	/** @var list<int> */
	private array $periodIds = [];
	/** @var list<int> */
	private array $employeeIds = [];
	/** @var list<int> */
	private array $locationIds = [];

	protected function setUp(): void
	{
		parent::setUp();
		if (!class_exists(\OC::class) || !isset(\OC::$server)) {
			$this->markTestSkipped('Nextcloud is not bootstrapped (run inside Docker with NEXTCLOUD_ROOT).');
		}
		$this->db = \OC::$server->get(IDBConnection::class);
		$this->runId = substr(bin2hex(random_bytes(4)), 0, 8);
	}

	protected function tearDown(): void
	{
		foreach ($this->periodIds as $periodId) {
			$this->deleteWhere('dc_assignments', 'period_id', $periodId);
			$this->deleteWhere('dc_periods', 'id', $periodId);
		}
		foreach ($this->employeeIds as $employeeId) {
			$this->deleteWhere('dc_absences', 'employee_id', $employeeId);
			$this->deleteWhere('dc_employees', 'id', $employeeId);
		}
		foreach ($this->locationIds as $locationId) {
			$this->deleteWhere('dc_locations', 'id', $locationId);
		}
		foreach ($this->companyIds as $companyId) {
			$this->deleteWhere('dc_company_members', 'company_id', $companyId);
			$this->deleteWhere('dc_companies', 'id', $companyId);
		}
		parent::tearDown();
	}

	private function deleteWhere(string $table, string $column, int $value): void
	{
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->eq($column, $qb->createNamedParameter($value, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		} catch (\Throwable) {
			// best-effort cleanup
		}
	}

	private function actor(string $who): string
	{
		return 'woit-' . $this->runId . '-' . $who;
	}

	private function makeCompany(string $label): int
	{
		$companies = new CompanyService($this->db);
		$created = $companies->createCompany('WOIT ' . $label . ' ' . $this->runId, $this->actor('creator'));
		$id = (int) $created['id'];
		$this->companyIds[] = $id;
		return $id;
	}

	private function rosterService(): RosterService
	{
		// Fresh CompanyService: avoids the per-request membership memo holding
		// a pre-fixture (empty) answer.
		return new RosterService(db: $this->db, companies: new CompanyService($this->db));
	}

	private function weekOverviewService(): WeekOverviewService
	{
		return new WeekOverviewService($this->db, new CompanyService($this->db));
	}

	/**
	 * @param array<string,mixed> $values
	 */
	private function insert(string $table, array $values): int
	{
		$qb = $this->db->getQueryBuilder();
		$params = [];
		foreach ($values as $col => $v) {
			$params[$col] = $qb->createNamedParameter($v, is_int($v) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR);
		}
		$qb->insert($table)->values($params)->executeStatement();
		return (int) $this->db->lastInsertId($table);
	}

	private function weeklyTargetOf(int $employeeId): ?int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('weekly_target_minutes')->from('dc_employees')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($employeeId, IQueryBuilder::PARAM_INT)));
		$row = $qb->executeQuery()->fetch();
		self::assertNotFalse($row);
		return $row['weekly_target_minutes'] !== null ? (int) $row['weekly_target_minutes'] : null;
	}

	private function employeeIdByName(string $displayName): int
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('dc_employees')
			->where($qb->expr()->eq('display_name', $qb->createNamedParameter($displayName)))
			->orderBy('id', 'DESC')->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();
		self::assertNotFalse($row, 'employee row exists');
		return (int) $row['id'];
	}

	public function testMigrationColumnExistsNullable(): void
	{
		self::assertTrue(
			SchemaProbe::hasColumn($this->db, 'dc_employees', 'weekly_target_minutes'),
			'Version1023 column present after upgrade',
		);
	}

	public function testMigration1023IsIdempotentOnLiveSchema(): void
	{
		// Executed proof: running changeSchema() twice against the live
		// schema is a no-op the second time (hasColumn guard) — the spec's
		// "migration re-run safe" requirement, beyond the applied-state
		// check above.
		$schema = new \OC\DB\SchemaWrapper($this->db->getInner());
		$output = new class implements \OCP\Migration\IOutput {
			public function warning($message) {}
			public function info($message) {}
			public function debug(string $message): void {}
			public function startProgress($max = 0) {}
			public function advance($step = 1, $description = '') {}
			public function finishProgress() {}
		};
		$migration = new \OCA\DutyCheck\Migration\Version1023Date20261209120000();
		$closure = static fn () => $schema;

		$migration->changeSchema($output, $closure, []);
		self::assertTrue($schema->getTable('dc_employees')->hasColumn('weekly_target_minutes'));

		$migration->changeSchema($output, $closure, []);
		self::assertTrue(
			$schema->getTable('dc_employees')->hasColumn('weekly_target_minutes'),
			'second run neither throws nor duplicates the column',
		);
	}

	public function testEmployeeWeeklyTargetRoundTripClearAndReject(): void
	{
		$companyId = $this->makeCompany('A');
		(new CompanyService($this->db))->addMember($companyId, $this->actor('a'), 'admin');
		$roster = $this->rosterService();
		$name = 'WOIT Emp ' . $this->runId;

		$roster->createEmployee([
			'displayName' => $name,
			'active' => 1,
			'weeklyTargetHours' => '30',
		], $this->actor('a'));
		$employeeId = $this->employeeIdByName($name);
		$this->employeeIds[] = $employeeId;
		self::assertSame(1800, $this->weeklyTargetOf($employeeId), '30h stored as 1800 minutes');
		fwrite(STDERR, "write_oracle.weekly_target.create\n");

		$catalog = $roster->listEmployeeCatalog($this->actor('a'));
		$entry = null;
		foreach ($catalog as $row) {
			if ((int) $row['id'] === $employeeId) {
				$entry = $row;
			}
		}
		self::assertNotNull($entry);
		self::assertSame(1800, $entry['weeklyTargetMinutes'], 'catalog exposes the target');

		$roster->updateEmployee($employeeId, [
			'displayName' => $name,
			'active' => 1,
			'weeklyTargetHours' => '',
		], $this->actor('a'));
		self::assertNull($this->weeklyTargetOf($employeeId), 'cleared to NULL, not 0 (AC-3)');
		fwrite(STDERR, "write_oracle.weekly_target.clear\n");

		try {
			$roster->updateEmployee($employeeId, [
				'displayName' => $name,
				'active' => 1,
				'weeklyTargetHours' => '200',
			], $this->actor('a'));
			self::fail('200h must be rejected');
		} catch (\InvalidArgumentException $e) {
			self::assertSame('WEEKLY_TARGET_RANGE', $e->getMessage(), 'AC-2 rejection code');
		}
		self::assertNull($this->weeklyTargetOf($employeeId), 'invalid write leaves the persisted value unchanged');
		fwrite(STDERR, "write_oracle.weekly_target.invalid\n");

		// Roster payload carries the target too (AC-1).
		$roster->updateEmployee($employeeId, [
			'displayName' => $name,
			'active' => 1,
			'weeklyTargetHours' => 30,
		], $this->actor('a'));
		$data = $roster->rosterData(null, $this->actor('a'));
		$payloadEntry = null;
		foreach ($data['employees'] ?? [] as $row) {
			if ((int) $row['id'] === $employeeId) {
				$payloadEntry = $row;
			}
		}
		self::assertNotNull($payloadEntry, 'employee present in roster payload');
		self::assertSame(1800, $payloadEntry['weeklyTargetMinutes'] ?? null, 'roster payload shows weeklyTargetMinutes');
		fwrite(STDERR, "write_oracle.weekly_target.update\n");
	}

	public function testWeekOverviewCompanyIsolationUniform404AndClosedPeriod(): void
	{
		$companyA = $this->makeCompany('A');
		$companyB = $this->makeCompany('B');
		$setup = new CompanyService($this->db);
		$setup->addMember($companyA, $this->actor('a'), 'admin');
		$setup->addMember($companyB, $this->actor('b'), 'admin');

		$now = '2026-12-09 00:00:00';
		$mkLocation = function (int $companyId, string $name) use ($now): int {
			$id = $this->insert('dc_locations', [
				'name' => $name,
				'timezone' => 'Europe/Berlin',
				'active' => 1,
				'created_at' => $now,
				'company_id' => $companyId,
			]);
			$this->locationIds[] = $id;
			return $id;
		};
		$mkEmployee = function (int $companyId, string $name, ?int $weekly) use ($now): int {
			$id = $this->insert('dc_employees', [
				'display_name' => $name,
				'linked_user_id' => null,
				'active' => 1,
				'created_at' => $now,
				'company_id' => $companyId,
				'weekly_target_minutes' => $weekly,
			]);
			$this->employeeIds[] = $id;
			return $id;
		};
		$mkPeriod = function (int $companyId, string $status) use ($now): int {
			$id = $this->insert('dc_periods', [
				'start_date' => '2026-12-14',
				'end_date' => '2026-12-20',
				'status' => $status,
				'created_by' => $this->actor('creator'),
				'created_at' => $now,
				'company_id' => $companyId,
			]);
			$this->periodIds[] = $id;
			return $id;
		};

		$locA = $mkLocation($companyA, 'WOIT Room A ' . $this->runId);
		$locB = $mkLocation($companyB, 'WOIT Room B ' . $this->runId);
		$empA = $mkEmployee($companyA, 'WOIT Worker A ' . $this->runId, 1800);
		$mkEmployee($companyB, 'WOIT Worker B ' . $this->runId, 600);
		$periodA = $mkPeriod($companyA, 'open');
		$periodB = $mkPeriod($companyB, 'open');
		$periodAClosed = $mkPeriod($companyA, 'closed');

		$this->insert('dc_assignments', [
			'period_id' => $periodA,
			'employee_id' => $empA,
			'location_id' => $locA,
			'duty_date' => '2026-12-14',
			'start_time' => '17:00',
			'end_time' => '21:30',
			'break_minutes' => 0,
			'note' => 'WOIT Probe',
			'created_by' => $this->actor('a'),
			'created_at' => $now,
			'slot_key' => 'woit-slot-1-' . $this->runId,
		]);
		$this->insert('dc_assignments', [
			'period_id' => $periodAClosed,
			'employee_id' => $empA,
			'location_id' => $locA,
			'duty_date' => '2026-12-15',
			'start_time' => '09:00',
			'end_time' => '12:00',
			'break_minutes' => 0,
			'note' => 'WOIT Closed',
			'created_by' => $this->actor('a'),
			'created_at' => $now,
			'slot_key' => 'woit-slot-2-' . $this->runId,
		]);

		$svc = $this->weekOverviewService();
		$out = $svc->overview($periodA, $this->actor('a'));

		self::assertSame('2026-12-14', $out['weeks'][0]['isoWeekStart']);
		$weekRow = null;
		foreach ($out['employeeWeeks'] as $row) {
			if ($row['employeeId'] === $empA) {
				$weekRow = $row;
			}
		}
		self::assertNotNull($weekRow);
		self::assertSame(270, $weekRow['plannedMinutes']);
		self::assertSame(1800, $weekRow['targetMinutes']);
		self::assertSame('manual', $weekRow['targetBasis']);

		$locationNames = array_column($out['locations'], 'name');
		self::assertContains('WOIT Room A ' . $this->runId, $locationNames);
		self::assertNotContains('WOIT Room B ' . $this->runId, $locationNames, 'no cross-company location leak (NN-02)');
		self::assertSame('WOIT Probe', $out['locationDays'][0]['lines'][0]['label']);

		// Foreign-company period and missing period are indistinguishable.
		foreach ([$periodB, 99999999] as $badId) {
			try {
				$svc->overview($badId, $this->actor('a'));
				self::fail('foreign/missing period must be rejected');
			} catch (\InvalidArgumentException $e) {
				self::assertSame('PERIOD_NOT_FOUND', $e->getMessage());
			}
		}
		fwrite(STDERR, "write_oracle.week_overview.not_found\n");

		// Container-resolved service (real DI incl. IL10N) aggregates too.
		$containerSvc = \OC::$server->get(WeekOverviewService::class);
		$viaContainer = $containerSvc->overview($periodA, $this->actor('a'));
		$viaContainerRow = null;
		foreach ($viaContainer['employeeWeeks'] as $row) {
			if ($row['employeeId'] === $empA) {
				$viaContainerRow = $row;
			}
		}
		self::assertNotNull($viaContainerRow);
		self::assertSame(270, $viaContainerRow['plannedMinutes']);
		self::assertNotSame('', $viaContainer['weeks'][0]['label'], 'IL10N week label resolved via DI');

		// Sealed periods still aggregate.
		$closed = $svc->overview($periodAClosed, $this->actor('a'));
		self::assertSame('closed', $closed['period']['status']);
		$closedPlanned = 0;
		foreach ($closed['employeeWeeks'] as $row) {
			if ($row['employeeId'] === $empA) {
				$closedPlanned = $row['plannedMinutes'];
			}
		}
		self::assertSame(180, $closedPlanned);
		fwrite(STDERR, "week_overview.read.closed_period\n");
	}
}
