(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var root = document.getElementById('lrc-preferences-root');

	function labeled(labelText, input) {
		var id = input.id;
		return el('div', { class: 'lrc-field' }, [el('label', { class: 'lrc-label', 'for': id, text: labelText }), input]);
	}
	function select(id, name, options, value) {
		var s = el('select', { id: id, name: name, class: 'lrc-select' });
		options.forEach(function (o) { s.appendChild(el('option', { value: o[0], text: o[1] })); });
		s.value = value;
		return s;
	}
	function boolField(labelText, name, value) {
		var id = 'lrc-pref-' + name;
		var input = el('input', { id: id, name: name, type: 'checkbox', class: 'lrc-switch-field__input' });
		input.checked = value === '1';
		var label = el('label', { class: 'lrc-switch-field__label', 'for': id }, [
			el('span', { class: 'lrc-switch-field__track', 'aria-hidden': 'true' }),
			el('span', { class: 'lrc-switch-field__text', text: labelText })
		]);
		return el('div', { class: 'lrc-switch-field' }, [input, label]);
	}
	function errorState(msg) {
		root.textContent = '';
		root.appendChild(el('div', { class: 'lrc-empty-state lrc-empty-state--error', role: 'alert' }, [el('p', { text: msg })]));
	}

	LRC.api('/me/preferences').then(function (r) {
		var p = r.preferences || {};
		root.textContent = '';
		var form = el('form', { class: 'lrc-form' });
		form.noValidate = true;
		form.appendChild(el('h2', { class: 'lrc-section-title', text: t('Learning preferences') }));
		form.appendChild(labeled(t('Editor mode'), select('lrc-pref-editor', 'editor_mode', [['guided', t('Guided')], ['expert', t('Expert')]], p.editor_mode || 'guided')));
		form.appendChild(labeled(t('Spaced repetition engine'), select('lrc-pref-srs', 'srs_engine', [['leitner', t('Leitner')], ['fsrs', t('FSRS-lite')]], p.srs_engine || 'leitner')));
		var goal = el('input', { id: 'lrc-pref-goal', name: 'daily_goal', type: 'number', min: '1', max: '200', value: p.daily_goal || '10', class: 'lrc-input' });
		form.appendChild(labeled(t('Daily goal'), goal));
		var reminder = el('input', { id: 'lrc-pref-reminder', name: 'reminder_time', type: 'time', value: p.reminder_time || '', class: 'lrc-input' });
		form.appendChild(labeled(t('Reminder time'), reminder));
		form.appendChild(el('h2', { class: 'lrc-section-title', text: t('Privacy and motivation') }));
		form.appendChild(boolField(t('Hide gamification for me'), 'gamification_off', p.gamification_off || '0'));
		form.appendChild(boolField(t('Opt out of streaks'), 'streaks_opt_out', p.streaks_opt_out || '0'));
		form.appendChild(boolField(t('Opt out of XP and badges'), 'xp_opt_out', p.xp_opt_out || '0'));
		form.appendChild(boolField(t('Opt out of leaderboards'), 'leaderboard_opt_out', p.leaderboard_opt_out || '0'));
		form.appendChild(el('h2', { class: 'lrc-section-title', text: t('Accessibility') }));
		form.appendChild(boolField(t('Use larger text'), 'accessibility_large_text', p.accessibility_large_text || '0'));
		form.appendChild(boolField(t('Reduce motion'), 'accessibility_reduced_motion', p.accessibility_reduced_motion || '0'));
		var save = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'submit', text: t('Save preferences') });
		form.appendChild(save);
		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			save.disabled = true;
			var prefs = {
				editor_mode: form.editor_mode.value,
				srs_engine: form.srs_engine.value,
				daily_goal: form.daily_goal.value,
				reminder_time: form.reminder_time.value,
				gamification_off: form.gamification_off.checked ? '1' : '0',
				streaks_opt_out: form.streaks_opt_out.checked ? '1' : '0',
				xp_opt_out: form.xp_opt_out.checked ? '1' : '0',
				leaderboard_opt_out: form.leaderboard_opt_out.checked ? '1' : '0',
				accessibility_large_text: form.accessibility_large_text.checked ? '1' : '0',
				accessibility_reduced_motion: form.accessibility_reduced_motion.checked ? '1' : '0'
			};
			LRC.api('/me/preferences', { method: 'PUT', json: { preferences: prefs } }).then(function () {
				LRC.toast('success', t('Preferences saved'));
			}).catch(function (e) {
				LRC.handleError(e);
			}).finally(function () { save.disabled = false; });
		});
		root.appendChild(form);
	}).catch(function (e) {
		errorState((e && e.message) || t('Preferences could not be loaded'));
	});
})();
