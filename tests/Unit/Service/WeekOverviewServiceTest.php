<?php

declare(strict_types=1);

namespace OCA\DutyCheck\Tests\Unit\Service;

use OCA\DutyCheck\Db\SchemaProbe;
use OCA\DutyCheck\Service\RotationAnchorService;
use OCA\DutyCheck\Service\WeekOverviewService;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * FM-02 aggregation logic against sequenced query-builder fakes. The
 * query order in WeekOverviewService::overview() is fixed: period (fetch),
 * employees, assignments, locations, rotation assignments, pattern
 * week-days, absences — constants regardless of employee count.
 *
 * Fixture week: Mon 2026-12-14 .. Sun 2026-12-20.
 *  - Gunnar (id 3): flat 1800, but rotation contract 2400 wins (AS-02);
 *    planned 1050 (270+270+270+240).
 *  - Max (id 4): flat 600, pattern week 480 wins; planned 570
 *    (Mon 300 Desk + Wed 270 Kultursalon shared with Gunnar); approved
 *    absence on Wed flags the day.
 *  - Lena (id 5): flat 210 manual; planned 210; a cancelled (300) and a
 *    standby (120) assignment must not contribute (AC-2/AS-03).
 *  - NoTarget (id 6): no target anywhere → targetMinutes/targetBasis null,
 *    never 0 (AC-4/NN-01).
 */
final class WeekOverviewServiceTest extends TestCase
{
	/** @var array<string,bool> */
	private array $savedTables = [];

	/** @var array<string,bool> */
	private array $savedColumns = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->seedSchemaProbe([
			'dc_emp_rot_assign' => true,
			'dc_rotation_patterns' => true,
			'dc_rotation_week_days' => true,
			'dc_absences' => true,
		], [
			'dc_employees.weekly_target_minutes' => true,
			'dc_assignments.status' => true,
			'dc_assignments.kind' => true,
		]);
	}

	protected function tearDown(): void
	{
		$this->restoreSchemaProbe();
		parent::tearDown();
	}

	/**
	 * @param array<string,bool> $tables
	 * @param array<string,bool> $columns
	 */
	private function seedSchemaProbe(array $tables, array $columns): void
	{
		$tablesProp = new \ReflectionProperty(SchemaProbe::class, 'tableCache');
		$tablesProp->setAccessible(true);
		$this->savedTables = $tablesProp->getValue();
		$tablesProp->setValue(null, array_merge($this->savedTables, $tables));

		$colsProp = new \ReflectionProperty(SchemaProbe::class, 'columnCache');
		$colsProp->setAccessible(true);
		$this->savedColumns = $colsProp->getValue();
		$colsProp->setValue(null, array_merge($this->savedColumns, $columns));
	}

	private function restoreSchemaProbe(): void
	{
		$tablesProp = new \ReflectionProperty(SchemaProbe::class, 'tableCache');
		$tablesProp->setAccessible(true);
		$tablesProp->setValue(null, $this->savedTables);
		$colsProp = new \ReflectionProperty(SchemaProbe::class, 'columnCache');
		$colsProp->setAccessible(true);
		$colsProp->setValue(null, $this->savedColumns);
	}

	private function exprMock(): IExpressionBuilder
	{
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('eq');
		$expr->method('lte')->willReturn('lte');
		$expr->method('gte')->willReturn('gte');
		$expr->method('in')->willReturn('in');
		$expr->method('isNull')->willReturn('isnull');
		$or = $this->createMock(ICompositeExpression::class);
		$or->method('add')->willReturnSelf();
		$expr->method('orX')->willReturn($or);
		return $expr;
	}

	/**
	 * @param list<array<string,mixed>> $rows
	 */
	private function qbReturning(array $rows, array|false|null $singleRow = null): IQueryBuilder
	{
		$result = $this->createMock(IResult::class);
		$result->method('fetch')->willReturn($singleRow ?? false);
		$result->method('fetchAll')->willReturn($rows);

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('leftJoin')->willReturnSelf();
		$qb->method('innerJoin')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('andWhere')->willReturnSelf();
		$qb->method('orderBy')->willReturnSelf();
		$qb->method('addOrderBy')->willReturnSelf();
		$qb->method('setMaxResults')->willReturnSelf();
		$qb->method('expr')->willReturn($this->exprMock());
		$qb->method('createNamedParameter')->willReturnCallback(static fn ($v) => $v);
		$qb->method('executeQuery')->willReturn($result);
		return $qb;
	}

	/**
	 * @param list<IQueryBuilder> $queue
	 * @param list<IQueryBuilder> $used populated with the QBs actually consumed
	 */
	private function connectionFor(array $queue, array &$used): IDBConnection
	{
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(function () use (&$queue, &$used) {
			$qb = array_shift($queue);
			self::assertNotNull($qb, 'WeekOverviewService issued more queries than the fixture provides');
			$used[] = $qb;
			return $qb;
		});
		return $db;
	}

	private function l10nMock(): IL10N
	{
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(static fn (string $s) => $s);
		$l10n->method('l')->willReturnCallback(
			static fn (string $type, $data) => date('Y-m-d', (int) $data),
		);
		return $l10n;
	}

	/** @return array<string,mixed> focused fixture (see class docblock) */
	private function runMainFixture(): array
	{
		$periodRow = [
			'id' => 7,
			'start_date' => '2026-12-14',
			'end_date' => '2026-12-20',
			'status' => 'open',
			'company_id' => 1,
		];
		$employeeRows = [
			['id' => 3, 'display_name' => 'Gunnar', 'weekly_target_minutes' => 1800],
			['id' => 4, 'display_name' => 'Max', 'weekly_target_minutes' => 600],
			['id' => 5, 'display_name' => 'Lena', 'weekly_target_minutes' => 210],
			['id' => 6, 'display_name' => 'NoTarget', 'weekly_target_minutes' => null],
		];
		$mk = static fn (int $emp, int $loc, string $locName, string $date, string $start, string $end, int $brk, string $note, ?string $status = 'active', string $kind = 'shift'): array => [
			'employee_id' => $emp,
			'location_id' => $loc,
			'location_name' => $locName,
			'duty_date' => $date,
			'start_time' => $start,
			'end_time' => $end,
			'break_minutes' => $brk,
			'note' => $note,
			'status' => $status,
			'kind' => $kind,
		];
		$assignmentRows = [
			$mk(4, 3, 'Office', '2026-12-14', '09:00', '14:00', 0, 'Desk'),                       // Max 300
			$mk(3, 2, 'Kultursalon', '2026-12-14', '17:00', '21:30', 0, 'Kultursalon (Probe)'),   // Gunnar 270
			$mk(3, 2, 'Kultursalon', '2026-12-15', '17:00', '21:30', 0, 'Kultursalon (Probe)'),   // Gunnar 270
			$mk(3, 2, 'Kultursalon', '2026-12-16', '17:00', '21:30', 0, 'Kultursalon (Probe)'),   // Gunnar 270
			$mk(4, 2, 'Kultursalon', '2026-12-16', '17:00', '21:30', 0, 'Kultursalon (Probe)'),   // Max 270 (shared line)
			$mk(3, 2, 'Kultursalon', '2026-12-17', '17:00', '21:00', 0, 'Kultursalon (Probe)'),   // Gunnar 240
			$mk(5, 3, 'Office', '2026-12-18', '10:00', '13:30', 0, 'Office'),                     // Lena 210
			$mk(5, 3, 'Office', '2026-12-19', '10:00', '15:00', 0, 'Office', 'cancelled'),        // excluded
			$mk(5, 3, 'Office', '2026-12-20', '10:00', '12:00', 0, 'Office', 'active', 'standby'), // excluded
		];
		$locationRows = [
			['id' => 2, 'name' => 'Kultursalon'],
			['id' => 3, 'name' => 'Office'],
			['id' => 4, 'name' => 'Storage'],
		];
		$rotRows = [
			[ // Gunnar: pattern 9, contract average wins over flat 1800
				'employee_id' => 3, 'pattern_id' => 9, 'valid_from' => '2026-01-01', 'valid_to' => null,
				'contract_avg_minutes' => 2400, 'cycle_weeks' => 2, 'anchor_type' => 'iso_week_parity',
				'anchor_iso_week_index' => null, 'anchor_date' => null, 'anchor_effective_from' => null,
			],
			[ // Max: pattern 10, no contract average → pattern week (cycle 1 → week_index 0)
				'employee_id' => 4, 'pattern_id' => 10, 'valid_from' => '2026-01-01', 'valid_to' => null,
				'contract_avg_minutes' => null, 'cycle_weeks' => 1, 'anchor_type' => 'iso_week_parity',
				'anchor_iso_week_index' => null, 'anchor_date' => null, 'anchor_effective_from' => null,
			],
		];
		$weekDayRows = [
			['pattern_id' => 10, 'week_index' => 0, 'net_minutes' => 200],
			['pattern_id' => 10, 'week_index' => 0, 'net_minutes' => 280],
		];
		$absenceRows = [
			['employee_id' => 4, 'start_date' => '2026-12-16', 'end_date' => '2026-12-16'],
		];

		$queue = [
			$this->qbReturning([], $periodRow),
			$this->qbReturning($employeeRows),
			$this->qbReturning($assignmentRows),
			$this->qbReturning($locationRows),
			$this->qbReturning($rotRows),
			$this->qbReturning($weekDayRows),
			$this->qbReturning($absenceRows),
		];
		$used = [];
		$svc = new WeekOverviewService(
			$this->connectionFor($queue, $used),
			null,
			null,
			new RotationAnchorService(),
			$this->l10nMock(),
		);
		$out = $svc->overview(7, 'planner1');
		$out['_queryCount'] = count($used);
		return $out;
	}

	public function testConstantQueryCount(): void
	{
		$out = $this->runMainFixture();
		// period + employees + assignments + locations + rot + week-days + absences
		self::assertSame(7, $out['_queryCount']);
	}

	public function testPeriodAndWeeksShape(): void
	{
		$out = $this->runMainFixture();
		self::assertSame(['id' => 7, 'status' => 'open', 'startDate' => '2026-12-14', 'endDate' => '2026-12-20'], $out['period']);
		self::assertSame('2026-12-14', $out['weeks'][0]['isoWeekStart']);
		self::assertNotSame('', $out['weeks'][0]['label']);
	}

	public function testEmployeeWeeksPlannedAndTargets(): void
	{
		$out = $this->runMainFixture();
		$byEmployee = [];
		foreach ($out['employeeWeeks'] as $row) {
			$byEmployee[$row['employeeId']] = $row;
		}

		$gunnar = $byEmployee[3];
		self::assertSame(1050, $gunnar['plannedMinutes']);
		self::assertSame(2400, $gunnar['targetMinutes'], 'rotation_contract outranks flat 1800');
		self::assertSame('rotation_contract', $gunnar['targetBasis']);
		self::assertSame(270, $gunnar['days']['2026-12-14']);
		self::assertSame(240, $gunnar['days']['2026-12-17']);
		self::assertSame(0, $gunnar['days']['2026-12-20']);

		$max = $byEmployee[4];
		self::assertSame(570, $max['plannedMinutes']);
		self::assertSame(480, $max['targetMinutes'], 'rotation_pattern outranks flat 600');
		self::assertSame('rotation_pattern', $max['targetBasis']);
		self::assertSame(['minutes' => 270, 'absent' => true], $max['days']['2026-12-16']);

		$lena = $byEmployee[5];
		self::assertSame(210, $lena['plannedMinutes'], 'cancelled + standby excluded');
		self::assertSame(210, $lena['targetMinutes']);
		self::assertSame('manual', $lena['targetBasis']);

		$none = $byEmployee[6];
		self::assertSame(0, $none['plannedMinutes']);
		self::assertNull($none['targetMinutes'], 'never a phantom 0 target');
		self::assertNull($none['targetBasis']);
	}

	public function testOccupancyGrouping(): void
	{
		$out = $this->runMainFixture();
		$wedKultursalon = null;
		foreach ($out['locationDays'] as $day) {
			if ($day['locationId'] === 2 && $day['dutyDate'] === '2026-12-16') {
				$wedKultursalon = $day;
			}
		}
		self::assertNotNull($wedKultursalon);
		self::assertSame(540, $wedKultursalon['personMinutes']);
		self::assertCount(1, $wedKultursalon['lines'], 'shared activity collapses to one line');
		$line = $wedKultursalon['lines'][0];
		self::assertSame('Kultursalon (Probe)', $line['label']);
		self::assertSame('17:00', $line['startTime']);
		self::assertSame(2, $line['persons']);
		self::assertSame(540, $line['personMinutes']);

		$names = array_column($out['locations'], 'name');
		self::assertContains('Storage', $names, 'locations without assignments still appear (read parity)');
	}

	public function testOvernightMinutesAndStraddlingWeeks(): void
	{
		// Period Wed 2026-12-30 .. Tue 2027-01-05 straddles two ISO weeks;
		// one overnight assignment 22:00–06:30 with 30m break = 480.
		$periodRow = [
			'id' => 8, 'start_date' => '2026-12-30', 'end_date' => '2027-01-05',
			'status' => 'published', 'company_id' => 1,
		];
		$queue = [
			$this->qbReturning([], $periodRow),
			$this->qbReturning([
				['id' => 3, 'display_name' => 'Gunnar', 'weekly_target_minutes' => 1800],
			]),
			$this->qbReturning([[
				'employee_id' => 3, 'location_id' => 2, 'location_name' => 'Kultursalon',
				'duty_date' => '2026-12-31', 'start_time' => '22:00', 'end_time' => '06:30',
				'break_minutes' => 30, 'note' => 'Night', 'status' => null, 'kind' => 'shift',
			]]),
			$this->qbReturning([['id' => 2, 'name' => 'Kultursalon']]),
			$this->qbReturning([]), // no rotation assignments
			// week-days query skipped: no patterns
			$this->qbReturning([]), // absences
		];
		$used = [];
		$svc = new WeekOverviewService(
			$this->connectionFor($queue, $used),
			null,
			null,
			new RotationAnchorService(),
			$this->l10nMock(),
		);
		$out = $svc->overview(8, 'planner1');

		self::assertSame(['2026-12-28', '2027-01-04'], array_column($out['weeks'], 'isoWeekStart'));
		$byWeek = [];
		foreach ($out['employeeWeeks'] as $row) {
			$byWeek[$row['isoWeekStart']] = $row;
		}
		$first = $byWeek['2026-12-28'];
		self::assertSame(
			['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02', '2027-01-03'],
			array_keys($first['days']),
			'out-of-period Mon/Tue excluded from days but week still listed',
		);
		self::assertSame(480, $first['days']['2026-12-31'], 'overnight 22:00–06:30 minus 30m break');
		self::assertSame(480, $first['plannedMinutes']);
		self::assertSame(['2027-01-04', '2027-01-05'], array_keys($byWeek['2027-01-04']['days']));
	}

	public function testMissingPeriodThrowsUniformNotFound(): void
	{
		$used = [];
		$queue = [$this->qbReturning([], false)];
		$svc = new WeekOverviewService(
			$this->connectionFor($queue, $used),
			null,
			null,
			new RotationAnchorService(),
			$this->l10nMock(),
		);
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('PERIOD_NOT_FOUND');
		$svc->overview(999, 'planner1');
	}
}
