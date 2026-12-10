/**
 * Week view (FM-03/FM-04) — Soll vs planned summary + room occupancy.
 *
 * Data comes from GET /apps/dutycheck/api/periods/{id}/week-overview
 * (WeekOverviewService). Everything renders through createElement +
 * textContent: the occupancy `label` is planner-controlled free text and
 * must never reach innerHTML (NN-06 stored-XSS vector).
 */
(function () {
	'use strict';

	function t(text, vars) {
		return typeof window.t === 'function' ? window.t('dutycheck', text, vars) : text;
	}

	const hoursFmt = typeof Intl !== 'undefined'
		? new Intl.NumberFormat(undefined, { minimumFractionDigits: 1, maximumFractionDigits: 1 })
		: null;
	const diffFmt = typeof Intl !== 'undefined'
		? new Intl.NumberFormat(undefined, { minimumFractionDigits: 1, maximumFractionDigits: 1, signDisplay: 'exceptZero' })
		: null;

	function fmtHours(minutes) {
		const value = (Number(minutes) || 0) / 60;
		return hoursFmt ? hoursFmt.format(value) : value.toFixed(1);
	}

	function fmtDiff(minutes) {
		const value = (Number(minutes) || 0) / 60;
		return diffFmt ? diffFmt.format(value) : value.toFixed(1);
	}

	function parseDate(dateStr) {
		const parts = String(dateStr || '').split('-').map((p) => Number(p));
		return new Date(parts[0] || 1970, (parts[1] || 1) - 1, parts[2] || 1);
	}

	function toDateStr(date) {
		const mm = String(date.getMonth() + 1).padStart(2, '0');
		const dd = String(date.getDate()).padStart(2, '0');
		return `${date.getFullYear()}-${mm}-${dd}`;
	}

	function weekdayShort(dateStr) {
		try {
			return new Intl.DateTimeFormat(undefined, { weekday: 'short' }).format(parseDate(dateStr));
		} catch (_) {
			return dateStr;
		}
	}

	function dateLong(dateStr) {
		try {
			return new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric', month: 'short' }).format(parseDate(dateStr));
		} catch (_) {
			return dateStr;
		}
	}

	function el(tag, className, text) {
		const node = document.createElement(tag);
		if (className) node.className = className;
		if (text !== undefined && text !== null) node.textContent = String(text);
		return node;
	}

	function clearChildren(node) {
		while (node.firstChild) {
			node.removeChild(node.firstChild);
		}
	}

	function bodyEl() {
		return document.getElementById('dc-roster-week-body');
	}

	function renderLoading() {
		const body = bodyEl();
		if (!body) return;
		clearChildren(body);
		body.setAttribute('aria-busy', 'true');
		const wrap = el('div', 'dc-week-loading');
		wrap.setAttribute('role', 'status');
		wrap.appendChild(el('p', 'dc-week-loading__text', t('Loading…')));
		body.appendChild(wrap);
	}

	function renderError(periodId) {
		const body = bodyEl();
		if (!body) return;
		clearChildren(body);
		body.removeAttribute('aria-busy');
		const wrap = el('div', 'dc-week-error');
		wrap.appendChild(el('p', 'dc-week-error__text', t('Week overview could not be loaded.')));
		const retry = el('button', 'button dc-week-retry', t('Retry'));
		retry.setAttribute('type', 'button');
		retry.addEventListener('click', () => {
			void loadWeek(periodId);
		});
		wrap.appendChild(retry);
		body.appendChild(wrap);
		const Msg = window.DutyCheckMessaging;
		if (Msg && typeof Msg.announce === 'function') {
			Msg.announce(t('Week overview could not be loaded.'), 'error');
		}
	}

	function renderEmpty() {
		const body = bodyEl();
		if (!body) return;
		clearChildren(body);
		body.removeAttribute('aria-busy');
		const wrap = el('div', 'dc-roster-empty-panel dc-week-empty');
		wrap.appendChild(el('p', 'dc-roster-empty-state__text', t('No assignments in this period yet.')));
		const cta = el('button', 'button primary dc-week-add', t('Add assignment'));
		cta.setAttribute('type', 'button');
		cta.addEventListener('click', () => {
			const trigger = document.getElementById('dc-roster-add-assignment');
			if (trigger && typeof trigger.click === 'function') {
				trigger.click();
			} else if (trigger && typeof trigger.focus === 'function') {
				trigger.focus();
			}
		});
		wrap.appendChild(cta);
		body.appendChild(wrap);
	}

	function dayCellValue(entry) {
		if (entry === undefined || entry === null) {
			return null; // outside the period range
		}
		if (typeof entry === 'object') {
			return {
				minutes: Number(entry.minutes) || 0,
				absent: Boolean(entry.absent),
			};
		}
		return { minutes: Number(entry) || 0, absent: false };
	}

	function buildSummaryTable(week, rows) {
		const section = el('div', 'dc-week-section');
		const headingId = `dc-week-title-${week.isoWeekStart}`;
		const heading = el('h4', 'dc-week-subtitle', week.label || week.isoWeekStart);
		heading.id = headingId;
		section.appendChild(heading);

		const wrap = el('div', 'dc-table-wrap');
		const table = el('table');
		table.className = 'dc-table dc-table--cards dc-week-table dc-week-summary-table';
		table.setAttribute('aria-labelledby', headingId);

		const monday = parseDate(week.isoWeekStart);
		const weekdayLabels = [];
		for (let i = 0; i < 7; i++) {
			const day = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + i);
			weekdayLabels.push(weekdayShort(toDateStr(day)));
		}

		const thead = el('thead');
		const headRow = el('tr');
		const headers = [t('Employee'), ...weekdayLabels, t('Week (h)'), t('Soll (h)'), t('Diff (h)')];
		for (const label of headers) {
			const th = el('th', '', label);
			th.setAttribute('scope', 'col');
			headRow.appendChild(th);
		}
		thead.appendChild(headRow);
		table.appendChild(thead);

		const tbody = el('tbody');
		for (const row of rows) {
			const tr = el('tr');
			const nameTh = el('th', 'dc-table__rowhead', row.displayName || `#${row.employeeId}`);
			nameTh.setAttribute('scope', 'row');
			nameTh.setAttribute('data-cell', t('Employee'));
			tr.appendChild(nameTh);

			for (let i = 0; i < 7; i++) {
				const day = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + i);
				const dateStr = toDateStr(day);
				const td = el('td');
				td.setAttribute('data-cell', weekdayLabels[i]);
				const value = dayCellValue((row.days || {})[dateStr]);
				if (value === null) {
					td.appendChild(el('span', 'dc-week-muted', '–'));
				} else {
					td.appendChild(document.createTextNode(fmtHours(value.minutes)));
					if (value.absent) {
						td.appendChild(document.createTextNode(' '));
						td.appendChild(el('span', 'dc-week-off', t('Off')));
					}
				}
				tr.appendChild(td);
			}

			const hasTarget = row.targetMinutes !== null && row.targetMinutes !== undefined;
			const weekTd = el('td', '', fmtHours(row.plannedMinutes));
			weekTd.setAttribute('data-cell', t('Week (h)'));
			tr.appendChild(weekTd);

			const sollTd = el('td', '', hasTarget ? fmtHours(row.targetMinutes) : '—');
			sollTd.setAttribute('data-cell', t('Soll (h)'));
			tr.appendChild(sollTd);

			const diffMinutes = (Number(row.plannedMinutes) || 0) - (Number(row.targetMinutes) || 0);
			const diffClass = !hasTarget ? '' : (diffMinutes < 0 ? 'dc-week-diff dc-week-diff--neg' : (diffMinutes > 0 ? 'dc-week-diff dc-week-diff--pos' : 'dc-week-diff'));
			const diffTd = el('td', diffClass, hasTarget ? fmtDiff(diffMinutes) : '—');
			diffTd.setAttribute('data-cell', t('Diff (h)'));
			tr.appendChild(diffTd);

			tbody.appendChild(tr);
		}
		table.appendChild(tbody);
		wrap.appendChild(table);
		section.appendChild(wrap);
		return section;
	}

	function buildOccupancy(data, dates) {
		const section = el('div', 'dc-week-section');
		const headingId = 'dc-week-occupancy-title';
		const heading = el('h4', 'dc-week-subtitle', t('Room occupancy'));
		heading.id = headingId;
		section.appendChild(heading);

		const locations = Array.isArray(data.locations) && data.locations.length > 0
			? data.locations
			: deriveLocations(data.locationDays || []);
		if (locations.length === 0) {
			section.appendChild(el('p', 'dc-week-muted', '—'));
			return section;
		}

		const byLocationDay = new Map();
		for (const entry of data.locationDays || []) {
			byLocationDay.set(`${entry.locationId}|${entry.dutyDate}`, entry);
		}

		const wrap = el('div', 'dc-table-wrap');
		const table = el('table');
		table.className = 'dc-table dc-table--cards dc-week-table dc-week-occupancy-table';
		table.setAttribute('aria-labelledby', headingId);

		const thead = el('thead');
		const headRow = el('tr');
		const dateTh = el('th', '', t('Date'));
		dateTh.setAttribute('scope', 'col');
		headRow.appendChild(dateTh);
		for (const loc of locations) {
			const th = el('th', '', loc.name);
			th.setAttribute('scope', 'col');
			headRow.appendChild(th);
		}
		thead.appendChild(headRow);
		table.appendChild(thead);

		const totalsByLocation = new Map(locations.map((loc) => [loc.id, 0]));
		const tbody = el('tbody');
		for (const dateStr of dates) {
			const tr = el('tr');
			const dateHead = el('th', 'dc-table__rowhead', dateLong(dateStr));
			dateHead.setAttribute('scope', 'row');
			dateHead.setAttribute('data-cell', t('Date'));
			tr.appendChild(dateHead);

			for (const loc of locations) {
				const td = el('td');
				td.setAttribute('data-cell', loc.name);
				const entry = byLocationDay.get(`${loc.id}|${dateStr}`);
				if (!entry || !Array.isArray(entry.lines) || entry.lines.length === 0) {
					td.appendChild(el('span', 'dc-week-muted', '—'));
				} else {
					totalsByLocation.set(loc.id, (totalsByLocation.get(loc.id) || 0) + (Number(entry.personMinutes) || 0));
					const ul = el('ul', 'dc-week-lines');
					for (const line of entry.lines) {
						let text = `${line.label || ''} ${line.startTime || ''}–${line.endTime || ''}`;
						const persons = Number(line.persons) || 0;
						if (persons > 1) {
							text += ` · ${persons} ${t('people')}`;
						}
						ul.appendChild(el('li', '', text));
					}
					td.appendChild(ul);
				}
				tr.appendChild(td);
			}
			tbody.appendChild(tr);
		}
		table.appendChild(tbody);

		const tfoot = el('tfoot');
		const footRow = el('tr');
		const footHead = el('th', 'dc-table__rowhead', t('Room total'));
		footHead.setAttribute('scope', 'row');
		footHead.setAttribute('data-cell', t('Date'));
		footRow.appendChild(footHead);
		for (const loc of locations) {
			const td = el('td', '', `${fmtHours(totalsByLocation.get(loc.id) || 0)} h`);
			td.setAttribute('data-cell', loc.name);
			footRow.appendChild(td);
		}
		tfoot.appendChild(footRow);
		table.appendChild(tfoot);

		wrap.appendChild(table);
		section.appendChild(wrap);
		return section;
	}

	function deriveLocations(locationDays) {
		const seen = new Map();
		for (const entry of locationDays) {
			if (entry && entry.locationId !== undefined && !seen.has(entry.locationId)) {
				seen.set(entry.locationId, { id: entry.locationId, name: entry.locationName || '' });
			}
		}
		return [...seen.values()];
	}

	function periodDates(period) {
		const dates = [];
		if (!period || !period.startDate || !period.endDate) return dates;
		const start = parseDate(period.startDate);
		const end = parseDate(period.endDate);
		for (let d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
			dates.push(toDateStr(d));
		}
		return dates;
	}

	function renderWeekData(data) {
		const body = bodyEl();
		if (!body || !data) return;
		clearChildren(body);
		body.removeAttribute('aria-busy');

		const employeeWeeks = Array.isArray(data.employeeWeeks) ? data.employeeWeeks : [];
		const locationDays = Array.isArray(data.locationDays) ? data.locationDays : [];
		const totalPlanned = employeeWeeks.reduce((sum, r) => sum + (Number(r.plannedMinutes) || 0), 0);
		if (totalPlanned === 0 && locationDays.length === 0) {
			renderEmpty();
			return;
		}

		const rowsByWeek = new Map();
		for (const row of employeeWeeks) {
			if (!rowsByWeek.has(row.isoWeekStart)) rowsByWeek.set(row.isoWeekStart, []);
			rowsByWeek.get(row.isoWeekStart).push(row);
		}
		const weeks = Array.isArray(data.weeks) && data.weeks.length > 0
			? data.weeks
			: [...rowsByWeek.keys()].map((isoWeekStart) => ({ isoWeekStart, label: isoWeekStart }));

		for (const week of weeks) {
			body.appendChild(buildSummaryTable(week, rowsByWeek.get(week.isoWeekStart) || []));
		}
		body.appendChild(buildOccupancy(data, periodDates(data.period)));
	}

	let weekSeq = 0;

	async function loadWeek(periodId) {
		const id = Number(periodId) || 0;
		if (!id) return null;
		const seq = ++weekSeq;
		renderLoading();
		try {
			const Api = window.DutyCheckApi;
			if (!Api || typeof Api.get !== 'function') {
				throw new Error('WEEK_API_UNAVAILABLE');
			}
			const response = await Api.get(`/apps/dutycheck/api/periods/${id}/week-overview`);
			if (seq !== weekSeq) return null;
			const data = response?.data || null;
			if (!data || !data.period) {
				throw new Error('WEEK_OVERVIEW_INVALID');
			}
			renderWeekData(data);
			return data;
		} catch (err) {
			if (seq !== weekSeq) return null;
			renderError(id);
			return null;
		}
	}

	/**
	 * NH-04/BQ-1: feed the assignment-note datalist with the distinct
	 * non-empty notes already used in this period, so activity labels stay
	 * consistent and occupancy grouping stays clean. Values go through
	 * setAttribute (never HTML), so stored-XSS via notes is impossible.
	 */
	function refreshNoteDatalist(assignments) {
		const list = document.getElementById('dc-assignment-note-list');
		if (!list) return;
		const seen = new Set();
		for (const a of assignments || []) {
			const note = typeof a?.note === 'string' ? a.note : '';
			if (note.trim() === '' || seen.has(note)) continue;
			seen.add(note);
			if (seen.size >= 100) break;
		}
		clearChildren(list);
		for (const note of seen) {
			const option = document.createElement('option');
			option.setAttribute('value', note);
			list.appendChild(option);
		}
	}

	window.DutyCheckRosterWeek = {
		load: loadWeek,
		renderWeekData,
		refreshNoteDatalist,
		// Exposed for the DOM-contract tests.
		_internal: { fmtHours, fmtDiff, periodDates, dayCellValue },
	};
})();
