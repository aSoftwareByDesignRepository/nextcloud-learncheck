#!/usr/bin/env node
/**
 * FM-07 dashboard source filter, exercised against the real
 * js/pages/dashboard.js in a vm sandbox: hidden courses must leave every
 * dashboard surface including the daily-challenge source, and nothing else
 * may be dropped.
 * Run: node tests/js/dashboard-hidden.test.cjs
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'pages', 'dashboard.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) { failures += 1; process.stderr.write('FAIL: ' + msg + '\n'); }
	else { process.stdout.write('ok: ' + msg + '\n'); }
}

const fakeEl = () => ({
	appendChild() {}, addEventListener() {}, setAttribute() {}, removeAttribute() {},
	querySelector() { return null; }, querySelectorAll() { return []; },
	classList: { add() {}, remove() {}, toggle() {} },
	hidden: false, textContent: '', innerHTML: ''
});
const lrc = {
	el: () => fakeEl(),
	t: (s) => s,
	n: (s) => s,
	api: () => new Promise(() => {}),
	handleError: () => {},
	toast: () => {},
	fmtDate: () => '',
	fmtDateTime: () => '',
	badge: () => fakeEl(),
	progressBar: () => fakeEl()
};
const sandbox = {
	window: { LRC: lrc },
	LRC: lrc,
	document: {
		getElementById: () => fakeEl(),
		querySelector: () => null,
		createElement: () => fakeEl(),
		addEventListener: () => {},
		body: fakeEl()
	}
};
vm.createContext(sandbox);
vm.runInContext(SRC, sandbox);

const fn = sandbox.window.LRCDashboardVisibleCourses;
assert(typeof fn === 'function', 'visibleCourses is exported for tests');
assert(fn([{ id: 1 }, { id: 2, hidden: true }]).map((c) => c.id).join(',') === '1', 'hidden course leaves the dashboard source (hero/daily/list)');
assert(fn([{ id: 2, hidden: false }]).length === 1, 'explicitly visible course stays');
assert(fn([]).length === 0, 'empty list stays empty');
assert(fn(null).length === 0, 'null payload is safe');

process.exit(failures === 0 ? 0 : 1);
