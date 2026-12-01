(function () {
	'use strict';
	if (!window.LRC) return;
	var t = LRC.t, el = LRC.el;

	/**
	 * Gamification visibility contract:
	 * - instance/course toggles win when boot exposes them
	 *   (boot.gamification / boot.toggles, both §3.3 key shapes tolerated)
	 * - per-user preferences (xp_opt_out / streaks_opt_out / gamification_off)
	 *   always win — they are the learner's own privacy switches.
	 * Unknown (not exposed) means "do not hide" — the server never awards
	 * points for disabled features anyway, so worst case the stat reads 0.
	 */
	function bootToggle(name) {
		var boot = LRC.boot || {};
		var sources = [boot.gamification, boot.toggles, boot.capabilities];
		for (var i = 0; i < sources.length; i++) {
			var src = sources[i];
			if (src && typeof src === 'object' && src[name] !== undefined) {
				return src[name] === true || src[name] === 1 || src[name] === '1';
			}
		}
		return null; // not exposed
	}

	function visibility(prefs) {
		var gamOff = bootToggle('gamification_enabled') === false
			|| prefs.gamification_off === '1';
		return {
			xp: !gamOff && bootToggle('xp_badges_enabled') !== false && prefs.xp_opt_out !== '1',
			streaks: !gamOff && bootToggle('streaks_enabled') !== false && prefs.streaks_opt_out !== '1'
		};
	}

	function statNode(value, label) {
		return el('div', { class: 'lrc-stat' }, [
			el('span', { class: 'lrc-stat__value', text: String(value) }),
			el('span', { class: 'lrc-stat__label', text: label })
		]);
	}

	function hideLoading() {
		var card = document.getElementById('lrc-dashboard-status-card');
		if (card) card.hidden = true;
	}

	function showError(e) {
		var card = document.getElementById('lrc-dashboard-status-card');
		if (!card) { LRC.handleError(e); return; }
		card.hidden = false;
		card.textContent = '';
		var box = el('div', { class: 'lrc-empty-state lrc-empty-state--error', role: 'alert' }, [
			el('p', { class: 'lrc-empty-state__title', text: t('Your dashboard could not be loaded') }),
			el('p', { class: 'lrc-empty-state__text', text: (e && e.message) || t('Unexpected error') })
		]);
		var retry = el('button', { type: 'button', class: 'lrc-btn lrc-btn--secondary', text: t('Retry') });
		retry.addEventListener('click', function () {
			card.textContent = '';
			card.appendChild(el('p', { class: 'lrc-loading', role: 'status', text: t('Loading…') }));
			load();
		});
		box.appendChild(retry);
		card.appendChild(box);
	}

	function load() {
		// Preferences and transcript enrich the dashboard but must never
		// break it — they resolve to null on failure.
		var prefsP = LRC.api('/me/preferences')
			.then(function (r) { return r.preferences || {}; })
			.catch(function () { return null; });
		var transcriptP = LRC.api('/me/transcript').catch(function () { return null; });

		Promise.all([LRC.api('/me/stats'), LRC.api('/courses'), prefsP, transcriptP]).then(function (res) {
			var stats = res[0], courses = res[1].courses || [];
			var prefs = res[2] || {};
			var transcript = res[3];
			hideLoading();
			renderStats(stats, prefs);
			renderObligations(stats);
			renderNextActions(courses, transcript);
			if (courses.length) {
				loadGrowth(courses[0].id);
			} else {
				renderNoCourses();
			}
		}).catch(showError);
	}

	function renderStats(stats, prefs) {
		var grid = document.getElementById('lrc-dashboard-stats');
		grid.textContent = '';
		var vis = visibility(prefs);
		if (vis.xp) {
			grid.appendChild(statNode(stats.xp || 0, t('XP earned')));
		}
		if (vis.streaks) {
			grid.appendChild(statNode(stats.streak || 0, t('Day streak')));
		}
		grid.appendChild(statNode((stats.obligations || []).length, t('Open obligations')));
	}

	function renderObligations(stats) {
		var section = document.querySelector('.lrc-dashboard');
		Array.prototype.forEach.call(section.querySelectorAll('.lrc-oblig'), function (n) { n.remove(); });
		(stats.obligations || []).forEach(function (o) {
			section.insertBefore(el('div', { class: 'lrc-card lrc-oblig lrc-oblig--' + o.status }, [
				el('strong', { text: t('Obligation') + ' #' + o.assignment_id }),
				el('span', { class: 'lrc-badge', text: o.status }),
				el('span', { text: o.window_due ? t('Due') + ': ' + LRC.fmtDate(o.window_due) : '' })
			]), document.getElementById('lrc-dashboard-next'));
		});
	}

	/**
	 * Resume/next actions: the first in-progress module wins (true resume),
	 * otherwise the first open module of the first course (next step),
	 * otherwise a library link so the page never dead-ends.
	 */
	function renderNextActions(courses, transcript) {
		var host = document.getElementById('lrc-dashboard-next');
		host.textContent = '';

		var resume = null, next = null;
		if (transcript && transcript.modules) {
			transcript.modules.forEach(function (m) {
				if (!resume && m.status === 'in_progress') resume = m;
				if (!next && m.status === 'open') next = m;
			});
		}
		var pick = resume || next;

		var card = el('div', { class: 'lrc-card' }, [
			el('h2', { class: 'lrc-section-title', text: pick ? t('Your next step') : t('Continue learning') })
		]);
		if (pick) {
			card.appendChild(el('p', { class: 'lrc-big-line', text: pick.module_title || '' }));
			card.appendChild(el('p', { class: 'lrc-muted', text: (pick.course_title || '') + ' · ' + (resume ? t('In progress') : t('Not started yet')) }));
			card.appendChild(el('p', { class: 'lrc-btn-row' }, [
				el('a', {
					class: 'lrc-btn lrc-btn--primary',
					href: LRC.appBase() + '/learn/' + pick.course_id
				}, [resume ? t('Resume') : t('Start now')])
			]));
		} else if (courses.length) {
			courses.slice(0, 4).forEach(function (c) {
				card.appendChild(el('a', { class: 'lrc-course-link', href: LRC.appBase() + '/course/' + c.id }, [c.title]));
			});
		} else {
			card.appendChild(el('p', { class: 'lrc-muted', text: t('You are not enrolled in any course yet.') }));
		}
		host.appendChild(card);
	}

	function renderNoCourses() {
		var focus = document.getElementById('lrc-dashboard-focus');
		focus.textContent = '';
		focus.appendChild(el('div', { class: 'lrc-empty-state', role: 'status' }, [
			el('p', { class: 'lrc-empty-state__title', text: t('No courses yet') }),
			el('p', { class: 'lrc-empty-state__text', text: t('Once a course is shared with you, your study plan and progress will appear here.') })
		]));
	}

	function loadGrowth(courseId) {
		var focus = document.getElementById('lrc-dashboard-focus');
		LRC.api('/courses/' + courseId + '/learning/summary').then(function (r) {
			focus.textContent = '';
			if (r.study_plan) {
				focus.appendChild(el('div', { class: 'lrc-card lrc-focus-card' }, [
					el('h2', { class: 'lrc-section-title', text: t('Study plan') }),
					el('p', { class: 'lrc-big-line', text: r.study_plan.daily_target + ' ' + t('cards today') }),
					el('p', { class: 'lrc-muted', text: t('Target') + ': ' + LRC.fmtDate(r.study_plan.target_date) + ' · ' + r.study_plan.days_left + ' ' + t('days left') })
				]));
			}
			if ((r.weak_spots || []).length) {
				var weak = el('div', { class: 'lrc-card lrc-focus-card' }, [el('h2', { class: 'lrc-section-title', text: t('Weak spots') })]);
				r.weak_spots.slice(0, 3).forEach(function (w) {
					weak.appendChild(el('p', { class: 'lrc-weak-line', text: w.stem + ' — ' + Math.round((w.accuracy || 0) * 100) + '%' }));
				});
				focus.appendChild(weak);
			}
			var cal = (r.calibration && r.calibration.buckets) || [];
			var high = cal.filter(function (b) { return b.confidence === 2 && b.answers > 0; })[0];
			if (high) {
				focus.appendChild(el('div', { class: 'lrc-card lrc-focus-card' }, [
					el('h2', { class: 'lrc-section-title', text: t('Confidence check') }),
					el('p', { text: t('When confident, you are correct') + ' ' + Math.round((high.accuracy || 0) * 100) + '% ' + t('of the time') })
				]));
			}
		}).catch(function () {});
		LRC.api('/courses/' + courseId + '/daily-challenge').then(function (r) {
			renderDaily(document.getElementById('lrc-daily-challenge'), r.daily_challenge, courseId);
		}).catch(function () {});
	}

	function renderDaily(host, challenge, courseId) {
		if (!challenge || !challenge.questions || !challenge.questions.length) return;
		host.hidden = false;
		host.textContent = '';
		host.appendChild(el('h2', { class: 'lrc-section-title', text: t('Daily challenge') }));
		if (challenge.completed) {
			host.appendChild(el('p', { text: t('Done for today — come back tomorrow.') }));
			return;
		}
		var form = el('form', { class: 'lrc-daily-form' });
		challenge.questions.forEach(function (q, idx) {
			var box = el('fieldset', { class: 'lrc-daily-question', 'data-qid': q.question_id, 'data-type': q.type });
			box.appendChild(el('legend', { text: (idx + 1) + '. ' + q.stem }));
			if (q.type === 'single' || q.type === 'multi' || q.type === 'truefalse') {
				var opts = q.type === 'truefalse' ? [{ id: 'true', text: t('True') }, { id: 'false', text: t('False') }] : (q.payload.options || []);
				opts.forEach(function (o) {
					var input = el('input', { type: q.type === 'multi' ? 'checkbox' : 'radio', name: 'dc-' + q.question_id, value: o.id });
					box.appendChild(el('label', { class: 'lrc-option' }, [input, el('span', { text: o.text })]));
				});
			} else if (q.type === 'numeric' || q.type === 'freetext') {
				box.appendChild(el('input', { class: 'lrc-input', type: 'text', name: 'dc-text-' + q.question_id, 'aria-label': t('Your answer') }));
			} else if (q.type === 'ordering') {
				var ol = el('ol', { class: 'lrc-ordering' });
				(q.payload.items || []).forEach(function (item) {
					var li = el('li', { class: 'lrc-ordering__item', 'data-item': item }, [el('span', { text: item })]);
					var up = el('button', { type: 'button', class: 'lrc-btn lrc-btn--small', text: t('Move up') });
					up.addEventListener('click', function () {
						var prev = li.previousElementSibling;
						if (prev) ol.insertBefore(li, prev);
					});
					li.appendChild(up);
					ol.appendChild(li);
				});
				box.appendChild(ol);
			}
			form.appendChild(box);
		});
		var submit = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'submit', text: t('Submit daily challenge') });
		form.appendChild(submit);
		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			submit.disabled = true;
			var answers = {};
			Array.prototype.forEach.call(form.querySelectorAll('.lrc-daily-question'), function (box) {
				var qid = box.dataset.qid, type = box.dataset.type;
				if (type === 'single') {
					var c = box.querySelector('input:checked');
					answers[qid] = { option_id: c ? c.value : '' };
				} else if (type === 'multi') {
					answers[qid] = Array.prototype.map.call(box.querySelectorAll('input:checked'), function (i) { return i.value; });
				} else if (type === 'truefalse') {
					var tf = box.querySelector('input:checked');
					answers[qid] = { value: tf ? tf.value === 'true' : null };
				} else if (type === 'ordering') {
					answers[qid] = Array.prototype.map.call(box.querySelectorAll('.lrc-ordering__item'), function (li) { return li.dataset.item; });
				} else {
					answers[qid] = { text: box.querySelector('input[type="text"]').value };
				}
			});
			LRC.api('/courses/' + courseId + '/daily-challenge/submit', { method: 'POST', json: { answers: answers } })
				.then(function (r) {
					host.textContent = '';
					host.appendChild(el('h2', { class: 'lrc-section-title', text: t('Daily challenge complete') }));
					host.appendChild(el('p', { class: 'lrc-big-line', text: (r.daily_challenge.correct || 0) + ' / ' + (r.daily_challenge.total || 0) + ' ' + t('correct') }));
				}).catch(function (e) { submit.disabled = false; LRC.handleError(e); });
		});
		host.appendChild(form);
	}

	load();
})();
