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
	var modulesCache = [];
	var objectivesCache = [];
	var misconceptionsCache = [];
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
						lang: data.lang,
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

	/* ---------- dual-mode lesson editor ---------- */

	function editorBoot() {
		return (LRC.boot && LRC.boot.editor) || {};
	}

	function preferredLessonMode(m) {
		if (m && (m.last_edited_mode === 'rich' || m.last_edited_mode === 'markdown')) return m.last_edited_mode;
		var boot = editorBoot();
		if (boot.mode === 'rich' || boot.mode === 'markdown') return boot.mode;
		return boot.default === 'markdown' ? 'markdown' : 'rich';
	}

	function lessonMarkdownClientError(markdown) {
		var boot = editorBoot();
		if ((markdown || '').length > 1048576) return t('Lesson markdown must be at most 1 MB.');
		var imageRe = /!\[[^\]]*\]\(([^)\s]+)\)/gi;
		var match;
		var mediaCount = 0;
		while ((match = imageRe.exec(markdown || ''))) {
			mediaCount++;
			if (/^nc:file\/\d+$/i.test(match[1])) continue;
			if (!boot.allow_external_media && /^https?:\/\//i.test(match[1])) return t('External media is disabled. Use the Nextcloud file picker.');
			if (!/^https?:\/\//i.test(match[1])) return t('Images must use https links or Nextcloud file embeds.');
		}
		var avRe = /\[(video|audio)(?::\s*[^\]]*)?\]\(([^)\s]+)\)/gi;
		var videos = 0;
		while ((match = avRe.exec(markdown || ''))) {
			mediaCount++;
			if (String(match[1]).toLowerCase() === 'video') videos++;
			if (!/^nc:file\/\d+$/i.test(match[2])) return t('Audio and video must be embedded from Nextcloud Files.');
		}
		if (mediaCount > 50) return t('A lesson may contain at most 50 media embeds.');
		if (videos > 10) return t('A lesson may contain at most 10 video embeds.');
		return '';
	}

	function pickLessonMedia(meta) {
		if (!meta.alt) return Promise.reject(new Error(t('Enter alt text before choosing a file.')));
		if (!window.CheckFilesPicker || !CheckFilesPicker.pickFile) {
			return Promise.reject(new Error(t('The Nextcloud file picker is unavailable. Use Markdown mode or reload the page.')));
		}
		return CheckFilesPicker.pickFile({
			appId: 'learncheck',
			title: t('Choose lesson media'),
			mimeTypes: ['image/*', 'video/*', 'audio/*']
		}).then(function (file) {
			if (!file) throw new Error('cancelled');
			return LRC.api('/media', {
				method: 'POST',
				json: { file_id: file.fileId, alt_text: meta.alt, transcript: meta.transcript || '' }
			}).then(function (r) { return r.media; });
		});
	}

	function lessonEditorField(m, markdown) {
		var wrap = el('div', { class: 'lrc-field lrc-lesson-field' });
		var label = el('label', { class: 'lrc-label', text: t('Lesson content') });
		wrap.appendChild(label);
		var help = el('p', { class: 'lrc-field-hint', text: t('Rich text is the default. Markdown mode is always available and no content is discarded when switching.') });
		wrap.appendChild(help);
		if (!window.LRCLessonEditor) {
			var fallback = el('textarea', { class: 'lrc-input', rows: '12', maxlength: '1048576' });
			fallback.value = markdown || '';
			wrap.appendChild(el('p', { class: 'lrc-field-error', text: t('The rich editor could not be loaded. Markdown mode is available and the lesson content is editable below.') }));
			wrap.appendChild(fallback);
			return {
				field: wrap,
				getMarkdown: function () { return { markdown: fallback.value }; },
				getMode: function () { return 'markdown'; },
				focus: function () { fallback.focus(); },
				setMode: function () {}
			};
		}
		var host = el('div', { class: 'lrc-lesson-editor-host' });
		wrap.appendChild(host);
		var editor = window.LRCLessonEditor.create({
			host: host,
			markdown: markdown || '',
			mode: preferredLessonMode(m),
			t: t,
			pickMedia: pickLessonMedia
		});
		return { field: wrap, editor: editor };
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
		var pretest = null;
		if (m.kind === 'quiz') {
			pretest = el('input', { type: 'checkbox' });
			pretest.checked = !!m.pretest;
			pretest.id = 'lrc-ac-mpretest-' + m.id;
			pretest.addEventListener('change', function () {
				required.disabled = pretest.checked ? 'disabled' : null;
				if (pretest.checked) required.checked = false;
			});
			if (pretest.checked) required.disabled = 'disabled';
		}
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
		if (pretest) {
			body.appendChild(el('div', { class: 'lrc-field' }, [
				el('span', { class: 'lrc-qe-rule' }, [
					pretest,
					el('label', { 'for': pretest.id, class: 'lrc-label--inline', text: t('Diagnostic pretest') })
				]),
				el('p', { class: 'lrc-field-hint', text: t('Measures prior knowledge without blocking progress or counting toward completion.') })
			]));
		}

		var kindSpecific = [];
		if (m.kind === 'lesson') {
			var lessonEditor = lessonEditorField(m, payload.body_markdown || '');
			kindSpecific.push(lessonEditor.field);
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
				var lessonMode = null;
				if (m.kind === 'lesson') {
					var contentResult = lessonEditor.editor ? lessonEditor.editor.getMarkdown() : lessonEditor.getMarkdown();
					if (contentResult.error === 'raw_deleted') {
						if (lessonEditor.editor && lessonEditor.editor.setMode) lessonEditor.editor.setMode('markdown');
						LRC.toast(t('This lesson contains protected advanced markdown that was removed in rich mode. Markdown mode was opened so you can restore or deliberately edit it before saving.'), 'error');
						return false;
					}
					var clientError = lessonMarkdownClientError(contentResult.markdown || '');
					if (clientError) {
						LRC.toast(clientError, 'warn');
						if (lessonEditor.editor) lessonEditor.editor.focus();
						return false;
					}
					newPayload.body_markdown = contentResult.markdown || '';
					lessonMode = lessonEditor.editor ? lessonEditor.editor.getMode() : lessonEditor.getMode();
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
				var updateJson = {
					title: titleVal,
					required: pretest && pretest.checked ? 0 : (required.checked ? 1 : 0),
					pretest: pretest ? (pretest.checked ? 1 : 0) : 0,
					min_dwell_seconds: Math.max(0, parseInt(dwell.value, 10) || 0),
					payload: newPayload
				};
				if (lessonMode) updateJson.last_edited_mode = lessonMode;
				return LRC.api('/modules/' + m.id, {
					method: 'PUT',
					json: updateJson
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


	/* ---------- objectives ---------- */

	function objectiveDialog(objective) {
		var isEdit = !!objective;
		var title = el('input', { class: 'lrc-input', type: 'text', name: 'title', required: 'required', maxlength: '191' });
		title.value = objective ? objective.title : '';
		var statement = el('textarea', { class: 'lrc-input', rows: '3', name: 'learner_statement', required: 'required', maxlength: '500' });
		statement.value = objective ? objective.learner_statement : '';
		var description = el('textarea', { class: 'lrc-input', rows: '2', name: 'description', maxlength: '4000' });
		description.value = objective && objective.description ? objective.description : '';
		var threshold = el('input', { class: 'lrc-input', type: 'number', name: 'mastery_threshold', min: '1', max: '100', step: '1' });
		threshold.value = String(objective ? objective.mastery_threshold : 80);
		var weight = el('input', { class: 'lrc-input', type: 'number', name: 'blueprint_weight', min: '1', max: '100', step: '1' });
		weight.value = objective && objective.blueprint_weight ? String(objective.blueprint_weight) : '';
		var parent = el('select', { class: 'lrc-select', name: 'parent_objective_id' }, [
			el('option', { value: '', text: t('No parent objective') })
		]);
		objectivesCache.forEach(function (o) {
			if (!isEdit || o.id !== objective.id) {
				parent.appendChild(el('option', {
					value: String(o.id), text: o.title,
					selected: objective && objective.parent_objective_id === o.id ? 'selected' : null
				}));
			}
		});

		var body = el('div', { class: 'lrc-form' });
		body.appendChild(labeledField(t('Objective title'), title));
		body.appendChild(labeledField(t('Learner statement'), statement));
		var more = el('details', { class: 'lrc-more-options' }, [
			el('summary', { text: t('More options') }),
			labeledField(t('Description'), description),
			labeledField(t('Parent objective'), parent),
			labeledField(t('Mastery threshold (percent)'), threshold),
			labeledField(t('Intended exam weight (percent)'), weight)
		]);
		body.appendChild(more);

		LRC.openDialog({
			title: isEdit ? t('Edit objective') : t('New objective'),
			wide: true,
			body: body,
			submitLabel: isEdit ? t('Save objective') : t('Create objective'),
			onSubmit: function () {
				var json = {
					title: title.value.trim(),
					learner_statement: statement.value.trim(),
					description: description.value.trim() || null,
					mastery_threshold: parseInt(threshold.value, 10),
					blueprint_weight: weight.value.trim() === '' ? null : parseInt(weight.value, 10),
					parent_objective_id: parent.value === '' ? null : parseInt(parent.value, 10)
				};
				if (json.title === '') {
					LRC.markFieldError(title, t('Title required'));
					return false;
				}
				if (json.learner_statement === '') {
					LRC.markFieldError(statement, t('Learner statement required'));
					return false;
				}
				if (isNaN(json.mastery_threshold) || json.mastery_threshold < 1 || json.mastery_threshold > 100) {
					LRC.markFieldError(threshold, t('Enter a value from 1 to 100'));
					return false;
				}
				if (json.blueprint_weight !== null && (isNaN(json.blueprint_weight) || json.blueprint_weight < 1 || json.blueprint_weight > 100)) {
					LRC.markFieldError(weight, t('Enter a value from 1 to 100'));
					return false;
				}
				var req = isEdit
					? LRC.api('/objectives/' + objective.id, {
						method: 'PUT', json: Object.assign({ expected_revision: objective.revision }, json)
					})
					: LRC.api('/courses/' + courseId + '/objectives', { method: 'POST', json: json });
				return req.then(function () {
					LRC.toast(isEdit ? t('Objective saved.') : t('Objective created.'), 'success');
					load();
				});
			}
		});
	}

	function targetLabel(row, modules, pools, questions) {
		if (row.target_type === 'module') {
			var m = modules.filter(function (x) { return x.id === row.target_id; })[0];
			return m ? m.title : t('Missing module');
		}
		if (row.target_type === 'pool') {
			var p = pools.filter(function (x) { return x.id === row.target_id; })[0];
			return p ? p.title : t('Missing pool');
		}
		var q = questions.filter(function (x) { return x.id === row.target_id; })[0];
		return q ? q.stem.slice(0, 90) : t('Missing question');
	}

	function fillTargetSelect(type, select, modules, pools, questions) {
		select.textContent = '';
		var rows = type === 'module' ? modules : (type === 'pool' ? pools : questions);
		rows.forEach(function (row) {
			var label = type === 'question' ? row.stem.slice(0, 90) : row.title;
			select.appendChild(el('option', { value: String(row.id), text: label }));
		});
		select.disabled = rows.length === 0 ? 'disabled' : null;
		return rows.length > 0;
	}

	function objectiveLinksDialog(objective) {
		Promise.all([
			LRC.api('/courses/' + courseId + '/modules?author=1'),
			LRC.api('/courses/' + courseId + '/pools')
		]).then(function (results) {
			var modules = results[0].modules || [];
			var pools = results[1].pools || [];
			return Promise.all(pools.map(function (pool) {
				return LRC.api('/pools/' + pool.id + '/questions').then(function (r) {
					return (r.questions || []).map(function (q) {
						q.pool_title = pool.title;
						return q;
					});
				});
			})).then(function (questionGroups) {
				var questions = [];
				questionGroups.forEach(function (group) { questions = questions.concat(group); });

				var working = (objective.links || []).map(function (row) {
					return { target_type: row.target_type, target_id: row.target_id, weight: row.weight };
				});
				var list = el('div', { class: 'lrc-form' });
				var type = el('select', { class: 'lrc-select', name: 'target_type' }, [
					el('option', { value: 'module', text: t('Module') }),
					el('option', { value: 'pool', text: t('Question pool') }),
					el('option', { value: 'question', text: t('Question') })
				]);
				var target = el('select', { class: 'lrc-select', name: 'target_id' });
				var weight = el('input', { class: 'lrc-input', type: 'number', name: 'weight', min: '1', max: '5', step: '1', value: '3' });
				var add = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', 'data-action': 'add-objective-link', text: t('Add link') });

				function renderWorking() {
					list.textContent = '';
					if (!working.length) {
						list.appendChild(el('p', { class: 'lrc-field-hint', text: t('No links yet. Link the content that teaches, practices, or assesses this objective.') }));
					}
					working.forEach(function (row, idx) {
						var remove = el('button', { class: 'lrc-btn lrc-btn--ghost lrc-btn--small', type: 'button', text: t('Remove'), 'aria-label': t('Remove link') + ' ' + targetLabel(row, modules, pools, questions) });
						remove.addEventListener('click', function () {
							working.splice(idx, 1);
							renderWorking();
						});
						list.appendChild(el('div', { class: 'lrc-question-row' }, [
							LRC.badge('neutral', row.target_type),
							el('span', { class: 'lrc-question-row__stem', text: targetLabel(row, modules, pools, questions) + ' · ' + t('Weight') + ' ' + row.weight }),
							el('span', { class: 'lrc-question-row__actions' }, [remove])
						]));
					});
				}

				function syncTargets() {
					if (!fillTargetSelect(type.value, target, modules, pools, questions)) {
						add.disabled = 'disabled';
					} else {
						add.disabled = null;
					}
				}
				type.addEventListener('change', syncTargets);
				syncTargets();
				add.addEventListener('click', function () {
					if (!target.value) return;
					var row = {
						target_type: type.value,
						target_id: parseInt(target.value, 10),
						weight: Math.max(1, Math.min(5, parseInt(weight.value, 10) || 1))
					};
					working = working.filter(function (x) { return !(x.target_type === row.target_type && x.target_id === row.target_id); });
					working.push(row);
					renderWorking();
				});

				var body = el('div', { class: 'lrc-form' }, [
					el('p', { class: 'lrc-field-hint', text: t('A link can point to a whole pool, one module, or one question. Duplicates are saved once with the latest weight.') }),
					list,
					el('div', { class: 'lrc-form lrc-objective-link-add' }, [
						labeledField(t('Target type'), type),
						labeledField(t('Target'), target),
						labeledField(t('Evidence weight'), weight),
						add
					])
				]);
				renderWorking();

				LRC.openDialog({
					title: t('Map objective content'),
					wide: true,
					body: body,
					submitLabel: t('Save links'),
					onSubmit: function () {
						return LRC.api('/objectives/' + objective.id + '/links', {
							method: 'PUT',
							json: { expected_revision: objective.revision, links: working }
						}).then(function () {
							LRC.toast(t('Objective links saved.'), 'success');
							load();
						});
					}
				});
			});
		}).catch(LRC.handleError);
	}

	function objectivePrereqsDialog(objective) {
		var body = el('div', { class: 'lrc-form' });
		body.appendChild(el('p', { class: 'lrc-field-hint', text: t('Choose what learners should master before this objective.') }));
		var boxes = [];
		objectivesCache.forEach(function (o) {
			if (o.id === objective.id || !o.active) return;
			var box = el('input', { type: 'checkbox', value: String(o.id), id: 'lrc-obj-pre-' + o.id });
			box.checked = (objective.prereq_objective_ids || []).indexOf(o.id) !== -1;
			boxes.push(box);
			body.appendChild(el('div', { class: 'lrc-field' }, [
				el('span', { class: 'lrc-qe-rule' }, [
					box,
					el('label', { 'for': 'lrc-obj-pre-' + o.id, class: 'lrc-label--inline', text: o.title })
				])
			]));
		});
		if (!boxes.length) {
			body.appendChild(el('p', { class: 'lrc-field-hint', text: t('Create another active objective before adding prerequisites.') }));
		}
		LRC.openDialog({
			title: t('Prerequisites'),
			body: body,
			submitLabel: t('Save prerequisites'),
			onSubmit: function () {
				var ids = boxes.filter(function (box) { return box.checked; }).map(function (box) { return parseInt(box.value, 10); });
				return LRC.api('/objectives/' + objective.id + '/prereqs', {
					method: 'PUT', json: { expected_revision: objective.revision, prereq_objective_ids: ids }
				}).then(function () {
					LRC.toast(t('Prerequisites saved.'), 'success');
					load();
				});
			}
		});
	}

	function archiveOrDeleteObjective(objective) {
		LRC.confirmDialog(
			t('Archive or delete this objective?'),
			t('Objectives with links or learning evidence are archived so history stays meaningful. Unused objectives are deleted.')
		).then(function (ok) {
			if (!ok) return;
			LRC.api('/objectives/' + objective.id, {
				method: 'DELETE', json: { expected_revision: objective.revision }
			}).then(function (r) {
				LRC.toast(r && r.deleted ? t('Objective deleted.') : t('Objective archived.'), 'success');
				load();
			}).catch(LRC.handleError);
		});
	}

	function renderObjectives(objectives) {
		var host = document.getElementById('lrc-ac-objectives');
		if (!host) return;
		host.textContent = '';
		if (!objectives.length) {
			host.appendChild(el('p', { class: 'lrc-field-hint', text: t('No objectives yet. Create the first objective, then map lessons and questions to it.') }));
			return;
		}
		objectives.forEach(function (o) {
			var actions = [];
			var edit = el('button', { class: 'lrc-btn lrc-btn--secondary lrc-btn--small', type: 'button', 'data-action': 'edit-objective', text: t('Edit') });
			edit.addEventListener('click', function () { objectiveDialog(o); });
			var links = el('button', { class: 'lrc-btn lrc-btn--secondary lrc-btn--small', type: 'button', 'data-action': 'map-objective', text: t('Map content') });
			links.addEventListener('click', function () { objectiveLinksDialog(o); });
			var prereqs = el('button', { class: 'lrc-btn lrc-btn--ghost lrc-btn--small', type: 'button', text: t('Prerequisites') });
			prereqs.addEventListener('click', function () { objectivePrereqsDialog(o); });
			var archive = el('button', { class: 'lrc-btn lrc-btn--danger lrc-btn--small', type: 'button', text: o.active ? t('Archive') : t('Delete') });
			archive.addEventListener('click', function () { archiveOrDeleteObjective(o); });
			actions = [edit, links, prereqs, archive];
			host.appendChild(el('div', { class: 'lrc-objective-row lrc-card', 'data-objective-id': String(o.id) }, [
				el('div', { class: 'lrc-objective-row__main' }, [
					el('strong', { text: o.title }),
					el('p', { class: 'lrc-field-hint', text: o.learner_statement }),
					el('div', { class: 'lrc-objective-row__meta' }, [
						o.active ? LRC.badge('success', t('Active')) : LRC.badge('neutral', t('Archived')),
						LRC.badge('info', t('%s links', [(o.links || []).length])),
						LRC.badge('neutral', t('%s prerequisites', [(o.prereq_objective_ids || []).length]))
					])
				]),
				el('div', { class: 'lrc-objective-row__actions' }, actions)
			]));
		});
	}

	/* ---------- misconceptions ---------- */

	function objectiveSelect(selectedId) {
		var sel = el('select', { class: 'lrc-select', name: 'objective_id' }, [
			el('option', { value: '', text: t('No objective') })
		]);
		objectivesCache.forEach(function (o) {
			sel.appendChild(el('option', {
				value: String(o.id), text: o.title,
				selected: parseInt(selectedId, 10) === parseInt(o.id, 10) ? 'selected' : null
			}));
		});
		return sel;
	}

	function misconceptionDialog(misconception) {
		var isEdit = !!misconception;
		var code = el('input', { class: 'lrc-input', type: 'text', name: 'code', required: 'required', maxlength: '64' });
		code.value = misconception ? misconception.code : '';
		var title = el('input', { class: 'lrc-input', type: 'text', name: 'title', required: 'required', maxlength: '191' });
		title.value = misconception ? misconception.title : '';
		var description = el('textarea', { class: 'lrc-input', rows: '3', name: 'description', maxlength: '4000' });
		description.value = misconception && misconception.description ? misconception.description : '';
		var objective = objectiveSelect(misconception ? misconception.objective_id : null);
		var body = el('div', { class: 'lrc-form' }, [
			labeledField(t('Code'), code),
			labeledField(t('Title'), title),
			labeledField(t('Objective'), objective),
			labeledField(t('Description'), description)
		]);
		LRC.openDialog({
			title: isEdit ? t('Edit misconception') : t('New misconception'),
			body: body,
			submitLabel: isEdit ? t('Save') : t('Create misconception'),
			onSubmit: function () {
				if (code.value.trim() === '') {
					LRC.markFieldError(code, t('Code required'));
					return false;
				}
				if (title.value.trim() === '') {
					LRC.markFieldError(title, t('Title required'));
					return false;
				}
				var json = {
					code: code.value.trim(),
					title: title.value.trim(),
					description: description.value.trim() || null,
					objective_id: objective.value === '' ? null : parseInt(objective.value, 10)
				};
				var req = isEdit
					? LRC.api('/misconceptions/' + misconception.id, {
						method: 'PUT', json: Object.assign({ expected_revision: misconception.revision }, json)
					})
					: LRC.api('/courses/' + courseId + '/misconceptions', { method: 'POST', json: json });
				return req.then(function () {
					LRC.toast(isEdit ? t('Misconception saved.') : t('Misconception created.'), 'success');
					load();
				});
			}
		});
	}

	function toggleMisconception(misconception, button) {
		if (button) button.disabled = true;
		LRC.api('/courses/' + courseId + '/misconceptions').then(function (r) {
			var current = (r.misconceptions || []).filter(function (m) { return m.id === misconception.id; })[0];
			if (!current) {
				LRC.toast(t('The misconception changed meanwhile. Reload and retry.'), 'error');
				load();
				return null;
			}
			return LRC.api('/misconceptions/' + current.id, {
				method: 'PUT',
				json: { expected_revision: current.revision, active: !current.active }
			}).then(function () {
				LRC.toast(current.active ? t('Misconception archived.') : t('Misconception reactivated.'), 'success');
				load();
			});
		}).catch(function (e) {
			if (button) button.disabled = false;
			LRC.handleError(e);
		});
	}

	function renderMisconceptions(rows) {
		var host = document.getElementById('lrc-ac-misconceptions');
		if (!host) return;
		host.textContent = '';
		if (!rows.length) {
			host.appendChild(el('p', { class: 'lrc-field-hint', text: t('No misconception codes yet. Add one, then reference its code in distractor feedback.') }));
			return;
		}
		rows.forEach(function (m) {
			var objective = objectivesCache.filter(function (o) { return o.id === m.objective_id; })[0];
			var edit = el('button', { class: 'lrc-btn lrc-btn--secondary lrc-btn--small', type: 'button', text: t('Edit') });
			edit.addEventListener('click', function () { misconceptionDialog(m); });
			var toggle = el('button', { class: 'lrc-btn lrc-btn--ghost lrc-btn--small', type: 'button', text: m.active ? t('Archive') : t('Reactivate'), 'data-action': m.active ? 'archive-misconception' : 'reactivate-misconception' });
			toggle.addEventListener('click', function () { toggleMisconception(m, toggle); });
			host.appendChild(el('div', { class: 'lrc-objective-row lrc-card', 'data-misconception-id': String(m.id), 'data-active': m.active ? '1' : '0' }, [
				el('div', { class: 'lrc-objective-row__main' }, [
					el('strong', { text: m.title }),
					el('p', { class: 'lrc-field-hint', text: m.code + (objective ? ' · ' + objective.title : '') }),
					el('div', { class: 'lrc-objective-row__meta' }, [
						m.active ? LRC.badge('success', t('Active')) : LRC.badge('neutral', t('Archived'))
					])
				]),
				el('div', { class: 'lrc-objective-row__actions' }, [edit, toggle])
			]));
		});
	}

	function loadMisconceptions() {
		return LRC.api('/courses/' + courseId + '/misconceptions').then(function (r) {
			misconceptionsCache = r.misconceptions || [];
			renderMisconceptions(misconceptionsCache);
		}).catch(function (e) {
			var host = document.getElementById('lrc-ac-misconceptions');
			if (host) {
				host.textContent = '';
				host.appendChild(el('p', { class: 'lrc-field-error', text: t('Misconceptions could not be loaded. Check your connection and try again.') }));
			}
			throw e;
		});
	}

	/* ---------- blueprint validation ---------- */

	function blueprintWarningText(code) {
		var map = {
			objective_uncovered: t('Objective uncovered: link a lesson or practice question to this objective.'),
			not_taught: t('Not taught: link an active lesson module that teaches this objective.'),
			not_practiced: t('Not practiced: link an active practice question or non-exam pool.'),
			not_assessed: t('Not assessed: link an active exam question or exam pool.'),
			exam_coverage_skewed: t('Exam coverage skewed: rebalance exam questions or adjust the intended exam weight.'),
			objectives_unmapped: t('No active objectives: publication is allowed, but objective reporting stays unmapped.'),
			duplicate_stem_risk: t('Duplicate stem risk: two active questions have the same normalized stem.'),
			checkpoint_broken: t('Broken checkpoint: a lesson checkpoint references a missing, inactive, or exam-pool question.')
		};
		return map[code] || code;
	}

	function blueprintBadge(kind, label) {
		return LRC.badge(kind, label);
	}

	function percentText(value) {
		return value === null || value === undefined ? '—' : String(value) + '%';
	}

	function warningList(codes) {
		var list = el('ul', { class: 'lrc-blueprint-warnings' });
		(codes || []).forEach(function (code) {
			list.appendChild(el('li', { 'data-warning-code': code }, [
				LRC.badge('warning', t('Warning')),
				document.createTextNode(' ' + blueprintWarningText(code))
			]));
		});
		return list;
	}

	function renderBlueprint(bp) {
		var host = document.getElementById('lrc-ac-blueprint');
		if (!host) return;
		host.textContent = '';
		var status = bp.status || 'error';
		var badgeKind = status === 'valid' ? 'success' : (status === 'warnings' ? 'warning' : 'danger');
		var statusLabel = status === 'valid' ? t('Valid') : (status === 'warnings' ? t('Warnings') : t('Error'));
		host.appendChild(el('div', { class: 'lrc-objective-row__meta', 'data-blueprint-status': status }, [
			blueprintBadge(badgeKind, statusLabel),
			el('span', { class: 'lrc-field-hint', text: t('Generated at') + ' ' + (bp.generated_at || '') }),
			bp.stale ? blueprintBadge('warning', t('Stale cached result')) : null
		].filter(Boolean)));
		if (bp.stale) {
			host.appendChild(el('p', { class: 'lrc-field-hint', text: t('Showing the last successful blueprint because validation failed just now.') }));
		}
		if (status === 'error') {
			host.appendChild(el('p', { class: 'lrc-field-error', text: t('The blueprint could not be calculated. Try refreshing; no course data was changed.') }));
			return;
		}

		var courseCodes = (bp.course_warnings || []).concat(bp.exam_warnings || []);
		if (courseCodes.length) {
			host.appendChild(warningList(courseCodes));
		}
		(bp.broken_checkpoints || []).forEach(function (row) {
			host.appendChild(el('p', { class: 'lrc-field-hint', 'data-warning-code': 'checkpoint_broken_detail', text:
				t('Checkpoint in') + ' “' + row.module_title + '” ' + t('references question') + ' ' + row.question_id + ' (' + row.reason + ').'
			}));
		});

		if (!(bp.objectives || []).length) {
			host.appendChild(el('p', { class: 'lrc-field-hint', text: t('No active objectives: publication is allowed, but objective reporting stays unmapped.') }));
			return;
		}
		(bp.objectives || []).forEach(function (row) {
			var children = [
				el('div', { class: 'lrc-objective-row__main' }, [
					el('strong', { text: row.title }),
					el('div', { class: 'lrc-objective-row__meta' }, [
						blueprintBadge(row.taught ? 'success' : 'neutral', t('Taught') + ': ' + (row.taught ? t('Yes') : t('No'))),
						blueprintBadge(row.practiced ? 'success' : 'neutral', t('Practiced') + ': ' + (row.practiced ? t('Yes') : t('No'))),
						blueprintBadge(row.assessed ? 'success' : 'neutral', t('Assessed') + ': ' + (row.assessed ? t('Yes') : t('No')))
					]),
					el('p', { class: 'lrc-field-hint', text:
						t('Active questions') + ': ' + row.active_question_count + ' · ' +
						t('Intended exam') + ': ' + percentText(row.intended_exam_percent) + ' · ' +
						t('Actual exam') + ': ' + percentText(row.actual_exam_percent)
					})
				])
			];
			if ((row.warnings || []).length) {
				children.push(warningList(row.warnings));
			}
			host.appendChild(el('div', { class: 'lrc-objective-row lrc-card', 'data-blueprint-objective-id': String(row.objective_id) }, children));
		});
		if (status === 'valid') {
			host.appendChild(el('p', { class: 'lrc-field-hint', text: t('No blueprint warnings. The course is ready to publish from an objective-coverage perspective.') }));
		}
		if (bp.unmapped_exam_weight > 0) {
			host.appendChild(el('p', { class: 'lrc-field-hint', text: t('Unmapped exam weight') + ': ' + bp.unmapped_exam_weight + ' (' + percentText(bp.unmapped_exam_percent) + ')' }));
		}
	}

	function loadBlueprint() {
		return LRC.api('/courses/' + courseId + '/blueprint').then(function (r) {
			renderBlueprint(r.blueprint || {});
		}).catch(function (e) {
			var host = document.getElementById('lrc-ac-blueprint');
			if (host) {
				host.textContent = '';
				host.appendChild(el('p', { class: 'lrc-field-error', text: t('The blueprint could not be loaded. Check your connection and try again.') }));
			}
			throw e;
		});
	}

	/* ---------- rendering ---------- */

	function moduleKindLabel(kind) {
		var map = { lesson: t('Lesson'), quiz: t('Quiz'), exam: t('Exam'), ack: t('Acknowledgement') };
		return map[kind] || kind;
	}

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
				el('span', { class: 'lrc-module__kind', text: moduleKindLabel(m.kind) + (m.pretest ? ' · ' + t('Diagnostic pretest') : '') }),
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
		var cap = el('input', { class: 'lrc-input', type: 'number', name: 'session_cap', min: '1', step: '1' });
		cap.value = p.session_cap ? String(p.session_cap) : '';
		var recall = el('input', { type: 'checkbox', id: 'lrc-pool-recall-first', name: 'recall_first', class: 'lrc-switch-field__input' });
		recall.checked = p.recall_first === true;
		var recallRow = el('div', { class: 'lrc-switch-field' }, [
			recall,
			el('label', { class: 'lrc-switch-field__label', 'for': 'lrc-pool-recall-first' }, [
				el('span', { class: 'lrc-switch-field__track', 'aria-hidden': 'true' }),
				el('span', { class: 'lrc-switch-field__text' }, [
					t('Recall first'),
					el('span', { class: 'lrc-switch-field__hint', text: t('Learners commit to an answer before seeing the options.') })
				])
			])
		]);

		var body = el('div', { class: 'lrc-form' });
		body.appendChild(labeledField(t('Title'), title));
		body.appendChild(labeledField(t('Description'), description));
		body.appendChild(labeledField(t('Feedback'), feedback));
		body.appendChild(recallRow);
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
						recall_first: recall.checked,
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


	function coursePracticeSwitch(id, name, title, hint, checked) {
		var input = el('input', {
			type: 'checkbox',
			id: id,
			name: name,
			class: 'lrc-switch-field__input'
		});
		input.checked = !!checked;
		input.addEventListener('change', function () {
			var desired = input.checked;
			var payload = {};
			payload[name] = desired;
			input.disabled = true;
			LRC.api('/courses/' + courseId, { method: 'PUT', json: payload })
				.then(function () {
					LRC.toast(t('Practice setting saved'), 'success');
				})
				.catch(function (e) {
					input.checked = !desired;
					LRC.handleError(e);
				})
				.finally(function () {
					input.disabled = false;
				});
		});
		return el('div', { class: 'lrc-switch-field' }, [
			input,
			el('label', { class: 'lrc-switch-field__label', 'for': input.id }, [
				el('span', { class: 'lrc-switch-field__track', 'aria-hidden': 'true' }),
				el('span', { class: 'lrc-switch-field__text' }, [
					el('strong', { text: title }),
					el('span', { class: 'lrc-switch-field__hint', text: hint })
				])
			])
		]);
	}

	function studyTeamSelect(course) {
		var select = el('select', { class: 'lrc-select', id: 'lrc-ac-course-study-team', name: 'team_circle_id', disabled: 'disabled' }, [
			el('option', { value: '', text: t('Loading study teams…') })
		]);
		var hint = el('p', { class: 'lrc-field-hint', text: t('Members see only shared totals and a team streak. Individual scores stay private.') });
		LRC.api('/study-circles').then(function (r) {
			select.textContent = '';
			select.appendChild(el('option', { value: '', text: t('No study team') }));
			var hasCurrent = false;
			(r.circles || []).forEach(function (circle) {
				if (circle.id === course.team_circle_id) hasCurrent = true;
				select.appendChild(el('option', {
					value: circle.id,
					text: circle.name,
					selected: circle.id === course.team_circle_id ? 'selected' : null
				}));
			});
			if (course.team_circle_id && !hasCurrent) {
				select.appendChild(el('option', {
					value: course.team_circle_id,
					text: t('Current Circle (membership unavailable)'),
					selected: 'selected'
				}));
			}
			if (!r.available) {
				hint.textContent = t('Study teams need the Circles app. Ask an administrator to enable it.');
				if (!course.team_circle_id) return;
			} else if (!(r.circles || []).length) {
				hint.textContent = t('You do not belong to a Circle yet. Create or join one in Circles, then return here.');
				if (!course.team_circle_id) return;
			}
			select.disabled = null;
		}).catch(function () {
			select.textContent = '';
			select.appendChild(el('option', { value: '', text: t('No study team') }));
			hint.textContent = t('Study teams could not be loaded. Existing course settings were not changed.');
		});
		select.addEventListener('change', function () {
			var desired = select.value;
			select.disabled = true;
			LRC.api('/courses/' + courseId, { method: 'PUT', json: { team_circle_id: desired === '' ? null : desired } })
				.then(function () {
					course.team_circle_id = desired === '' ? null : desired;
					LRC.toast(t('Study team saved'), 'success');
				})
				.catch(function (e) {
					select.value = course.team_circle_id || '';
					LRC.handleError(e);
				})
				.finally(function () { select.disabled = false; });
		});
		return el('div', { class: 'lrc-field' }, [
			el('label', { class: 'lrc-label', 'for': 'lrc-ac-course-study-team', text: t('Study team Circle') }),
			select,
			hint
		]);
	}

	function load() {
		LRC.api('/courses/' + courseId).then(function (r) {
			var c = r.course;
			var host = document.getElementById('lrc-ac-course');
			host.textContent = '';
			var pub = el('button', { class: 'lrc-btn lrc-btn--' + (c.published ? 'secondary' : 'primary') + ' lrc-ac-course-head__action', type: 'button', text: c.published ? t('Unpublish') : t('Publish') });
			pub.addEventListener('click', function () {
				LRC.api('/courses/' + courseId, { method: 'PUT', json: { published: !c.published } }).then(load).catch(LRC.handleError);
			});
			var copy = el('div', { class: 'lrc-ac-course-head__copy' }, [
				el('h2', { class: 'lrc-ac-course-head__title', text: c.title }),
				c.description ? el('p', { class: 'lrc-ac-course-head__desc', text: c.description }) : null
			]);
			var practiceSettings = el('div', { class: 'lrc-ac-course-settings', 'aria-label': t('Course practice and team settings') }, [
				coursePracticeSwitch(
					'lrc-ac-course-adaptive-practice',
					'adaptive_practice',
					t('Adaptive practice'),
					t('Prioritizes harder questions the learner has not mastered yet. Exams are never adaptive.'),
					c.adaptive_practice !== false
				),
				coursePracticeSwitch(
					'lrc-ac-course-interleave',
					'interleave',
					t('Interleave practice topics'),
					t('Practice sessions mix active questions across this course’s non-exam pools. Exams always stay inside their own pool.'),
					c.interleave === true
				)
			]);
			practiceSettings.appendChild(studyTeamSelect(c));
			host.appendChild(el('div', { class: 'lrc-ac-course-head' }, [
				copy,
				el('div', { class: 'lrc-ac-course-head__side' }, [
					c.published ? LRC.badge('success', t('Published')) : LRC.badge('warn', t('Draft')),
					pub,
					practiceSettings
				])
			]));
		}).catch(LRC.handleError);
		LRC.api('/courses/' + courseId + '/modules?author=1').then(function (r) {
			modulesCache = r.modules || [];
			renderModules(modulesCache);
		}).catch(LRC.handleError);
		LRC.api('/courses/' + courseId + '/objectives').then(function (r) {
			objectivesCache = r.objectives || [];
			renderObjectives(objectivesCache);
			loadMisconceptions().catch(LRC.handleError);
		}).catch(LRC.handleError);
		LRC.api('/courses/' + courseId + '/pools').then(function (r) {
			poolsCache = r.pools || [];
			renderPools(poolsCache);
			syncModuleKindFields();
		}).catch(LRC.handleError);
		loadBlueprint().catch(LRC.handleError);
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
		var pretestRow = document.getElementById('lrc-ac-mod-pretest-row');
		if (pretestRow) {
			pretestRow.hidden = kind !== 'quiz';
			if (pretestRow.hidden) document.getElementById('lrc-ac-mod-pretest').checked = false;
		}
		if (examRow) examRow.hidden = kind !== 'exam';
		if (ackRow) ackRow.hidden = kind !== 'ack';
	}

	kindSel.addEventListener('change', syncModuleKindFields);

	document.getElementById('lrc-ac-blueprint-refresh').addEventListener('click', function () {
		loadBlueprint().catch(LRC.handleError);
	});

	document.getElementById('lrc-ac-objective-add').addEventListener('click', function () {
		objectiveDialog(null);
	});

	document.getElementById('lrc-ac-misconception-add').addEventListener('click', function () {
		misconceptionDialog(null);
	});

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
		var pretestInput = document.getElementById('lrc-ac-mod-pretest');
		var pretest = kind === 'quiz' && pretestInput && pretestInput.checked;
		LRC.api('/courses/' + courseId + '/modules', { method: 'POST', json: { title: title, kind: kind, required: pretest ? 0 : 1, pretest: pretest ? 1 : 0, payload: payload } })
			.then(function () {
				document.getElementById('lrc-ac-mod-title').value = '';
				if (pretestInput) pretestInput.checked = false;
				load();
			})
			.catch(LRC.handleError);
	});

	load();
})();
