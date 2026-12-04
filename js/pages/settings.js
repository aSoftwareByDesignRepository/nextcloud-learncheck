(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var settingsSurface = document.querySelector('.lrc-settings');
	var root = document.getElementById('lrc-settings-root');
	if (!settingsSurface || !root) return;
	var section = settingsSurface.dataset.section;

	function field(label, name, type, value) {
		var wrap = el('div', { class: 'lrc-field' });
		wrap.appendChild(el('label', { class: 'lrc-label', 'for': 'lrc-set-' + name, text: label }));
		var input;
		if (type === 'checkbox') {
			input = el('input', { type: 'checkbox', id: 'lrc-set-' + name, name: name });
			input.checked = !!value;
		} else {
			input = el('input', { type: type, id: 'lrc-set-' + name, name: name, value: value });
		}
		wrap.appendChild(input);
		return wrap;
	}

	LRC.api('/settings').then(function (r) {
		root.textContent = '';
		var tog = r.toggles || {};
		var fields = [];
		if (section === 'access') {
			var mode = el('div', { class: 'lrc-field' }, [
				el('label', { class: 'lrc-label', 'for': 'lrc-set-mode', text: t('Access mode') }),
				el('select', { id: 'lrc-set-mode', name: 'mode' }, [
					el('option', { value: 'open', text: t('Open') }),
					el('option', { value: 'restricted', text: t('Restricted') })
				])
			]);
			mode.querySelector('select').value = r.access.mode;
			fields.push(mode);
			// Directory pickers — never raw uid typing (design-system access door).
			var selectedUsers = (r.access.users || []).slice();
			var selectedGroups = (r.access.groups || []).slice();

			function pickerField(labelText, name, initial, searchFn, emptyText, onChange) {
				var wrap = el('div', { class: 'lrc-field' });
				wrap.appendChild(el('label', { class: 'lrc-label', 'for': 'lrc-set-' + name, text: labelText }));
				var input = el('input', {
					type: 'search', id: 'lrc-set-' + name, name: name,
					class: 'lrc-input', autocomplete: 'off',
					role: 'combobox', 'aria-expanded': 'false', 'aria-autocomplete': 'list',
					'aria-controls': 'lrc-set-' + name + '-results',
					placeholder: t('Search by name or login…')
				});
				var results = el('ul', { id: 'lrc-set-' + name + '-results', class: 'lrc-picker__results', role: 'listbox', hidden: true });
				var chips = el('div', { class: 'lrc-picker__chips', role: 'list' });
				wrap.appendChild(input);
				wrap.appendChild(results);
				wrap.appendChild(chips);
				LRC.initPicker({
					input: input, results: results, chips: chips,
					selected: initial,
					search: searchFn,
					emptyText: emptyText,
					onChange: onChange
				});
				return wrap;
			}

			fields.push(pickerField(t('Allowed users'), 'users',
				(r.access.users || []).map(function (id) { return { id: id, label: id }; }),
				function (term, signal) {
					return LRC.api('/settings/users/search?q=' + encodeURIComponent(term), { signal: signal }).then(function (res) {
						return (res.users || []).map(function (u) { return { id: u.userId || u.id, label: u.displayName + ' (' + (u.userId || u.id) + ')' }; });
					});
				},
				t('No matching people found.'),
				function (ids) { selectedUsers = ids; }
			));
			fields.push(pickerField(t('Allowed groups'), 'groups',
				(r.access.groups || []).map(function (id) { return { id: id, label: id }; }),
				function (term, signal) {
					return LRC.api('/settings/groups/search?q=' + encodeURIComponent(term), { signal: signal }).then(function (res) {
						return (res.groups || []).map(function (g) { return { id: g.groupId || g.id, label: g.displayName || g.groupId || g.id }; });
					});
				},
				t('No matching groups found.'),
				function (ids) { selectedGroups = ids; }
			));
			var save = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Save') });
			save.addEventListener('click', function () {
				LRC.api('/settings/access', { method: 'POST', json: {
					mode: document.getElementById('lrc-set-mode').value,
					users: selectedUsers,
					groups: selectedGroups
				}}).then(function () { LRC.toast(t('Saved'), 'success'); }).catch(LRC.handleError);
			});
			fields.push(save);
		} else {
			var map = {
				general: [['gamification_enabled', t('Gamification'), 'checkbox'], ['offline_sync_allowed', t('Offline sync'), 'checkbox'], ['public_shares_enabled', t('Public shares'), 'checkbox'], ['editor_default', t('Default editor'), 'text']],
				gamification: [['streaks_enabled', t('Streaks'), 'checkbox'], ['xp_badges_enabled', t('XP & badges'), 'checkbox'], ['leaderboards_enabled', t('Leaderboards'), 'checkbox']],
				ai: [['ai_master_enabled', t('AI assist master'), 'checkbox'], ['ai_user_daily_cap', t('AI daily cap per user'), 'number'], ['ai_instance_daily_budget', t('AI daily budget (instance)'), 'number']],
				privacy: [['response_retention_months', t('Response retention (months)'), 'number'], ['anon_retention_months', t('Anonymous retention (months)'), 'number'], ['flag_daily_cap', t('Flag daily cap'), 'number']],
				integrations: [['pack_max_questions', t('Pack max questions'), 'number'], ['exam_grace_seconds', t('Exam grace seconds'), 'number']]
			};
			(map[section] || []).forEach(function (f) {
				var key = f[0];
				fields.push(field(f[1], key, f[2], tog[key]));
			});
			// §12.5.3 enable-acknowledgement: shown only while no ack is
			// recorded — the server requires it to switch the master on.
			if (section === 'ai' && !tog.ai_ack_recorded) {
				fields.push(el('p', { class: 'lrc-note', text: t('Content you select is sent to the configured AI provider. Enabling AI assist requires acknowledging this notice.') }));
				fields.push(field(t('I acknowledge the AI data-protection notice'), 'ai_acknowledge', 'checkbox', false));
			}
			var save2 = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Save') });
			save2.addEventListener('click', function () {
				var payload = {};
				(map[section] || []).forEach(function (f) {
					var input = document.getElementById('lrc-set-' + f[0]);
					payload[f[0]] = input.type === 'checkbox' ? input.checked : input.value;
				});
				var ack = document.getElementById('lrc-set-ai_acknowledge');
				if (ack) { payload.ai_acknowledge = ack.checked; }
				LRC.api('/settings/toggles', { method: 'POST', json: payload }).then(function () { LRC.toast(t('Saved'), 'success'); }).catch(LRC.handleError);
			});
			fields.push(save2);
		}
		fields.forEach(function (f) { root.appendChild(f); });
		if (section === 'general' && r.license) {
			root.appendChild(el('h2', { class: 'lrc-section-title', text: t('License') }));
			root.appendChild(el('p', { text: r.license.active ? t('License active') : t('Community mode — no license') }));
		}
	}).catch(LRC.handleError);
})();
