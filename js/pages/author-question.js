/**
 * LearnCheck question authoring — canonical question editor.
 *
 * This file has two roles:
 *  1. Library: exposes window.LRCQuestionEditor, the type-aware question
 *     form factory (create + edit). js/pages/author-course.js lazy-loads
 *     this file to reuse the same editor inside its dialogs, so the
 *     payload editors live in exactly one place.
 *  2. Page glue: on /author/question/{id} it locates the question through
 *     the existing author APIs (courses → pools → questions) and renders
 *     the full-page editor with Save/Delete.
 *
 * Payload contract (mirrors lib/Service/ScoringService::validatePayload):
 *  - single:    { options: [{text, correct}], exactly 1 correct, ≥2 options }
 *  - multi:     { options: [{text, correct}], ≥1 correct, ≥2 options }
 *  - truefalse: { correct: bool }
 *  - freetext:  { accepted: [str…], match: {case,diacritics,whitespace,
 *                 homoglyphs}, similarity?: 0..1 }
 *  - numeric:   { value: number, tolerance: {mode: abs|percent, amount} }
 *  - ordering:  { items: [str…] in correct order, ≥2 }
 * Mnemonic travels inside the payload (LearnApiController reads
 * $payload['mnemonic']); explanation/tags are top-level question fields.
 */
(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;

	var TYPES = ['single', 'multi', 'truefalse', 'freetext', 'numeric', 'ordering'];
	var seq = 0;

	function typeLabel(type) {
		switch (type) {
			case 'single': return t('Single choice');
			case 'multi': return t('Multiple choice');
			case 'truefalse': return t('True / false');
			case 'freetext': return t('Free text');
			case 'numeric': return t('Numeric');
			case 'ordering': return t('Ordering');
		}
		return type;
	}

	function field(labelText, control, hint) {
		var wrap = el('div', { class: 'lrc-field' });
		var id = control.id || ('lrc-qe-' + (++seq));
		control.id = id;
		wrap.appendChild(el('label', { class: 'lrc-label', 'for': id, text: labelText }));
		wrap.appendChild(control);
		if (hint) {
			var hintId = id + '-hint';
			var p = el('p', { class: 'lrc-field-hint', id: hintId, text: hint });
			control.setAttribute('aria-describedby', hintId);
			wrap.appendChild(p);
		}
		return wrap;
	}

	function input(type, value, attrs) {
		var a = { class: 'lrc-input', type: type };
		if (attrs) Object.keys(attrs).forEach(function (k) { a[k] = attrs[k]; });
		var n = el('input', a);
		if (value !== undefined && value !== null) n.value = value;
		return n;
	}

	function smallBtn(label, ariaLabel) {
		return el('button', {
			type: 'button', class: 'lrc-btn lrc-btn--ghost lrc-btn--small',
			text: label, 'aria-label': ariaLabel || label
		});
	}

	function clearErrors(root) {
		Array.prototype.forEach.call(
			root.querySelectorAll('[data-lrc-invalid]'), function (c) {
				LRC.clearFieldError(c);
			});
	}

	/* ---------- type-specific payload editors ---------- */

	function optionsEditor(payload, single) {
		var list = el('div', { class: 'lrc-qe-options', role: 'group' });
		var host = el('div');
		var options = (payload && Array.isArray(payload.options) ? payload.options : [])
			.map(function (o, idx) {
				return {
					id: o.id ? String(o.id) : 'opt-' + (idx + 1),
					text: String(o.text || ''), correct: o.correct === true,
					feedback: o.feedback ? String(o.feedback) : '',
					misconception_code: o.misconception_code ? String(o.misconception_code) : ''
				};
			});
		while (options.length < 2) options.push({ id: 'opt-' + (options.length + 1), text: '', correct: false, feedback: '', misconception_code: '' });

		var inputType = single ? 'radio' : 'checkbox';
		var groupName = 'lrc-qe-correct-' + (++seq);

		function row(opt) {
			var correct = el('input', {
				type: inputType, class: 'lrc-qe-option__correct',
				name: groupName
			});
			correct.checked = opt.correct;
			var correctId = 'lrc-qe-optc-' + (++seq);
			correct.id = correctId;
			var text = input('text', opt.text, {
				class: 'lrc-input lrc-qe-option__text', maxlength: '500'
			});
			var textId = 'lrc-qe-optt-' + (++seq);
			text.id = textId;
			var feedback = input('text', opt.feedback || '', {
				class: 'lrc-input lrc-qe-option__feedback', maxlength: '1000'
			});
			var feedbackId = 'lrc-qe-optf-' + (++seq);
			feedback.id = feedbackId;
			var misconception = input('text', opt.misconception_code || '', {
				class: 'lrc-input lrc-qe-option__misconception', maxlength: '64'
			});
			var misconceptionId = 'lrc-qe-optm-' + (++seq);
			misconception.id = misconceptionId;
			var del = smallBtn('×', t('Remove option'));
			var row = el('div', { class: 'lrc-qe-option', 'data-option-id': opt.id }, [
				el('span', { class: 'lrc-qe-option__correctwrap' }, [
					correct,
					el('label', { 'for': correctId, class: 'lrc-label--inline', text: t('Correct') })
				]),
				el('label', { 'for': textId, class: 'lrc-visually-hidden', text: t('Option text') }),
				text,
				del,
				el('div', { class: 'lrc-qe-option__metadata' }, [
					el('label', { 'for': feedbackId, class: 'lrc-label--inline', text: t('Feedback when chosen') }),
					feedback,
					el('label', { 'for': misconceptionId, class: 'lrc-label--inline', text: t('Misconception code') }),
					misconception
				])
			]);
			del.addEventListener('click', function () {
				if (host.querySelectorAll('.lrc-qe-option').length <= 2) {
					LRC.toast(t('At least two options are required.'), 'warn');
					return;
				}
				row.remove();
			});
			// single-choice: radios must be un-checkable by picking another —
			// native radio behavior already handles that within the group.
			return row;
		}

		function rebuild() {
			host.textContent = '';
			options.forEach(function (opt) { host.appendChild(row(opt)); });
		}
		rebuild();

		var add = smallBtn(t('Add option'));
		add.addEventListener('click', function () {
			var r = row({ id: 'opt-new-' + (++seq), text: '', correct: false, feedback: '', misconception_code: '' });
			host.appendChild(r);
			var inp = r.querySelector('.lrc-qe-option__text');
			if (inp) inp.focus();
		});

		list.appendChild(host);
		list.appendChild(add);
		return {
			node: list,
			collect: function (root) {
				var out = [];
				var correctCount = 0;
				var rows = host.querySelectorAll('.lrc-qe-option');
				var valid = true;
				Array.prototype.forEach.call(rows, function (r) {
					var txt = r.querySelector('.lrc-qe-option__text');
					var chk = r.querySelector('.lrc-qe-option__correct');
					var v = txt.value.trim();
					if (v === '') {
						LRC.markFieldError(txt, t('Every option needs text.'));
						valid = false;
					}
					if (chk.checked) correctCount++;
					var feedbackInput = r.querySelector('.lrc-qe-option__feedback');
					var misconceptionInput = r.querySelector('.lrc-qe-option__misconception');
					var optionOut = {
						id: r.getAttribute('data-option-id') || v,
						text: v,
						correct: chk.checked
					};
					var feedbackValue = feedbackInput ? feedbackInput.value.trim() : '';
					var misconceptionValue = misconceptionInput ? misconceptionInput.value.trim() : '';
					if (feedbackValue !== '') optionOut.feedback = feedbackValue;
					if (misconceptionValue !== '') optionOut.misconception_code = misconceptionValue;
					out.push(optionOut);
				});
				if (out.length < 2) {
					LRC.toast(t('At least two options are required.'), 'warn');
					valid = false;
				}
				if (single && correctCount !== 1) {
					var first = host.querySelector('.lrc-qe-option__correct');
					if (first) LRC.markFieldError(first, t('Exactly one option must be correct.'));
					valid = false;
				}
				if (!single && correctCount < 1) {
					var firstM = host.querySelector('.lrc-qe-option__correct');
					if (firstM) LRC.markFieldError(firstM, t('At least one option must be correct.'));
					valid = false;
				}
				return valid ? { options: out } : null;
			}
		};
	}

	function truefalseEditor(payload) {
		var correct = payload && typeof payload.correct === 'boolean' ? payload.correct : true;
		var name = 'lrc-qe-tf-' + (++seq);
		var trueId = 'lrc-qe-tft-' + (++seq);
		var falseId = 'lrc-qe-tff-' + (++seq);
		var tIn = el('input', { type: 'radio', name: name, id: trueId, value: 'true' });
		var fIn = el('input', { type: 'radio', name: name, id: falseId, value: 'false' });
		tIn.checked = correct === true;
		fIn.checked = correct === false;
		var node = el('fieldset', { class: 'lrc-qe-truefalse' }, [
			el('legend', { class: 'lrc-label', text: t('Correct answer') }),
			el('span', { class: 'lrc-qe-tf__opt' }, [tIn, el('label', { 'for': trueId, class: 'lrc-label--inline', text: t('True') })]),
			el('span', { class: 'lrc-qe-tf__opt' }, [fIn, el('label', { 'for': falseId, class: 'lrc-label--inline', text: t('False') })])
		]);
		return {
			node: node,
			collect: function () {
				if (!tIn.checked && !fIn.checked) {
					LRC.markFieldError(tIn, t('Choose the correct answer.'));
					return null;
				}
				return { correct: tIn.checked };
			}
		};
	}

	function listEditor(items, cfg) {
		// Shared dynamic string-list editor (freetext accepted / ordering items).
		var host = el('div');
		var rows = [];
		var values = (items || []).map(function (s) { return String(s); });
		while (values.length < cfg.min) values.push('');

		function row(value) {
			var inp = input('text', value, { maxlength: '500', class: 'lrc-input lrc-qe-list__text' });
			var inpId = 'lrc-qe-li-' + (++seq);
			inp.id = inpId;
			var rowEl = el('div', { class: 'lrc-qe-list__row' }, [
				el('label', { 'for': inpId, class: 'lrc-visually-hidden', text: cfg.rowLabel }),
				inp
			]);
			if (cfg.reorder) {
				var up = smallBtn('↑', t('Move up'));
				var down = smallBtn('↓', t('Move down'));
				up.addEventListener('click', function () {
					var prev = rowEl.previousElementSibling;
					if (prev) host.insertBefore(rowEl, prev);
				});
				down.addEventListener('click', function () {
					var next = rowEl.nextElementSibling;
					if (next) host.insertBefore(next, rowEl);
				});
				rowEl.appendChild(up);
				rowEl.appendChild(down);
			}
			var del = smallBtn('×', t('Remove'));
			del.addEventListener('click', function () {
				if (host.querySelectorAll('.lrc-qe-list__row').length <= cfg.min) {
					LRC.toast(cfg.minMsg, 'warn');
					return;
				}
				rowEl.remove();
			});
			rowEl.appendChild(del);
			rows.push(rowEl);
			return rowEl;
		}

		values.forEach(function (v) { host.appendChild(row(v)); });

		var add = smallBtn(cfg.addLabel);
		add.addEventListener('click', function () {
			var r = row('');
			host.appendChild(r);
			var inp = r.querySelector('input');
			if (inp) inp.focus();
		});

		var node = el('div', { class: 'lrc-qe-list', role: 'group' }, [host, add]);
		return {
			node: node,
			collect: function () {
				var out = [];
				var valid = true;
				Array.prototype.forEach.call(host.querySelectorAll('.lrc-qe-list__row'), function (r) {
					var inp = r.querySelector('input');
					var v = inp.value.trim();
					if (v === '') {
						LRC.markFieldError(inp, cfg.emptyMsg);
						valid = false;
					} else {
						out.push(v);
					}
				});
				if (out.length < cfg.min) {
					LRC.toast(cfg.minMsg, 'warn');
					valid = false;
				}
				return valid ? out : null;
			}
		};
	}

	function freetextEditor(payload) {
		payload = payload || {};
		var accepted = listEditor(payload.accepted || [], {
			min: 1,
			reorder: false,
			rowLabel: t('Accepted answer'),
			addLabel: t('Add accepted answer'),
			emptyMsg: t('Accepted answers cannot be empty.'),
			minMsg: t('At least one accepted answer is required.')
		});

		var rules = payload.match || {};
		function ruleBox(key, label) {
			var cb = el('input', { type: 'checkbox', 'data-rule': key });
			// Normalizer defaults every rule ON when the key is absent —
			// mirror that default in the UI so visual state = scored state.
			cb.checked = rules[key] !== false;
			var id = 'lrc-qe-rule-' + key + '-' + (++seq);
			cb.id = id;
			return el('span', { class: 'lrc-qe-rule' }, [
				cb, el('label', { 'for': id, class: 'lrc-label--inline', text: label })
			]);
		}
		var matchFs = el('fieldset', { class: 'lrc-qe-rules' }, [
			el('legend', { class: 'lrc-label', text: t('Match rules') }),
			ruleBox('case', t('Ignore case')),
			ruleBox('diacritics', t('Ignore diacritics')),
			ruleBox('whitespace', t('Ignore extra whitespace')),
			ruleBox('homoglyphs', t('Ignore lookalike characters'))
		]);

		var sim = input('number',
			payload.similarity !== undefined && payload.similarity !== null ? payload.similarity : '',
			{ min: '0', max: '1', step: '0.05' });
		var simField = field(t('Similarity threshold (optional)'), sim,
			t('0–1, e.g. 0.8 accepts minor typos. Empty means exact matches only.'));

		var node = el('div', null, [
			el('p', { class: 'lrc-label', text: t('Accepted answers') }),
			accepted.node,
			matchFs,
			simField
		]);
		return {
			node: node,
			collect: function () {
				var list = accepted.collect();
				var s = sim.value.trim();
				var simVal = null;
				if (s !== '') {
					simVal = parseFloat(s);
					if (isNaN(simVal) || simVal < 0 || simVal > 1) {
						LRC.markFieldError(sim, t('Threshold must be between 0 and 1.'));
						return null;
					}
				}
				if (!list) return null;
				var match = {};
				['case', 'diacritics', 'whitespace', 'homoglyphs'].forEach(function (k) {
					var cb = node.querySelector('input[data-rule="' + k + '"]');
					match[k] = cb ? cb.checked : true;
				});
				var payload = { accepted: list, match: match };
				if (simVal !== null) payload.similarity = simVal;
				return payload;
			}
		};
	}

	function numericEditor(payload) {
		payload = payload || {};
		var tol = payload.tolerance || {};
		var val = input('number', payload.value !== undefined ? payload.value : '', { step: 'any', required: 'required' });
		var amount = input('number', tol.amount !== undefined ? tol.amount : '0', { min: '0', step: 'any' });
		var mode = el('select', { class: 'lrc-select' }, [
			el('option', { value: 'abs', text: t('Absolute'), selected: tol.mode !== 'percent' ? 'selected' : null }),
			el('option', { value: 'percent', text: t('Percent'), selected: tol.mode === 'percent' ? 'selected' : null })
		]);
		var node = el('div', null, [
			field(t('Expected value'), val),
			field(t('Tolerance mode'), mode),
			field(t('Tolerance amount'), amount, t('0 means the answer must match exactly.'))
		]);
		return {
			node: node,
			collect: function () {
				var v = val.value.trim();
				if (v === '' || isNaN(parseFloat(v))) {
					LRC.markFieldError(val, t('A numeric expected value is required.'));
					return null;
				}
				var a = amount.value.trim() === '' ? 0 : parseFloat(amount.value);
				if (isNaN(a) || a < 0) {
					LRC.markFieldError(amount, t('Tolerance must be zero or greater.'));
					return null;
				}
				return { value: parseFloat(v), tolerance: { mode: mode.value, amount: a } };
			}
		};
	}

	function orderingEditor(payload) {
		var items = listEditor((payload && payload.items) || [], {
			min: 2,
			reorder: true,
			rowLabel: t('Ordering item'),
			addLabel: t('Add item'),
			emptyMsg: t('Items cannot be empty.'),
			minMsg: t('Ordering needs at least two items.')
		});
		var node = el('div', { class: 'lrc-form' }, [
			el('p', { class: 'lrc-label', text: t('Items in correct order') }),
			el('p', { class: 'lrc-field-hint', text: t('Arrange the steps the way a correct answer must sequence them; learners see them shuffled.') }),
			items.node
		]);
		return {
			node: node,
			collect: function () {
				var list = items.collect();
				return list ? { items: list } : null;
			}
		};
	}

	function buildPayloadEditor(type, payload) {
		switch (type) {
			case 'single': return optionsEditor(payload, true);
			case 'multi': return optionsEditor(payload, false);
			case 'truefalse': return truefalseEditor(payload);
			case 'freetext': return freetextEditor(payload);
			case 'numeric': return numericEditor(payload);
			case 'ordering': return orderingEditor(payload);
		}
		return { node: el('div'), collect: function () { return null; } };
	}

	/* ---------- question form factory ---------- */

	/**
	 * createEditor({ question }) → { node, collect }
	 * question null → create mode (type selectable); otherwise edit mode
	 * (type immutable — the update API never retypes a question).
	 * collect() returns null and marks inline errors when invalid; on
	 * success: { stem, type, payload, explanation, tags }.
	 */
	function createEditor(opts) {
		opts = opts || {};
		var q = opts.question || null;
		var payload = (q && q.payload) || {};
		var payloadType = q ? q.type : 'single'; // type the stored payload belongs to
		var currentType = q ? q.type : 'single';

		var stem = el('textarea', { class: 'lrc-input lrc-qe-stem', rows: '3', maxlength: '4000', required: 'required' });
		if (q) stem.value = q.stem || '';
		var stemField = field(t('Question'), stem);

		// FM-04: content language drives built-in learner labels (True/False).
		// "Automatic" means the author's display language at save time.
		var langSel = el('select', { class: 'lrc-select' });
		langSel.appendChild(el('option', { value: '', text: t('Automatic (your display language)') }));
		langSel.appendChild(el('option', { value: 'de', text: 'Deutsch' }));
		langSel.appendChild(el('option', { value: 'en', text: 'English' }));
		langSel.value = (payload && typeof payload.lang === 'string') ? payload.lang : '';
		var langField = field(t('Content language'), langSel,
			t('The language this question is written in — learners see built-in labels like True/False in it.'));

		var payloadHost = el('div', { class: 'lrc-qe-payload' });
		var editor = null;

		function mountPayload(type) {
			payloadHost.textContent = '';
			// Only prefill when the stored payload actually matches the type
			// being edited — carrying single-choice options into a numeric
			// editor would seed garbage.
			editor = buildPayloadEditor(type, type === payloadType ? payload : null);
			payloadHost.appendChild(editor.node);
		}

		var typeControl;
		if (q) {
			typeControl = el('p', { class: 'lrc-qe-typefixed' }, [
				LRC.badge('neutral', typeLabel(q.type))
			]);
		} else {
			var sel = el('select', { class: 'lrc-select' });
			TYPES.forEach(function (ty) {
				sel.appendChild(el('option', { value: ty, text: typeLabel(ty) }));
			});
			sel.value = currentType;
			sel.addEventListener('change', function () {
				currentType = sel.value;
				mountPayload(currentType);
			});
			typeControl = field(t('Question type'), sel);
		}

		var explanation = el('textarea', { class: 'lrc-input', rows: '2', maxlength: '4000' });
		if (q && q.explanation) explanation.value = q.explanation;
		var mnemonic = input('text', payload && payload.mnemonic ? payload.mnemonic : '', { maxlength: '500' });
		var tags = input('text', q && Array.isArray(q.tags) ? q.tags.join(', ') : '', { maxlength: '500' });

		mountPayload(currentType);

		var node = el('div', { class: 'lrc-qe' }, [
			typeControl,
			stemField,
			langField,
			payloadHost,
			el('details', { class: 'lrc-details' }, [
				el('summary', { text: t('Feedback & organisation') }),
				field(t('Explanation'), explanation, t('Shown after answering — explain why the correct answer is correct.')),
				field(t('Mnemonic'), mnemonic, t('Optional memory hook shown with the feedback.')),
				field(t('Tags'), tags, t('Comma-separated, e.g. safety, chapter-3.'))
			])
		]);

		return {
			node: node,
			/**
			 * collect() → valid payload object or null (inline errors marked).
			 */
			collect: function () {
				clearErrors(node);
				var stemVal = stem.value.trim();
				var valid = true;
				if (stemVal === '') {
					LRC.markFieldError(stem, t('The question text is required.'));
					valid = false;
				}
				var pl = editor ? editor.collect() : null;
				if (!pl) valid = false;
				if (!valid) return null;
				var mn = mnemonic.value.trim();
				if (mn !== '') pl.mnemonic = mn;
				var tagList = tags.value.split(',')
					.map(function (s) { return s.trim(); })
					.filter(function (s) { return s !== ''; });
				return {
					stem: stemVal,
					type: currentType,
					payload: pl,
					lang: langSel.value !== '' ? langSel.value : null,
					explanation: explanation.value.trim(),
					tags: tagList
				};
			}
		};
	}

	window.LRCQuestionEditor = {
		TYPES: TYPES,
		typeLabel: typeLabel,
		createEditor: createEditor
	};

	/* ---------- page glue: /author/question/{id} ---------- */

	var pageHost = document.querySelector('.lrc-author-question');
	if (!pageHost) return; // loaded as a library only
	var questionId = parseInt(pageHost.getAttribute('data-question-id') || '0', 10);
	var editorHost = document.getElementById('lrc-aq-editor');
	if (!editorHost || !questionId) return;

	function renderStatus(msg) {
		editorHost.textContent = '';
		editorHost.appendChild(el('p', { class: 'lrc-field-hint', text: msg, role: 'status' }));
	}

	/**
	 * There is no single-question GET endpoint; the question is located
	 * through the author's editable courses (course → pools → questions).
	 */
	function locateQuestion() {
		renderStatus(t('Loading question…'));
		return LRC.api('/courses?author=1').then(function (r) {
			var courses = r.courses || [];
			var chain = Promise.resolve(null);
			courses.forEach(function (c) {
				chain = chain.then(function (found) {
					if (found) return found;
					return LRC.api('/courses/' + c.id + '/pools').then(function (pr) {
						var inner = Promise.resolve(null);
						(pr.pools || []).forEach(function (p) {
							inner = inner.then(function (foundInner) {
								if (foundInner) return foundInner;
								return LRC.api('/pools/' + p.id + '/questions').then(function (qr) {
									var hit = (qr.questions || []).filter(function (qq) {
										return parseInt(qq.id, 10) === questionId;
									})[0];
									return hit ? { question: hit, pool: p, course: c } : null;
								});
							});
						});
						return inner;
					});
				});
			});
			return chain;
		});
	}

	function renderEditor(ctx) {
		var q = ctx.question;
		editorHost.textContent = '';

		var nav = el('p', { class: 'lrc-qe-back' });
		var back = el('a', {
			class: 'lrc-btn lrc-btn--ghost lrc-btn--small',
			href: LRC.appBase() + '/author/course/' + ctx.course.id,
			text: t('Back to course editor')
		});
		nav.appendChild(back);
		editorHost.appendChild(nav);

		editorHost.appendChild(el('p', { class: 'lrc-field-hint', text: ctx.course.title + ' · ' + ctx.pool.title }));

		var editor = createEditor({ question: q });
		editorHost.appendChild(editor.node);

		var actions = el('div', { class: 'lrc-dialog__actions lrc-qe-actions' });
		var del = el('button', { type: 'button', class: 'lrc-btn lrc-btn--danger', text: t('Delete question') });
		var save = el('button', { type: 'button', class: 'lrc-btn lrc-btn--primary', text: t('Save question') });
		actions.appendChild(del);
		actions.appendChild(save);
		editorHost.appendChild(actions);

		var guard = LRC.busyGuard(save);
		save.addEventListener('click', function () {
			var data = editor.collect();
			if (!data) {
				LRC.toast(t('Please fix the highlighted fields.'), 'warn');
				return;
			}
			if (!guard.tryStart()) return;
			LRC.api('/questions/' + q.id, {
				method: 'PUT',
				json: {
					stem: data.stem,
					payload: data.payload,
					lang: data.lang,
					explanation: data.explanation,
					tags: data.tags
				}
			}).then(function () {
				guard.end();
				LRC.toast(t('Question saved.'), 'success');
			}).catch(function (e) {
				guard.end();
				LRC.handleError(e);
			});
		});

		del.addEventListener('click', function () {
			LRC.confirmDialog(
				t('Delete this question?'),
				t('This removes the question from the pool. Existing attempt history is kept.')
			).then(function (ok) {
				if (!ok) return;
				LRC.api('/questions/' + q.id, { method: 'DELETE' }).then(function () {
					location.href = LRC.appBase() + '/author/course/' + ctx.course.id;
				}).catch(LRC.handleError);
			});
		});
	}

	locateQuestion().then(function (ctx) {
		if (!ctx) {
			renderStatus(t('This question could not be found in any of your editable courses. It may have been deleted.'));
			return;
		}
		renderEditor(ctx);
	}).catch(LRC.handleError);
})();
