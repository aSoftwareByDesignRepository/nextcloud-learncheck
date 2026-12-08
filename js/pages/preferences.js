(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var root = document.getElementById('lrc-preferences-root');
	if (!root) return;

	var state = {};
	var statusText = null;
	var retryButton = null;
	var goalInput = null;
	var goalError = null;
	var saveInFlight = false;
	var saveQueued = false;
	var saveTimer = null;

	function inverse(value) { return value === '1' ? '0' : '1'; }

	function setStatus(kind, message) {
		if (!statusText) return;
		statusText.textContent = message;
		statusText.className = 'lrc-prefs-status lrc-prefs-status--' + kind;
		if (retryButton) retryButton.hidden = kind !== 'error';
	}

	function section(id, title, text, children) {
		return el('section', { class: 'lrc-card lrc-pref-section', 'aria-labelledby': id }, [
			el('div', { class: 'lrc-pref-section__head' }, [
				el('h2', { id: id, class: 'lrc-pref-section__title', text: title }),
				el('p', { class: 'lrc-pref-section__text', text: text })
			])
		].concat(children));
	}

	function choiceCards(name, legend, options, value) {
		var fieldset = el('fieldset', { class: 'lrc-pref-choice-group' });
		fieldset.appendChild(el('legend', { text: legend }));
		var grid = el('div', { class: 'lrc-choice-cards' });
		options.forEach(function (option) {
			var input = el('input', { type: 'radio', name: name, value: option.value });
			input.checked = option.value === value;
			grid.appendChild(el('label', { class: 'lrc-choice-card' }, [
				input,
				el('span', { class: 'lrc-choice-card__copy' }, [
					el('span', { class: 'lrc-choice-card__title', text: option.title }),
					el('span', { class: 'lrc-choice-card__hint', text: option.hint })
				])
			]));
		});
		fieldset.appendChild(grid);
		return fieldset;
	}

	function switchRow(name, title, hint, checked) {
		var id = 'lrc-pref-' + name;
		var input = el('input', { type: 'checkbox', id: id, name: name, class: 'lrc-switch-field__input' });
		input.checked = checked;
		return el('div', { class: 'lrc-switch-field lrc-pref-switch' }, [
			input,
			el('label', { class: 'lrc-switch-field__label', 'for': id }, [
				el('span', { class: 'lrc-switch-field__track', 'aria-hidden': 'true' }),
				el('span', { class: 'lrc-switch-field__text' }, [
					title,
					el('span', { class: 'lrc-switch-field__hint', text: hint })
				])
			])
		]);
	}

	function goalIsValid() {
		if (!goalInput) return false;
		var raw = goalInput.value.trim();
		var value = raw === '' ? NaN : Number(raw);
		var valid = Number.isInteger(value) && value >= 1 && value <= 200;
		goalInput.setAttribute('aria-invalid', valid ? 'false' : 'true');
		if (goalError) {
			goalError.hidden = valid;
			goalError.textContent = valid ? '' : t('Choose a whole number from 1 to 200.');
		}
		return valid;
	}

	function collect() {
		var srs = root.querySelector('input[name="srs_engine"]:checked');
		var editor = root.querySelector('input[name="editor_mode"]:checked');
		var showXp = root.querySelector('[name="show_xp"]').checked;
		var showStreaks = root.querySelector('[name="show_streaks"]').checked;
		return {
			srs_engine: srs ? srs.value : (state.srs_engine || 'leitner'),
			editor_mode: editor ? editor.value : (state.editor_mode || 'auto'),
			daily_goal: goalInput ? goalInput.value.trim() : (state.daily_goal || '10'),
			confidence_capture: root.querySelector('[name="confidence_capture"]').checked ? '1' : '0',
			gamification_off: (!showXp && !showStreaks) ? '1' : '0',
			xp_opt_out: inverse(showXp ? '1' : '0'),
			streaks_opt_out: inverse(showStreaks ? '1' : '0'),
			accessibility_large_text: root.querySelector('[name="accessibility_large_text"]').checked ? '1' : '0',
			accessibility_reduced_motion: root.querySelector('[name="accessibility_reduced_motion"]').checked ? '1' : '0',
			low_load: root.querySelector('[name="low_load"]').checked ? '1' : '0'
		};
	}

	function applyAccessibility(payload) {
		LRC.boot.preferences = LRC.boot.preferences || {};
		LRC.boot.preferences.accessibility_large_text = payload.accessibility_large_text;
		LRC.boot.preferences.accessibility_reduced_motion = payload.accessibility_reduced_motion;
		if (LRC.applyAccessibilityPreferences) LRC.applyAccessibilityPreferences();
	}

	function saveNow() {
		if (!goalIsValid()) {
			setStatus('error', t('Fix the daily goal before it can be saved.'));
			return;
		}
		if (saveInFlight) {
			saveQueued = true;
			return;
		}
		saveInFlight = true;
		var payload = collect();
		setStatus('saving', t('Saving…'));
		LRC.api('/me/preferences', { method: 'PUT', json: { preferences: payload } }).then(function (r) {
			state = Object.assign({}, state, r.preferences || {});
			applyAccessibility(state);
			setStatus('saved', t('Saved'));
		}).catch(function (e) {
			setStatus('error', (e && e.message) || t('Preferences could not be saved'));
		}).finally(function () {
			saveInFlight = false;
			if (saveQueued) {
				saveQueued = false;
				saveNow();
			}
		});
	}

	function scheduleSave() {
		window.clearTimeout(saveTimer);
		saveTimer = window.setTimeout(saveNow, 500);
	}

	function wireAutosave() {
		root.addEventListener('change', function (ev) {
			if (!ev.target || !ev.target.closest('.lrc-preferences__form')) return;
			if (ev.target === goalInput) {
				if (goalIsValid()) saveNow();
				return;
			}
			saveNow();
		});
		if (goalInput) {
			goalInput.addEventListener('input', function () {
				if (goalIsValid()) scheduleSave();
			});
		}
		if (retryButton) retryButton.addEventListener('click', saveNow);
	}

	function render(prefs) {
		state = Object.assign({}, prefs);
		root.textContent = '';
		var form = el('div', { class: 'lrc-preferences__form' });

		statusText = el('span', { class: 'lrc-prefs-status', role: 'status', 'aria-live': 'polite', text: t('Changes save automatically') });
		retryButton = el('button', { type: 'button', class: 'lrc-btn lrc-btn--secondary', text: t('Retry saving'), hidden: true });
		form.appendChild(el('div', { class: 'lrc-prefs-intro' }, [
			el('div', { class: 'lrc-prefs-intro__copy' }, [
				el('h2', { class: 'lrc-prefs-intro__title', text: t('Make learning feel right') }),
				el('p', { class: 'lrc-prefs-intro__text', text: t('Choose a realistic goal, how reviews behave, and what motivation you want to see.') })
			]),
			el('div', { class: 'lrc-prefs-intro__status' }, [statusText, retryButton])
		]));

		var goalHintId = 'lrc-pref-goal-hint';
		goalError = el('p', { class: 'lrc-field-error', id: 'lrc-pref-goal-error', hidden: true });
		goalInput = el('input', {
			id: 'lrc-pref-goal',
			name: 'daily_goal',
			type: 'number',
			min: '1',
			max: '200',
			step: '1',
			inputmode: 'numeric',
			value: state.daily_goal || '10',
			class: 'lrc-input lrc-pref-goal-input',
			'aria-describedby': goalHintId + ' lrc-pref-goal-error'
		});
		form.appendChild(section('lrc-pref-routine-title', t('Your routine'), t('Small, repeatable practice beats heroic plans.'), [
			el('div', { class: 'lrc-field lrc-pref-goal-field' }, [
				el('label', { class: 'lrc-label', 'for': 'lrc-pref-goal', text: t('Daily XP goal') }),
				goalInput,
				el('p', { class: 'lrc-form-help', id: goalHintId, text: t('Choose 1–200 XP per day. Ten is a good start.') }),
				goalError
			]),
			choiceCards('srs_engine', t('Review timing'), [
				{ value: 'leitner', title: t('Simple review'), hint: t('Predictable intervals that are easy to understand.') },
				{ value: 'fsrs', title: t('Adaptive review'), hint: t('Adjusts timing based on how well you remember.') }
			], state.srs_engine || 'leitner')
		]));

		form.appendChild(section('lrc-pref-authoring-title', t('Authoring'), t('Choose how lesson editing starts for you. You can switch modes inside each lesson at any time.'), [
			choiceCards('editor_mode', t('Lesson editor'), [
				{ value: 'auto', title: t('Automatic'), hint: t('Use the instance default recommended by your administrator.') },
				{ value: 'rich', title: t('Rich text'), hint: t('Formatting buttons and visual editing with markdown stored underneath.') },
				{ value: 'markdown', title: t('Markdown'), hint: t('Direct markdown editing for full control and advanced content.') }
			], state.editor_mode || 'auto')
		]));

		var masterGamificationOff = state.gamification_off === '1';
		form.appendChild(section('lrc-pref-privacy-title', t('Motivation and privacy'), t('You control what is collected and shown. Turning something off here does not affect course completion.'), [
			el('div', { class: 'lrc-pref-switch-list' }, [
				switchRow('show_xp', t('Show XP and badges'), t('When off, LearnCheck stops awarding XP points and hides badges.'), !masterGamificationOff && state.xp_opt_out !== '1'),
				switchRow('show_streaks', t('Show streaks'), t('When off, LearnCheck stops counting consecutive learning days.'), !masterGamificationOff && state.streaks_opt_out !== '1'),
				switchRow('confidence_capture', t('Ask how confident I feel'), t('Short confidence questions help LearnCheck separate lucky guesses from secure knowledge.'), state.confidence_capture !== '0')
			])
		]));

		form.appendChild(section('lrc-pref-access-title', t('Accessibility'), t('These choices apply across LearnCheck for your account.'), [
			el('div', { class: 'lrc-pref-switch-list' }, [
				switchRow('accessibility_large_text', t('Use larger text'), t('Increases text size inside LearnCheck pages.'), state.accessibility_large_text === '1'),
				switchRow('accessibility_reduced_motion', t('Reduce motion'), t('Turns off non-essential animation and movement.'), state.accessibility_reduced_motion === '1'),
				switchRow('low_load', t('Simplify practice'), t('Removes points, streaks and extra questions so practice stays calm and focused.'), state.low_load === '1')
			])
		]));

		root.appendChild(form);
		wireAutosave();
	}

	function renderLoadError(e) {
		root.textContent = '';
		var retry = el('button', { type: 'button', class: 'lrc-btn lrc-btn--primary', text: t('Try again') });
		retry.addEventListener('click', load);
		root.appendChild(el('div', { class: 'lrc-card' }, [
			el('div', { class: 'lrc-empty-state lrc-empty-state--error', role: 'alert' }, [
				el('p', { class: 'lrc-empty-state__title', text: t('Preferences could not be loaded') }),
				el('p', { class: 'lrc-empty-state__text', text: (e && e.message) || t('Unexpected error') }),
				retry
			])
		]));
	}

	function load() {
		LRC.api('/me/preferences').then(function (r) {
			render(r.preferences || {});
		}).catch(renderLoadError);
	}

	load();
})();
