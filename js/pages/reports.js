(function () {
	'use strict';
	if (!window.LRC) return;
	var t = LRC.t, el = LRC.el;
	var role = typeof LRC.role === 'string' ? LRC.role : '';
	var apiV1 = LRC.appBase() + '/api/v1';

	/* ---------- shared render helpers ---------- */

	function stateBox(kind, title, text, retry) {
		var box = el('div', {
			class: 'lrc-empty-state' + (kind === 'error' ? ' lrc-empty-state--error' : ''),
			role: kind === 'error' ? 'alert' : 'status'
		}, [
			el('p', { class: 'lrc-empty-state__title', text: title }),
			el('p', { class: 'lrc-empty-state__text', text: text })
		]);
		if (retry) {
			var btn = el('button', { type: 'button', class: 'lrc-btn lrc-btn--secondary', text: t('Retry') });
			btn.addEventListener('click', retry);
			box.appendChild(btn);
		}
		return box;
	}

	function loading() {
		return el('p', { class: 'lrc-loading', role: 'status', text: t('Loading…') });
	}

	function permissionNote(needed) {
		return stateBox('empty', t('Not available for your role'),
			t('This report requires the %s role. Ask an administrator if you need access.', [needed]), null);
	}

	function table(headers, rows) {
		var wrap = el('div', { class: 'lrc-table-wrap' });
		var tbl = el('table', { class: 'lrc-table lrc-table--responsive' });
		var thead = el('thead');
		var hrow = el('tr');
		headers.forEach(function (h) { hrow.appendChild(el('th', { scope: 'col', text: h })); });
		thead.appendChild(hrow);
		tbl.appendChild(thead);
		var tbody = el('tbody');
		rows.forEach(function (cells) {
			var tr = el('tr');
			cells.forEach(function (c, idx) {
				var attrs = { 'data-label': headers[idx] || '' };
				if (!(typeof c === 'object' && c && c.nodeType)) attrs.text = String(c);
				tr.appendChild(el('td', attrs,
					typeof c === 'object' && c && c.nodeType ? [c] : []));
			});
			tbody.appendChild(tr);
		});
		tbl.appendChild(tbody);
		wrap.appendChild(tbl);
		return wrap;
	}

	function errorMessage(e) {
		if (e && (e.status === 403 || e.code === 'FORBIDDEN' || e.code === 'ACCESS_DENIED')) {
			return t('You do not have permission for this report.');
		}
		return (e && e.message) || t('Unexpected error');
	}

	function exportLink(path, label, primary) {
		return el('a', {
			class: 'lrc-btn ' + (primary ? 'lrc-btn--primary' : 'lrc-btn--secondary'),
			href: apiV1 + path
		}, [label]);
	}

	function countRows(counts) {
		return Object.keys(counts || {}).map(function (k) { return [k, counts[k]]; });
	}

	function bandRows(bands) {
		return Object.keys(bands || {}).map(function (k) { return [k, bands[k]]; });
	}

	function ensureCard(id, title) {
		var card = document.getElementById(id);
		if (card) return card;
		var section = document.querySelector('.lrc-reports');
		if (!section) return null;
		card = el('div', { class: 'lrc-card', id: id, hidden: true }, [
			el('h2', { class: 'lrc-section-title', text: title }),
			el('div', { class: id + '__body' })
		]);
		section.appendChild(card);
		return card;
	}

	/* ---------- R1 — my transcript (every role) ---------- */

	function transcriptActions() {
		return el('p', { class: 'lrc-btn-row lrc-report-dynamic' }, [
			exportLink('/me/transcript.pdf', t('Download your answers (PDF)'), true),
			exportLink('/me/transcript.csv', t('Download your answers (CSV)')),
			exportLink('/me/export.zip', t('Download personal data export (ZIP)'))
		]);
	}

	function loadTranscript() {
		var host = document.getElementById('lrc-report-transcript');
		if (!host) return;
		Array.prototype.forEach.call(host.querySelectorAll('.lrc-report-dynamic'), function (n) { n.remove(); });
		var spin = host.querySelector('.lrc-loading');
		if (spin) spin.hidden = false;
		LRC.api('/me/transcript').then(function (r) {
			if (spin) spin.hidden = true;
			host.appendChild(transcriptActions());
			var courses = r.courses || [];
			var attempts = r.attempts || [];
			var certs = r.certificates || [];
			if (!courses.length && !attempts.length && !certs.length) {
				host.appendChild(el('div', { class: 'lrc-report-dynamic' }, [
					stateBox('empty', t('Nothing to report yet'),
						t('Once you start learning, your attempts and certificates will show up here.'), null)
				]));
				return;
			}
			var frag = el('div', { class: 'lrc-report-dynamic' });
			if (courses.length) {
				frag.appendChild(el('h3', { class: 'lrc-section-title', text: t('Courses') }));
				frag.appendChild(table(
					[t('Course'), t('Progress'), t('Mastery'), t('Readiness'), t('Best exam'), t('Diagnostic growth')],
					courses.map(function (c) {
						return [
							c.course_title || '—',
							(c.progress_pct || 0) + '%',
							Math.round((c.mastery || 0) * 100) + '%',
							c.readiness_score !== null && c.readiness_score !== undefined
								? c.readiness_score + '% (' + c.readiness_band + ')'
								: t('Not enough data'),
							c.best_exam_score !== null && c.best_exam_score !== undefined ? Math.round(c.best_exam_score) + '%' : '—',
							c.baseline_final_status === 'ready'
								? t('Baseline %s, final %s, growth %s points', [
									Math.round(c.pretest_baseline_score) + '%',
									Math.round(c.final_assessment_score) + '%',
									(c.baseline_final_delta >= 0 ? '+' : '') + Math.round(c.baseline_final_delta)
								])
								: (c.baseline_final_status === 'pending_final' ? t('Final assessment pending') : t('Baseline pending'))
						];
					})
				));
				frag.appendChild(el('p', { class: 'lrc-muted', text: t('Current streak: %s days', [r.streak_days || 0]) }));
			}
			var calibration = r.calibration || null;
			if (calibration) {
				var calSection = el('div', { 'data-testid': 'transcript-calibration' });
				calSection.appendChild(el('h3', { class: 'lrc-section-title', text: t('Calibration insight') }));
				if (calibration.sufficient_data && (calibration.confidence_answers || 0) > 0) {
					calSection.appendChild(table(
						[t('Confidence'), t('Accuracy'), t('Answers')],
						(calibration.buckets || []).map(function (b) {
							var confidenceLabel = b.confidence === 0 ? t('Low confidence') : (b.confidence === 1 ? t('Medium confidence') : t('High confidence'));
							return [
								confidenceLabel,
								b.accuracy === null || b.accuracy === undefined ? '—' : Math.round(b.accuracy * 100) + '%',
								String(b.answers || 0)
							];
						})
					));
				} else if ((calibration.confidence_answers || 0) === 0) {
					calSection.appendChild(el('p', { class: 'lrc-muted', text: t('No confidence-marked answers yet.') }));
				}
				if (!calibration.sufficient_data) {
					calSection.appendChild(el('p', { class: 'lrc-muted', text: t('Tag insight unlocks after %s confidence-marked answers (%s recorded).', [calibration.required_confidence_answers || 30, calibration.confidence_answers || 0]) }));
				} else if ((calibration.overconfident_tags || []).length) {
					calSection.appendChild(el('h4', { text: t('Overconfident topics') }));
					var tagList = el('ul');
					calibration.overconfident_tags.forEach(function (tag) {
						tagList.appendChild(el('li', { text: t('%s: %s of %s high-confidence answers were wrong', [tag.tag, tag.confident_wrong, tag.high_confidence_answers]) }));
					});
					calSection.appendChild(tagList);
				} else {
					calSection.appendChild(el('p', { class: 'lrc-muted', text: t('No repeated high-confidence mistakes by topic yet.') }));
				}
				frag.appendChild(calSection);
			}
			if (attempts.length) {
				var rows = attempts.slice().reverse().slice(0, 25).map(function (a) {
					return [
						t('Attempt') + ' #' + a.id,
						a.state,
						a.score !== null && a.score !== undefined ? Math.round(a.score) + '%' : '—',
						a.passed === 1 || a.passed === true ? t('Passed') : (a.passed === 0 || a.passed === false ? t('Not passed') : '—'),
						LRC.fmtDateTime(a.submitted_at || a.started_at)
					];
				});
				frag.appendChild(el('h3', { class: 'lrc-section-title', text: t('Attempts') }));
				frag.appendChild(table([t('Attempt'), t('State'), t('Score'), t('Result'), t('When')], rows));
			}
			if (certs.length) {
				frag.appendChild(el('h3', { class: 'lrc-section-title', text: t('Certificates') }));
				frag.appendChild(table([t('Course'), t('Certificate'), t('Issued'), t('Valid until'), t('Verify')],
					certs.map(function (c) {
						return [
							c.course_title || '—',
							c.cert_id || '—',
							LRC.fmtDate(c.issued_at),
							c.valid_until ? LRC.fmtDate(c.valid_until) : t('No expiry'),
							c.verify_url ? el('a', { href: c.verify_url, target: '_blank', rel: 'noopener noreferrer' }, [t('Open'), el('span', { class: 'lrc-sr-only lrc-new-tab', text: t('(opens in a new tab)') })]) : '—'
						];
					})));
				frag.appendChild(el('p', { class: 'lrc-muted' }, [
					el('a', { href: LRC.appBase() + '/certificates', text: t('Open your certificate wallet') })
				]));
			}
			host.appendChild(frag);
		}).catch(function (e) {
			if (spin) spin.hidden = true;
			host.appendChild(el('div', { class: 'lrc-report-dynamic' }, [
				stateBox('error', t('Learning record could not be loaded'), errorMessage(e), loadTranscript)
			]));
		});
	}

	/* ---------- course picker factory ---------- */

	var pickerSeq = 0;
	function coursePicker(listPath, labelText, onPick) {
		pickerSeq++;
		var pickerId = 'lrc-report-course-' + pickerSeq;
		var wrap = el('div');
		function loadList() {
			wrap.textContent = '';
			wrap.appendChild(loading());
			LRC.api(listPath).then(function (r) {
				wrap.textContent = '';
				var courses = r.courses || [];
				if (!courses.length) {
					wrap.appendChild(stateBox('empty', t('No courses available'),
						t('There is no course you can report on yet.'), null));
					return;
				}
				var select = el('select', { class: 'lrc-select', id: pickerId });
				courses.forEach(function (c) {
					select.appendChild(el('option', { value: String(c.id), text: c.title }));
				});
				var label = el('label', { class: 'lrc-muted', for: select.id, text: labelText });
				wrap.appendChild(el('p', { class: 'lrc-btn-row' }, [label, select]));
				var body = el('div');
				wrap.appendChild(body);
				select.addEventListener('change', function () { onPick(body, parseInt(select.value, 10)); });
				onPick(body, parseInt(select.value, 10));
			}).catch(function (e) {
				wrap.textContent = '';
				wrap.appendChild(stateBox('error', t('Courses could not be loaded'), errorMessage(e), loadList));
			});
		}
		loadList();
		return wrap;
	}


	/* ---------- FM-10 — objective learning heatmap ---------- */

	function heatmapBadge(band) {
		var labels = {
			secure: t('Secure'), decaying: t('Decaying'), needs_review: t('Needs review'),
			building: t('Building'), not_started: t('Not started')
		};
		var variants = { secure: 'success', decaying: 'warn', needs_review: 'danger', building: 'info', not_started: 'neutral' };
		return LRC.badge(variants[band] || 'neutral', labels[band] || t('No data'));
	}

	function heatmapCell(label, content) {
		var td = el('td', { 'data-cell': label });
		if (content && content.nodeType) td.appendChild(content);
		else td.textContent = content === null || content === undefined || content === '' ? '—' : String(content);
		return td;
	}

	function reteachEmptyState(courseId) {
		return el('span', { class: 'lrc-inline-empty' }, [
			el('span', { text: t('No eligible practice questions.') + ' ' }),
			el('a', { href: LRC.appBase() + '/author/course/' + courseId, text: t('Add questions') })
		]);
	}

	function renderReteachResult(host, result) {
		host.textContent = '';
		var r = result.reteach || {};
		var count = ((r.session_plan || {}).items || []).length;
		host.appendChild(el('div', { class: 'lrc-empty-state', role: 'status' }, [
			el('p', { class: 'lrc-empty-state__title', text: t('Reteach practice is ready') }),
			el('p', { class: 'lrc-empty-state__text', text: t('The focused plan contains %s active non-exam questions linked to this objective.', [count]) }),
			el('p', { class: 'lrc-btn-row' }, [
				el('a', { class: 'lrc-btn lrc-btn--primary', href: r.deeplink, text: t('Open focused practice') })
			])
		]));
	}

	function renderAssignmentHeatmap(out, assignmentId, courseId) {
		out.textContent = '';
		out.appendChild(loading());
		LRC.api('/assignments/' + assignmentId + '/learning-heatmap').then(function (r) {
			out.textContent = '';
			out.appendChild(el('h3', { class: 'lrc-section-title', text: t('Objective learning heatmap') }));
			out.appendChild(el('p', { class: 'lrc-muted', text: t('Projection generated: %s', [LRC.fmtDateTime(r.generated_at)]) }));
			var resultHost = el('div', { class: 'lrc-reteach-result' });
			out.appendChild(resultHost);
			if (r.privacy && r.privacy.suppressed) {
				out.appendChild(stateBox('empty', t('Heatmap hidden for privacy'),
					t('At least %s learners with evidence are required before course-wide objective aggregates are shown.', [(r.privacy || {}).floor || 10]), null));
				return;
			}
			var rows = r.rows || [];
			if (!rows.length) {
				out.appendChild(stateBox('empty', t('No objectives mapped yet'),
					t('Map objectives to questions before using the learning heatmap.'), null));
				return;
			}
			var tbl = el('table', { class: 'lrc-table lrc-table--cards', 'data-lrc-list': 'objective-heatmap' });
			var thead = el('thead');
			var hr = el('tr');
			[t('Objective'), t('Mastery'), t('Evidence'), t('Learners'), t('Top misconception'), t('Last activity'), t('Reteach')].forEach(function (h) {
				hr.appendChild(el('th', { scope: 'col', text: h }));
			});
			thead.appendChild(hr); tbl.appendChild(thead);
			var tbody = el('tbody');
			rows.forEach(function (row) {
				var tr = el('tr', { 'data-objective-id': String(row.objective_id) });
				var title = el('span', {}, [row.title || ('#' + row.objective_id)]);
				if (row.archived) title.appendChild(el('span', { class: 'lrc-muted', text: ' ' + t('(archived)') }));
				tr.appendChild(heatmapCell(t('Objective'), title));
				tr.appendChild(heatmapCell(t('Mastery'), row.mastery_band ? heatmapBadge(row.mastery_band) : t('Hidden for privacy')));
				tr.appendChild(heatmapCell(t('Evidence'), row.evidence_count));
				tr.appendChild(heatmapCell(t('Learners'), row.learner_count));
				tr.appendChild(heatmapCell(t('Top misconception'), row.top_misconception
					? row.top_misconception.title + ' (' + row.top_misconception.count + ')'
					: t('None recorded')));
				tr.appendChild(heatmapCell(t('Last activity'), row.last_activity_at ? LRC.fmtDateTime(row.last_activity_at) : '—'));
				var action;
				if (!row.reteach || !row.reteach.available) {
					action = reteachEmptyState(courseId);
				} else {
					action = el('button', {
						type: 'button', class: 'lrc-btn lrc-btn--secondary',
						'data-reteach-objective': String(row.objective_id), text: t('Create reteach practice')
					});
					action.addEventListener('click', function () {
						action.disabled = true;
						resultHost.textContent = '';
						LRC.api('/assignments/' + assignmentId + '/learning-heatmap/reteach', {
							method: 'POST', json: { objective_id: row.objective_id, size: 10 }
						}).then(function (result) {
							renderReteachResult(resultHost, result);
						}).catch(function (e) {
							resultHost.textContent = '';
							if (e && e.code === 'reteach_no_eligible_questions') {
								resultHost.appendChild(stateBox('empty', t('No eligible questions for reteach'),
									t('This objective has no active non-exam practice questions. Add or map questions before creating reteach practice.'), null));
								resultHost.appendChild(el('p', {}, [el('a', { href: LRC.appBase() + '/author/course/' + courseId, text: t('Open question authoring') })]));
							} else {
								resultHost.appendChild(stateBox('error', t('Reteach practice could not be created'), errorMessage(e), null));
							}
						}).finally(function () { action.disabled = false; });
					});
				}
				tr.appendChild(heatmapCell('', action));
				tbody.appendChild(tr);
			});
			tbl.appendChild(tbody);
			out.appendChild(el('div', { class: 'lrc-table-wrap' }, [tbl]));
		}).catch(function (e) {
			out.textContent = '';
			out.appendChild(stateBox('error', t('Learning heatmap could not be loaded'), errorMessage(e), function () {
				renderAssignmentHeatmap(out, assignmentId, courseId);
			}));
		});
	}

	/* ---------- R3 — assignment-scoped cohort + aggregate course view ---------- */

	function renderAggregate(courseId) {
		var box = el('div');
		function load() {
			box.textContent = '';
			box.appendChild(loading());
			LRC.api('/courses/' + courseId + '/cohort').then(function (r) {
				box.textContent = '';
				if (r.suppressed) {
					box.appendChild(stateBox('empty', t('Aggregate hidden for privacy'),
						t('Course-level reporting needs at least %s learners. Use an assignment you manage for named compliance rows.', [r.privacy_floor || 10]), null));
					return;
				}
				box.appendChild(el('h3', { class: 'lrc-section-title', text: t('Course aggregate (no names)') }));
				box.appendChild(el('p', { class: 'lrc-muted', text: t('Learners: %s', [r.learner_count || 0]) }));
				box.appendChild(table([t('Status'), t('Count')], countRows(r.status_counts)));
				box.appendChild(el('h3', { class: 'lrc-section-title', text: t('Progress bands') }));
				box.appendChild(table([t('Band'), t('Learners')], bandRows(r.progress_bands)));
				box.appendChild(el('h3', { class: 'lrc-section-title', text: t('Score bands') }));
				box.appendChild(table([t('Band'), t('Learners')], bandRows(r.score_bands)));
			}).catch(function (e) {
				box.textContent = '';
				box.appendChild(stateBox('error', t('Course aggregate could not be loaded'), errorMessage(e), load));
			});
		}
		load();
		return box;
	}

	function renderAssignmentReport(out, assignmentId) {
		out.textContent = '';
		out.appendChild(loading());
		LRC.api('/assignments/' + assignmentId + '/report').then(function (r) {
			out.textContent = '';
			var actions = el('p', { class: 'lrc-btn-row' }, [
				exportLink('/assignments/' + assignmentId + '/report.csv', t('Export CSV')),
				exportLink('/assignments/' + assignmentId + '/report.ods', t('Export ODS')),
				exportLink('/assignments/' + assignmentId + '/snapshot.csv', t('Snapshot CSV (today)')),
				exportLink('/assignments/' + assignmentId + '/snapshot.ods', t('Snapshot ODS (today)'))
			]);
			out.appendChild(actions);
			out.appendChild(el('h3', { class: 'lrc-section-title', text: t('Compliance matrix') }));
			var rows = r.rows || [];
			if (!rows.length) {
				out.appendChild(stateBox('empty', t('No learners assigned'),
					t('Rows appear when this assignment has active obligations.'), null));
			} else {
				out.appendChild(table(
					[t('Learner'), t('Status'), t('Due'), t('Completed'), t('Score'), t('Certificate')],
					rows.map(function (u) {
						return [
							u.user_id,
							u.status,
							u.window_due ? LRC.fmtDate(u.window_due) : '—',
							u.completed_at ? LRC.fmtDateTime(u.completed_at) : '—',
							u.score !== null && u.score !== undefined ? Math.round(u.score) + '%' : '—',
							u.cert_id || '—'
						];
					})
				));
			}
			out.appendChild(el('h3', { class: 'lrc-section-title', text: t('Score bands') }));
			out.appendChild(table([t('Band'), t('Learners')], bandRows(r.score_bands)));
			if ((r.most_missed || []).length) {
				out.appendChild(el('h3', { class: 'lrc-section-title', text: t('Most missed questions') }));
				out.appendChild(table([t('Question'), t('Answers'), t('Accuracy')], r.most_missed.map(function (q) {
					return [q.stem || ('#' + q.question_id), q.n, q.pct_correct + '%'];
				})));
			}
		}).catch(function (e) {
			out.textContent = '';
			out.appendChild(stateBox('error', t('Assignment report could not be loaded'), errorMessage(e), function () {
				renderAssignmentReport(out, assignmentId);
			}));
		});
	}

	function initCohort() {
		var card = document.getElementById('lrc-report-cohort');
		if (!card) return;
		var canTry = role === 'manager' || role === 'admin' || role === 'author';
		card.hidden = false;
		var host = card.querySelector('.lrc-report-cohort__body');
		if (!canTry) {
			host.appendChild(permissionNote(t('author or manager')));
			return;
		}
		host.appendChild(coursePicker('/courses', t('Course'), function (body, courseId) {
			body.textContent = '';
			body.appendChild(renderAggregate(courseId));
			if (role !== 'manager' && role !== 'admin') return;
			var assignmentHost = el('div');
			body.appendChild(assignmentHost);
			assignmentHost.appendChild(loading());
			LRC.api('/courses/' + courseId + '/assignments').then(function (r) {
				assignmentHost.textContent = '';
				var assignments = r.assignments || [];
				if (!assignments.length) {
					assignmentHost.appendChild(stateBox('empty', t('No assignments yet'),
						t('Create an assignment before using the named compliance report.'), null));
					return;
				}
				var select = el('select', { class: 'lrc-select', id: 'lrc-report-assignment-select' });
				assignments.forEach(function (a) {
					select.appendChild(el('option', { value: String(a.id), text: a.title || (t('Assignment') + ' #' + a.id) }));
				});
				assignmentHost.appendChild(el('p', { class: 'lrc-btn-row' }, [
					el('label', { class: 'lrc-muted', for: 'lrc-report-assignment-select', text: t('Assignment') }), select
				]));
				var heatmapOut = el('div', { class: 'lrc-learning-heatmap' });
				assignmentHost.appendChild(heatmapOut);
				var out = el('div');
				assignmentHost.appendChild(out);
				var renderAssignmentDetails = function () {
					var assignmentId = parseInt(select.value, 10);
					renderAssignmentHeatmap(heatmapOut, assignmentId, courseId);
					renderAssignmentReport(out, assignmentId);
				};
				select.addEventListener('change', renderAssignmentDetails);
				renderAssignmentDetails();
			}).catch(function (e) {
				assignmentHost.textContent = '';
				assignmentHost.appendChild(stateBox('error', t('Assignments could not be loaded'), errorMessage(e), null));
			});
		}));
	}

	/* ---------- R2 — pool health (author) ---------- */

	function initPoolHealth() {
		var card = document.getElementById('lrc-report-poolhealth');
		if (!card) return;
		var canTry = role === 'author' || role === 'admin' || role === 'manager';
		card.hidden = false;
		var host = card.querySelector('.lrc-report-poolhealth__body');
		if (!canTry) {
			host.appendChild(permissionNote(t('Author')));
			return;
		}
		host.appendChild(coursePicker('/courses?author=1', t('Course'), function (body, courseId) {
			body.textContent = '';
			body.appendChild(loading());
			LRC.api('/courses/' + courseId + '/pools').then(function (r) {
				body.textContent = '';
				var pools = r.pools || [];
				if (!pools.length) {
					body.appendChild(stateBox('empty', t('No question pools'),
						t('This course has no question pools to report on.'), null));
					return;
				}
				var select = el('select', { class: 'lrc-select', id: 'lrc-report-pool-select' });
				pools.forEach(function (p) {
					select.appendChild(el('option', { value: String(p.id), text: p.title }));
				});
				body.appendChild(el('p', { class: 'lrc-btn-row' }, [
					el('label', { class: 'lrc-muted', for: 'lrc-report-pool-select', text: t('Question pool') }),
					select
				]));
				var out = el('div');
				body.appendChild(out);
				select.addEventListener('change', function () { renderPoolHealth(out, parseInt(select.value, 10)); });
				renderPoolHealth(out, parseInt(select.value, 10));
			}).catch(function (e) {
				body.textContent = '';
				body.appendChild(stateBox('error', t('Pools could not be loaded'), errorMessage(e), null));
			});
		}));
	}

	function renderPoolHealth(out, poolId) {
		out.textContent = '';
		out.appendChild(loading());
		LRC.api('/pools/' + poolId + '/health').then(function (r) {
			out.textContent = '';
			out.appendChild(el('p', { class: 'lrc-btn-row' }, [
				exportLink('/pools/' + poolId + '/health.csv', t('Export pool health (CSV)'))
			]));
			var questions = r.questions || [];
			if (!questions.length) {
				out.appendChild(stateBox('empty', t('No questions yet'),
					t('This pool has no questions to analyse.'), null));
				return;
			}
			out.appendChild(table(
				[t('Question'), t('Answers'), t('Accuracy'), t('Anonymous'), t('Needs review'), t('Signals'), t('Option picks')],
				questions.map(function (q) {
					var picks = q.option_picks
						? Object.keys(q.option_picks).map(function (k) { return k + ': ' + q.option_picks[k]; }).join(', ')
						: (q.sufficient_data ? '—' : t('Hidden until n≥%s', [q.privacy_floor || 10]));
					return [
						q.stem || ('#' + q.question_id),
						q.n,
						q.pct_correct !== null && q.pct_correct !== undefined ? q.pct_correct + '%' : t('Hidden until n≥%s', [q.privacy_floor || 10]),
						(q.anon_n || 0) + (q.anon_pct_correct !== null && q.anon_pct_correct !== undefined ? ' · ' + q.anon_pct_correct + '%' : ''),
						q.needs_review || 0,
						(q.health_flags || []).length ? q.health_flags.join(', ') : '—',
						picks
					];
				})
			));
		}).catch(function (e) {
			out.textContent = '';
			out.appendChild(stateBox('error', t('Pool health could not be loaded'), errorMessage(e), function () {
				renderPoolHealth(out, poolId);
			}));
		});
	}

	/* ---------- R4 — compliance dashboard ---------- */

	function initCompliance() {
		var card = ensureCard('lrc-report-compliance', t('Compliance dashboard'));
		if (!card) return;
		card.hidden = false;
		var host = card.querySelector('.lrc-report-compliance__body');
		if (role !== 'manager' && role !== 'admin') {
			host.appendChild(permissionNote(t('Manager')));
			return;
		}
		function load() {
			host.textContent = '';
			host.appendChild(loading());
			LRC.api('/reports/compliance').then(function (r) {
				host.textContent = '';
				host.appendChild(el('p', { class: 'lrc-btn-row' }, [
					exportLink('/reports/compliance.csv', t('Export CSV')),
					exportLink('/reports/compliance.ods', t('Export ODS'))
				]));
				var assignments = r.assignments || [];
				if (!assignments.length) {
					host.appendChild(stateBox('empty', t('No assignments in scope'),
						t('Assignments you manage will appear here.'), null));
				} else {
					host.appendChild(table(
						[t('Assignment'), t('Course'), t('Red'), t('Amber'), t('Green'), t('Due')],
						assignments.map(function (a) {
							return [
								a.title || ('#' + a.assignment_id), a.course_title || '—',
								a.rag.red, a.rag.amber, a.rag.green,
								a.due_at ? LRC.fmtDate(a.due_at) : '—'
							];
						})
					));
				}
				var days = r.due_curve || [];
				if (days.length) {
					host.appendChild(el('h3', { class: 'lrc-section-title', text: t('Due in the next 30 days') }));
					host.appendChild(table([t('Day'), t('Due obligations')], days.map(function (d) {
						return [LRC.fmtDate(d.day), d.n];
					})));
				}
			}).catch(function (e) {
				host.textContent = '';
				host.appendChild(stateBox('error', t('Compliance dashboard could not be loaded'), errorMessage(e), load));
			});
		}
		load();
	}

	/* ---------- R6 — certificate registry ---------- */

	function initCertificateRegistry() {
		var card = ensureCard('lrc-report-certificates', t('Certificate registry'));
		if (!card) return;
		card.hidden = false;
		var host = card.querySelector('.lrc-report-certificates__body');
		if (role !== 'manager' && role !== 'admin') {
			host.appendChild(permissionNote(t('Manager')));
			return;
		}
		function load() {
			host.textContent = '';
			host.appendChild(loading());
			LRC.api('/reports/certificates').then(function (r) {
				host.textContent = '';
				host.appendChild(el('p', { class: 'lrc-btn-row' }, [
					exportLink('/reports/certificates.csv', t('Export registry (CSV)'))
				]));
				var rows = r.rows || [];
				if (!rows.length) {
					host.appendChild(stateBox('empty', t('No certificates issued'),
						t('Issued certificates will appear in the registry.'), null));
					return;
				}
				host.appendChild(table(
					[t('Learner'), t('Course'), t('Certificate'), t('Issued'), t('Valid until'), t('Verify')],
					rows.slice(0, 100).map(function (c) {
						return [
							c.user_id,
							c.course_title || '—',
							c.cert_id,
							LRC.fmtDate(c.issued_at),
							c.valid_until ? LRC.fmtDate(c.valid_until) : t('No expiry'),
							c.verify_url ? el('a', { href: c.verify_url, target: '_blank', rel: 'noopener noreferrer' }, [t('Open'), el('span', { class: 'lrc-sr-only lrc-new-tab', text: t('(opens in a new tab)') })]) : '—'
						];
					})
				));
				if (rows.length > 100) {
					host.appendChild(el('p', { class: 'lrc-muted', text: t('Showing the first 100 rows. Use CSV export for the full registry.') }));
				}
			}).catch(function (e) {
				host.textContent = '';
				host.appendChild(stateBox('error', t('Certificate registry could not be loaded'), errorMessage(e), load));
			});
		}
		load();
	}

	/* ---------- R7 — admin usage ---------- */

	function initUsage() {
		var card = document.getElementById('lrc-report-usage');
		if (!card) return;
		card.hidden = false;
		var host = card.querySelector('.lrc-report-usage__body');
		if (role !== 'admin') {
			host.appendChild(permissionNote(t('Admin')));
			return;
		}
		function load() {
			host.textContent = '';
			host.appendChild(loading());
			LRC.api('/admin/usage').then(function (r) {
				host.textContent = '';
				var counts = r.counts || {};
				var grid = el('div', { class: 'lrc-card-grid lrc-card-grid--stats' });
				[
					['courses', t('Courses')], ['modules', t('Modules')], ['questions', t('Questions')],
					['attempts', t('Attempts')], ['anon_attempts', t('Anonymous attempts')], ['completions', t('Completions')],
					['obligations', t('Obligations')], ['ai_jobs', t('AI jobs')]
				].forEach(function (pair) {
					if (counts[pair[0]] === undefined) return;
					grid.appendChild(el('div', { class: 'lrc-stat' }, [
						el('span', { class: 'lrc-stat__value', text: String(counts[pair[0]]) }),
						el('span', { class: 'lrc-stat__label', text: pair[1] })
					]));
				});
				grid.appendChild(el('div', { class: 'lrc-stat' }, [
					el('span', { class: 'lrc-stat__value', text: String(r.active_learners_30d || 0) }),
					el('span', { class: 'lrc-stat__label', text: t('Active learners (30 days)') })
				]));
				grid.appendChild(el('div', { class: 'lrc-stat' }, [
					el('span', { class: 'lrc-stat__value', text: String(r.ai_usage_count_30d || 0) }),
					el('span', { class: 'lrc-stat__label', text: t('AI uses (30 days)') })
				]));
				host.appendChild(grid);
				host.appendChild(el('p', { class: 'lrc-muted', text: t('Media storage: %s bytes', [r.storage_bytes || 0]) }));
				var days = r.attempts_per_day || [];
				if (days.length) {
					host.appendChild(el('h3', { class: 'lrc-section-title', text: t('Attempts per day (last 30 days)') }));
					host.appendChild(table([t('Day'), t('Attempts')], days.map(function (d) {
						return [LRC.fmtDate(d.day), d.n];
					})));
				}
				var anonDays = r.anon_attempts_per_day || [];
				if (anonDays.length) {
					host.appendChild(el('h3', { class: 'lrc-section-title', text: t('Anonymous attempts per day') }));
					host.appendChild(table([t('Day'), t('Attempts')], anonDays.map(function (d) {
						return [LRC.fmtDate(d.day), d.n];
					})));
				}
			}).catch(function (e) {
				host.textContent = '';
				host.appendChild(stateBox('error', t('Usage report could not be loaded'), errorMessage(e), load));
			});
		}
		load();
	}

	loadTranscript();
	initCohort();
	initPoolHealth();
	initCompliance();
	initCertificateRegistry();
	initUsage();
})();
