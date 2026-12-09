(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var courseSel = document.getElementById('lrc-asg-course');
	var typeSel = document.getElementById('lrc-asg-target-type');
	var targetWrap = document.getElementById('lrc-asg-targets-wrap');
	var targetInput = document.getElementById('lrc-asg-target-search');
	var targetResults = document.getElementById('lrc-asg-target-results');
	var targetChips = document.getElementById('lrc-asg-target-chips');
	var targetLabel = document.getElementById('lrc-asg-target-label');
	var targetHelp = document.getElementById('lrc-asg-target-help');
	var host = document.getElementById('lrc-asg-list');
	var count = document.getElementById('lrc-asg-count');
	var empty = document.getElementById('lrc-asg-empty');
	var filterForm = document.getElementById('lrc-asg-filter-form');
	var filterCourse = document.getElementById('lrc-asg-filter-course');
	if (!courseSel || !typeSel || !host || !filterForm) return;
	var courses = [];
	var assignments = [];
	var selectedTargets = [];
	var panel = null;

	function labelled(id, name) {
		return { id: id, label: (name || id) + (name && name !== id ? ' (' + id + ')' : '') };
	}

	function searchCircles(term, signal) {
		var needle = String(term || '').toLocaleLowerCase();
		return LRC.api('/study-circles', { signal: signal }).then(function (res) {
			return (res.circles || []).filter(function (row) {
				var hay = [row.id, row.name].join(' ').toLocaleLowerCase();
				return hay.indexOf(needle) !== -1;
			}).map(function (row) { return labelled(row.id, row.name); });
		});
	}

	function searchDirectory(term, signal) {
		var mode = typeSel.value;
		if (mode === 'circles') return searchCircles(term, signal);
		var groupMode = mode === 'groups';
		var path = groupMode ? '/settings/groups/search?q=' : '/settings/users/search?q=';
		return LRC.api(path + encodeURIComponent(term), { signal: signal }).then(function (res) {
			var rows = groupMode ? (res.groups || []) : (res.users || []);
			return rows.map(function (row) {
				var id = row.userId || row.groupId || row.id;
				return labelled(id, row.displayName);
			});
		});
	}

	function targetCopy() {
		var copy = {
			users: {
				label: t('Choose people'),
				help: t('Select entries from the user directory. This prevents typing mistakes and exposes only valid users.'),
				empty: t('No matching people found.')
			},
			groups: {
				label: t('Choose groups'),
				help: t('Select entries from the group directory. This prevents typing mistakes and exposes only valid groups.'),
				empty: t('No matching groups found.')
			},
			circles: {
				label: t('Choose Circles'),
				help: t('Only Circles you belong to are offered.'),
				empty: t('No matching Circles found.')
			},
			guests: {
				label: t('Choose guest users'),
				help: t('Guest users are selected from the user directory.'),
				empty: t('No matching guest users found.')
			}
		};
		return copy[typeSel.value] || {
			label: t('Choose people or groups'),
			help: t('Select entries from the directory. This prevents typing mistakes and exposes only valid users, groups, guests, or Circles.'),
			empty: t('No matching directory entries found.')
		};
	}

	function applyTargetCopy() {
		var copy = targetCopy();
		if (targetLabel) targetLabel.textContent = copy.label;
		if (targetHelp) targetHelp.textContent = copy.help;
	}

	var targetPicker = LRC.initPicker({
		input: targetInput,
		results: targetResults,
		chips: targetChips,
		selected: [],
		search: searchDirectory,
		emptyText: function () { return targetCopy().empty; },
		onChange: function (ids) { selectedTargets = ids; }
	});

	typeSel.addEventListener('change', function () {
		targetWrap.hidden = typeSel.value === 'all';
		selectedTargets = [];
		targetPicker.clear();
		targetInput.value = '';
		applyTargetCopy();
	});
	applyTargetCopy();

	document.getElementById('lrc-asg-create').addEventListener('click', function () {
		var type = typeSel.value;
		var targets;
		if (type === 'all') {
			targets = [{ target_type: 'all', target_id: 'all' }];
		} else {
			var wireTypes = { users: 'user', groups: 'group', circles: 'circle', guests: 'guest' };
			var wireType = wireTypes[type] || 'user';
			targets = selectedTargets.map(function (id) { return { target_type: wireType, target_id: id }; });
		}
		if (!targets.length) {
			LRC.toast('error', t('Choose at least one audience entry.'));
			targetInput.focus();
			return;
		}
		LRC.api('/assignments', { method: 'POST', json: {
			course_id: parseInt(courseSel.value, 10),
			targets: targets,
			due_at: document.getElementById('lrc-asg-due').value || null,
			recur_months: parseInt(document.getElementById('lrc-asg-recur').value, 10) || 0
		}}).then(function () { LRC.toast(t('Assignment created'), 'success'); load(); }).catch(LRC.handleError);
	});

	function matches(row, params) {
		var q = String(params.get('q') || '').toLocaleLowerCase();
		var courseId = params.get('course_id') || '';
		if (courseId && String(row.assignment.course_id) !== courseId) return false;
		if (!q) return true;
		var hay = [row.course.title, row.assignment.title || '', String(row.assignment.id), row.assignment.due_at || ''].join(' ').toLocaleLowerCase();
		return hay.indexOf(q) !== -1;
	}

	function formatDate(value) {
		if (!value) return '';
		var dateOnly = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value));
		var date = dateOnly
			? new Date(parseInt(dateOnly[1], 10), parseInt(dateOnly[2], 10) - 1, parseInt(dateOnly[3], 10))
			: new Date(value);
		if (isNaN(date.getTime())) return String(value);
		return date.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
	}

	function recurrenceLabel(months) {
		months = parseInt(months, 10) || 0;
		return months > 0 ? t('Every %s months', [String(months)]) : t('One-time');
	}

	function assignmentMeta(label, value) {
		return el('div', { class: 'lrc-assignment-card__meta-item' }, [
			el('span', { class: 'lrc-assignment-card__meta-label', text: label }),
			el('strong', { class: 'lrc-assignment-card__meta-value', text: value })
		]);
	}

	function render(params) {
		var visible = assignments.filter(function (row) { return matches(row, params || new URLSearchParams()); });
		host.textContent = '';
		empty.hidden = visible.length !== 0;
		count.textContent = assignments.length ? t('Showing %s of %s assignments', [String(visible.length), String(assignments.length)]) : '';
		visible.forEach(function (row) {
			var a = row.assignment;
			var title = a.title || row.course.title;
			var card = el('article', { class: 'lrc-card lrc-assignment-card' }, [
				el('div', { class: 'lrc-assignment-card__head' }, [
					el('div', { class: 'lrc-assignment-card__identity' }, [
						el('span', { class: 'lrc-assignment-card__eyebrow', text: t('Assignment #%s', [String(a.id)]) }),
						el('h2', { class: 'lrc-assignment-card__title', text: title })
					]),
					LRC.badge(a.mandatory ? 'danger' : 'info', a.mandatory ? t('Mandatory') : t('Voluntary'))
				]),
				el('div', { class: 'lrc-assignment-card__meta' }, [
					assignmentMeta(t('Course'), row.course.title),
					assignmentMeta(t('Due'), a.due_at ? formatDate(a.due_at) : t('No due date')),
					assignmentMeta(t('Renewal'), recurrenceLabel(a.recur_months))
				])
			]);
			var actions = el('div', { class: 'lrc-assignment-card__actions' });
			var btn = el('button', { class: 'lrc-btn lrc-btn--secondary lrc-assignment-card__action', type: 'button', text: t('View compliance') });
			btn.addEventListener('click', function () { matrix(a.id); });
			var arch = el('button', { class: 'lrc-btn lrc-btn--ghost lrc-assignment-card__action lrc-assignment-card__archive', type: 'button', text: t('Archive') });
			arch.addEventListener('click', function () {
				LRC.confirmDialog(
					t('Archive assignment?'),
					t('Learners keep their completion history, but this assignment will no longer create new work.'),
					{ confirmLabel: t('Archive'), danger: true }
				).then(function (confirmed) {
					if (!confirmed) return;
					LRC.api('/assignments/' + a.id + '/archive', { method: 'POST', json: {} }).then(load).catch(LRC.handleError);
				});
			});
			actions.appendChild(btn); actions.appendChild(arch);
			card.appendChild(actions);
			host.appendChild(card);
		});
	}

	function load() {
		host.textContent = '';
		host.appendChild(el('p', { class: 'lrc-loading', role: 'status', text: t('Loading…') }));
		assignments = [];
		LRC.api('/assignments?active=1').then(function (r) {
			var byId = {};
			courses.forEach(function (c) { byId[String(c.id)] = c; });
			(r.assignments || []).forEach(function (a) {
				var course = byId[String(a.course_id)];
				if (course && a.active) assignments.push({ course: course, assignment: a });
			});
			if (panel) panel.apply(); else render(new URLSearchParams(location.search));
		}).catch(LRC.handleError);
	}

	function statusBadge(status) {
		var labels = {
			scheduled: t('Scheduled'),
			open: t('Open'),
			in_progress: t('In progress'),
			done: t('Done'),
			overdue: t('Overdue'),
			expired_renewal: t('Renewal expired'),
			declined: t('Declined'),
			waived: t('Waived'),
			removed: t('Removed')
		};
		var variants = {
			scheduled: 'neutral',
			open: 'warn',
			in_progress: 'info',
			done: 'success',
			overdue: 'danger',
			expired_renewal: 'danger',
			declined: 'neutral',
			waived: 'neutral',
			removed: 'neutral'
		};
		return LRC.badge(variants[status] || 'neutral', labels[status] || status);
	}

	function personCell(row) {
		var displayName = row.display_name || row.user_id;
		var children = [el('strong', { class: 'lrc-assignment-matrix__person-name', text: displayName })];
		if (displayName !== row.user_id) {
			children.push(el('span', { class: 'lrc-assignment-matrix__person-id', text: row.user_id }));
		}
		return el('td', { 'data-label': t('Person'), class: 'lrc-assignment-matrix__person' }, children);
	}

	function matrix(id) {
		LRC.api('/assignments/' + id + '/matrix').then(function (r) {
			var matrixHost = document.getElementById('lrc-asg-matrix');
			var assignment = r.assignment || {};
			var entry = assignments.filter(function (item) { return item.assignment.id === id; })[0];
			var courseTitle = entry ? entry.course.title : '';
			var rows = r.rows || [];
			matrixHost.hidden = false;
			matrixHost.textContent = '';
			matrixHost.classList.add('lrc-assignment-matrix');
			matrixHost.appendChild(el('div', { class: 'lrc-assignment-matrix__head' }, [
				el('div', { class: 'lrc-assignment-matrix__heading' }, [
					el('span', { class: 'lrc-assignment-card__eyebrow', text: courseTitle }),
					el('h2', { class: 'lrc-assignment-matrix__title', text: assignment.title || t('Compliance matrix') }),
					el('p', { class: 'lrc-assignment-matrix__intro', text: t('Completion status for every assigned person.') })
				]),
				el('a', { class: 'lrc-btn lrc-btn--secondary lrc-assignment-matrix__export', href: LRC.appBase() + '/api/v1/assignments/' + id + '/matrix.csv', text: t('Export CSV') })
			]));
			if (!rows.length) {
				matrixHost.appendChild(el('div', { class: 'lrc-assignment-matrix__empty' }, [
					el('strong', { text: t('No assigned people yet') }),
					el('p', { text: t('People will appear here after the assignment audience is resolved.') })
				]));
			} else {
				var table = el('table', { class: 'lrc-table lrc-table--responsive lrc-assignment-matrix__table' });
				table.appendChild(el('thead', {}, [el('tr', {}, [
					el('th', { scope: 'col', text: t('Person') }),
					el('th', { scope: 'col', text: t('Status') }),
					el('th', { scope: 'col', text: t('Due') }),
					el('th', { scope: 'col', text: t('Done') })
				])]));
				var tbody = el('tbody');
				rows.forEach(function (row) {
					tbody.appendChild(el('tr', {}, [
						personCell(row),
						el('td', { 'data-label': t('Status') }, [statusBadge(row.status)]),
						el('td', { 'data-label': t('Due'), text: row.due_at ? formatDate(row.due_at) : '—' }),
						el('td', { 'data-label': t('Done'), text: row.completed_at ? formatDate(row.completed_at) : '—' })
					]));
				});
				table.appendChild(tbody);
				matrixHost.appendChild(el('div', { class: 'lrc-table-wrap lrc-assignment-matrix__table-wrap' }, [table]));
			}
			matrixHost.scrollIntoView({ block: 'nearest' });
		}).catch(LRC.handleError);
	}

	LRC.api('/courses').then(function (r) {
		courses = r.courses || [];
		courses.forEach(function (c) {
			courseSel.appendChild(el('option', { value: c.id, text: c.title }));
			filterCourse.appendChild(el('option', { value: c.id, text: c.title }));
		});
		panel = LRC.initFilterPanel({ form: filterForm, onApply: function (params) { render(params); } });
		load();
	}).catch(LRC.handleError);
})();
