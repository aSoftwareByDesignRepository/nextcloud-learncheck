#!/usr/bin/env node
/**
 * FM-02 badge truth on the web course page, exercised against the real
 * js/pages/course.js code in a vm sandbox:
 *   - an open attempt (open_attempt_id) is "in progress" with no Modprog row
 *   - a lesson whose Modprog row is in progress is "in progress"
 *   - a locked module gets no badge, even with an open attempt (lock wins)
 *   - submitted/expired only (no open id) is "not started" (AC2)
 *   - a recorded done module stays done
 * Run: node tests/js/course-badge.test.cjs
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'pages', 'course.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) { failures += 1; process.stderr.write('FAIL: ' + msg + '\n'); }
	else { process.stdout.write('ok: ' + msg + '\n'); }
}

const lrc = {
	el: (tag, attrs, children) => ({ tag, attrs, children }),
	t: (s) => s,
	api: () => new Promise(() => {}),
	handleError: () => {}
};
const sandbox = {
	window: { LRC: lrc },
	LRC: lrc,
	document: {
		querySelector: (sel) => (sel === '.lrc-course' ? { dataset: { courseId: '7' } } : null),
		getElementById: () => null,
		createTextNode: (text) => ({ text }),
		addEventListener: () => {}
	}
};
vm.createContext(sandbox);
vm.runInContext(SRC, sandbox);

const fn = sandbox.window.LRCModuleBadgeStatus;
assert(typeof fn === 'function', 'moduleBadgeStatus is exported for tests');
assert(fn({ unlocked: true, open_attempt_id: 55, progress: null }) === 'in_progress', 'open attempt is in progress without a Modprog row');
assert(fn({ unlocked: true, open_attempt_id: null, progress: { status: 'in_progress' } }) === 'in_progress', 'lesson Modprog in_progress renders in progress');
assert(fn({ unlocked: false, open_attempt_id: 55, progress: null }) === null, 'lock wins over an open attempt');
assert(fn({ unlocked: true, open_attempt_id: null, progress: null }) === 'not_started', 'submitted/expired only (no open id) is not started');
assert(fn({ unlocked: true, open_attempt_id: null, progress: { status: 'done' } }) === 'done', 'a recorded done module stays done');
assert(fn({ unlocked: false, open_attempt_id: null, progress: null }) === null, 'locked untouched module gets no badge');

process.exit(failures === 0 ? 0 : 1);
