(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var root = document.querySelector('.lrc-course');
	if (!root) return;
	var courseId = root.dataset.courseId;

	function n(singular, plural, count) {
		var c = Number.isFinite(Number(count)) ? Number(count) : 0;
		if (typeof window.n === 'function') return window.n('learncheck', singular, plural, c);
		return String(c === 1 ? singular : plural).replace('%n', String(c));
	}


	function progressBar(pct, label) {
		var value = Math.max(0, Math.min(100, Math.round(Number(pct) || 0)));
		return el('span', {
			class: 'lrc-progress-bar',
			role: 'progressbar',
			'aria-valuemin': '0',
			'aria-valuemax': '100',
			'aria-valuenow': String(value),
			'aria-label': label
		}, [el('span', { class: 'lrc-progress-bar__fill', style: 'width: ' + value + '%' })]);
	}

	function renderStudyTeam(team, configured) {
		var host = document.getElementById('lrc-study-team');
		if (!host) return;
		host.hidden = true;
		host.textContent = '';
		if (!configured && (!team || team.state === 'unconfigured')) return;
		host.hidden = false;
		var body = el('div', { class: 'lrc-card__body', 'data-testid': 'study-team-card' });
		body.appendChild(el('h2', { class: 'lrc-card__title', text: t('Study team') }));
		if (!team) {
			body.appendChild(el('p', { class: 'lrc-field-error', text: t('The study team could not be loaded. Your own course progress is unaffected.') }));
		} else if (team.state === 'active') {
			var memberCount = Number(team.member_count || 0);
			var circleName = team.circle && team.circle.name ? team.circle.name : t('Circle');
			body.appendChild(el('p', { class: 'lrc-muted', text: circleName + ' · ' + n('1 member', '%n members', memberCount) }));
			if (team.progress && team.progress.percent !== null && team.progress.percent !== undefined) {
				body.appendChild(el('div', { class: 'lrc-actions' }, [
					progressBar(team.progress.percent, t('Study team aggregate completion')),
					el('strong', { text: String(team.progress.percent) + '%' })
				]));
				body.appendChild(el('p', { class: 'lrc-hint', text: t('Shared completion across required modules: %s of %s member-module steps done.', [String(team.progress.completed_required_assignments || 0), String(team.progress.total_required_assignments || 0)]) }));
			} else {
				body.appendChild(el('p', { class: 'lrc-hint', text: t('No required modules yet, so there is no team progress bar.') }));
			}
			var streakDays = Number(team.team_streak && team.team_streak.days ? team.team_streak.days : 0);
			body.appendChild(el('p', { class: 'lrc-hint', text: n('Team streak: 1 day. Every member met their own daily minimum on each counted day.', 'Team streak: %n days. Every member met their own daily minimum on each counted day.', streakDays) }));
			body.appendChild(el('p', { class: 'lrc-field-hint', text: t('Only team totals are shown. Individual member scores stay private.') }));
		} else if (team.state === 'circles_unavailable') {
			body.appendChild(el('p', { class: 'lrc-field-error', text: t('Study teams are temporarily unavailable because the Circles app is not available.') }));
		} else if (team.state === 'not_member') {
			body.appendChild(el('p', { class: 'lrc-muted', text: t('This course has a study team, but you are not a member of its Circle.') }));
		}
		host.appendChild(body);
	}

	// FM-02: badge truth for one module, exported for behavioural tests.
	// An open quiz/exam attempt is "in progress" even though Modprog is only
	// stamped for lessons — the projection's open key is the truth source,
	// not the progress row. A recorded "done" still wins. A locked module
	// gets no badge at all (lock wins; the lock is stated by the CTA/hint).
	function moduleBadgeStatus(m) {
		if (m.progress && m.progress.status === 'done') return 'done';
		if (!m.unlocked) return null;
		if (m.open_attempt_id || (m.progress && m.progress.status === 'in_progress')) return 'in_progress';
		return 'not_started';
	}
	window.LRCModuleBadgeStatus = moduleBadgeStatus;

	function moduleBadge(m) {
		var map = {
			done: ['success', t('Done')],
			in_progress: ['warn', t('In progress')],
			not_started: ['neutral', t('Not started')]
		};
		var status = moduleBadgeStatus(m);
		if (status === null) return null;
		var b = map[status] || map.not_started;
		return el('span', { class: 'lrc-badge lrc-badge--' + b[0] }, [
			el('span', { class: 'lrc-badge__dot', 'aria-hidden': 'true' }),
			document.createTextNode(b[1])
		]);
	}

	function kindLabel(kind) {
		var map = { lesson: t('Lesson'), quiz: t('Quiz'), exam: t('Exam'), ack: t('Acknowledgement') };
		return map[kind] || kind;
	}

	function blockingModule(m, modules, course) {
		if (!course || course.path_mode !== 'sequential') return null;
		var blockers = modules.filter(function (candidate) {
			return candidate.required
				&& !candidate.pretest
				&& Number(candidate.position) < Number(m.position)
				&& (!candidate.progress || candidate.progress.status !== 'done');
		}).sort(function (a, b) { return Number(a.position) - Number(b.position); });
		return blockers.length ? blockers[0] : null;
	}

	function lockExplanation(m, modules, course) {
		var blocker = blockingModule(m, modules, course);
		if (blocker) return t('Locked — finish “%s” first.', [blocker.title]);
		return t('Locked — finish the earlier required modules first.');
	}

	function titleBlock(m) {
		var children = [el('span', { text: m.title })];
		if (m.kind === 'ack' && m.payload && m.payload.statement) {
			children.push(el('p', { class: 'lrc-hint', text: m.payload.statement }));
		}
		return el('div', { class: 'lrc-module__title' }, children);
	}

	function actionFor(m, modules, course) {
		if (!m.unlocked) {
			var reason = lockExplanation(m, modules, course);
			var locked = el('span', { class: 'lrc-badge lrc-badge--neutral', title: reason }, [
				el('span', { class: 'lrc-badge__dot', 'aria-hidden': 'true' }),
				document.createTextNode(t('Locked'))
			]);
			// FM-08: authors/admins get a read-only preview of locked modules.
			if (m.previewable) {
				return el('span', { class: 'lrc-module__action-group' }, [
					locked,
					el('button', {
						class: 'lrc-btn lrc-btn--ghost lrc-module__action', type: 'button', text: t('Preview'),
						'data-preview': m.id, 'data-preview-title': m.title,
						'aria-label': t('Preview') + ': ' + m.title,
						'aria-expanded': 'false'
					})
				]);
			}
			return locked;
		}
		if (m.kind === 'lesson') {
			return el('button', {
				class: 'lrc-btn lrc-btn--secondary lrc-module__action', type: 'button', text: t('Open'),
				'data-open': m.id, 'aria-label': t('Open lesson') + ': ' + m.title,
				'aria-expanded': 'false'
			});
		}
		if (m.kind === 'ack') {
			return el('button', {
				class: 'lrc-btn lrc-btn--primary lrc-module__action', type: 'button', text: t('I acknowledge'),
				'data-ack': m.id, 'data-ack-version': m.ack_text_version || '',
				'aria-label': t('Acknowledge') + ': ' + m.title
			});
		}
		if (m.open_attempt_id) {
			// FM-02: an open attempt exists — the honest CTA is "Continue"
			// into that session, never "Start" (which would only replay the
			// same attempt anyway via findInProgress).
			return el('a', {
				class: 'lrc-btn lrc-btn--primary lrc-module__action',
				href: LRC.appBase() + '/session/' + m.open_attempt_id,
				text: t('Continue'),
				'aria-label': t('Continue') + ': ' + m.title
			});
		}
		return el('button', {
			class: 'lrc-btn lrc-btn--primary lrc-module__action', type: 'button',
			text: m.kind === 'exam' ? t('Start exam') : t('Start quiz'),
			'data-start': m.id,
			'aria-label': (m.kind === 'exam' ? t('Start exam') : t('Start quiz')) + ': ' + m.title
		});
	}

	function masteryBadge(state) {
		var map = {
			not_started: ['neutral', t('Not started')],
			building: ['warn', t('Building')],
			needs_review: ['error', t('Needs review')],
			secure: ['success', t('Secure')],
			decaying: ['warn', t('Decaying')]
		};
		var row = map[state] || map.building;
		return el('span', { class: 'lrc-badge lrc-badge--' + row[0] }, [
			el('span', { class: 'lrc-badge__dot', 'aria-hidden': 'true' }),
			document.createTextNode(row[1])
		]);
	}

	function uncertaintyText(item) {
		var count = item.evidence_count || 0;
		if (count === 0) return t('No evidence yet — practice before relying on this estimate.');
		if ((item.uncertainty || 0) >= 0.5) return t('Very uncertain — evidence answers: only %s.', [count]);
		if ((item.uncertainty || 0) >= 0.25) return t('Still uncertain — evidence answers: %s.', [count]);
		return t('Evidence answers: %s.', [count]);
	}

	function renderMastery(host, mastery) {
		host.hidden = true;
		host.textContent = '';
		var items = (mastery && mastery.objectives) || [];
		if (!items.length) return;
		host.hidden = false;
		host.appendChild(el('h2', { class: 'lrc-section-title', text: t('Objective mastery') }));
		host.appendChild(el('p', { class: 'lrc-muted', text: t('These estimates show current evidence, not a guaranteed exam result.') }));
		var byId = {};
		items.forEach(function (item) { byId[item.objective_id] = item; });
		var list = el('ol', { class: 'lrc-module-list lrc-mastery-list' });
		items.forEach(function (item) {
			var children = [
				el('div', { class: 'lrc-module__title' }, [
					el('span', { text: item.title }),
					el('p', { class: 'lrc-hint', text: item.learner_statement || '' })
				]),
				masteryBadge(item.state)
			];
			if (item.archived) {
				children.push(el('span', { class: 'lrc-badge lrc-badge--neutral', text: t('Archived') }));
			}
			if (item.mastery_score !== null && item.mastery_score !== undefined) {
				children.push(el('strong', { text: item.mastery_score + '%' }));
			}
			children.push(el('span', { class: 'lrc-muted', text: uncertaintyText(item) }));
			var weakNames = (item.weak_prereq_objective_ids || []).map(function (id) {
				return byId[id] ? byId[id].title : '#' + id;
			});
			if (weakNames.length) {
				children.push(el('p', { class: 'lrc-hint', text: t('First strengthen %s before “%s”.', [weakNames.join(', '), item.title]) }));
			}
			if (item.remediation && item.remediation.lesson_module_id) {
				children.push(el('p', { class: 'lrc-hint', text: t('Review the linked lesson, then practise this objective again.') }));
			}
			list.appendChild(el('li', { class: 'lrc-module lrc-mastery-item', 'data-objective-id': item.objective_id }, children));
		});
		host.appendChild(list);
		var unmapped = mastery.unmapped_coverage || {};
		if ((unmapped.response_count || 0) > 0) {
			host.appendChild(el('p', { class: 'lrc-muted', text: t('Unlinked evidence answers not counted above: %s.', [unmapped.response_count]) }));
		}
	}

	function practiceQuery() {
		var params = new URLSearchParams(location.search);
		if (params.get('practice') !== '1') return null;
		return {
			size: Math.max(1, Math.min(100, parseInt(params.get('size') || '10', 10) || 10)),
			mode: ['guided', 'normal', 'challenge'].indexOf(params.get('mode')) !== -1 ? params.get('mode') : 'normal',
			objectiveId: params.get('objective_id') ? parseInt(params.get('objective_id'), 10) : null
		};
	}

	function startModuleAttempt(moduleId, btn) {
		btn.disabled = true;
		LRC.api('/modules/' + moduleId + '/attempts', { method: 'POST', json: { request_id: 'practice-' + Date.now() + '-' + moduleId } })
			.then(function (r) { location.href = LRC.appBase() + '/session/' + r.attempt.id; })
			.catch(function (err) { btn.disabled = false; LRC.handleError(err); });
	}

	function renderPracticeBanner(modules) {
		var cfg = practiceQuery();
		if (!cfg) return;
		var summary = document.getElementById('lrc-course-summary');
		if (!summary || document.getElementById('lrc-targeted-practice')) return;
		var params = '?size=' + cfg.size + '&mode=' + encodeURIComponent(cfg.mode);
		if (cfg.objectiveId) params += '&objective_id=' + encodeURIComponent(String(cfg.objectiveId));
		LRC.api('/courses/' + courseId + '/learning/session-plan' + params).then(function (r) {
			var plan = r.session_plan || {};
			var comp = plan.composition || {};
			var body = el('div', { class: 'lrc-card__body' }, [
				el('h2', { class: 'lrc-card__title', text: t('Targeted practice') }),
				el('p', { text: t('%s questions planned: %s due, %s weak-objective, %s new, %s maintenance.', [
					String((plan.items || []).length), String(comp.due || 0), String(comp.weak_objective || 0), String(comp.new || 0), String(comp.maintenance || 0)
				]) })
			]);
			if (plan.partial === true) {
				body.appendChild(el('p', { class: 'lrc-hint', text: t('Only the available eligible questions are included.') }));
			}
			var firstPool = plan.items && plan.items.length ? plan.items[0].pool_id : null;
			var module = modules.filter(function (m) {
				return m.kind === 'quiz' && m.unlocked && firstPool !== null && parseInt(m.ref_pool_id, 10) === parseInt(firstPool, 10);
			})[0];
			if (module) {
				var start = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Start targeted practice') });
				start.addEventListener('click', function () { startModuleAttempt(module.id, start); });
				body.appendChild(el('p', { class: 'lrc-hint', text: t('Starts the unlocked quiz module containing the first planned questions.') }));
				body.appendChild(el('div', { class: 'lrc-actions' }, [start]));
			} else {
				body.appendChild(el('p', { class: 'lrc-field-hint', text: t('No unlocked practice module contains the planned questions yet. Continue with the course path below.') }));
			}
			var card = el('section', { class: 'lrc-card', id: 'lrc-targeted-practice', 'aria-label': t('Targeted practice') }, [body]);
			summary.parentNode.insertBefore(card, summary.nextSibling);
		}).catch(function (e) {
			var card = el('section', { class: 'lrc-card', id: 'lrc-targeted-practice' }, [
				el('div', { class: 'lrc-card__body' }, [
					el('h2', { class: 'lrc-card__title', text: t('Targeted practice') }),
					el('p', { class: 'lrc-field-error', text: t('The practice plan could not be loaded. Continue with the course path below.') })
				])
			]);
			summary.parentNode.insertBefore(card, summary.nextSibling);
			LRC.handleError(e);
		});
	}

	function load() {
		var errorBox = document.getElementById('lrc-course-error');
		if (errorBox) errorBox.hidden = true;
		Promise.all([
			LRC.api('/courses/' + courseId),
			LRC.api('/courses/' + courseId + '/modules'),
			LRC.api('/courses/' + courseId + '/readiness'),
			LRC.api('/courses/' + courseId + '/objective-mastery'),
			LRC.api('/courses/' + courseId + '/study-team').catch(function () { return null; })
		]).then(function (res) {
			var course = res[0].course || {}, modules = res[1].modules || [], readiness = res[2].readiness || {}, mastery = res[3] || {}, teamResponse = res[4];
			var summary = document.getElementById('lrc-course-summary');
			summary.textContent = '';
			var summaryBody = el('div', { class: 'lrc-card__body' }, [
				el('h2', { class: 'lrc-card__title', text: course.title || t('Course') })
			]);
			if (course.description) summaryBody.appendChild(el('p', { text: course.description }));
			summary.appendChild(summaryBody);
			renderStudyTeam(teamResponse && teamResponse.study_team ? teamResponse.study_team : null, course.team_configured === true || !!course.team_circle_id);
			var list = document.getElementById('lrc-module-list');
			list.textContent = '';
			if (!modules.length) {
				list.appendChild(el('li', { class: 'lrc-empty-state' }, [
					el('h2', { class: 'lrc-empty-state__title', text: t('No modules yet') }),
					el('p', { class: 'lrc-empty-state__text', text: t('This course does not have learning modules yet.') })
				]));
			}
			modules.forEach(function (m) {
				var children = [
					el('span', { class: 'lrc-module__kind', text: kindLabel(m.kind) + (m.pretest ? ' · ' + t('Diagnostic pretest') : '') }),
					titleBlock(m)
				];
				var badge = moduleBadge(m);
				if (badge) children.push(badge);
				if (!m.unlocked) {
					children.push(el('span', { class: 'lrc-hint', text: lockExplanation(m, modules, course) }));
				}
				children.push(actionFor(m, modules, course));
				list.appendChild(el('li', { id: 'lrc-module-' + m.id, class: 'lrc-module' + (m.unlocked ? '' : ' lrc-module--locked') }, children));
			});
			var r = document.getElementById('lrc-course-readiness');
			r.hidden = false;
			var seenText = ' (' + (readiness.seen || 0) + '/' + (readiness.total || 0) + ' ' + t('questions seen') + ')';
			r.textContent = readiness.score === null || readiness.score === undefined
				? t('Readiness: not enough data yet') + seenText
				: t('Readiness') + ': ' + readiness.score + '%' + seenText;
			renderMastery(document.getElementById('lrc-objective-mastery'), mastery);
			renderPracticeBanner(modules);
			wireActions(list);
			revealRequestedModule(list);
		}).catch(function (e) {
			var box = document.getElementById('lrc-course-error');
			if (box) {
				box.hidden = false;
				var msg = box.querySelector('.lrc-empty-state__text');
				if (msg) msg.textContent = (e && e.message) ? e.message : t('The course could not be loaded.');
			}
			LRC.handleError(e);
		});
	}


	function revealRequestedModule(list) {
		var requested = new URLSearchParams(location.search).get('module');
		if (!requested) return;
		var row = document.getElementById('lrc-module-' + requested);
		if (!row || !list.contains(row)) return;
		row.scrollIntoView({ block: 'center' });
		var action = row.querySelector('[data-open], [data-start], [data-ack]');
		if (!action) return;
		if (action.dataset.open) {
			// Lessons may be opened automatically: this reveals reading content but
			// never confirms completion or starts assessment state for the learner.
			action.click();
		} else {
			action.focus({ preventScroll: true });
		}
	}

	// FM-08: author/admin preview — read-only body render with a visible
	// banner; never posts dwell/ack/attempt (server refuses with
	// preview_readonly anyway, but the UI simply does not offer writes).
	// FM-08: keep the disclosure's visible label and accessible name in sync
	// in both directions (WCAG 2.5.3 label-in-name; no stale "Close preview"
	// after the pane is gone).
	function setPreviewButton(btn, open, title) {
		var label = open ? t('Close preview') : t('Preview');
		btn.textContent = label;
		btn.setAttribute('aria-label', label + (title ? ': ' + title : ''));
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
	}

	function previewModule(btn, moduleId) {
		var item = document.getElementById('lrc-module-' + moduleId);
		var title = btn.getAttribute('data-preview-title') || '';
		var existing = item && item.querySelector('.lrc-lesson');
		if (existing) {
			existing.remove();
			setPreviewButton(btn, false, title);
			return;
		}
		btn.disabled = true;
		LRC.api('/modules/' + moduleId + '/body?preview=1').then(function (r) {
			var body = el('div', { class: 'lrc-lesson lrc-lesson--preview', role: 'region', 'aria-label': t('Module preview') });
			body.appendChild(el('div', { class: 'lrc-callout lrc-callout--warning lrc-preview-banner' }, [
				el('p', { text: t('Preview — read-only. No progress is recorded.') })
			]));
			if (r.kind === 'lesson') {
				(r.objective_statements || []).forEach(function (o) {
					body.appendChild(el('div', { class: 'lrc-callout lrc-callout--info lrc-lesson__objective' }, [
						el('p', { class: 'lrc-lesson__objective-label', text: t('Learning objective') }),
						el('p', { text: o.learner_statement || o.title })
					]));
				});
				if (r.html) body.appendChild(el('div', { class: 'lrc-lesson__content', html: r.html }));
				(r.segments || []).forEach(function (seg) {
					if (seg.type === 'checkpoint') {
						var box = el('div', { class: 'lrc-callout lrc-callout--info lrc-checkpoint' });
						box.appendChild(el('p', { text: n('Checkpoint: answer 1 practice question to continue.', 'Checkpoint: answer %n practice questions to continue.', (seg.question_ids || []).length || 1) }));
						body.appendChild(box);
						return;
					}
					var section = el('div', { class: 'lrc-lesson__segment lrc-lesson__segment--' + seg.type });
					if (seg.title) section.appendChild(el('h3', { text: seg.title }));
					section.appendChild(el('div', { html: seg.html }));
					body.appendChild(section);
				});
			} else if (r.kind === 'ack') {
				body.appendChild(el('p', { class: 'lrc-lesson__content', text: r.statement || '' }));
			} else {
				// quiz/exam: metadata only — question content never renders
				// outside an attempt.
				var meta = el('dl', { class: 'lrc-preview-meta' });
				var rows = [
					[t('Kind'), kindLabel(r.kind)],
					[t('Question pool'), r.pool_title || '—'],
					[t('Questions'), String(r.question_count != null ? r.question_count : (r.configured_question_count || 0))],
					[t('Pass mark'), r.pass_percent != null ? r.pass_percent + '%' : '—']
				];
				rows.forEach(function (pair) {
					meta.appendChild(el('dt', { text: pair[0] }));
					meta.appendChild(el('dd', { text: pair[1] }));
				});
				body.appendChild(meta);
			}
			item.appendChild(body);
			btn.disabled = false;
			setPreviewButton(btn, true, title);
		}).catch(function (e) {
			btn.disabled = false;
			setPreviewButton(btn, false, title);
			LRC.handleError(e);
		});
	}

	function wireActions(list) {
		if (list.dataset.wired === '1') return;
		list.dataset.wired = '1';
		list.addEventListener('click', function (e) {
			var btn = e.target.closest('[data-start],[data-ack],[data-open],[data-preview]');
			if (!btn) return;
			if (btn.dataset.preview) {
				previewModule(btn, btn.dataset.preview);
				return;
			}
			if (btn.dataset.open) {
				openLesson(btn, btn.dataset.open);
			} else if (btn.dataset.ack) {
				btn.disabled = true;
				var ackBody = {};
				if (btn.dataset.ackVersion) ackBody.ack_text_version = btn.dataset.ackVersion;
				LRC.api('/modules/' + btn.dataset.ack + '/ack', { method: 'POST', json: ackBody })
					.then(function () { location.reload(); })
					.catch(function (err) { btn.disabled = false; LRC.handleError(err); });
			} else if (btn.dataset.start) {
				btn.disabled = true;
				LRC.api('/modules/' + btn.dataset.start + '/attempts', { method: 'POST', json: { request_id: 'web-' + Date.now() + '-' + btn.dataset.start } })
					.then(function (r2) { location.href = LRC.appBase() + '/session/' + r2.attempt.id; })
					.catch(function (err) { btn.disabled = false; LRC.handleError(err); });
			}
		});
	}

	function openLesson(btn, moduleId) {
		var item = btn.closest('.lrc-module');
		var existing = item.querySelector('.lrc-lesson');
		if (existing) {
			existing.hidden = !existing.hidden;
			btn.textContent = existing.hidden ? t('Open') : t('Close');
			btn.setAttribute('aria-expanded', existing.hidden ? 'false' : 'true');
			return;
		}
		btn.disabled = true;
		btn.textContent = t('Loading…');
		LRC.api('/modules/' + moduleId + '/body').then(function (r) {
			var bodyId = 'lrc-lesson-' + moduleId;
			var body = el('div', { class: 'lrc-lesson', role: 'region', 'aria-label': t('Lesson content'), id: bodyId });
			// FM-11 AC-111-1: objective statements appear before the content.
			(r.objective_statements || []).forEach(function (o) {
				body.appendChild(el('div', { class: 'lrc-callout lrc-callout--info lrc-lesson__objective' }, [
					el('p', { class: 'lrc-lesson__objective-label', text: t('Learning objective') }),
					el('p', { text: o.learner_statement || o.title })
				]));
			});
			// Server-side MarkdownRenderer emits sanitized HTML; never use raw author markdown here.
			body.appendChild(el('div', { class: 'lrc-lesson__content', html: r.html }));
			var checkpointPending = 0;
			// FM-11 AC-111-4/6: author-ordered segments; broken checkpoints get
			// honest fallback copy instead of a dead interaction.
			(r.segments || []).forEach(function (seg) {
				if (seg.type === 'checkpoint') {
					checkpointPending += seg.pending || 0;
					var box = el('div', { class: 'lrc-callout lrc-callout--info lrc-checkpoint' });
					if ((seg.broken_ids || []).length > 0 && (seg.question_ids || []).length === 0) {
						box.appendChild(el('p', { class: 'lrc-hint', text: t('This checkpoint is temporarily unavailable. You can continue reading.') }));
					} else {
						var checkpointCount = (seg.question_ids || []).length;
						box.appendChild(el('p', { text: n('Checkpoint: answer 1 practice question to continue.', 'Checkpoint: answer %n practice questions to continue.', checkpointCount) }));
						if ((seg.pending || 0) > 0) {
							var go = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Practice checkpoint') });
							go.addEventListener('click', function () {
								go.disabled = true;
								LRC.api('/modules/' + moduleId + '/attempts', { method: 'POST', json: { request_id: 'checkpoint-' + Date.now() + '-' + moduleId } })
									.then(function (r2) { location.href = LRC.appBase() + '/session/' + r2.attempt.id; })
									.catch(function (e) { go.disabled = false; LRC.handleError(e); });
							});
							box.appendChild(go);
						} else {
							box.appendChild(el('p', { class: 'lrc-hint', text: t('Checkpoint completed.') }));
						}
						if ((seg.broken_ids || []).length > 0) {
							box.appendChild(el('p', { class: 'lrc-hint', text: t('One checkpoint question was removed by the course author.') }));
						}
					}
					body.appendChild(box);
				} else {
					var section = el('div', { class: 'lrc-lesson__segment lrc-lesson__segment--' + seg.type });
					if (seg.title) section.appendChild(el('h3', { text: seg.title }));
					section.appendChild(el('div', { html: seg.html }));
					body.appendChild(section);
				}
			});
			var confirm = el('button', { class: 'lrc-btn lrc-btn--primary lrc-lesson__confirm', type: 'button', text: t('I have read this lesson') });
			confirm.hidden = (r.min_dwell_seconds || 0) > 0;
			// AC-111-2: checkpoint responses are required before the lesson can
			// be confirmed — dwell evidence stays a separate fact (AC-111-3).
			if (checkpointPending > 0) {
				confirm.hidden = true;
				body.appendChild(el('p', { class: 'lrc-hint', text: t('Finish the practice checkpoint above before confirming this lesson.') }));
			}
			confirm.addEventListener('click', function () {
				confirm.disabled = true;
				LRC.api('/modules/' + moduleId + '/ack', { method: 'POST', json: {} })
					.then(function () { location.reload(); })
					.catch(function (e) { confirm.disabled = false; LRC.handleError(e); });
			});
			body.appendChild(el('div', { class: 'lrc-lesson__actions' }, [confirm]));
			if ((r.min_dwell_seconds || 0) > 0) {
				body.appendChild(el('p', { class: 'lrc-hint', text: t('The confirmation button appears after the required reading time.') }));
			}
			item.appendChild(body);
			btn.disabled = false;
			btn.textContent = t('Close');
			btn.setAttribute('aria-expanded', 'true');
			btn.setAttribute('aria-controls', bodyId);
			startDwellHeartbeats(moduleId, body, confirm, r.min_dwell_seconds || 0);
		}).catch(function (e) {
			btn.disabled = false;
			btn.textContent = t('Open');
			btn.setAttribute('aria-expanded', 'false');
			LRC.handleError(e);
		});
	}

	function startDwellHeartbeats(moduleId, body, confirm, minSeconds) {
		var open = true;
		var sentDone = false;
		function beat() {
			if (!open || body.hidden || document.hidden) return;
			LRC.api('/modules/' + moduleId + '/dwell', { method: 'POST', json: { seconds: 5 } })
				.then(function (r) {
					if (!sentDone && r.progress && (r.progress.dwell_seconds || 0) >= minSeconds) {
						sentDone = true;
						open = false;
						confirm.hidden = false;
						confirm.focus();
					}
				}).catch(function () {});
		}
		var iv = setInterval(function () {
			if (!open) { clearInterval(iv); return; }
			beat();
		}, 5000);
	}

	var retry = document.getElementById('lrc-course-retry');
	if (retry) retry.addEventListener('click', load);
	load();
})();
