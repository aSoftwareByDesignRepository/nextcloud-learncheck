(function () {
	'use strict';
	if (!window.LRC) return;
	var t = LRC.t, el = LRC.el;
	var heroZone = document.getElementById('lrc-dashboard-hero');
	var statsHost = document.getElementById('lrc-dashboard-stats');
	var dueHost = document.getElementById('lrc-dashboard-due');
	var coursesHost = document.getElementById('lrc-dashboard-courses');
	var dailyHost = document.getElementById('lrc-daily-challenge');
	var dailyBody = document.getElementById('lrc-daily-challenge-body');
	if (!heroZone || !statsHost || !dueHost || !coursesHost || !dailyHost || !dailyBody) return;

	/**
	 * Gamification visibility contract: instance/course toggles win when boot
	 * exposes them; the learner's own privacy opt-outs always win. Unknown means
	 * do not hide — the server never awards disabled points anyway.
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
		return null;
	}

	function visibility(prefs) {
		var gamOff = bootToggle('gamification_enabled') === false || prefs.gamification_off === '1' || prefs.low_load === '1';
		return {
			xp: !gamOff && bootToggle('xp_badges_enabled') !== false && prefs.xp_opt_out !== '1',
			streaks: !gamOff && bootToggle('streaks_enabled') !== false && prefs.streaks_opt_out !== '1'
		};
	}

	function statusCard() {
		return document.getElementById('lrc-dashboard-status-card');
	}

	function hideStatus() {
		var card = statusCard();
		if (card) card.hidden = true;
	}

	function showError(e) {
		var card = statusCard();
		if (!card) { LRC.handleError(e); return; }
		card.hidden = false;
		card.textContent = '';
		var box = el('div', { class: 'lrc-empty-state lrc-empty-state--error', role: 'alert' }, [
			el('p', { class: 'lrc-empty-state__title', text: t('Your dashboard could not be loaded') }),
			el('p', { class: 'lrc-empty-state__text', text: (e && e.message) || t('Unexpected error') })
		]);
		var retry = el('button', { type: 'button', class: 'lrc-btn lrc-btn--primary', text: t('Try again') });
		retry.addEventListener('click', load);
		box.appendChild(retry);
		card.appendChild(box);
	}

	function progressBar(pct, label) {
		var value = Math.max(0, Math.min(100, Math.round(pct || 0)));
		return el('div', {
			class: 'lrc-progress-bar',
			role: 'progressbar',
			'aria-label': label,
			'aria-valuemin': '0',
			'aria-valuemax': '100',
			'aria-valuenow': String(value),
			'aria-valuetext': value + '%'
		}, [el('span', { class: 'lrc-progress-bar__fill', style: 'width: ' + value + '%' })]);
	}

	function shieldIcon() {
		var template = document.getElementById('lrc-shield-icon-template');
		if (!template || !template.content || !template.content.firstElementChild) return null;
		return template.content.firstElementChild.cloneNode(true);
	}

	function statItem(value, label, icon, statName) {
		var children = [];
		if (icon) {
			children.push(el('span', { class: 'lrc-progress-strip__icon', 'aria-hidden': 'true' }, [icon]));
		}
		children.push(el('span', { class: 'lrc-progress-strip__value', text: String(value) }));
		children.push(el('span', { class: 'lrc-progress-strip__label', text: label }));
		var attrs = { class: 'lrc-progress-strip__item' };
		if (statName) attrs['data-stat'] = statName;
		return el('li', attrs, children);
	}

	function renderStats(stats, prefs) {
		var vis = visibility(prefs || {});
		var items = [];
		// FM-05/AC-5.2: bare zero counters ("0 XP · 0 day streak") on a
		// brand-new account read as malfunction — gamification counters
		// appear only after first activity. "Tasks due" stays always.
		if (vis.xp && (stats.xp || 0) > 0) items.push(statItem(stats.xp || 0, t('XP earned'), null, 'xp'));
		if (vis.streaks) {
			if ((stats.streak || 0) > 0) items.push(statItem(stats.streak || 0, t('day streak'), null, 'streak'));
			var freezes = stats.freezes || {};
			if ((freezes.earned || 0) > 0 || (freezes.used || 0) > 0) {
				var available = freezes.available || 0;
				items.push(statItem(available, available === 1 ? t('streak shield') : t('streak shields'), shieldIcon(), 'streak-freezes'));
			}
		}
		items.push(statItem((stats.obligations || []).length, t('tasks due'), null, 'tasks-due'));
		statsHost.textContent = '';
		items.forEach(function (item) { statsHost.appendChild(item); });
		statsHost.hidden = items.length === 0;
	}

	function statusMeta(status) {
		if (status === 'overdue' || status === 'expired_renewal') return [t('Overdue'), 'danger'];
		if (status === 'in_progress') return [t('Started'), 'info'];
		return [t('Due'), 'warn'];
	}

	function renderDue(obligations) {
		dueHost.textContent = '';
		dueHost.appendChild(el('div', { class: 'lrc-home-card__head' }, [
			el('h2', { class: 'lrc-home-card__title', text: t('Due work') })
		]));
		if (!obligations.length) {
			dueHost.appendChild(el('div', { class: 'lrc-home-positive' }, [
				LRC.badge('success', t('Caught up')),
				el('p', { class: 'lrc-home-positive__text', text: t('Nothing is due right now.') })
			]));
			return;
		}
		var list = el('ul', { class: 'lrc-due-list' });
		obligations.forEach(function (o) {
			var meta = statusMeta(o.status);
			var title = o.assignment_title || o.course_title || t('Required training');
			var rowAttrs = { class: 'lrc-due-row' };
			if (o.course_id) {
				rowAttrs.href = LRC.appBase() + '/course/' + o.course_id;
			}
			var row = el(o.course_id ? 'a' : 'div', rowAttrs, [
				el('span', { class: 'lrc-due-row__main' }, [
					el('strong', { class: 'lrc-due-row__title', text: title }),
					o.course_title && o.course_title !== title
						? el('span', { class: 'lrc-due-row__course', text: o.course_title })
						: null,
					el('span', { class: 'lrc-due-row__date', text: o.window_due ? t('Due') + ' ' + LRC.fmtDate(o.window_due) : t('No due date') })
				]),
				el('span', { class: 'lrc-due-row__side' }, [
					LRC.badge(meta[1], meta[0]),
					o.course_id ? el('span', { class: 'lrc-due-row__chevron', 'aria-hidden': 'true', text: '›' }) : null
				])
			]);
			list.appendChild(el('li', {}, [row]));
		});
		dueHost.appendChild(list);
	}

	function transcriptCourseMap(transcript) {
		var map = {};
		((transcript && transcript.courses) || []).forEach(function (row) {
			map[String(row.course_id)] = row;
		});
		return map;
	}

	function courseProgress(row) {
		if (!row) return { pct: 0, text: t('Not started yet') };
		var pct = Number(row.progress_pct || 0);
		var total = Number(row.modules_total || 0);
		var done = Number(row.modules_done || 0);
		return {
			pct: pct,
			text: total > 0 ? t('%s of %s steps done', [String(done), String(total)]) : t('Not started yet')
		};
	}

	function renderCourses(courses, transcript) {
		coursesHost.textContent = '';
		var map = transcriptCourseMap(transcript);
		coursesHost.appendChild(el('div', { class: 'lrc-home-card__head' }, [
			el('h2', { class: 'lrc-home-card__title', text: t('Your courses') }),
			courses.length > 3 ? el('a', { class: 'lrc-link', href: LRC.appBase() + '/library', text: t('View all') }) : null
		]));
		if (!courses.length) {
			coursesHost.appendChild(el('p', { class: 'lrc-muted', text: t('No courses have been shared with you yet.') }));
			return;
		}
		var list = el('ul', { class: 'lrc-home-course-list' });
		courses.slice(0, 3).forEach(function (course) {
			var progress = courseProgress(map[String(course.id)]);
			var pct = Math.round(progress.pct);
			var link = el('a', {
				class: 'lrc-home-course-row',
				href: LRC.appBase() + '/course/' + course.id,
				}, [
				el('span', { class: 'lrc-home-course-row__main' }, [
					el('strong', { class: 'lrc-home-course-row__title', text: course.title }),
					el('span', { class: 'lrc-home-course-row__meta', text: progress.text })
				]),
				el('span', { class: 'lrc-home-course-row__progress' }, [
					el('span', { class: 'lrc-home-course-row__pct', text: pct + '%' }),
					progressBar(pct, t('Progress for %s', [course.title]))
				]),
				el('span', { class: 'lrc-home-course-row__chevron', 'aria-hidden': 'true', text: '›' })
			]);
			var enroll = enrollToggle(course);
			list.appendChild(el('li', {}, [
				enroll ? el('div', { class: 'lrc-home-course-row-wrap' }, [link, enroll]) : link
			]));
		});
		coursesHost.appendChild(list);
	}

	// FM-07: compact un-enroll on dashboard rows; obligated courses get a
	// disabled toggle with the reason (server drops obligated ids anyway).
	function enrollToggle(course) {
		if (course.obligated === true) {
			// FM-07 AC3: the reason must be perceivable, not a hover title on
			// a disabled button.
			var reasonId = 'lrc-dash-enroll-reason-' + course.id;
			return el('div', { class: 'lrc-course-card__enroll-col' }, [
				el('button', {
					type: 'button',
					class: 'lrc-btn lrc-btn--ghost lrc-course-card__enroll',
					text: t('Unenroll'),
					disabled: 'disabled',
					'aria-describedby': reasonId,
					'aria-label': t('Unenroll') + ': ' + course.title
				}),
				el('p', {
					class: 'lrc-hint lrc-course-card__enroll-reason', id: reasonId,
					text: t('This course is assigned to you — it cannot be hidden.')
				})
			]);
		}
		var btn = el('button', {
			type: 'button',
			class: 'lrc-btn lrc-btn--ghost lrc-course-card__enroll',
			text: t('Unenroll'),
			'aria-label': t('Unenroll') + ': ' + course.title
		});
		btn.addEventListener('click', function () {
			btn.disabled = true;
			// Full-set write: merge with the stored ids, never overwrite them.
			LRC.api('/me/preferences').then(function (r) {
				var stored = String(((r || {}).preferences || {}).hidden_course_ids || '')
					.split(',').filter(function (s) { return s !== ''; });
				if (stored.indexOf(String(course.id)) === -1) stored.push(String(course.id));
				return LRC.api('/me/preferences', {
					method: 'PUT',
					json: { preferences: { hidden_course_ids: stored.join(',') } }
				});
			}).then(function () {
				LRC.toast(t('Course hidden. Find it again in the library under Hidden.'), 'success');
				load();
			}).catch(function (e) {
				btn.disabled = false;
				LRC.handleError(e);
			});
		});
		return btn;
	}

	function chooseCourse(courses, transcript) {
		if (!courses.length) return null;
		var byId = {};
		courses.forEach(function (course) { byId[String(course.id)] = course; });
		var modules = (transcript && transcript.modules) || [];
		for (var i = 0; i < modules.length; i++) {
			if (modules[i].status === 'in_progress' && byId[String(modules[i].course_id)]) {
				return byId[String(modules[i].course_id)];
			}
		}
		var transcriptCourses = ((transcript && transcript.courses) || []).slice().sort(function (a, b) {
			return String(b.last_module_completion || '').localeCompare(String(a.last_module_completion || ''));
		});
		for (var j = 0; j < transcriptCourses.length; j++) {
			var row = transcriptCourses[j];
			if (byId[String(row.course_id)] && Number(row.progress_pct || 0) < 100) {
				return byId[String(row.course_id)];
			}
		}
		return courses[0];
	}

	function sortedModules(modules) {
		return (modules || []).slice().sort(function (a, b) {
			return Number(a.position || 0) - Number(b.position || 0);
		});
	}

	function pickNextModule(modules) {
		var rows = sortedModules(modules);
		var inProgress = rows.filter(function (m) {
			return m.unlocked && m.progress && m.progress.status === 'in_progress';
		})[0];
		if (inProgress) return inProgress;
		return rows.filter(function (m) {
			return m.unlocked && (!m.progress || m.progress.status !== 'done');
		})[0] || null;
	}

	function activeAttemptFor(module, transcript) {
		if (!module) return null;
		var attempts = ((transcript && transcript.attempts) || []).slice().reverse();
		for (var i = 0; i < attempts.length; i++) {
			if (Number(attempts[i].module_id) === Number(module.id) && attempts[i].state === 'in_progress') {
				return attempts[i];
			}
		}
		return null;
	}

	function kindLabel(kind) {
		if (kind === 'lesson') return t('Lesson');
		if (kind === 'quiz') return t('Practice');
		if (kind === 'exam') return t('Exam');
		if (kind === 'acknowledgement') return t('Acknowledgement');
		return t('Step');
	}

	function moduleHelp(module) {
		if (!module) return '';
		if (module.kind === 'lesson') return t('Read one short lesson, then confirm it when you are done.');
		if (module.kind === 'quiz') return t('Answer a short practice set. You can pause and continue later.');
		if (module.kind === 'exam') return t('Open the course path to review the exam before starting it.');
		if (module.kind === 'acknowledgement') return t('Read the acknowledgement and confirm it in the course path.');
		return t('Take the next step in your course.');
	}

	function moduleAction(course, module, transcript) {
		var attempt = activeAttemptFor(module, transcript);
		if (attempt) {
			return {
				type: 'link',
				href: LRC.appBase() + '/session/' + attempt.id,
				label: t('Resume now')
			};
		}
		var started = module.progress && module.progress.status === 'in_progress';
		if (module.kind === 'quiz') {
			return { type: 'start', label: started ? t('Continue practice') : t('Start practice') };
		}
		var labels = {
			lesson: started ? t('Continue lesson') : t('Start lesson'),
			exam: t('Open exam'),
			acknowledgement: t('Review acknowledgement')
		};
		return {
			type: 'link',
			href: LRC.appBase() + '/course/' + course.id + '?module=' + module.id,
			label: labels[module.kind] || t('Continue course')
		};
	}

	function heroShell() {
		var hero = el('div', { class: 'lrc-hero lrc-home-hero' });
		heroZone.textContent = '';
		heroZone.appendChild(hero);
		return hero;
	}

	function renderHeroEmpty(hasAuthoring) {
		var hero = heroShell();
		hero.appendChild(el('div', { class: 'lrc-hero__main lrc-home-hero__main' }, [
			el('p', { class: 'lrc-home-hero__eyebrow', text: t('Welcome to LearnCheck') }),
			el('h2', { class: 'lrc-home-hero__title', text: t('Start with your first course') }),
			el('p', { class: 'lrc-home-hero__meta', text: t('When a course is shared with you, your next step will appear here automatically.') }),
			el('div', { class: 'lrc-btn-row lrc-home-hero__actions' }, [
				el('a', {
					class: 'lrc-btn lrc-btn--primary',
					href: LRC.appBase() + (hasAuthoring ? '/author' : '/library')
				}, [hasAuthoring ? t('Create a course') : t('Browse courses')])
			])
		]));
	}

	function renderHeroFallback(course, e) {
		var hero = heroShell();
		hero.appendChild(el('div', { class: 'lrc-hero__main lrc-home-hero__main' }, [
			el('p', { class: 'lrc-home-hero__eyebrow', text: t('Your next step') }),
			el('h2', { class: 'lrc-home-hero__title', text: course.title }),
			el('p', { class: 'lrc-home-hero__meta', text: t('The detailed course plan could not be loaded, but the course is still available.') }),
			el('p', { class: 'lrc-form-help', text: (e && e.message) || t('Unexpected error') }),
			el('div', { class: 'lrc-btn-row lrc-home-hero__actions' }, [
				el('a', { class: 'lrc-btn lrc-btn--primary', href: LRC.appBase() + '/course/' + course.id }, [t('Open course')]),
				el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: t('Try again'), onclick: load })
			])
		]));
	}

	function renderHero(course, modules, transcript, summary, options) {
		var opts = options || {};
		var rows = sortedModules(modules);
		var next = pickNextModule(rows);
		var done = rows.filter(function (m) { return m.progress && m.progress.status === 'done'; }).length;
		var total = rows.length;
		var pct = total > 0 ? Math.round(done * 100 / total) : 0;
		var hero = heroShell();
		hero.setAttribute('data-course-id', String(course.id));

		if (!total) {
			hero.appendChild(el('div', { class: 'lrc-hero__main lrc-home-hero__main' }, [
				el('p', { class: 'lrc-home-hero__eyebrow', text: t('Your course') }),
				el('h2', { class: 'lrc-home-hero__title', text: course.title }),
				el('p', { class: 'lrc-home-hero__meta', text: t('This course is being prepared. Please check again soon.') }),
				el('div', { class: 'lrc-btn-row lrc-home-hero__actions' }, [
					el('a', { class: 'lrc-btn lrc-btn--secondary', href: LRC.appBase() + '/library' }, [t('Browse courses')])
				])
			]));
			return;
		}

		var main = el('div', { class: 'lrc-hero__main lrc-home-hero__main' });
		var actions = el('div', { class: 'lrc-btn-row lrc-home-hero__actions' });
		if (!next) {
			main.appendChild(el('p', { class: 'lrc-home-hero__eyebrow', text: t('Well done') }));
			main.appendChild(el('h2', { class: 'lrc-home-hero__title', text: t('Course complete') }));
			main.appendChild(el('p', { class: 'lrc-home-hero__meta', text: course.title }));
			main.appendChild(el('p', { class: 'lrc-home-hero__help', text: t('You finished every step in this course. You can review it whenever you need a refresher.') }));
			actions.appendChild(el('a', { class: 'lrc-btn lrc-btn--primary', href: LRC.appBase() + '/course/' + course.id }, [t('Review course')]));
		} else {
			var action = moduleAction(course, next, transcript);
			var actionLabel = opts.demoIntro ? t('Try the demo') : action.label;
			if (opts.demoIntro) {
				main.appendChild(el('p', { class: 'lrc-home-hero__eyebrow', text: t('Welcome to LearnCheck') }));
				main.appendChild(el('h2', { class: 'lrc-home-hero__title', text: course.title }));
				main.appendChild(el('p', { class: 'lrc-home-hero__meta', text: t('A guided tour: lesson, all six question types, practice, and a timed exam ending in a real certificate.') }));
				main.appendChild(el('p', { class: 'lrc-home-hero__help', text: moduleHelp(next) }));
			} else {
				main.appendChild(el('p', { class: 'lrc-home-hero__eyebrow', text: t('Your next step') }));
				main.appendChild(el('h2', { class: 'lrc-home-hero__title', text: next.title }));
				main.appendChild(el('p', { class: 'lrc-home-hero__meta', text: course.title + ' · ' + kindLabel(next.kind) }));
				main.appendChild(el('p', { class: 'lrc-home-hero__help', text: moduleHelp(next) }));
			}
			if (action.type === 'start') {
				var start = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: actionLabel, 'data-demo-cta': opts.demoIntro ? 'true' : null });
				start.addEventListener('click', function () {
					start.disabled = true;
					start.textContent = t('Starting…');
					LRC.api('/modules/' + next.id + '/attempts', {
						method: 'POST',
						json: { request_id: 'web-dashboard-' + Date.now() + '-' + next.id }
					}).then(function (r) {
						location.href = LRC.appBase() + '/session/' + r.attempt.id;
					}).catch(function (e) {
						start.disabled = false;
						start.textContent = actionLabel;
						LRC.handleError(e);
					});
				});
				actions.appendChild(start);
			} else {
				actions.appendChild(el('a', { class: 'lrc-btn lrc-btn--primary', href: action.href, 'data-demo-cta': opts.demoIntro ? 'true' : null }, [actionLabel]));
			}
		}
		actions.appendChild(el('a', { class: 'lrc-btn lrc-btn--secondary', href: LRC.appBase() + '/library' }, [t('All courses')]));
		main.appendChild(actions);
		hero.appendChild(main);

		var planText = t('%s of %s steps done', [String(done), String(total)]);
		var planNoteAttrs = { class: 'lrc-home-hero__progress-note', text: planText };
		if (summary && summary.study_plan) {
			var sp = summary.study_plan;
			var band = sp.band === 'ready' ? t('Ready')
				: sp.band === 'at_risk' ? t('At risk')
				: sp.band === 'behind' ? t('Behind')
				: t('On track');
			planText = t('Today\'s plan: %s cards', [String(sp.daily_target)]) + ' · ' + band;
			if (typeof sp.unmastered_questions === 'number' && typeof sp.total_questions === 'number') {
				planText += ' · ' + t('%s of %s questions still unmastered', [String(sp.unmastered_questions), String(sp.total_questions)]);
			}
			if (sp.readiness && typeof sp.readiness.score === 'number') {
				planText += ' · ' + t('Readiness %s%', [String(Math.round(sp.readiness.score))]);
			}
			planNoteAttrs.text = planText;
			planNoteAttrs['data-plan-band'] = sp.band || '';
			planNoteAttrs['data-daily-target'] = String(sp.daily_target);
		}
		hero.appendChild(el('div', { class: 'lrc-home-hero__progress' }, [
			el('span', { class: 'lrc-home-hero__progress-value', text: pct + '%' }),
			el('span', { class: 'lrc-home-hero__progress-label', text: t('course complete') }),
			progressBar(pct, t('Progress for %s', [course.title])),
			el('span', planNoteAttrs)
		]));
	}

	// FM-04: render a daily-challenge correct_answer (server shape mirrors
	// the session review projection) to learner-readable text.
	function dailyCorrectText(q, correct) {
		function s(v) { return (v === null || v === undefined) ? '' : String(v); }
		if (correct === null || correct === undefined) return '';
		if (q && q.type === 'truefalse') { var tf = LRC.tfLabels(q); return correct === true || String(correct) === 'true' ? tf['true'] : tf['false']; }
		var opts = (q && q.payload && q.payload.options) || [];
		function label(id) {
			for (var i = 0; i < opts.length; i++) {
				if (String(opts[i].id) === String(id)) return s(opts[i].text || opts[i].id);
			}
			return s(id);
		}
		if (Array.isArray(correct)) return correct.map(label).join(', ');
		if (correct && typeof correct === 'object') return s(correct.value !== undefined ? correct.value : '');
		return label(correct);
	}

	function renderDaily(challenge, course) {
		// FM-04/AC-4.1: the daily header names its course. Callers pass the
		// course object; a bare id is still accepted for older call sites.
		var courseId = (course && typeof course === 'object') ? course.id : course;
		var courseTitle = (course && typeof course === 'object') ? course.title : null;
		var summaryText = dailyHost.querySelector('.lrc-daily-details__summary-text');
		var summaryHint = dailyHost.querySelector('.lrc-daily-details__summary-hint');
		if (!challenge || !challenge.questions || !challenge.questions.length) {
			dailyHost.hidden = true;
			return;
		}
		dailyHost.hidden = false;
		dailyBody.textContent = '';
		if (challenge.completed) {
			summaryText.textContent = t('Daily challenge complete');
			summaryHint.textContent = t('Done for today');
			dailyHost.open = false;
			dailyBody.appendChild(el('div', { class: 'lrc-home-positive' }, [
				LRC.badge('success', t('Done')),
				el('p', { class: 'lrc-home-positive__text', text: t('Nice work — come back tomorrow for the next challenge.') })
			]));
			return;
		}
		summaryText.textContent = courseTitle ? t('Daily challenge') + ' — ' + courseTitle : t('Daily challenge');
		summaryHint.textContent = t('Optional quick practice');

		var form = el('form', { class: 'lrc-daily-form' });
		challenge.questions.forEach(function (q, idx) {
			var box = el('fieldset', { class: 'lrc-daily-question', 'data-qid': q.question_id, 'data-type': q.type });
			box.appendChild(el('legend', { text: (idx + 1) + '. ' + q.stem }));
			if (q.type === 'single' || q.type === 'multi' || q.type === 'truefalse') {
				var dtf = LRC.tfLabels(q);
				var opts = q.type === 'truefalse' ? [{ id: 'true', text: dtf['true'] }, { id: 'false', text: dtf['false'] }] : (q.payload.options || []);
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
		form.appendChild(el('div', { class: 'lrc-btn-row' }, [submit]));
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
					dailyBody.textContent = '';
					dailyBody.appendChild(el('div', { class: 'lrc-home-positive' }, [
						LRC.badge('success', t('Complete')),
						el('p', { class: 'lrc-home-positive__text', text: (r.daily_challenge.correct || 0) + ' / ' + (r.daily_challenge.total || 0) + ' ' + t('correct') })
					]));
					// FM-04/AC-4.2: per-question verdicts (server results[]),
					// not only the daily count — the tester asked for
					// right/wrong feedback on all five questions.
					var dailyResults = (r.daily_challenge && r.daily_challenge.results) || [];
					dailyResults.forEach(function (res) {
						var dq = null;
						(challenge.questions || []).forEach(function (cand) {
							if (String(cand.question_id) === String(res.question_id)) dq = cand;
						});
						if (!dq) return;
						var badgeKind = 'warning';
						var badgeLabel = t('Incorrect');
						if (res.correct === true) { badgeKind = 'success'; badgeLabel = t('Correct'); }
						else if (res.partial === true) { badgeLabel = t('Not quite'); }
						var correctText = dailyCorrectText(dq, res.correct_answer);
						var line = dq.stem + (correctText !== '' ? ' — ' + t('Correct answer') + ': ' + correctText : '');
						dailyBody.appendChild(el('div', { class: 'lrc-home-positive' }, [
							LRC.badge(badgeKind, badgeLabel),
							el('p', { class: 'lrc-home-positive__text', text: line })
						]));
					});
					summaryText.textContent = t('Daily challenge complete');
					summaryHint.textContent = t('Done for today');
					// The completion is a streak-qualifying day server-side: refresh
					// the progress strip so streak/XP/shield counts never lag the
					// ledger until the next full page load.
					Promise.all([
						LRC.api('/me/stats'),
						LRC.api('/me/preferences').then(function (pr) { return pr.preferences || {}; }).catch(function () { return null; })
					]).then(function (fresh) {
						renderStats(fresh[0], fresh[1] || {});
					}).catch(function () { /* strip refresh is best-effort; the result card already confirms completion */ });
				}).catch(function (e) { submit.disabled = false; LRC.handleError(e); });
		});
		dailyBody.appendChild(form);
	}

	function demoOnlyUnstarted(courses, transcript, course) {
		if (!course || course.is_demo !== true) return false;
		if (courses.some(function (row) { return row.is_demo !== true; })) return false;
		var transcriptCourses = (transcript && transcript.courses) || [];
		return !transcriptCourses.some(function (row) {
			return Number(row.course_id) === Number(course.id);
		});
	}

	function loadHomeCourse(courses, transcript) {
		var course = chooseCourse(courses, transcript);
		if (!course) {
			renderHeroEmpty(LRC.role !== 'learner');
			dailyHost.hidden = true;
			return;
		}
		Promise.all([
			LRC.api('/courses/' + course.id + '/modules'),
			LRC.api('/courses/' + course.id + '/learning/summary').catch(function () { return null; })
		]).then(function (pre) {
			var summary = pre[1];
			if (!summary || summary.daily_challenge_available !== true) {
				return [pre[0], summary, null];
			}
			return LRC.api('/courses/' + course.id + '/daily-challenge')
				.catch(function () { return null; })
				.then(function (daily) { return [pre[0], summary, daily]; });
		}).then(function (res) {
			renderHero(course, res[0].modules || [], transcript, res[1], { demoIntro: demoOnlyUnstarted(courses, transcript, course) });
			renderDaily(res[2] && res[2].daily_challenge, course);
		}).catch(function (e) {
			renderHeroFallback(course, e);
			dailyHost.hidden = true;
		});
	}

	function load() {
		hideStatus();
		var prefsP = LRC.api('/me/preferences')
			.then(function (r) { return r.preferences || {}; })
			.catch(function () { return null; });
		var transcriptP = LRC.api('/me/transcript').catch(function () { return null; });
		Promise.all([LRC.api('/me/stats'), LRC.api('/courses'), prefsP, transcriptP]).then(function (res) {
			var stats = res[0], allCourses = res[1].courses || [];
			// FM-07: hidden courses leave the dashboard surfaces (list, hero
			// pick, daily-challenge source); the library filter can still
			// reach them.
			var courses = visibleCourses(allCourses);
			var prefs = res[2] || {};
			var transcript = res[3];
			renderStats(stats, prefs);
			renderDue(stats.obligations || []);
			renderCourses(courses, transcript);
			loadHomeCourse(courses, transcript);
		}).catch(showError);
	}

	// FM-07: dashboard surfaces (including the daily-challenge source) only
	// see courses the learner has not hidden. Exported for behavioural tests.
	function visibleCourses(all) {
		return (all || []).filter(function (c) { return c.hidden !== true; });
	}
	window.LRCDashboardVisibleCourses = visibleCourses;

	load();
})();
