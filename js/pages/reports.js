(function () {
	'use strict';
	if (!window.LRC) return;
	var t = LRC.t, el = LRC.el;
	var role = typeof LRC.role === 'string' ? LRC.role : '';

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
		var tbl = el('table', { class: 'lrc-table' });
		var thead = el('thead');
		var hrow = el('tr');
		headers.forEach(function (h) { hrow.appendChild(el('th', { scope: 'col', text: h })); });
		thead.appendChild(hrow);
		tbl.appendChild(thead);
		var tbody = el('tbody');
		rows.forEach(function (cells) {
			var tr = el('tr');
			cells.forEach(function (c) {
				tr.appendChild(el('td', typeof c === 'object' && c && c.nodeType ? {} : { text: String(c) },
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

	/* ---------- R1 — my transcript (every role) ---------- */

	function loadTranscript() {
		var host = document.getElementById('lrc-report-transcript');
		if (!host) return;
		Array.prototype.forEach.call(host.querySelectorAll('.lrc-report-dynamic'), function (n) { n.remove(); });
		var spin = host.querySelector('.lrc-loading');
		if (spin) spin.hidden = false;
		LRC.api('/me/transcript').then(function (r) {
			if (spin) spin.hidden = true;
			var attempts = r.attempts || [];
			var certs = r.certificates || [];
			if (!attempts.length && !certs.length) {
				host.appendChild(el('div', { class: 'lrc-report-dynamic' }, [
					stateBox('empty', t('Nothing to report yet'),
						t('Once you start learning, your attempts and certificates will show up here.'), null)
				]));
				return;
			}
			var frag = el('div', { class: 'lrc-report-dynamic' });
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
				frag.appendChild(table([t('Course'), t('Certificate'), t('Issued'), t('Valid until')],
					certs.map(function (c) {
						return [
							c.course_title || '—',
							c.cert_id || '—',
							LRC.fmtDate(c.issued_at),
							c.valid_until ? LRC.fmtDate(c.valid_until) : t('No expiry')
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
				stateBox('error', t('Transcript could not be loaded'), errorMessage(e), loadTranscript)
			]));
		});
	}

	/* ---------- course picker factory ---------- */

	var pickerSeq = 0;
	function coursePicker(listPath, labelText, onPick) {
		pickerSeq++;
		var pickerId = 'lrc-report-course-' + pickerSeq;
		var wrap = el('div');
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
			var row = el('p', { class: 'lrc-btn-row' }, [label, select]);
			wrap.appendChild(row);
			var body = el('div');
			wrap.appendChild(body);
			select.addEventListener('change', function () { onPick(body, parseInt(select.value, 10)); });
			onPick(body, parseInt(select.value, 10));
		}).catch(function (e) {
			wrap.textContent = '';
			wrap.appendChild(stateBox('error', t('Courses could not be loaded'), errorMessage(e), null));
		});
		return wrap;
	}

	/* ---------- R7 — cohort report (manager/course editor) ---------- */

	function initCohort() {
		var card = document.getElementById('lrc-report-cohort');
		if (!card) return;
		var canTry = role === 'manager' || role === 'admin' || role === 'author';
		card.hidden = false;
		var host = card.querySelector('.lrc-report-cohort__body');
		if (!canTry) {
			host.appendChild(permissionNote(t('manager')));
			return;
		}
		host.appendChild(coursePicker('/courses', t('Course'), function (body, courseId) {
			body.textContent = '';
			body.appendChild(loading());
			LRC.api('/courses/' + courseId + '/cohort').then(function (r) {
				body.textContent = '';
				var learners = r.learners || [];
				if (!learners.length) {
					body.appendChild(stateBox('empty', t('No learners assigned'),
						t('Cohort rows appear once obligations exist for this course.'), null));
					return;
				}
				body.appendChild(table(
					[t('Learner'), t('Progress'), t('Modules'), t('Best score'), t('Last activity')],
					learners.map(function (u) {
						return [
							u.user_id,
							(u.progress_pct || 0) + '%',
							(u.modules_done || 0) + ' / ' + (u.modules_total || 0),
							u.best_score !== null && u.best_score !== undefined ? Math.round(u.best_score) + '%' : '—',
							u.last_activity ? LRC.fmtDateTime(u.last_activity) : t('Never')
						];
					})
				));
			}).catch(function (e) {
				body.textContent = '';
				body.appendChild(stateBox('error', t('Cohort report could not be loaded'), errorMessage(e), null));
			});
		}));
	}

	/* ---------- R2 — pool health (author) ---------- */

	function initPoolHealth() {
		var card = document.getElementById('lrc-report-poolhealth');
		if (!card) return;
		var canTry = role === 'author' || role === 'admin';
		card.hidden = false;
		var host = card.querySelector('.lrc-report-poolhealth__body');
		if (!canTry) {
			host.appendChild(permissionNote(t('author')));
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
			var questions = r.questions || [];
			if (!questions.length) {
				out.appendChild(stateBox('empty', t('No questions yet'),
					t('This pool has no questions to analyse.'), null));
				return;
			}
			out.appendChild(table(
				[t('Question'), t('Answers'), t('% correct'), t('Needs review'), t('Flags'), t('Active')],
				questions.map(function (q) {
					return [
						q.stem || ('#' + q.question_id),
						q.n,
						q.pct_correct !== null && q.pct_correct !== undefined ? q.pct_correct + '%' : '—',
						q.needs_review || 0,
						(q.flags || 0) + (q.flag_users ? ' (' + q.flag_users + ')' : ''),
						q.active ? t('Yes') : t('No')
					];
				})
			));
		}).catch(function (e) {
			out.textContent = '';
			out.appendChild(stateBox('error', t('Pool health could not be loaded'), errorMessage(e), null));
		});
	}

	/* ---------- R5 — admin usage ---------- */

	function initUsage() {
		var card = document.getElementById('lrc-report-usage');
		if (!card) return;
		card.hidden = false;
		var host = card.querySelector('.lrc-report-usage__body');
		if (role !== 'admin') {
			host.appendChild(permissionNote(t('admin')));
			return;
		}
		host.appendChild(loading());
		LRC.api('/admin/usage').then(function (r) {
			host.textContent = '';
			var counts = r.counts || {};
			var grid = el('div', { class: 'lrc-card-grid lrc-card-grid--stats' });
			[
				['courses', t('Courses')], ['modules', t('Modules')], ['questions', t('Questions')],
				['attempts', t('Attempts')], ['completions', t('Completions')],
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
			host.appendChild(grid);
			var days = r.attempts_per_day || [];
			if (days.length) {
				host.appendChild(el('h3', { class: 'lrc-section-title', text: t('Attempts per day (last 30 days)') }));
				host.appendChild(table([t('Day'), t('Attempts')], days.map(function (d) {
					return [LRC.fmtDate(d.day), d.n];
				})));
			}
		}).catch(function (e) {
			host.textContent = '';
			host.appendChild(stateBox('error', t('Usage report could not be loaded'), errorMessage(e), null));
		});
	}

	loadTranscript();
	initCohort();
	initPoolHealth();
	initUsage();
})();
