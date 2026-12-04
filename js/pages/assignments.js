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

	function searchDirectory(term, signal) {
		var groupMode = typeSel.value === 'groups';
		var path = groupMode ? '/settings/groups/search?q=' : '/settings/users/search?q=';
		return LRC.api(path + encodeURIComponent(term), { signal: signal }).then(function (res) {
			var rows = groupMode ? (res.groups || []) : (res.users || []);
			return rows.map(function (row) {
				var id = row.userId || row.groupId || row.id;
				return { id: id, label: (row.displayName || id) + (row.displayName && row.displayName !== id ? ' (' + id + ')' : '') };
			});
		});
	}

	var targetPicker = LRC.initPicker({
		input: targetInput,
		results: targetResults,
		chips: targetChips,
		selected: [],
		search: searchDirectory,
		emptyText: t('No matching people or groups found.'),
		onChange: function (ids) { selectedTargets = ids; }
	});

	typeSel.addEventListener('change', function () {
		targetWrap.hidden = typeSel.value === 'all';
		selectedTargets = [];
		targetPicker.clear();
		targetInput.value = '';
	});

	document.getElementById('lrc-asg-create').addEventListener('click', function () {
		var type = typeSel.value;
		var targets;
		if (type === 'all') {
			targets = [{ target_type: 'all', target_id: 'all' }];
		} else {
			var wireType = type === 'users' ? 'user' : 'group';
			targets = selectedTargets.map(function (id) { return { target_type: wireType, target_id: id }; });
		}
		if (!targets.length) {
			LRC.toast('error', t('Choose at least one person or group.'));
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

	function render(params) {
		var visible = assignments.filter(function (row) { return matches(row, params || new URLSearchParams()); });
		host.textContent = '';
		empty.hidden = visible.length !== 0;
		count.textContent = assignments.length ? t('Showing %s of %s assignments', [String(visible.length), String(assignments.length)]) : '';
		visible.forEach(function (row) {
			var a = row.assignment;
			var card = el('div', { class: 'lrc-card lrc-assignment-card' }, [
				el('div', { class: 'lrc-course-card__top' }, [
					el('h2', { class: 'lrc-course-card__title', text: a.title || row.course.title }),
					LRC.badge('info', '#' + a.id)
				]),
				el('p', { class: 'lrc-course-card__desc', text: row.course.title }),
				el('p', { class: 'lrc-muted', text: a.due_at ? t('Due') + ': ' + a.due_at : t('No due date') })
			]);
			var actions = el('div', { class: 'lrc-btn-row' });
			var btn = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: t('Matrix') });
			btn.addEventListener('click', function () { matrix(a.id); });
			var arch = el('button', { class: 'lrc-btn lrc-btn--danger', type: 'button', text: t('Archive') });
			arch.addEventListener('click', function () {
				LRC.api('/assignments/' + a.id + '/archive', { method: 'POST', json: {} }).then(load).catch(LRC.handleError);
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
		var fetches = courses.map(function (c) {
			return LRC.api('/courses/' + c.id + '/assignments').then(function (r) {
				(r.assignments || []).forEach(function (a) {
					if (a.active) assignments.push({ course: c, assignment: a });
				});
			});
		});
		Promise.all(fetches).then(function () {
			if (panel) panel.apply(); else render(new URLSearchParams(location.search));
		}).catch(LRC.handleError);
	}

	function matrix(id) {
		LRC.api('/assignments/' + id + '/matrix').then(function (r) {
			var matrixHost = document.getElementById('lrc-asg-matrix');
			matrixHost.hidden = false;
			matrixHost.textContent = '';
			matrixHost.appendChild(el('h2', { class: 'lrc-section-title', text: t('Compliance matrix') }));
			var table = el('table', { class: 'lrc-table' });
			table.appendChild(el('tr', {}, [el('th', { text: t('User') }), el('th', { text: t('Status') }), el('th', { text: t('Due') }), el('th', { text: t('Done') })]));
			(r.rows || []).forEach(function (row) {
				table.appendChild(el('tr', {}, [
					el('td', { text: row.user_id }),
					el('td', { text: row.status }),
					el('td', { text: row.due_at || '—' }),
					el('td', { text: row.completed_at || '—' })
				]));
			});
			matrixHost.appendChild(el('div', { class: 'lrc-table-wrap' }, [table]));
			matrixHost.appendChild(el('a', { class: 'lrc-btn lrc-btn--secondary', href: LRC.appBase() + '/api/v1/assignments/' + id + '/matrix.csv', text: t('Export CSV') }));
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
