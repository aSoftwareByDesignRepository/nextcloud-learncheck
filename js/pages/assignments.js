(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var courseSel = document.getElementById('lrc-asg-course');
	var typeSel = document.getElementById('lrc-asg-target-type');
	var courses = [];

	typeSel.addEventListener('change', function () {
		document.getElementById('lrc-asg-targets-wrap').hidden = typeSel.value === 'all';
	});

	document.getElementById('lrc-asg-create').addEventListener('click', function () {
		var type = typeSel.value;
		var targets;
		if (type === 'all') {
			targets = [{ target_type: 'all', target_id: 'all' }];
		} else {
			var wireType = type === 'users' ? 'user' : 'group';
			targets = document.getElementById('lrc-asg-targets').value.split(',')
				.map(function (s) { return s.trim(); }).filter(Boolean)
				.map(function (id) { return { target_type: wireType, target_id: id }; });
		}
		LRC.api('/assignments', { method: 'POST', json: {
			course_id: parseInt(courseSel.value, 10),
			targets: targets,
			due_at: document.getElementById('lrc-asg-due').value || null,
			recur_months: parseInt(document.getElementById('lrc-asg-recur').value, 10) || 0
		}}).then(function () { LRC.toast(t('Assignment created'), 'success'); load(); }).catch(LRC.handleError);
	});

	function load() {
		var host = document.getElementById('lrc-asg-list');
		host.textContent = '';
		var fetches = courses.map(function (c) {
			return LRC.api('/courses/' + c.id + '/assignments').then(function (r) {
				(r.assignments || []).forEach(function (a) {
					if (!a.active) {
						return;
					}
					var card = el('div', { class: 'lrc-card' }, [
						el('strong', { text: c.title }),
						el('span', { text: ' · #' + a.id + (a.due_at ? ' · ' + t('due') + ' ' + a.due_at : '') }),
					]);
					var btn = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: t('Matrix') });
					btn.addEventListener('click', function () { matrix(a.id, card); });
					var arch = el('button', { class: 'lrc-btn lrc-btn--danger', type: 'button', text: t('Archive') });
					arch.addEventListener('click', function () {
						LRC.api('/assignments/' + a.id + '/archive', { method: 'POST', json: {} }).then(load).catch(LRC.handleError);
					});
					card.appendChild(btn); card.appendChild(arch);
					host.appendChild(card);
				});
			});
		});
		Promise.all(fetches).catch(LRC.handleError);
	}

	function matrix(id, card) {
		LRC.api('/assignments/' + id + '/matrix').then(function (r) {
			var host = document.getElementById('lrc-asg-matrix');
			host.hidden = false;
			host.textContent = '';
			host.appendChild(el('h2', { class: 'lrc-section-title', text: t('Compliance matrix') }));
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
			host.appendChild(table);
			var csv = el('a', { class: 'lrc-btn lrc-btn--secondary', href: LRC.appBase() + '/api/v1/assignments/' + id + '/matrix.csv', text: t('Export CSV') });
			host.appendChild(csv);
		}).catch(LRC.handleError);
	}

	LRC.api('/courses').then(function (r) {
		courses = r.courses || [];
		courses.forEach(function (c) { courseSel.appendChild(el('option', { value: c.id, text: c.title })); });
		load();
	}).catch(LRC.handleError);
})();
