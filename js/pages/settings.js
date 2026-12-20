(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var settingsSurface = document.querySelector('.lrc-settings');
	if (!settingsSurface) return;
	var section = settingsSurface.dataset.section;

	/* GDPR export card — rendered for every signed-in user on the privacy
	   section (FM-05); identical endpoints to the old certificates card. */
	function wireDownload(btnId, path, filename) {
		var btn = document.getElementById(btnId);
		if (!btn) return;
		btn.addEventListener('click', function () {
			btn.disabled = true;
			LRC.download(path).then(function (blob) {
				LRC.saveBlob(blob, filename);
				LRC.toast(t('Download started'));
			}).catch(function (e) {
				LRC.handleError(e);
			}).then(function () {
				btn.disabled = false;
			});
		});
	}
	wireDownload('lrc-privacy-transcript-csv', '/me/transcript.csv', 'learncheck-transcript.csv');
	wireDownload('lrc-privacy-gdpr-export', '/me/export', 'learncheck-gdpr-export.json');

	var root = document.getElementById('lrc-settings-root');
	if (!root) return;

	var sectionCopy = {
		general: [t('General'), t('Choose which learner-facing features are available on this instance.')],
		access: [t('Access'), t('Open LearnCheck to everyone or limit it to selected people and groups.')],
		gamification: [t('Gamification'), t('Control motivation features. Learners can still opt out individually.')],
		ai: [t('AI assist'), t('Enable AI-assisted authoring carefully and set clear daily cost limits.')],
		privacy: [t('Privacy'), t('Decide how long learning data is retained and how often learners can report content.')],
		integrations: [t('Integrations'), t('Tune import and exam behaviour for connected tools and companion apps.')]
	};
	var fieldHelp = {
		gamification_enabled: t('Enables XP, streaks, badges, and other motivation features where a course uses them.'),
		offline_sync_allowed: t('Allows companion apps to keep learning data available offline and synchronize later.'),
		public_shares_enabled: t('Allows authors to share question packs outside signed-in user accounts.'),
		editor_default: t('The editor mode authors start with when their personal preference is automatic: rich text or markdown.'),
		allow_external_media: t('Allows authors to embed externally hosted images. Keep this off to require Nextcloud Files media.'),
		streaks_enabled: t('Rewards learners for returning on consecutive days.'),
		xp_badges_enabled: t('Shows experience points and achievement badges.'),
		leaderboards_enabled: t('Enables optional comparisons between learners.'),
		ai_master_enabled: t('Allows authors to use AI assistance. Individual AI features still need to be enabled.'),
		ai_user_daily_cap: t('Maximum AI operations one user may trigger per day.'),
		ai_instance_daily_budget: t('Maximum AI operations for the whole instance per day.'),
		response_retention_months: t('Choose how long individual answers are kept before automatic deletion. Zero keeps all answers indefinitely.'),
		anon_retention_months: t('How long anonymized learning data is kept before automatic deletion.'),
		flag_daily_cap: t('How many content reports one learner may submit per day.'),
		pack_max_questions: t('Largest number of questions accepted in one imported pack.'),
		exam_grace_seconds: t('Extra time after the deadline during which an exam submission is still accepted.')
	};
	function helpText(name) { return fieldHelp[name] || ''; }
	function field(label, name, type, value) {
		if (type === 'checkbox') {
			var input = el('input', { type: 'checkbox', id: 'lrc-set-' + name, name: name, class: 'lrc-switch-field__input' });
			input.checked = !!value;
			var text = el('span', { class: 'lrc-switch-field__text' }, [
				label,
				helpText(name) ? el('span', { class: 'lrc-switch-field__hint', text: helpText(name) }) : null
			]);
			return el('div', { class: 'lrc-switch-field' }, [
				input,
				el('label', { class: 'lrc-switch-field__label', 'for': 'lrc-set-' + name }, [
					el('span', { class: 'lrc-switch-field__track', 'aria-hidden': 'true' }), text
				])
			]);
		}
		var input = el('input', { type: type, id: 'lrc-set-' + name, name: name, value: value, class: 'lrc-input' });
		return el('div', { class: 'lrc-field' }, [
			el('label', { class: 'lrc-label', 'for': 'lrc-set-' + name, text: label }),
			input,
			helpText(name) ? el('p', { class: 'lrc-form-help', text: helpText(name) }) : null
		]);
	}

	LRC.api('/settings').then(function (r) {
		root.textContent = '';
		var copy = sectionCopy[section] || [t('Settings'), ''];
		root.appendChild(el('div', { class: 'lrc-settings-section-head' }, [
			el('h2', { class: 'lrc-section-title', text: copy[0] }),
			copy[1] ? el('p', { class: 'lrc-form-help', text: copy[1] }) : null
		]));
		var tog = r.toggles || {};
		var fields = [];
		if (section === 'access') {
			var mode = el('div', { class: 'lrc-field' }, [
				el('label', { class: 'lrc-label', 'for': 'lrc-set-mode', text: t('Access mode') }),
				el('select', { id: 'lrc-set-mode', name: 'mode', class: 'lrc-select' }, [
					el('option', { value: 'open', text: t('Open') }),
					el('option', { value: 'restricted', text: t('Restricted') })
				])
			]);
			mode.querySelector('select').value = r.access.mode;
			mode.appendChild(el('p', { class: 'lrc-form-help', text: t('Restricted mode hides LearnCheck from everyone except the people and groups below and app administrators.') }));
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
			var save = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Save access settings') });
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
				general: [['gamification_enabled', t('Gamification'), 'checkbox'], ['offline_sync_allowed', t('Offline sync'), 'checkbox'], ['public_shares_enabled', t('Public shares'), 'checkbox'], ['editor_default', t('Default editor'), 'select'], ['allow_external_media', t('Allow external media'), 'checkbox']],
				gamification: [['streaks_enabled', t('Streaks'), 'checkbox'], ['xp_badges_enabled', t('XP & badges'), 'checkbox'], ['leaderboards_enabled', t('Leaderboards'), 'checkbox']],
				ai: [['ai_master_enabled', t('AI assist master'), 'checkbox'], ['ai_user_daily_cap', t('AI daily cap per user'), 'number'], ['ai_instance_daily_budget', t('AI daily budget (instance)'), 'number']],
				privacy: [['response_retention_months', t('Response retention'), 'select'], ['anon_retention_months', t('Anonymous retention (months)'), 'number'], ['flag_daily_cap', t('Flag daily cap'), 'number']],
				integrations: [['pack_max_questions', t('Pack max questions'), 'number'], ['exam_grace_seconds', t('Exam grace seconds'), 'number']]
			};
			(map[section] || []).forEach(function (f) {
				var key = f[0];
				if (key === 'response_retention_months') {
					var retention = el('select', { id: 'lrc-set-response_retention_months', name: 'response_retention_months', class: 'lrc-select' }, [
						el('option', { value: '0', text: t('Keep all') }),
						el('option', { value: '24', text: t('24 months') }),
						el('option', { value: '60', text: t('60 months') }),
						el('option', { value: '120', text: t('120 months') })
					]);
					retention.value = String(tog.response_retention_months || 0);
					fields.push(el('div', { class: 'lrc-field' }, [
						el('label', { class: 'lrc-label', 'for': 'lrc-set-response_retention_months', text: f[1] }),
						retention,
						el('p', { class: 'lrc-form-help', text: helpText(key) })
					]));
				} else if (key === 'editor_default') {
					var select = el('select', { id: 'lrc-set-editor_default', name: 'editor_default', class: 'lrc-select' }, [
						el('option', { value: 'rich', text: t('Rich text') }),
						el('option', { value: 'markdown', text: t('Markdown') })
					]);
					select.value = tog.editor_default === 'markdown' ? 'markdown' : 'rich';
					fields.push(el('div', { class: 'lrc-field' }, [
						el('label', { class: 'lrc-label', 'for': 'lrc-set-editor_default', text: f[1] }),
						select,
						el('p', { class: 'lrc-form-help', text: helpText(key) })
					]));
				} else {
					fields.push(field(f[1], key, f[2], tog[key]));
				}
			});
			// §12.5.3 enable-acknowledgement: shown only while no ack is
			// recorded — the server requires it to switch the master on.
			if (section === 'ai' && !tog.ai_ack_recorded) {
				fields.push(el('p', { class: 'lrc-note', text: t('Content you select is sent to the configured AI provider. Enabling AI assist requires acknowledging this notice.') }));
				fields.push(field(t('I acknowledge the AI data-protection notice'), 'ai_acknowledge', 'checkbox', false));
			}
			var save2 = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Save settings') });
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
		if (section === 'general') {
			var sharePanel = el('section', { class: 'lrc-settings-public-shares' });
			var shareHost = el('div');
			var revokeAll = el('button', { class: 'lrc-btn lrc-btn--danger', type: 'button', text: t('Revoke all public practice links') });
			sharePanel.appendChild(el('h2', { class: 'lrc-section-title', text: t('Public practice links') }));
			sharePanel.appendChild(el('p', { class: 'lrc-form-help', text: t('Review anonymous practice-link usage and revoke links when abuse appears.') }));
			sharePanel.appendChild(shareHost);
			sharePanel.appendChild(revokeAll);
			root.appendChild(sharePanel);

			function renderShareStats(shares) {
				shareHost.textContent = '';
				if (!shares.length) {
					shareHost.appendChild(el('p', { class: 'lrc-empty-state__text', text: t('No public practice links exist yet.') }));
					return;
				}
				var tbl = el('table', { class: 'lrc-table lrc-table--cards', 'data-lrc-list': 'public-shares' });
				tbl.appendChild(el('thead', {}, [el('tr', {}, [
					el('th', { text: t('Link') }), el('th', { text: t('Starts') }), el('th', { text: t('Answers') }), el('th', { text: t('Status') })
				])]));
				var tbody = el('tbody');
				shares.forEach(function (share) {
					var label = share.label || (t('Pool') + ' #' + share.pool_id);
					tbody.appendChild(el('tr', {}, [
						el('td', { 'data-cell': t('Link'), text: label }),
						el('td', { 'data-cell': t('Starts'), text: String(share.starts || 0) }),
						el('td', { 'data-cell': t('Answers'), text: String(share.submits || 0) }),
						el('td', { 'data-cell': t('Status'), text: share.active ? t('Active') : t('Revoked') })
					]));
				});
				tbl.appendChild(tbody);
				shareHost.appendChild(el('div', { class: 'lrc-table-wrap' }, [tbl]));
			}

			function loadShareStats() {
				shareHost.textContent = '';
				shareHost.appendChild(el('p', { class: 'lrc-form-help', text: t('Loading public practice links…') }));
				LRC.api('/admin/public-shares').then(function (res) {
					renderShareStats(res.shares || []);
				}).catch(function (e) {
					shareHost.textContent = '';
					var retry = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: t('Retry') });
					retry.addEventListener('click', loadShareStats);
					shareHost.appendChild(el('div', { class: 'lrc-callout lrc-callout--error', role: 'alert' }, [
						el('p', { class: 'lrc-callout__title', text: t('Public practice-link statistics could not be loaded.') }),
						el('p', { text: t('Check your connection and try again.') }),
						retry
					]));
				});
			}

			revokeAll.addEventListener('click', function () {
				LRC.confirmDialog(
					t('Revoke all public practice links?'),
					t('Every active public practice link on this instance will stop accepting new visitors. This cannot be undone.'),
					{ confirmLabel: t('Revoke all'), danger: true }
				).then(function (ok) {
					if (!ok) return;
					revokeAll.disabled = true;
					LRC.api('/admin/public-shares/revoke-all', { method: 'POST', json: { confirm: true } }).then(function (res) {
						LRC.toast(t('Revoked') + ': ' + (res.revoked || 0), 'success');
						loadShareStats();
					}).catch(LRC.handleError).finally(function () { revokeAll.disabled = false; });
				});
			});
			loadShareStats();
		}
	}).catch(LRC.handleError);
})();
