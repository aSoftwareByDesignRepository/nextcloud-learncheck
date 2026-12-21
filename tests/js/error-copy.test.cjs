#!/usr/bin/env node
/**
 * §9.2 error-copy contract behaviour: describe(code) returns a localized
 * sentence + recovery for known codes and null for everything else (the
 * caller then falls back to the server message).
 * Run: node tests/js/error-copy.test.cjs
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'common', 'error-copy.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) { failures += 1; process.stderr.write('FAIL: ' + msg + '\n'); }
	else { process.stdout.write('ok: ' + msg + '\n'); }
}

const sandbox = {
	window: {
		OC: { L10N: { translate: (app, s) => '[' + app + '] ' + s } },
	},
};
vm.createContext(sandbox);
vm.runInContext(SRC, sandbox);

const pack = sandbox.window.LRCErrorCopy;
assert(pack && typeof pack.describe === 'function', 'LRCErrorCopy.describe is exported');

for (const code of ['restart_limit', 'restart_not_allowed', 'attempt_closed', 'preview_readonly']) {
	const copy = pack.describe(code);
	assert(copy && typeof copy.sentence === 'string' && copy.sentence.length > 10, code + ' has a sentence');
	assert(copy && typeof copy.recovery === 'string' && copy.recovery.length > 10, code + ' has a recovery action');
	assert(copy && copy.sentence.startsWith('[learncheck] '), code + ' is localized through the app catalog');
}
assert(pack.describe('not_a_real_code') === null, 'unknown codes fall back (null)');

if (failures > 0) { process.exit(1); }
process.stdout.write('All error-copy assertions passed.\n');
