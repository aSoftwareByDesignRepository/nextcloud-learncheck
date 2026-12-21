#!/usr/bin/env node
/**
 * FM-03 resume-index contract: the exported resumeIndexFor helper from
 * js/pages/session.js must land on the first unanswered snapshot, on 0 for a
 * fresh attempt, and on the last index when every question is answered but
 * the attempt is still open (AS-01).
 * Run: node tests/js/session-resume.test.cjs
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'pages', 'session.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) { failures += 1; process.stderr.write('FAIL: ' + msg + '\n'); }
	else { process.stdout.write('ok: ' + msg + '\n'); }
}

const lrc = { el: () => null, t: (s) => s, api: () => new Promise(() => {}), handleError: () => {} };
const sandbox = {
	window: { LRC: lrc },
	LRC: lrc,
	document: { querySelector: (sel) => (sel === '.lrc-session' ? { dataset: { attemptId: '7' } } : null), getElementById: () => null },
};
vm.createContext(sandbox);
vm.runInContext(SRC, sandbox);

const fn = sandbox.window.LRCSessionResumeIndex;
assert(typeof fn === 'function', 'resumeIndexFor is exported for tests');

assert(fn([]) === 0, 'empty question list resumes at 0');
assert(fn([{ answered: false }, { answered: false }]) === 0, 'fresh attempt starts at 0');
assert(fn([{ answered: true }, { answered: false }, { answered: false }]) === 1, '3/20 answered lands on next unanswered');
assert(fn([{ answered: true }, { answered: true }, { answered: true }]) === 2, 'all answered unsubmitted lands on last index');
assert(fn([{ answered: false }, { answered: true }]) === 0, 'first unanswered wins even at index 0');

// FM-03 AC3: an all-answered resume must render as answered so Finish (not a
// re-answer form) is the visible action.
const answeredFn = sandbox.window.LRCSessionResumeAnswered;
assert(typeof answeredFn === 'function', 'resumeAnsweredFor is exported for tests');
assert(answeredFn([]) === false, 'empty list is not answered');
assert(answeredFn([{ answered: true }, { answered: false }]) === false, 'partially answered is not answered');
assert(answeredFn([{ answered: true }, { answered: true }]) === true, 'all answered resumes as answered');
assert(answeredFn([{ answered: false }, { answered: true }]) === false, 'one open question is not answered');

// FM-03 AC9: the restart request_id is minted once and reused on retry, so a
// lost response cannot abandon a second attempt or burn a second cap slot.
const ridFn = sandbox.window.LRCSessionRestartRequestId;
assert(typeof ridFn === 'function', 'restartRequestIdFor is exported for tests');
const firstRid = ridFn(null, 7, 1000);
assert(firstRid === 'restart-1000-7', 'first restart mints a deterministic id');
assert(ridFn(firstRid, 7, 9999) === firstRid, 'retry after a lost response reuses the same id');
assert(ridFn(null, 8, 2000) === 'restart-2000-8', 'a different module gets its own id');

if (failures > 0) { process.exit(1); }
process.stdout.write('All session-resume assertions passed.\n');
