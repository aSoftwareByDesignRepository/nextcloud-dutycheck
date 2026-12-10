<?php

declare(strict_types=1);

namespace OCA\DutyCheck\Service;

use DateTimeImmutable;
use OCA\DutyCheck\Db\SchemaProbe;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Weekly Plan Overview aggregation (FM-02): one read serving the Week view's
 * Soll-vs-planned summary and the room occupancy grid.
 *
 * Read parity with the roster grid is deliberate: `PlannerLocationScopeService`
 * is a write-time guard only, so this service applies NO location filter —
 * a location-scoped planner sees the same company-wide view on the grid.
 * Company scoping still applies everywhere (`restrictQuery` + period gate);
 * a foreign-company period is indistinguishable from a missing one
 * (uniform `PERIOD_NOT_FOUND`).
 *
 * Query budget is constant regardless of employee count (no N+1):
 * period fetch, assignments (+location names), employees incl. flat targets,
 * locations reference list, rotation assignments+patterns, pattern week-days
 * for the distinct pattern IDs, approved absences. Soll precedence resolves
 * in memory per employee×week. Read-only: no writes, no audit entries.
 */
class WeekOverviewService
{
	private ?RotationAnchorService $anchors;

	public function __construct(
		private IDBConnection $db,
		private ?CompanyService $companies = null,
		private ?ApiRateLimitService $rateLimits = null,
		?RotationAnchorService $anchors = null,
		private ?IL10N $l10n = null,
	) {
		$this->anchors = $anchors;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function overview(int $periodId, string $actorUserId): array
	{
		$this->rateLimits?->assertAllowed('week-overview:' . $actorUserId, 60);

		$period = $this->loadPeriod($periodId, $actorUserId);
		$periodStart = $period['startDate'];
		$periodEnd = $period['endDate'];

		$weeks = $this->weekMondays($periodStart, $periodEnd);
		$employees = $this->loadEmployees($actorUserId);
		$assignments = $this->loadAssignments($periodId);
		$locations = $this->loadLocations($actorUserId);
		$rotByEmployee = $this->loadRotationAssignments(
			array_map(static fn (array $e): int => $e['id'], $employees),
			$period['companyId'],
			$periodStart,
			$periodEnd,
		);
		$patternWeekSums = $this->loadPatternWeekSums($rotByEmployee);
		$absentByEmployee = $this->loadAbsentDays(
			array_map(static fn (array $e): int => $e['id'], $employees),
			$periodStart,
			$periodEnd,
		);

		$employeeWeeks = $this->buildEmployeeWeeks(
			$employees,
			$weeks,
			$assignments,
			$rotByEmployee,
			$patternWeekSums,
			$absentByEmployee,
			$periodStart,
			$periodEnd,
		);
		$locationDays = $this->buildLocationDays($assignments);

		$weekPayload = [];
		foreach ($weeks as $monday) {
			$sunday = $monday->modify('+6 days');
			$weekPayload[] = [
				'isoWeekStart' => $monday->format('Y-m-d'),
				'label' => $this->weekLabel($monday, $sunday),
			];
		}

		return [
			'period' => [
				'id' => $period['id'],
				'status' => $period['status'],
				'startDate' => $periodStart,
				'endDate' => $periodEnd,
			],
			'weeks' => $weekPayload,
			'employeeWeeks' => $employeeWeeks,
			'locationDays' => $locationDays,
			'locations' => $locations,
		];
	}

	/**
	 * @return array{id:int,status:string,startDate:string,endDate:string,companyId:int}
	 */
	private function loadPeriod(int $periodId, string $actorUserId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'start_date', 'end_date', 'status', 'company_id')
			->from('dc_periods')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($periodId, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();
		if ($row === false) {
			throw new \InvalidArgumentException('PERIOD_NOT_FOUND');
		}
		$companyId = (int) ($row['company_id'] ?? 1);
		// Same existence-blind result as CompanyService::assertRowCompany:
		// foreign company and missing period both surface as PERIOD_NOT_FOUND.
		$this->companies?->assertCanAccessCompany($actorUserId, $companyId, 'PERIOD_NOT_FOUND');

		return [
			'id' => (int) $row['id'],
			'status' => (string) ($row['status'] ?? ''),
			'startDate' => substr((string) $row['start_date'], 0, 10),
			'endDate' => substr((string) $row['end_date'], 0, 10),
			'companyId' => $companyId,
		];
	}

	/**
	 * ISO Mondays covering [start, end] inclusive.
	 *
	 * @return list<DateTimeImmutable>
	 */
	private function weekMondays(string $startDate, string $endDate): array
	{
		$anchors = $this->anchors();
		$monday = $anchors->isoMonday(new DateTimeImmutable($startDate . ' 00:00:00'));
		$end = new DateTimeImmutable($endDate . ' 00:00:00');
		$weeks = [];
		while ($monday <= $end) {
			$weeks[] = $monday;
			$monday = $monday->modify('+7 days');
		}
		return $weeks === [] ? [$monday] : $weeks;
	}

	private function weekLabel(DateTimeImmutable $monday, DateTimeImmutable $sunday): string
	{
		if ($this->l10n !== null) {
			return (string) $this->l10n->l('date', $monday->getTimestamp())
				. ' – '
				. (string) $this->l10n->l('date', $sunday->getTimestamp());
		}
		return $monday->format('Y-m-d') . ' – ' . $sunday->format('Y-m-d');
	}

	/**
	 * Active company employees (incl. flat weekly target when the FM-01
	 * column exists), restricted exactly like the roster grid payload.
	 *
	 * @return list<array{id:int,displayName:string,weeklyTargetMinutes:?int}>
	 */
	private function loadEmployees(string $actorUserId): array
	{
		$hasWeeklyTarget = SchemaProbe::hasColumn($this->db, 'dc_employees', 'weekly_target_minutes');
		$select = ['id', 'display_name'];
		if ($hasWeeklyTarget) {
			$select[] = 'weekly_target_minutes';
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select(...$select)
			->from('dc_employees')
			->where($qb->expr()->eq('active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('display_name', 'ASC');
		if ($this->companies !== null) {
			$this->companies->restrictQuery($qb, 'company_id', $actorUserId);
		}
		$rows = $qb->executeQuery()->fetchAll();
		return array_map(static function (array $r) use ($hasWeeklyTarget): array {
			$raw = $hasWeeklyTarget ? ($r['weekly_target_minutes'] ?? null) : null;
			return [
				'id' => (int) $r['id'],
				'displayName' => (string) $r['display_name'],
				'weeklyTargetMinutes' => $raw !== null ? (int) $raw : null,
			];
		}, $rows);
	}

	/**
	 * Active company locations for the occupancy columns — including rooms
	 * without any assignment in the period (grid parity).
	 *
	 * @return list<array{id:int,name:string}>
	 */
	private function loadLocations(string $actorUserId): array
	{
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name')
			->from('dc_locations')
			->where($qb->expr()->eq('active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->orderBy('name', 'ASC');
		if ($this->companies !== null) {
			$this->companies->restrictQuery($qb, 'company_id', $actorUserId);
		}
		$rows = $qb->executeQuery()->fetchAll();
		return array_map(static fn (array $r): array => [
			'id' => (int) $r['id'],
			'name' => (string) $r['name'],
		], $rows);
	}

	/**
	 * Worked assignments for the period with location names. Cancelled rows
	 * and standby duties are dropped here (AS-03); NULL status counts as
	 * active, matching the roster grid convention.
	 *
	 * @return list<array{employeeId:int,locationId:int,locationName:string,dutyDate:string,startTime:string,endTime:string,breakMinutes:int,note:string,minutes:int}>
	 */
	private function loadAssignments(int $periodId): array
	{
		$hasStatus = SchemaProbe::hasColumn($this->db, 'dc_assignments', 'status');
		$hasKind = SchemaProbe::hasColumn($this->db, 'dc_assignments', 'kind');
		$select = [
			'a.employee_id', 'a.location_id', 'a.duty_date', 'a.start_time', 'a.end_time',
			'a.break_minutes', 'a.note', 'l.name AS location_name',
		];
		if ($hasStatus) {
			$select[] = 'a.status';
		}
		if ($hasKind) {
			$select[] = 'a.kind';
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select(...$select)
			->from('dc_assignments', 'a')
			->leftJoin('a', 'dc_locations', 'l', 'a.location_id = l.id')
			->where($qb->expr()->eq('a.period_id', $qb->createNamedParameter($periodId, IQueryBuilder::PARAM_INT)))
			->orderBy('a.duty_date', 'ASC')
			->addOrderBy('a.start_time', 'ASC');
		$rows = $qb->executeQuery()->fetchAll();

		$out = [];
		foreach ($rows as $r) {
			if ($hasStatus && ($r['status'] ?? null) === 'cancelled') {
				continue;
			}
			if ($hasKind && AssignmentKind::isStandby($r['kind'] ?? null)) {
				continue;
			}
			$startTime = (string) $r['start_time'];
			$endTime = (string) $r['end_time'];
			$breakMinutes = max(0, (int) ($r['break_minutes'] ?? 0));
			$out[] = [
				'employeeId' => (int) $r['employee_id'],
				'locationId' => (int) $r['location_id'],
				'locationName' => (string) ($r['location_name'] ?? ''),
				'dutyDate' => substr((string) $r['duty_date'], 0, 10),
				'startTime' => substr($startTime, 0, 5),
				'endTime' => substr($endTime, 0, 5),
				'breakMinutes' => $breakMinutes,
				'note' => (string) ($r['note'] ?? ''),
				'minutes' => $this->effectiveMinutes($startTime, $endTime, $breakMinutes),
			];
		}
		return $out;
	}

	/**
	 * Rotation assignments overlapping the period, joined to their pattern
	 * (contract average + anchor/cycle fields). Keyed by employeeId.
	 *
	 * @param list<int> $employeeIds
	 * @return array<int, list<array<string,mixed>>>
	 */
	private function loadRotationAssignments(array $employeeIds, int $companyId, string $periodStart, string $periodEnd): array
	{
		if ($employeeIds === []
			|| !SchemaProbe::tableExists($this->db, 'dc_emp_rot_assign')
			|| !SchemaProbe::tableExists($this->db, 'dc_rotation_patterns')) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select(
			'a.employee_id', 'a.pattern_id', 'a.valid_from', 'a.valid_to',
			'p.contract_avg_minutes', 'p.cycle_weeks', 'p.anchor_type',
			'p.anchor_iso_week_index', 'p.anchor_date', 'p.anchor_effective_from',
		)
			->from('dc_emp_rot_assign', 'a')
			->innerJoin('a', 'dc_rotation_patterns', 'p', 'a.pattern_id = p.id')
			->where($qb->expr()->eq('a.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('p.company_id', $qb->createNamedParameter($companyId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('p.is_active', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('a.valid_from', $qb->createNamedParameter($periodEnd)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('a.valid_to'),
				$qb->expr()->gte('a.valid_to', $qb->createNamedParameter($periodStart)),
			));
		$rows = $qb->executeQuery()->fetchAll();

		$wanted = array_fill_keys($employeeIds, true);
		$out = [];
		foreach ($rows as $r) {
			$employeeId = (int) $r['employee_id'];
			if (!isset($wanted[$employeeId])) {
				continue;
			}
			$out[$employeeId][] = [
				'patternId' => (int) $r['pattern_id'],
				'validFrom' => substr((string) $r['valid_from'], 0, 10),
				'validTo' => ($r['valid_to'] ?? null) !== null ? substr((string) $r['valid_to'], 0, 10) : null,
				'contractAvgMinutes' => ($r['contract_avg_minutes'] ?? null) !== null ? (int) $r['contract_avg_minutes'] : null,
				'pattern' => [
					'cycle_weeks' => (int) ($r['cycle_weeks'] ?? 2),
					'anchor_type' => (string) ($r['anchor_type'] ?? RotationAnchorService::ANCHOR_ISO_WEEK_PARITY),
					'anchor_iso_week_index' => ($r['anchor_iso_week_index'] ?? null) !== null ? (int) $r['anchor_iso_week_index'] : null,
					'anchor_date' => ($r['anchor_date'] ?? null) !== null ? (string) $r['anchor_date'] : null,
					'anchor_effective_from' => ($r['anchor_effective_from'] ?? null) !== null ? (string) $r['anchor_effective_from'] : null,
				],
			];
		}
		return $out;
	}

	/**
	 * Pattern week sums: [patternId][weekIndex] => summed net minutes.
	 * A key exists iff the pattern has week-day rows for that index (a
	 * present-but-zero week is a real 0 target, mirroring the facade).
	 *
	 * @param array<int, list<array<string,mixed>>> $rotByEmployee
	 * @return array<int, array<int,int>>
	 */
	private function loadPatternWeekSums(array $rotByEmployee): array
	{
		$patternIds = [];
		foreach ($rotByEmployee as $rows) {
			foreach ($rows as $row) {
				$patternIds[(int) $row['patternId']] = true;
			}
		}
		if ($patternIds === [] || !SchemaProbe::tableExists($this->db, 'dc_rotation_week_days')) {
			return [];
		}
		$ids = array_keys($patternIds);
		$qb = $this->db->getQueryBuilder();
		$qb->select('pattern_id', 'week_index', 'net_minutes')
			->from('dc_rotation_week_days')
			->where($qb->expr()->in(
				'pattern_id',
				$qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY),
			));
		$rows = $qb->executeQuery()->fetchAll();

		$sums = [];
		foreach ($rows as $r) {
			$pid = (int) $r['pattern_id'];
			$weekIndex = (int) $r['week_index'];
			$sums[$pid][$weekIndex] = ($sums[$pid][$weekIndex] ?? 0) + max(0, (int) ($r['net_minutes'] ?? 0));
		}
		return $sums;
	}

	/**
	 * Approved absence days per employee, clamped to the period.
	 * Keyed [employeeId][Y-m-d] => true.
	 *
	 * @param list<int> $employeeIds
	 * @return array<int, array<string,bool>>
	 */
	private function loadAbsentDays(array $employeeIds, string $periodStart, string $periodEnd): array
	{
		if ($employeeIds === [] || !SchemaProbe::tableExists($this->db, 'dc_absences')) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('employee_id', 'start_date', 'end_date')
			->from('dc_absences')
			->where($qb->expr()->eq('status', $qb->createNamedParameter('approved')))
			->andWhere($qb->expr()->lte('start_date', $qb->createNamedParameter($periodEnd)))
			->andWhere($qb->expr()->gte('end_date', $qb->createNamedParameter($periodStart)))
			->andWhere($qb->expr()->in(
				'employee_id',
				$qb->createNamedParameter($employeeIds, IQueryBuilder::PARAM_INT_ARRAY),
			));
		$rows = $qb->executeQuery()->fetchAll();

		$out = [];
		foreach ($rows as $r) {
			$employeeId = (int) $r['employee_id'];
			$from = max(substr((string) $r['start_date'], 0, 10), $periodStart);
			$to = min(substr((string) $r['end_date'], 0, 10), $periodEnd);
			$cursor = new DateTimeImmutable($from . ' 00:00:00');
			$last = new DateTimeImmutable($to . ' 00:00:00');
			while ($cursor <= $last) {
				$out[$employeeId][$cursor->format('Y-m-d')] = true;
				$cursor = $cursor->modify('+1 day');
			}
		}
		return $out;
	}

	/**
	 * @param list<array{id:int,displayName:string,weeklyTargetMinutes:?int}> $employees
	 * @param list<DateTimeImmutable> $weeks Mondays
	 * @param list<array<string,mixed>> $assignments
	 * @param array<int, list<array<string,mixed>>> $rotByEmployee
	 * @param array<int, array<int,int>> $patternWeekSums
	 * @param array<int, array<string,bool>> $absentByEmployee
	 * @return list<array<string,mixed>>
	 */
	private function buildEmployeeWeeks(
		array $employees,
		array $weeks,
		array $assignments,
		array $rotByEmployee,
		array $patternWeekSums,
		array $absentByEmployee,
		string $periodStart,
		string $periodEnd,
	): array {
		// [employeeId][date] => minutes
		$minutesByEmployeeDay = [];
		foreach ($assignments as $a) {
			$date = (string) $a['dutyDate'];
			if ($date < $periodStart || $date > $periodEnd) {
				continue;
			}
			$eid = (int) $a['employeeId'];
			$minutesByEmployeeDay[$eid][$date] = ($minutesByEmployeeDay[$eid][$date] ?? 0) + (int) $a['minutes'];
		}

		$out = [];
		foreach ($employees as $employee) {
			$eid = $employee['id'];
			foreach ($weeks as $monday) {
				$days = [];
				$planned = 0;
				for ($i = 0; $i < 7; $i++) {
					$date = $monday->modify("+{$i} days")->format('Y-m-d');
					if ($date < $periodStart || $date > $periodEnd) {
						continue;
					}
					$minutes = $minutesByEmployeeDay[$eid][$date] ?? 0;
					$planned += $minutes;
					if (isset($absentByEmployee[$eid][$date])) {
						$days[$date] = ['minutes' => $minutes, 'absent' => true];
					} else {
						$days[$date] = $minutes;
					}
				}
				[$targetMinutes, $targetBasis] = $this->resolveTarget(
					$employee,
					$rotByEmployee[$eid] ?? [],
					$patternWeekSums,
					$monday,
				);
				$out[] = [
					'employeeId' => $eid,
					'displayName' => $employee['displayName'],
					'isoWeekStart' => $monday->format('Y-m-d'),
					'plannedMinutes' => $planned,
					'targetMinutes' => $targetMinutes,
					'targetBasis' => $targetBasis,
					'days' => $days,
				];
			}
		}
		return $out;
	}

	/**
	 * Soll precedence (AS-02): rotation contract average → rotation pattern
	 * week → flat weekly target → none (null, never 0).
	 *
	 * @param array{id:int,displayName:string,weeklyTargetMinutes:?int} $employee
	 * @param list<array<string,mixed>> $rotRows
	 * @param array<int, array<int,int>> $patternWeekSums
	 * @return array{0:?int,1:?string}
	 */
	private function resolveTarget(array $employee, array $rotRows, array $patternWeekSums, DateTimeImmutable $monday): array
	{
		$context = $this->rotationContextForWeek($rotRows, $monday);
		if ($context !== null) {
			if ($context['contractAvgMinutes'] !== null) {
				return [$context['contractAvgMinutes'], 'rotation_contract'];
			}
			$weekIndex = $this->anchors()->weekIndexForDate($context['pattern'], $monday);
			$patternId = $context['patternId'];
			if (isset($patternWeekSums[$patternId]) && array_key_exists($weekIndex, $patternWeekSums[$patternId])) {
				return [$patternWeekSums[$patternId][$weekIndex], 'rotation_pattern'];
			}
		}
		if ($employee['weeklyTargetMinutes'] !== null) {
			return [$employee['weeklyTargetMinutes'], 'manual'];
		}
		return [null, null];
	}

	/**
	 * Newest rotation assignment covering the week's Monday (mirrors the
	 * facade's `valid_from DESC LIMIT 1` pick, resolved in memory).
	 *
	 * @param list<array<string,mixed>> $rotRows
	 * @return array<string,mixed>|null
	 */
	private function rotationContextForWeek(array $rotRows, DateTimeImmutable $monday): ?array
	{
		$mondayStr = $monday->format('Y-m-d');
		$best = null;
		foreach ($rotRows as $row) {
			if ($row['validFrom'] > $mondayStr) {
				continue;
			}
			if ($row['validTo'] !== null && $row['validTo'] < $mondayStr) {
				continue;
			}
			if ($best === null
				|| $row['validFrom'] > $best['validFrom']
				|| ($row['validFrom'] === $best['validFrom'] && $row['patternId'] > $best['patternId'])) {
				$best = $row;
			}
		}
		return $best;
	}

	/**
	 * Occupancy grouped by (location, date, note, start, end). The note
	 * travels raw in JSON; clients MUST render it as text (NN-06).
	 *
	 * @param list<array<string,mixed>> $assignments
	 * @return list<array<string,mixed>>
	 */
	private function buildLocationDays(array $assignments): array
	{
		$shiftFallback = $this->l10n?->t('Shift') ?? 'Shift';
		$groups = [];
		foreach ($assignments as $a) {
			$key = implode("\x1F", [
				(int) $a['locationId'],
				(string) $a['dutyDate'],
				(string) $a['note'],
				(string) $a['startTime'],
				(string) $a['endTime'],
			]);
			if (!isset($groups[$key])) {
				$groups[$key] = [
					'locationId' => (int) $a['locationId'],
					'locationName' => (string) $a['locationName'],
					'dutyDate' => (string) $a['dutyDate'],
					'label' => (string) $a['note'] !== '' ? (string) $a['note'] : $shiftFallback,
					'startTime' => (string) $a['startTime'],
					'endTime' => (string) $a['endTime'],
					'personsSet' => [],
					'personMinutes' => 0,
				];
			}
			$groups[$key]['personsSet'][(int) $a['employeeId']] = true;
			$groups[$key]['personMinutes'] += (int) $a['minutes'];
		}

		$byLocationDay = [];
		foreach ($groups as $group) {
			$dayKey = $group['locationId'] . '|' . $group['dutyDate'];
			if (!isset($byLocationDay[$dayKey])) {
				$byLocationDay[$dayKey] = [
					'locationId' => $group['locationId'],
					'locationName' => $group['locationName'],
					'dutyDate' => $group['dutyDate'],
					'personMinutes' => 0,
					'lines' => [],
				];
			}
			$byLocationDay[$dayKey]['personMinutes'] += $group['personMinutes'];
			$byLocationDay[$dayKey]['lines'][] = [
				'label' => $group['label'],
				'startTime' => $group['startTime'],
				'endTime' => $group['endTime'],
				'persons' => count($group['personsSet']),
				'personMinutes' => $group['personMinutes'],
			];
		}

		$out = array_values($byLocationDay);
		foreach ($out as &$day) {
			usort($day['lines'], static function (array $a, array $b): int {
				$byStart = strcmp($a['startTime'], $b['startTime']);
				return $byStart !== 0 ? $byStart : strcmp($a['label'], $b['label']);
			});
		}
		unset($day);
		usort($out, static function (array $a, array $b): int {
			$byDate = strcmp($a['dutyDate'], $b['dutyDate']);
			return $byDate !== 0 ? $byDate : ($a['locationId'] <=> $b['locationId']);
		});
		return $out;
	}

	private function anchors(): RotationAnchorService
	{
		return $this->anchors ??= new RotationAnchorService();
	}

	/** Same overnight rule as RosterMinutesExportService::effectiveMinutes. */
	private function effectiveMinutes(string $startTime, string $endTime, int $breakMinutes): int
	{
		$start = $this->toMinuteOfDay($startTime);
		$end = $this->toMinuteOfDay($endTime);
		if ($end <= $start) {
			$end += 24 * 60;
		}
		return max(0, $end - $start - max(0, $breakMinutes));
	}

	private function toMinuteOfDay(string $hhmm): int
	{
		$parts = explode(':', substr($hhmm, 0, 5));
		return ((int) ($parts[0] ?? 0)) * 60 + (int) ($parts[1] ?? 0);
	}
}
