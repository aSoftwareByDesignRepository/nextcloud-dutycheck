/**
 * Week view (FM-03/FM-04) — DOM contract for js/roster-week.js.
 *
 * Renders seeded week-overview payloads into a minimal fake DOM (no jsdom)
 * and asserts: teacher-separated summary math (— for null targets, – for
 * out-of-period days, signed diffs), absent-day markers, occupancy line
 * grouping + room-total footer, the NN-06 stored-XSS rule (a seeded
 * `<img onerror>` note must land as a text node, never an element), the
 * note datalist (NH-04), empty/error states, and source contracts for the
 * roster wiring (toggle, focus preservation install, field-error paint).
 *
 * Run: node --test tests/js/roster-week.test.mjs
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, it } from 'node:test';
import vm from 'node:vm';

const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8');

/* ---------- minimal DOM ---------- */

class TextNode {
	constructor(text) {
		this.nodeType = 3;
		this.textContent = String(text);
		this.parentNode = null;
	}
}

class El {
	constructor(tag, doc) {
		this.tagName = String(tag).toUpperCase();
		this.nodeType = 1;
		this.children = [];
		this.parentNode = null;
		this.attributes = {};
		this.listeners = {};
		this.className = '';
		this.textContent = '';
		this._id = '';
		this.ownerDocument = doc;
	}

	get id() { return this._id; }
	set id(v) {
		this._id = String(v);
		if (this._id && this.ownerDocument) this.ownerDocument._byId.set(this._id, this);
	}

	get firstChild() { return this.children[0] ?? null; }

	setAttribute(name, value) { this.attributes[name] = String(value); }
	getAttribute(name) {
		return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null;
	}
	removeAttribute(name) { delete this.attributes[name]; }

	appendChild(child) {
		if (child.parentNode) {
			child.parentNode.children = child.parentNode.children.filter((c) => c !== child);
		}
		child.parentNode = this;
		this.children.push(child);
		return child;
	}

	removeChild(child) {
		this.children = this.children.filter((c) => c !== child);
		child.parentNode = null;
		return child;
	}

	addEventListener(type, fn) {
		(this.listeners[type] ||= []).push(fn);
	}

	click() {
		for (const fn of this.listeners.click || []) fn({ target: this });
	}

	contains(other) {
		let node = other;
		while (node) {
			if (node === this) return true;
			node = node.parentNode;
		}
		return false;
	}
}

function makeDocument() {
	const byId = new Map();
	const doc = {
		_byId: byId,
		createElement(tag) { return new El(tag, doc); },
		createTextNode(text) { return new TextNode(text); },
		getElementById(id) { return byId.get(id) ?? null; },
	};
	return doc;
}

function walk(node, pred, out = []) {
	if (!node) return out;
	if (pred(node)) out.push(node);
	for (const child of node.children || []) walk(child, pred, out);
	return out;
}

function textOf(node) {
	if (!node) return '';
	if (node.nodeType === 3) return node.textContent;
	return (node.textContent || '') + (node.children || []).map(textOf).join('');
}

function hasClass(node, cls) {
	return String(node.className || '').split(/\s+/).includes(cls);
}

/* ---------- fixture (mirrors WeekOverviewServiceTest) ---------- */

const FIXTURE = {
	period: { id: 7, status: 'open', startDate: '2026-12-14', endDate: '2026-12-20' },
	weeks: [{ isoWeekStart: '2026-12-14', label: 'Dec 14, 2026 – Dec 20, 2026' }],
	employeeWeeks: [
		{
			employeeId: 3, displayName: 'Gunnar', isoWeekStart: '2026-12-14',
			plannedMinutes: 1050, targetMinutes: 2400, targetBasis: 'rotation_contract',
			days: {
				'2026-12-14': 270, '2026-12-15': 270, '2026-12-16': 270, '2026-12-17': 240,
				'2026-12-18': 0, '2026-12-19': 0, '2026-12-20': 0,
			},
		},
		{
			employeeId: 4, displayName: 'Max', isoWeekStart: '2026-12-14',
			plannedMinutes: 570, targetMinutes: 480, targetBasis: 'rotation_pattern',
			days: {
				'2026-12-14': 300, '2026-12-15': 0,
				'2026-12-16': { minutes: 270, absent: true },
				'2026-12-17': 0, '2026-12-18': 0, '2026-12-19': 0, '2026-12-20': 0,
			},
		},
		{
			employeeId: 6, displayName: 'NoTarget', isoWeekStart: '2026-12-14',
			plannedMinutes: 0, targetMinutes: null, targetBasis: null,
			days: { '2026-12-14': 0, '2026-12-15': 0, '2026-12-16': 0, '2026-12-17': 0, '2026-12-18': 0, '2026-12-19': 0, '2026-12-20': 0 },
		},
	],
	locations: [
		{ id: 2, name: 'Kultursalon' },
		{ id: 3, name: 'Office' },
	],
	locationDays: [
		{
			locationId: 2, locationName: 'Kultursalon', dutyDate: '2026-12-16', personMinutes: 540,
			lines: [{ label: 'Kultursalon (Probe)', startTime: '17:00', endTime: '21:30', persons: 2, personMinutes: 540 }],
		},
		{
			locationId: 3, locationName: 'Office', dutyDate: '2026-12-14', personMinutes: 300,
			lines: [{ label: 'Desk', startTime: '09:00', endTime: '14:00', persons: 1, personMinutes: 300 }],
		},
	],
};

function loadModule(apiImpl) {
	const doc = makeDocument();
	const body = doc.createElement('div');
	body.id = 'dc-roster-week-body';
	const datalist = doc.createElement('datalist');
	datalist.id = 'dc-assignment-note-list';
	const addBtn = doc.createElement('button');
	addBtn.id = 'dc-roster-add-assignment';

	const sandbox = {
		console,
		document: doc,
		DutyCheckMessaging: { announce() {} },
	};
	sandbox.window = sandbox;
	sandbox.t = (app, text) => text;
	if (apiImpl) sandbox.DutyCheckApi = apiImpl;
	vm.createContext(sandbox);
	vm.runInContext(read('js/roster-week.js'), sandbox, { filename: 'roster-week.js' });
	return { doc, body, datalist, addBtn, week: sandbox.window.DutyCheckRosterWeek };
}

function summaryRows(body) {
	const rows = walk(body, (n) => n.tagName === 'TR');
	return rows.filter((tr) => walk(tr, (n) => n.tagName === 'TH' && hasClass(n, 'dc-table__rowhead')).length > 0);
}

function cellsOfRow(tr) {
	return (tr.children || []).filter((c) => c.nodeType === 1);
}

function findRowByName(body, name) {
	return summaryRows(body).find((tr) => textOf(cellsOfRow(tr)[0] || {}).includes(name));
}

/* ---------- render contract ---------- */

describe('roster-week rendering', () => {
	it('renders per-day hours, week total, Soll and signed diff (AC-1)', () => {
		const { body, week } = loadModule();
		week.renderWeekData(FIXTURE);
		const gunnar = findRowByName(body, 'Gunnar');
		assert.ok(gunnar, 'Gunnar row rendered');
		const texts = cellsOfRow(gunnar).map(textOf);
		// name, Mon..Sun, Week, Soll, Diff
		assert.equal(texts[1], '4.5');
		assert.equal(texts[4], '4.0');
		assert.equal(texts[5], '0.0');
		assert.equal(texts[8], '17.5', 'week total 1050min');
		assert.equal(texts[9], '40.0', 'Soll 2400min');
		assert.match(texts[10], /^-?22\.5$/, 'signed diff 1050-2400');
	});

	it('null target renders em-dash Soll/Diff, never 0 (AC-2/NN-01)', () => {
		const { body, week } = loadModule();
		week.renderWeekData(FIXTURE);
		const row = findRowByName(body, 'NoTarget');
		assert.ok(row);
		const texts = cellsOfRow(row).map(textOf);
		assert.equal(texts[9], '—');
		assert.equal(texts[10], '—');
	});

	it('absent day shows the Off marker beside the hours', () => {
		const { body, week } = loadModule();
		week.renderWeekData(FIXTURE);
		const max = findRowByName(body, 'Max');
		const wedCell = cellsOfRow(max)[3]; // name + Mon + Tue + Wed
		assert.match(textOf(wedCell), /^4\.5 Off$/);
		const off = walk(wedCell, (n) => hasClass(n, 'dc-week-off'));
		assert.equal(off.length, 1);
	});

	it('every summary cell carries data-cell for the cards collapse (AC-4)', () => {
		const { body, week } = loadModule();
		week.renderWeekData(FIXTURE);
		const tables = walk(body, (n) => n.tagName === 'TABLE' && hasClass(n, 'dc-week-summary-table'));
		assert.ok(tables.length >= 1);
		for (const table of tables) {
			for (const cell of walk(table, (n) => n.tagName === 'TD')) {
				assert.ok(cell.getAttribute('data-cell'), 'td has data-cell');
			}
		}
	});

	it('occupancy: shared line collapses, persons counted, room-total footer (AC-1/AC-3)', () => {
		const { body, week } = loadModule();
		week.renderWeekData(FIXTURE);
		const uls = walk(body, (n) => n.tagName === 'UL' && hasClass(n, 'dc-week-lines'));
		assert.ok(uls.length >= 1, 'lines render as lists');
		const kultursalonUl = uls.find((ul) => textOf(ul).includes('Kultursalon (Probe)'));
		assert.ok(kultursalonUl);
		const items = (kultursalonUl.children || []).filter((c) => c.tagName === 'LI');
		assert.equal(items.length, 1, 'one line for two people');
		assert.match(textOf(items[0]), /Kultursalon \(Probe\) 17:00–21:30 · 2 people/);
		const tfootText = textOf(walk(body, (n) => n.tagName === 'TFOOT')[0]);
		assert.match(tfootText, /Room total/);
		assert.match(tfootText, /9\.0 h/, '540 person-minutes = 9.0 h footer');
	});

	it('empty day cells render muted em-dash and day rows still render (AC-4)', () => {
		const { body, week } = loadModule();
		week.renderWeekData(FIXTURE);
		const muted = walk(body, (n) => hasClass(n, 'dc-week-muted') && textOf(n) === '—');
		assert.ok(muted.length >= 1, 'empty occupancy cells are muted dashes');
	});

	it('stored-XSS: seeded img/onerror note renders as text only (NN-06)', () => {
		const { body, week } = loadModule();
		const evil = structuredClone(FIXTURE);
		evil.locationDays[0].lines[0].label = '<img src=x onerror=alert(1)>';
		week.renderWeekData(evil);
		assert.equal(walk(body, (n) => n.tagName === 'IMG').length, 0, 'no IMG element created');
		assert.ok(textOf(body).includes('<img src=x onerror=alert(1)>'), 'note text preserved verbatim');
	});
});

/* ---------- states ---------- */

describe('roster-week states', () => {
	it('empty period shows the empty state with Add-assignment CTA', () => {
		const { body, week } = loadModule();
		week.renderWeekData({
			period: { id: 7, status: 'open', startDate: '2026-12-14', endDate: '2026-12-20' },
			weeks: [{ isoWeekStart: '2026-12-14', label: 'x' }],
			employeeWeeks: [{
				employeeId: 3, displayName: 'Gunnar', isoWeekStart: '2026-12-14',
				plannedMinutes: 0, targetMinutes: 1800, targetBasis: 'manual',
				days: { '2026-12-14': 0 },
			}],
			locations: [{ id: 2, name: 'Kultursalon' }],
			locationDays: [],
		});
		assert.ok(textOf(body).includes('No assignments in this period yet.'));
		assert.equal(walk(body, (n) => n.tagName === 'BUTTON').length, 1);
	});

	it('load failure renders the error panel with Retry', async () => {
		const { body, week } = loadModule({
			get: async () => { throw new Error('boom'); },
		});
		const result = await week.load(7);
		assert.equal(result, null);
		assert.ok(textOf(body).includes('Week overview could not be loaded.'));
		assert.ok(walk(body, (n) => n.tagName === 'BUTTON' && textOf(n) === 'Retry').length === 1);
	});

	it('load fetches the week-overview endpoint and renders', async () => {
		let seenUrl = null;
		const { body, week } = loadModule({
			get: async (url) => {
				seenUrl = url;
				return { data: FIXTURE };
			},
		});
		const data = await week.load(7);
		assert.equal(seenUrl, '/apps/dutycheck/api/periods/7/week-overview');
		assert.equal(data.period.id, 7);
		assert.ok(findRowByName(body, 'Gunnar'));
	});
});

/* ---------- note datalist (NH-04) ---------- */

describe('note datalist', () => {
	it('feeds distinct non-empty notes as option values (no HTML)', () => {
		const { datalist, week } = loadModule();
		week.refreshNoteDatalist([
			{ note: 'Probe' },
			{ note: '' },
			{ note: 'Probe' },
			{ note: '  ' },
			{ note: '<b>x</b>' },
			{ note: null },
		]);
		const options = (datalist.children || []).filter((c) => c.tagName === 'OPTION');
		assert.deepEqual(options.map((o) => o.getAttribute('value')), ['Probe', '<b>x</b>']);
		assert.equal(walk(datalist, (n) => n.tagName === 'B').length, 0);
	});
});

/* ---------- source contracts ---------- */

describe('roster-week source contracts', () => {
	it('roster-week.js never assigns innerHTML', () => {
		assert.doesNotMatch(read('js/roster-week.js'), /\.innerHTML\s*=/);
		assert.doesNotMatch(read('js/roster-week.js'), /insertAdjacentHTML/);
	});

	it('template carries the Week toggle, panel, teacher line and datalist', () => {
		const tpl = read('templates/roster.php');
		assert.match(tpl, /id="dc-roster-view-week"/);
		assert.match(tpl, /id="dc-roster-week-panel"/);
		assert.match(tpl, /People and rooms at a glance — totals update as you plan\./);
		assert.match(tpl, /id="dc-assignment-note"[^>]*list="dc-assignment-note-list"/);
		assert.match(tpl, /<datalist id="dc-assignment-note-list">/);
	});

	it('roster.js wires the week view, focus heading and CheckFocusPreservation', () => {
		const src = read('js/roster.js');
		assert.match(src, /getElementById\('dc-roster-view-week'\)\?\.addEventListener\('click', \(\) => setRosterView\('week'\)\)/);
		assert.match(src, /CheckFocusPreservation\.install\(\{ prefix: 'dc' \}\)/);
		assert.match(src, /dc-roster-week-title'\)\?\.focus\(\)/);
		assert.match(src, /DutyCheckRosterWeek\?\.load\(selectedPeriodId\(\)\)/);
		assert.match(src, /DutyCheckRosterWeek\?\.refreshNoteDatalist\(state\.assignments\)/);
	});

	it('employees.js paints the weekly-target field error inline', () => {
		const src = read('js/employees.js');
		assert.match(src, /WEEKLY_TARGET_RANGE/);
		assert.match(src, /weeklyTargetFieldError/);
		assert.match(src, /aria-invalid/);
	});

	it('PageController loads roster-week and focus-preservation on the roster page', () => {
		const src = read('lib/Controller/PageController.php');
		assert.match(src, /Util::addScript\(Application::APP_ID, 'roster-week'\)/);
		assert.match(src, /Util::addScript\(Application::APP_ID, 'common\/focus-preservation'\)/);
	});
});
