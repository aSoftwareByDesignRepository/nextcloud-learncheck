#!/usr/bin/env node
/**
 * Behavioural tests for the LearnCheck question editor factory
 * (js/pages/author-question.js → window.LRCQuestionEditor).
 *
 * Uses a minimal DOM shim covering exactly the subset the editor uses.
 * Run: node tests/js/author-question.test.cjs
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..', '..');
const SRC = fs.readFileSync(path.join(ROOT, 'js', 'pages', 'author-question.js'), 'utf8');

let failures = 0;
function assert(cond, msg) {
	if (!cond) {
		failures += 1;
		process.stderr.write('FAIL: ' + msg + '\n');
	} else {
		process.stdout.write('ok: ' + msg + '\n');
	}
}

/* ---------- minimal DOM shim ---------- */

function makeNode(tag) {
	const node = {
		tagName: String(tag).toUpperCase(),
		children: [],
		childNodes: [],
		attrs: {},
		listeners: {},
		className: '',
		textContent: '',
		checked: false,
		hidden: false,
		disabled: false,
		parentNode: null,
	};
	let _value = '';
	Object.defineProperty(node, 'value', {
		get() { return _value; },
		set(v) { _value = v === null || v === undefined ? '' : String(v); },
	});
	node.setAttribute = function (k, v) { node.attrs[k] = String(v); };
	node.getAttribute = function (k) { return k in node.attrs ? node.attrs[k] : null; };
	node.removeAttribute = function (k) { delete node.attrs[k]; };
	node.appendChild = function (c) {
		c.parentNode = node;
		node.children.push(c);
		node.childNodes.push(c);
		// emulate <select> value semantics: selected option wins, else first option
		if (node.tagName === 'SELECT' && c.tagName === 'OPTION') {
			if (c.getAttribute && c.getAttribute('selected') !== null) {
				node.value = c.getAttribute('value') || c.textContent || '';
			} else if (node.value === '') {
				node.value = c.getAttribute('value') || c.textContent || '';
			}
		}
		return c;
	};
	node.insertBefore = function (c, ref) {
		c.parentNode = node;
		const i = node.children.indexOf(ref);
		node.children.splice(i < 0 ? node.children.length : i, 0, c);
		return c;
	};
	node.remove = function () {
		if (!node.parentNode) return;
		const i = node.parentNode.children.indexOf(node);
		if (i >= 0) node.parentNode.children.splice(i, 1);
		node.parentNode = null;
	};
	node.addEventListener = function (ev, fn) {
		(node.listeners[ev] = node.listeners[ev] || []).push(fn);
	};
	node.focus = function () {};
	node.insertAdjacentElement = function (pos, el) {
		if (node.parentNode) node.parentNode.appendChild(el);
	};
	return node;
}

function descendants(node, out) {
	out = out || [];
	for (const c of node.children) {
		out.push(c);
		descendants(c, out);
	}
	return out;
}

function matches(node, selector) {
	selector = selector.trim();
	// supported: '.cls', 'tag', 'tag.cls', 'input[data-rule="x"]', '[data-x]'
	const attrMatch = selector.match(/^([a-z]*)(\[data-([a-z-]+)(?:="([^"]*)")?\])?(\.[a-z0-9_-]+)?$/i);
	if (!attrMatch) return false;
	const [, tag, attrWhole, attrName, attrVal, cls] = attrMatch;
	if (tag && node.tagName !== tag.toUpperCase()) return false;
	if (attrName) {
		const v = node.getAttribute('data-' + attrName);
		if (v === null) return false;
		if (attrVal !== undefined && v !== attrVal) return false;
	}
	if (cls) {
		const want = cls.slice(1);
		if (!node.className.split(/\s+/).includes(want)) return false;
	}
	if (!tag && !attrName && cls) {
		// pure class selector already handled
	}
	return true;
}

function querySelectorAll(node, selector) {
	return descendants(node).filter((n) => matches(n, selector));
}
function querySelector(node, selector) {
	const all = querySelectorAll(node, selector);
	return all.length ? all[0] : null;
}

function bootShim() {
	const documentNode = makeNode('#document');
	documentNode.createElement = (tag) => {
		const n = makeNode(tag);
		n.querySelector = function (sel) { return querySelector(n, sel); };
		n.querySelectorAll = function (sel) { return querySelectorAll(n, sel); };
		return n;
	};
	documentNode.createTextNode = (txt) => ({ textContent: String(txt), nodeType: 3 });
	documentNode.querySelector = () => null;
	documentNode.getElementById = () => null;
	documentNode.head = makeNode('head');
	documentNode.body = makeNode('body');
	documentNode.addEventListener = () => {};

	const marked = [];
	const LRC = {
		t: (s) => s,
		el: function (tag, attrs, children) {
			const node = documentNode.createElement(tag);
			if (attrs) {
				Object.keys(attrs).forEach((k) => {
					const v = attrs[k];
					if (v === null || v === undefined || v === false) return;
					if (k === 'class') node.className = v;
					else if (k === 'text') node.textContent = v;
					else if (k.slice(0, 2) === 'on' && typeof v === 'function') node.addEventListener(k.slice(2).toLowerCase(), v);
					else node.setAttribute(k, v === true ? '' : v);
				});
			}
			(children || []).forEach((c) => {
				if (c) node.appendChild(typeof c === 'string' ? documentNode.createTextNode(c) : c);
			});
			return node;
		},
		badge: () => makeNode('span'),
		toast: () => {},
		markFieldError: (input, msg) => { marked.push({ input, msg }); input.setAttribute('aria-invalid', 'true'); input.setAttribute('data-lrc-invalid', '1'); },
		clearFieldError: (input) => { input.removeAttribute('data-lrc-invalid'); },
	};

	const sandbox = {
		window: { LRC },
		document: documentNode,
		location: { href: '' },
		console,
	};
	sandbox.window.LRC = LRC;
	sandbox.LRC = LRC; // browsers expose window props as globals
	vm.createContext(sandbox);
	vm.runInContext(SRC, sandbox);
	return { sandbox, marked, documentNode };
}

function fillOptions(editorNode, texts, correctIdx) {
	const rows = querySelectorAll(editorNode, '.lrc-qe-option');
	rows.forEach((r, i) => {
		querySelector(r, '.lrc-qe-option__text').value = texts[i] || '';
		const chk = querySelector(r, '.lrc-qe-option__correct');
		chk.checked = Array.isArray(correctIdx) ? correctIdx.includes(i) : correctIdx === i;
	});
	return rows;
}

function setStem(node, value) {
	querySelector(node, '.lrc-qe-stem').value = value;
}

/* ---------- tests ---------- */

// 1. Library is exposed even without the page host.
{
	const { sandbox } = bootShim();
	assert(sandbox.window.LRCQuestionEditor, 'LRCQuestionEditor exposed');
	assert(Array.isArray(sandbox.window.LRCQuestionEditor.TYPES)
		&& sandbox.window.LRCQuestionEditor.TYPES.length === 6, 'six question types exposed');
	assert(sandbox.window.LRCQuestionEditor.typeLabel('numeric') === 'Numeric', 'typeLabel numeric');
}

// 2. single: valid when exactly one correct, invalid otherwise.
{
	const { sandbox, marked } = bootShim();
	const QE = sandbox.window.LRCQuestionEditor;
	const ed = QE.createEditor({ question: null });
	setStem(ed.node, 'Capital of France?');
	fillOptions(ed.node, ['Paris', 'London'], 0);
	const out = ed.collect();
	assert(out && out.type === 'single' && out.payload.options.length === 2
		&& out.payload.options[0].correct === true && out.payload.options[1].correct === false,
		'single: valid payload with exactly one correct');

	fillOptions(ed.node, ['Paris', 'London'], -1);
	marked.length = 0;
	assert(ed.collect() === null, 'single: zero correct rejected');
	assert(marked.length > 0, 'single: zero correct marks inline error');

	fillOptions(ed.node, ['Paris', ''], 0);
	assert(ed.collect() === null, 'single: empty option text rejected');
}

// 3. multi: at least one correct required.
{
	const { sandbox } = bootShim();
	const QE = sandbox.window.LRCQuestionEditor;
	const ed = QE.createEditor({ question: { id: 5, type: 'multi', stem: 's', payload: {}, tags: [] } });
	setStem(ed.node, 'Pick all even numbers');
	fillOptions(ed.node, ['2', '3'], [0]);
	const out = ed.collect();
	assert(out && out.type === 'multi' && out.payload.options[0].correct === true, 'multi: valid with one correct');
	fillOptions(ed.node, ['2', '3'], []);
	assert(ed.collect() === null, 'multi: zero correct rejected');
	assert(out.type === 'multi', 'multi: edit mode keeps immutable type');
}

// 4. truefalse roundtrip.
{
	const { sandbox } = bootShim();
	const QE = sandbox.window.LRCQuestionEditor;
	const ed = QE.createEditor({ question: { id: 7, type: 'truefalse', stem: 's', payload: { correct: false }, tags: [] } });
	setStem(ed.node, 'Water is wet');
	const out = ed.collect();
	assert(out && out.payload.correct === false, 'truefalse: prefilled false survives collect');
}

// 5. freetext: accepted required, similarity bounds.
{
	const { sandbox } = bootShim();
	const QE = sandbox.window.LRCQuestionEditor;
	const ed = QE.createEditor({ question: { id: 9, type: 'freetext', stem: 's', payload: { accepted: ['einstein'], similarity: 0.8 }, tags: [] } });
	setStem(ed.node, 'Who wrote E=mc²?');
	const out = ed.collect();
	assert(out && out.payload.accepted.length === 1 && out.payload.accepted[0] === 'einstein',
		'freetext: accepted answer collected');
	assert(out && Math.abs(out.payload.similarity - 0.8) < 1e-9, 'freetext: similarity collected');
	assert(out && out.payload.match && out.payload.match.case === true, 'freetext: match rules default on');
}

// 6. numeric: value required, tolerance shape.
{
	const { sandbox } = bootShim();
	const QE = sandbox.window.LRCQuestionEditor;
	const ed = QE.createEditor({ question: { id: 11, type: 'numeric', stem: 's', payload: { value: 42, tolerance: { mode: 'percent', amount: 5 } }, tags: [] } });
	setStem(ed.node, 'Meaning of life?');
	const out = ed.collect();
	assert(out && out.payload.value === 42, 'numeric: value collected');
	assert(out && out.payload.tolerance.mode === 'percent' && out.payload.tolerance.amount === 5,
		'numeric: tolerance collected');
}

// 7. ordering: needs 2+ items, order preserved.
{
	const { sandbox } = bootShim();
	const QE = sandbox.window.LRCQuestionEditor;
	const ed = QE.createEditor({ question: { id: 13, type: 'ordering', stem: 's', payload: { items: ['first', 'second', 'third'] }, tags: [] } });
	setStem(ed.node, 'Order the steps');
	const out = ed.collect();
	assert(out && out.payload.items.join('|') === 'first|second|third', 'ordering: item order preserved');
}

// 8. stem required across types.
{
	const { sandbox, marked } = bootShim();
	const QE = sandbox.window.LRCQuestionEditor;
	const ed = QE.createEditor({ question: null });
	setStem(ed.node, '   ');
	fillOptions(ed.node, ['a', 'b'], 0);
	marked.length = 0;
	assert(ed.collect() === null, 'blank stem rejected');
	assert(marked.length > 0, 'blank stem marks inline error');
}

// 9. mnemonic + tags + explanation collected.
{
	const { sandbox } = bootShim();
	const QE = sandbox.window.LRCQuestionEditor;
	const ed = QE.createEditor({ question: null });
	setStem(ed.node, 'Q?');
	fillOptions(ed.node, ['a', 'b'], 0);
	// fill mnemonic/tags/explanation inputs (the two text inputs after payload + textarea)
	const inputs = querySelectorAll(ed.node, 'input').filter((n) => n.getAttribute('maxlength') === '500');
	const mnemonicInput = inputs[inputs.length - 2];
	const tagsInput = inputs[inputs.length - 1];
	if (mnemonicInput) mnemonicInput.value = 'ROYGBIV';
	if (tagsInput) tagsInput.value = 'colors, light';
	const textareas = querySelectorAll(ed.node, 'textarea').filter((n) => n.getAttribute('rows') === '2');
	if (textareas[0]) textareas[0].value = 'Because physics.';
	const out = ed.collect();
	assert(out && out.payload.mnemonic === 'ROYGBIV', 'mnemonic stored inside payload');
	assert(out && out.tags.length === 2 && out.tags[0] === 'colors', 'tags split on commas');
	assert(out && out.explanation === 'Because physics.', 'explanation collected');
}

if (failures) {
	process.stderr.write(failures + ' failure(s)\n');
	process.exit(1);
}
process.stdout.write('all question-editor tests passed\n');
