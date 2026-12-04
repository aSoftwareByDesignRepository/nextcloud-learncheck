/**
 * LearnCheck course editor — modules + pools + question authoring.
 *
 * Question create/edit dialogs reuse the canonical editor from
 * js/pages/author-question.js (window.LRCQuestionEditor), lazy-loaded by
 * rewriting this script's own URL — same directory, same cache-busting,
 * no hardcoded webroot assumptions.
 */
(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var courseId = document.querySelector('.lrc-author-course').dataset.courseId;

	var poolsCache = [];
	var editorLibPromise = null;

	/* ---------- lazy editor library ---------- */

	function loadEditorLib() {
		if (window.LRCQuestionEditor) return Promise.resolve(window.LRCQuestionEditor);
		if (editorLibPromise) return editorLibPromise;
		editorLibPromise = new Promise(function (resolve, reject) {
			var own = document.querySelector('script[src*="pages/author-course"]');
			if (!own) {
				reject(new Error('editor library URL not derivable'));
				return;
			}
			var s = document.createElement('script');
			s.src = own.src.replace('author-course', 'author-question');
			s.onload = function () {
				if (window.LRCQuestionEditor) resolve(window.LRCQuestionEditor);
				else reject(new Error('editor library did not initialise'));
			};
			s.onerror = function () { reject(new Error('editor library failed to load')); };
			document.head.appendChild(s);
		});
		return editorLibPromise;
	}

	/* ---------- question dialogs ---------- */

	function questionDialog(poolId, question) {
		loadEditorLib().then(function (QE) {
			var editor = QE.createEditor({ question: question || null });
			LRC.openDialog({
				title: question ? t('Edit question') : t('New question'),
				wide: true,
				body: editor.node,
				submitLabel: question ? t('Save') : t('Create question'),
				onSubmit: function () {
					var data = editor.collect();
					if (!data) {
						LRC.toast(t('Please fix the highlighted fields.'), 'warn');
						return false;
					}
					var json = {
						stem: data.stem,
						payload: data.payload,
						explanation: data.explanation,
						tags: data.tags
					};
					var req = question
						? LRC.api('/questions/' + question.id, { method: 'PUT', json: json })
						: LRC.api('/pools/' + poolId + '/questions', {
							method: 'POST',
							json: Object.assign({ type: data.type }, json)
						});
					return req.then(function () {
						LRC.toast(question ? t('Question saved.') : t('Question created.'), 'success');
						load();
					});
				}
			});
		}).catch(function () {
			LRC.toast(t('The question editor could not be loaded. Reload the page and try again.'), 'error');
		});
	}

	function deleteQuestion(q) {
		LRC.confirmDialog(
			t('Delete this question?'),
			t('This removes the question from the pool. Existing attempt history is kept.')
		).then(function (ok) {
			if (!ok) return;
			LRC.api('/questions/' + q.id, { method: 'DELETE' })
				.then(function () {
					LRC.toast(t('Question deleted.'), 'success');
					load();
				})
				.catch(LRC.handleError);
		});
	}

	/* ---------- module edit / reorder ---------- */

	function poolSelect(selectedId) {
		var sel = el('select', { class: 'lrc-select', name: 'pool_id' });
		poolsCache.forEach(function (p) {
			sel.appendChild(el('option', {
				value: String(p.id), text: p.title,
				selected: parseInt(selectedId, 10) === parseInt(p.id, 10) ? 'selected' : null
			}));
		});
		return sel;
	}

	function labeledField(labelText, control) {
		var id = control.id || ('lrc-ac-f-' + Math.random().toString(36).slice(2, 9));
		control.id = id;
		return el('div', { class: 'lrc-field' }, [
			el('label', { class: 'lrc-label', 'for': id, text: labelText }),
			control
		]);
	}

	function moduleDialog(m) {
		var payload = m.payload || {};

		var title = el('input', { class: 'lrc-input', type: 'text', required: 'required', maxlength: '200' });
		title.value = m.title || '';
		var required = el('input', { type: 'checkbox' });
		required.checked = !!m.required;
		var reqId = 'lrc-ac-mreq-' + m.id;
		required.id = reqId;
		var dwell = el('input', { class: 'lrc-input', type: 'number', min: '0', step: '1' });
		dwell.value = String(m.min_dwell_seconds || 0);

		var body = el('div', { class: 'lrc-form' });
		body.appendChild(labeledField(t('Title'), title));
		body.appendChild(el('div', { class: 'lrc-field' }, [
			el('span', { class: 'lrc-qe-rule' }, [
				required,
				el('label', { 'for': reqId, class: 'lrc-label--inline', text: t('Required for completion') })
			])
		]));
		body.appendChild(labeledField(t('Minimum dwell time (seconds)'), dwell));

		var kindSpecific = [];
		if (m.kind === 'lesson') {
			var md = el('textarea', { class: 'lrc-input', rows: '8', maxlength: '50000' });
			md.value = payload.body_markdown || '';
			kindSpecific.push(labeledField(t('Content (Markdown)'), md));
		} else if (m.kind === 'quiz' || m.kind === 'exam') {
			if (!poolsCache.length) {
				kindSpecific.push(el('p', {
					class: 'lrc-field-error', text: t('This course has no question pool yet — create one in the pools column first.')
				}));
			} else {
				kindSpecific.push(labeledField(t('Question pool'), poolSelect(payload.pool_id || m.ref_pool_id)));
			}
			var pass = el('input', { class: 'lrc-input', type: 'number', min: '0', max: '100', step: '1' });
			pass.value = String(payload.pass_percent !== undefined ? payload.pass_percent : 60);
			kindSpecific.push(labeledField(t('Pass percent'), pass));
			if (m.kind === 'quiz') {
				var qc = el('input', { class: 'lrc-input', type: 'number', min: '1', step: '1' });
				qc.value = payload.question_count ? String(payload.question_count) : '';
				kindSpecific.push(labeledField(t('Question count (optional)'), qc));
			}
			if (m.kind === 'exam') {
				var dur = el('input', { class: 'lrc-input', type: 'number', min: '1', step: '1', required: 'required' });
				dur.value = String(payload.duration_minutes || 30);
				kindSpecific.push(labeledField(t('Duration (minutes)'), dur));
			}
		} else if (m.kind === 'ack') {
			var stmt = el('textarea', { class: 'lrc-input', rows: '4', required: 'required', maxlength: '4000' });
			stmt.value = payload.statement || '';
			kindSpecific.push(labeledField(t('Acknowledgement statement'), stmt));
		}
		kindSpecific.forEach(function (n) { body.appendChild(n); });

		LRC.openDialog({
			title: t('Edit module'),
			wide: true,
			body: body,
			submitLabel: t('Save module'),
			onSubmit: function () {
				var titleVal = title.value.trim();
				if (titleVal === '') {
					LRC.markFieldError(title, t('Title required'));
					return false;
				}
				var newPayload = Object.assign({}, payload);
				if (m.kind === 'lesson') {
					newPayload.body_markdown = md.value;
				} else if (m.kind === 'quiz' || m.kind === 'exam') {
					if (!poolsCache.length) return false;
					var sel = body.querySelector('select[name="pool_id"]');
					newPayload.pool_id = sel ? parseInt(sel.value, 10) : null;
					newPayload.pass_percent = parseInt(pass.value, 10);
					if (isNaN(newPayload.pass_percent) || newPayload.pass_percent < 0 || newPayload.pass_percent > 100) {
						LRC.markFieldError(pass, t('0–100 required'));
						return false;
					}
					if (m.kind === 'quiz') {
						var qcv = qc.value.trim();
						if (qcv !== '') {
							var qcn = parseInt(qcv, 10);
							if (isNaN(qcn) || qcn < 1) {
								LRC.markFieldError(qc, t('Must be at least 1'));
								return false;
							}
							newPayload.question_count = qcn;
						} else {
							delete newPayload.question_count;
						}
					}
					if (m.kind === 'exam') {
						var durn = parseInt(dur.value, 10);
						if (isNaN(durn) || durn < 1) {
							LRC.markFieldError(dur, t('Must be at least 1 minute'));
							return false;
						}
						newPayload.duration_minutes = durn;
					}
				} else if (m.kind === 'ack') {
					if (stmt.value.trim() === '') {
						LRC.markFieldError(stmt, t('Statement required'));
						return false;
					}
					newPayload.statement = stmt.value.trim();
				}
				return LRC.api('/modules/' + m.id, {
					method: 'PUT',
					json: {
						title: titleVal,
						required: required.checked ? 1 : 0,
						min_dwell_seconds: Math.max(0, parseInt(dwell.value, 10) || 0),
						payload: newPayload
					}
				}).then(function () {
					LRC.toast(t('Module saved.'), 'success');
					load();
				});
			}
		});
	}

	function moveModule(modules, idx, dir) {
		var swap = idx + dir;
		if (swap < 0 || swap >= modules.length) return;
		var order = modules.map(function (m) { return m.id; });
		var tmp = order[idx];
		order[idx] = order[swap];
		order[swap] = tmp;
		LRC.api('/courses/' + courseId + '/modules/order', { method: 'PUT', json: { order: order } })
			.then(load)
			.catch(LRC.handleError);
	}

	/* ---------- rendering ---------- */

	function renderModules(modules) {
		var host = document.getElementById('lrc-ac-modules');
		host.textContent = '';
		if (!modules.length) {
			host.appendChild(el('li', { class: 'lrc-field-hint', text: t('No modules yet — add the first one below.') }));
			return;
		}
		modules.forEach(function (m, idx) {
			var edit = el('button', { class: 'lrc-btn lrc-btn--secondary lrc-btn--small', type: 'button', 'data-action': 'edit-module', text: t('Edit') });
			edit.addEventListener('click', function () { moduleDialog(m); });

			var up = el('button', {
				class: 'lrc-btn lrc-btn--ghost lrc-btn--small', type: 'button',
				text: '↑', 'aria-label': t('Move up') + ': ' + m.title,
				disabled: idx === 0 ? 'disabled' : null
			});
			up.addEventListener('click', function () { moveModule(modules, idx, -1); });
			var down = el('button', {
				class: 'lrc-btn lrc-btn--ghost lrc-btn--small', type: 'button',
				text: '↓', 'aria-label': t('Move down') + ': ' + m.title,
				disabled: idx === modules.length - 1 ? 'disabled' : null
			});
			down.addEventListener('click', function () { moveModule(modules, idx, 1); });

			var del = el('button', { class: 'lrc-btn lrc-btn--danger lrc-btn--small', type: 'button', 'data-action': 'delete-module', text: t('Delete') });
			del.addEventListener('click', function () {
				LRC.confirmDialog(t('Delete this module?'), t('Learner progress on this module is lost.'))
					.then(function (ok) {
						if (!ok) return;
						LRC.api('/modules/' + m.id, { method: 'DELETE' }).then(load).catch(LRC.handleError);
					});
			});

			host.appendChild(el('li', { class: 'lrc-module' }, [
				el('span', { class: 'lrc-module__kind', text: m.kind }),
				el('span', { class: 'lrc-module__title', text: m.title }),
				el('span', { class: 'lrc-module__actions' }, [up, down, edit, del])
			]));
		});
	}

	function questionRow(q) {
		var row = el('div', { class: 'lrc-question-row' }, [
			LRC.badge('neutral', q.type),
			el('span', { class: 'lrc-question-row__stem', text: ' ' + q.stem.slice(0, 80) })
		]);
		if (!q.active) {
			row.appendChild(LRC.badge('warn', t('Disabled')));
		}
		var toggle = el('button', {
			class: 'lrc-btn lrc-btn--ghost lrc-btn--small', type: 'button',
			text: q.active ? t('Disable') : t('Enable')
		});
		toggle.addEventListener('click', function () {
			LRC.api('/questions/' + q.id, { method: 'PUT', json: { active: !q.active } })
				.then(load)
				.catch(LRC.handleError);
		});
		var edit = el('button', { class: 'lrc-btn lrc-btn--secondary lrc-btn--small', type: 'button', text: t('Edit') });
		edit.addEventListener('click', function () { questionDialog(q.pool_id || null, q); });
		var del = el('button', { class: 'lrc-btn lrc-btn--danger lrc-btn--small', type: 'button', text: t('Delete') });
		del.addEventListener('click', function () { deleteQuestion(q); });
		row.appendChild(el('span', { class: 'lrc-question-row__actions' }, [edit, toggle, del]));
		return row;
	}

	function poolDialog(p) {
		var title = el('input', { class: 'lrc-input', type: 'text', name: 'title', required: 'required', maxlength: '200' });
		title.value = p.title || '';
		var description = el('textarea', { class: 'lrc-input', rows: '3', name: 'description', maxlength: '4000' });
		description.value = p.description || '';
		var feedback = el('select', { class: 'lrc-select', name: 'feedback' }, [
			el('option', { value: 'immediate', text: t('Immediate') }),
			el('option', { value: 'deferred', text: t('Deferred') })
		]);
		feedback.value = p.feedback === 'deferred' ? 'deferred' : 'immediate';
		var recall = el('input', { type: 'checkbox', name: 'recall_first', class: 'lrc-switch-field__input' });
		recall.checked = !!p.recall_first;
		var recallId = 'lrc-pool-recall-' + p.id;
		recall.id = recallId;
		var cap = el('input', { class: 'lrc-input', type: 'number', name: 'session_cap', min: '1', step: '1' });
		cap.value = p.session_cap ? String(p.session_cap) : '';

		var body = el('div', { class: 'lrc-form' });
		body.appendChild(labeledField(t('Title'), title));
		body.appendChild(labeledField(t('Description'), description));
		body.appendChild(labeledField(t('Feedback'), feedback));
		body.appendChild(el('div', { class: 'lrc-field' }, [
			el('div', { class: 'lrc-switch-field' }, [
				recall,
				el('label', { 'for': recallId, class: 'lrc-switch-field__label' }, [
					el('span', { class: 'lrc-switch-field__track', 'aria-hidden': 'true' }),
					el('span', { class: 'lrc-switch-field__text', text: t('Recall first') })
				])
			])
		]));
		body.appendChild(labeledField(t('Session cap'), cap));

		LRC.openDialog({
			title: t('Edit pool'),
			body: body,
			submitLabel: t('Save'),
			onSubmit: function () {
				var titleVal = title.value.trim();
				if (titleVal === '') {
					LRC.markFieldError(title, t('Title required'));
					return false;
				}
				var capVal = cap.value.trim();
				var capNum = null;
				if (capVal !== '') {
					capNum = parseInt(capVal, 10);
					if (isNaN(capNum) || capNum < 1) {
						LRC.markFieldError(cap, t('Must be at least 1'));
						return false;
					}
				}
				return LRC.api('/pools/' + p.id, {
					method: 'PUT',
					json: {
						title: titleVal,
						description: description.value,
						feedback: feedback.value,
						recall_first: recall.checked ? 1 : 0,
						session_cap: capNum
					}
				}).then(function () {
					LRC.toast(t('Pool saved.'), 'success');
					load();
				});
			}
		});
	}

	function deletePool(p) {
		LRC.confirmDialog(
			t('Delete this pool?'),
			t('Unused pools and their questions are removed. Pools bound to modules, shares, flags, or learner history cannot be deleted.')
		).then(function (ok) {
			if (!ok) return;
			LRC.api('/pools/' + p.id, { method: 'DELETE' })
				.then(function () {
					LRC.toast(t('Pool deleted.'), 'success');
					load();
				})
				.catch(function (e) {
					if (e && e.code === 'pool_in_use') {
						e.message = t('This pool is in use and cannot be deleted.') + ' ' + t('Remove it from modules and retire shares first. Existing learner history cannot be deleted.');
					}
					LRC.handleError(e);
				});
		});
	}

	function renderPools(pools) {
		var host = document.getElementById('lrc-ac-pools');
		host.textContent = '';
		pools.forEach(function (p) {
			var addQ = el('button', {
				class: 'lrc-btn lrc-btn--primary lrc-btn--small', type: 'button', 'data-action': 'add-question',
				text: t('Add question')
			});
			addQ.addEventListener('click', function () { questionDialog(p.id, null); });
			var edit = el('button', { class: 'lrc-btn lrc-btn--secondary lrc-btn--small', type: 'button', 'data-action': 'edit-pool', text: t('Edit') });
			edit.addEventListener('click', function () { poolDialog(p); });
			var del = el('button', { class: 'lrc-btn lrc-btn--danger lrc-btn--small', type: 'button', 'data-action': 'delete-pool', text: t('Delete') });
			del.addEventListener('click', function () { deletePool(p); });
			var card = el('div', { class: 'lrc-card', 'data-pool-id': String(p.id) }, [
				el('div', { class: 'lrc-pool__head' }, [
					el('strong', { text: p.title }),
					el('span', { class: 'lrc-pool__actions' }, [addQ, edit, del])
				])
			]);
			var qHost = el('div', { class: 'lrc-pool__questions' });
			card.appendChild(qHost);
			LRC.api('/pools/' + p.id + '/questions').then(function (q2) {
				var qs = q2.questions || [];
				if (!qs.length) {
					qHost.appendChild(el('p', { class: 'lrc-field-hint', text: t('No questions yet.') }));
					return;
				}
				qs.forEach(function (q) { qHost.appendChild(questionRow(q)); });
			}).catch(LRC.handleError);
			host.appendChild(card);
		});
	}

	function load() {
		LRC.api('/courses/' + courseId).then(function (r) {
			var c = r.course;
			var host = document.getElementById('lrc-ac-course');
			host.textContent = '';
			host.appendChild(el('h2', { text: c.title }));
			host.appendChild(el('p', { text: c.description || '' }));
			var pub = el('button', { class: 'lrc-btn lrc-btn--' + (c.published ? 'danger' : 'primary'), type: 'button', text: c.published ? t('Unpublish') : t('Publish') });
			pub.addEventListener('click', function () {
				LRC.api('/courses/' + courseId, { method: 'PUT', json: { published: !c.published } }).then(load).catch(LRC.handleError);
			});
			host.appendChild(pub);
		}).catch(LRC.handleError);
		LRC.api('/courses/' + courseId + '/modules?author=1').then(function (r) {
			renderModules(r.modules || []);
		}).catch(LRC.handleError);
		LRC.api('/courses/' + courseId + '/pools').then(function (r) {
			poolsCache = r.pools || [];
			renderPools(poolsCache);
			syncModuleKindFields();
		}).catch(LRC.handleError);
	}

	/* ---------- add-module form: kind-conditional fields ---------- */

	var kindSel = document.getElementById('lrc-ac-mod-kind');

	function syncModuleKindFields() {
		var kind = kindSel.value;
		var poolRow = document.getElementById('lrc-ac-mod-pool-row');
		var examRow = document.getElementById('lrc-ac-mod-exam-row');
		var passRow = document.getElementById('lrc-ac-mod-pass-row');
		var ackRow = document.getElementById('lrc-ac-mod-ack-row');
		if (poolRow) {
			poolRow.hidden = !(kind === 'quiz' || kind === 'exam');
			if (!poolRow.hidden) {
				var sel = document.getElementById('lrc-ac-mod-pool');
				sel.textContent = '';
				poolsCache.forEach(function (p) {
					sel.appendChild(el('option', { value: String(p.id), text: p.title }));
				});
			}
		}
		if (passRow) passRow.hidden = !(kind === 'quiz' || kind === 'exam');
		if (examRow) examRow.hidden = kind !== 'exam';
		if (ackRow) ackRow.hidden = kind !== 'ack';
	}

	kindSel.addEventListener('change', syncModuleKindFields);

	document.getElementById('lrc-ac-pool-add').addEventListener('click', function () {
		var input = document.getElementById('lrc-ac-pool-title');
		var title = input.value.trim();
		if (!title) { LRC.toast(t('Title required'), 'warn'); input.focus(); return; }
		LRC.api('/courses/' + courseId + '/pools', { method: 'POST', json: { title: title } })
			.then(function () { input.value = ''; load(); }).catch(LRC.handleError);
	});

	document.getElementById('lrc-ac-mod-add').addEventListener('click', function () {
		var title = document.getElementById('lrc-ac-mod-title').value.trim();
		var kind = kindSel.value;
		if (!title) {
			LRC.toast(t('Title required'), 'warn');
			document.getElementById('lrc-ac-mod-title').focus();
			return;
		}
		var payload = {};
		if (kind === 'quiz' || kind === 'exam') {
			var poolSel = document.getElementById('lrc-ac-mod-pool');
			var poolId = poolSel && poolSel.value ? parseInt(poolSel.value, 10) : null;
			if (!poolId) {
				LRC.toast(t('Create a question pool first, then bind it here.'), 'warn');
				return;
			}
			payload.pool_id = poolId;
			var passInput = document.getElementById('lrc-ac-mod-pass');
			var passVal = parseInt(passInput.value, 10);
			if (isNaN(passVal) || passVal < 0 || passVal > 100) {
				LRC.markFieldError(passInput, t('0–100 required'));
				passInput.focus();
				return;
			}
			payload.pass_percent = passVal;
		}
		if (kind === 'exam') {
			var durInput = document.getElementById('lrc-ac-mod-duration');
			var dur = parseInt(durInput.value, 10);
			if (isNaN(dur) || dur < 1) {
				LRC.markFieldError(durInput, t('Must be at least 1 minute'));
				durInput.focus();
				return;
			}
			payload.duration_minutes = dur;
		}
		if (kind === 'ack') {
			var stmtInput = document.getElementById('lrc-ac-mod-statement');
			var stmt = stmtInput.value.trim();
			if (stmt === '') {
				LRC.markFieldError(stmtInput, t('Statement required'));
				stmtInput.focus();
				return;
			}
			payload.statement = stmt;
		}
		LRC.api('/courses/' + courseId + '/modules', { method: 'POST', json: { title: title, kind: kind, payload: payload } })
			.then(function () {
				document.getElementById('lrc-ac-mod-title').value = '';
				load();
			})
			.catch(LRC.handleError);
	});

	load();
})();
