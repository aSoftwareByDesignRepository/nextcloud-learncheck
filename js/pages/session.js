(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var root = document.querySelector('.lrc-session');
	if (!root) return;
	var attemptId = root.dataset.attemptId;
	var state = {
		questions: [], idx: 0, done: false, answered: false, answering: false,
		feedback: null, finishing: false, timerIv: null, announced: {},
		questionStartedAt: Date.now(), loadError: null,
		confidence: null, recall: null, recallRevealed: false,
		confidenceEnabled: false, recallFirst: false
	};

	function text(v) {
		return (v === null || v === undefined) ? '' : String(v);
	}

	function uuid(prefix) {
		if (window.crypto && crypto.randomUUID) {
			return (prefix + '-' + crypto.randomUUID().replace(/-/g, '')).slice(0, 64);
		}
		return (prefix + '-' + Date.now() + '-' + Math.random().toString(36).slice(2)).slice(0, 64);
	}

	function optionText(q, id) {
		var opts = (q.payload && q.payload.options) || [];
		for (var i = 0; i < opts.length; i++) {
			if (String(opts[i].id) === String(id)) return text(opts[i].text || opts[i].id);
		}
		return text(id);
	}

	function fmtAnswer(q, answer) {
		if (answer === null || answer === undefined || answer === '') return t('No answer submitted');
		if (q.type === 'single') return optionText(q, answer);
		if (q.type === 'multi') {
			return (Array.isArray(answer) ? answer : [answer]).map(function (id) { return optionText(q, id); }).join(', ') || t('No answer submitted');
		}
		if (q.type === 'truefalse') {
			var v = answer;
			if (typeof v === 'string') v = v.toLowerCase() === 'true' || v === '1' || v.toLowerCase() === 'yes';
			return v ? t('True') : t('False');
		}
		if (q.type === 'ordering') {
			return (Array.isArray(answer) ? answer : [answer]).map(text).join(' → ');
		}
		if (typeof answer === 'object') return text(answer.text !== undefined ? answer.text : answer.value);
		return text(answer);
	}

	function fmtCorrect(q) {
		var c = q.correct_answer;
		if (c === null || c === undefined) return t('Not available');
		if (q.type === 'single') return optionText(q, c);
		if (q.type === 'multi') return (Array.isArray(c) ? c : [c]).map(function (id) { return optionText(q, id); }).join(', ');
		if (q.type === 'truefalse') return c ? t('True') : t('False');
		if (q.type === 'freetext') return (Array.isArray(c) ? c : [c]).map(text).join(', ');
		if (q.type === 'numeric' && typeof c === 'object') return text(c.value);
		if (q.type === 'ordering') return (Array.isArray(c) ? c : [c]).map(text).join(' → ');
		return text(c);
	}

	function clearValidation() {
		var old = document.querySelector('[data-lrc-session-local-error]');
		if (old) old.remove();
	}

	function showValidation(message, input) {
		clearValidation();
		if (input) LRC.markFieldError(input, message);
		var box = el('div', {
			class: 'lrc-callout lrc-callout--warning', role: 'alert',
			'data-lrc-session-local-error': '1'
		}, [el('p', { class: 'lrc-callout__title', text: message })]);
		var form = document.getElementById('lrc-session-form');
		if (form) form.appendChild(box);
		if (input) input.focus();
	}

	function setControlsDisabled(disabled) {
		var form = document.getElementById('lrc-session-form');
		if (!form) return;
		Array.prototype.forEach.call(form.querySelectorAll('input,textarea,button'), function (c) { c.disabled = disabled; });
		var nav = document.getElementById('lrc-session-nav');
		if (nav) Array.prototype.forEach.call(nav.querySelectorAll('button'), function (b) { b.disabled = disabled; });
	}

	function choiceLegend(q) {
		if (q.type === 'multi') return t('Choose every correct answer');
		if (q.type === 'truefalse') return t('Choose true or false');
		return t('Choose one answer');
	}

	function buildChoices(q) {
		var opts = q.type === 'truefalse'
			? [{ id: 'true', text: t('True') }, { id: 'false', text: t('False') }]
			: ((q.payload && q.payload.options) || []);
		var inputType = q.type === 'multi' ? 'checkbox' : 'radio';
		var fs = el('fieldset', { class: 'lrc-fieldset' });
		fs.appendChild(el('legend', { text: choiceLegend(q) }));
		opts.forEach(function (o, i) {
			var id = 'lrc-answer-' + state.idx + '-' + i;
			var input = el('input', {
				type: inputType, name: 'lrc-answer-' + state.idx, value: o.id, id: id,
				disabled: state.answering || state.answered
			});
			if (q.type !== 'multi') {
				input.addEventListener('change', function () { submitAnswer(); });
			}
			fs.appendChild(el('label', { class: 'lrc-option', 'for': id }, [
				input, el('span', { text: text(o.text || o.id) })
			]));
		});
		return fs;
	}

	function buildTextAnswer(q) {
		var id = 'lrc-answer-text-' + state.idx;
		var label = el('label', { class: 'lrc-label', 'for': id, text: q.type === 'numeric' ? t('Numeric answer') : t('Your answer') });
		var input;
		if (q.type === 'freetext') {
			input = el('textarea', { class: 'lrc-textarea', id: id, name: 'lrc-answer-text', rows: '4', required: 'required' });
		} else {
			input = el('input', {
				class: 'lrc-input', id: id, type: 'text', inputmode: 'decimal', autocomplete: 'off',
				name: 'lrc-answer-text', required: 'required'
			});
		}
		input.disabled = state.answering || state.answered;
		input.addEventListener('input', function () { LRC.clearFieldError(input); clearValidation(); });
		return el('div', { class: 'lrc-field' }, [label, input]);
	}

	function refreshOrderingButtons(ol) {
		Array.prototype.forEach.call(ol.children, function (li, i) {
			var up = li.querySelector('[data-move="up"]');
			var down = li.querySelector('[data-move="down"]');
			if (up) up.disabled = state.answering || state.answered || i === 0;
			if (down) down.disabled = state.answering || state.answered || i === ol.children.length - 1;
		});
	}

	function buildOrdering(q) {
		var fs = el('fieldset', { class: 'lrc-fieldset' });
		fs.appendChild(el('legend', { text: t('Put the items in the correct order') }));
		var live = el('p', { class: 'lrc-sr-only', role: 'status', 'aria-live': 'polite' });
		var ol = el('ol', { class: 'lrc-ordering' });
		var items = ((q.payload && q.payload.items) || []).map(text);
		items.forEach(function (item) {
			var li = el('li', { class: 'lrc-ordering__item', 'data-item': item });
			var label = el('span', { text: item });
			var up = el('button', {
				class: 'lrc-btn lrc-btn--ghost lrc-btn--sm', type: 'button', 'data-move': 'up',
				'aria-label': t('Move up') + ': ' + item, text: t('Up')
			});
			var down = el('button', {
				class: 'lrc-btn lrc-btn--ghost lrc-btn--sm', type: 'button', 'data-move': 'down',
				'aria-label': t('Move down') + ': ' + item, text: t('Down')
			});
			up.addEventListener('click', function () { moveOrdering(ol, li, -1, live); });
			down.addEventListener('click', function () { moveOrdering(ol, li, 1, live); });
			li.appendChild(label); li.appendChild(up); li.appendChild(down);
			ol.appendChild(li);
		});
		refreshOrderingButtons(ol);
		fs.appendChild(ol);
		fs.appendChild(el('p', { class: 'lrc-hint', text: t('Use the Up and Down buttons to arrange the items, then check your answer.') }));
		fs.appendChild(live);
		return fs;
	}

	function moveOrdering(ol, li, dir, live) {
		if (state.answering || state.answered) return;
		if (dir < 0 && li.previousElementSibling) ol.insertBefore(li, li.previousElementSibling);
		if (dir > 0 && li.nextElementSibling) ol.insertBefore(li.nextElementSibling, li);
		refreshOrderingButtons(ol);
		var pos = Array.prototype.indexOf.call(ol.children, li) + 1;
		live.textContent = t('Moved to position') + ' ' + pos;
		var btn = li.querySelector(dir < 0 ? '[data-move="up"]' : '[data-move="down"]');
		if (btn && !btn.disabled) btn.focus();
	}

	function appLink(path) {
		if (!path) return '#';
		var prefix = '/apps/learncheck';
		if (String(path).indexOf(prefix) === 0) return LRC.appBase() + String(path).slice(prefix.length);
		return path;
	}

	function remediationView(remediation) {
		if (!remediation || !remediation.objective) return null;
		var children = [
			el('p', { class: 'lrc-callout__title', text: t('Targeted next step') }),
			el('p', { text: remediation.objective.title || t('Review this objective') })
		];
		var actions = el('div', { class: 'lrc-actions' });
		if (remediation.practice_deeplink) {
			actions.appendChild(el('a', { class: 'lrc-btn lrc-btn--primary', href: appLink(remediation.practice_deeplink), text: t('Practice this objective'), 'data-remediation-action': 'practice' }));
		}
		if (remediation.lesson_module_id) {
			actions.appendChild(el('a', { class: 'lrc-btn lrc-btn--ghost', href: LRC.appBase() + '/course/' + (remediation.course_id || '') + '#module-' + remediation.lesson_module_id, text: t('Open the lesson') }));
		}
		if (actions.children.length) children.push(actions);
		return el('div', { class: 'lrc-callout lrc-callout--info lrc-remediation' }, children);
	}

	function optionFeedbackList(rows) {
		if (!Array.isArray(rows) || !rows.length) return null;
		var list = el('div', { class: 'lrc-option-feedback' });
		rows.forEach(function (row) {
			if (!row || (!row.feedback && !(row.misconception && row.misconception.title))) return;
			var bits = [];
			if (row.misconception && row.misconception.title) {
				bits.push(el('p', { class: 'lrc-option-feedback__misconception', text: row.misconception.title }));
			}
			if (row.feedback) bits.push(el('p', { text: row.feedback }));
			if (bits.length) list.appendChild(el('div', { class: 'lrc-option-feedback__item' }, bits));
		});
		return list.children.length ? list : null;
	}

	function learningHelpButton(responseId, source) {
		if (!responseId) return null;
		var btn = el('button', { class: 'lrc-btn lrc-btn--ghost lrc-btn--sm', type: 'button', text: t('I do not understand this explanation'), 'data-learning-help': source || 'immediate' });
		btn.addEventListener('click', function () {
			btn.disabled = true;
			LRC.api('/responses/' + responseId + '/learning-help', { method: 'POST', json: { source: source || 'immediate' } })
				.then(function () {
					btn.textContent = t('Learning help noted');
					LRC.toast(t('Learning help noted. Your answer history was not changed.'), 'success');
				})
				.catch(function (e) {
					btn.disabled = false;
					LRC.handleError(e);
				});
		});
		return btn;
	}

	function feedbackView() {
		var r = state.feedback;
		if (!r) return null;
		var kind = 'info', title = t('Answer saved');
		if (r.correct === true) { kind = 'success'; title = t('Correct'); }
		else if (r.correct === false) { kind = 'warning'; title = t('Not quite'); }
		else if (r.needs_review) { title = t('Answer sent for review'); }
		else if (r.feedback_deferred) { title = t('Answer saved — feedback is available after submission'); }
		var box = el('div', { class: 'lrc-callout lrc-callout--' + kind, role: 'status', 'aria-live': 'polite' });
		box.appendChild(el('p', { class: 'lrc-callout__title', text: title }));
		if (r.explanation) box.appendChild(el('p', { text: r.explanation }));
		if (r.mnemonic) box.appendChild(el('p', { class: 'lrc-hint', text: r.mnemonic }));
		var optionFeedback = optionFeedbackList(r.option_feedback);
		if (optionFeedback) box.appendChild(optionFeedback);
		var remediation = remediationView(r.remediation);
		if (remediation) box.appendChild(remediation);
		if (!r.feedback_deferred) {
			var help = learningHelpButton(r.response_id, 'immediate');
			if (help) box.appendChild(el('div', { class: 'lrc-actions' }, [help]));
		}
		return box;
	}

	function confidenceView() {
		if (!state.confidenceEnabled) return null;
		var fs = el('fieldset', { class: 'lrc-confidence' });
		fs.appendChild(el('legend', { class: 'lrc-confidence__legend', text: t('How confident are you?') }));
		fs.appendChild(el('p', { class: 'lrc-hint', text: t('Optional — skip if you prefer.') }));
		var row = el('div', { class: 'lrc-confidence__row' });
		[
			[0, t('Guessing')],
			[1, t('Unsure')],
			[2, t('Sure')]
		].forEach(function (pair) {
			var value = pair[0];
			var selected = state.confidence === value;
			var btn = el('button', {
				class: 'lrc-confidence__chip' + (selected ? ' is-selected' : ''),
				type: 'button',
				'aria-pressed': selected ? 'true' : 'false',
				text: pair[1]
			});
			btn.addEventListener('click', function () {
				state.confidence = state.confidence === value ? null : value;
				Array.prototype.forEach.call(row.children, function (chip, i) {
					var on = state.confidence === [0, 1, 2][i];
					chip.classList.toggle('is-selected', on);
					chip.setAttribute('aria-pressed', on ? 'true' : 'false');
				});
			});
			row.appendChild(btn);
		});
		fs.appendChild(row);
		return fs;
	}

	function recallPanel(q) {
		var sid = 'lrc-recall-' + state.idx;
		var section = el('section', { class: 'lrc-recall', 'aria-labelledby': sid });
		section.appendChild(el('h3', { class: 'lrc-recall__title', id: sid, text: t('Commit to an answer before seeing the options') }));
		section.appendChild(el('p', { class: 'lrc-hint', text: t('Say or type your answer first. The options stay hidden until you are ready.') }));
		var inputId = sid + '-text';
		section.appendChild(el('label', { class: 'lrc-label', 'for': inputId, text: t('Optional: type your recall attempt') }));
		var input = el('input', {
			class: 'lrc-input', id: inputId, type: 'text', autocomplete: 'off',
			placeholder: t('Your recall attempt (optional)')
		});
		section.appendChild(input);
		var actions = el('div', { class: 'lrc-recall__actions' });
		var commit = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('I have an answer') });
		commit.addEventListener('click', function () {
			var typed = text(input.value).trim();
			// Raw typed recall is never sent or persisted for non-freetext
			// questions (FM-05): only the mode/commit flags travel.
			state.recall = {
				mode: typed !== '' ? 'typed_recall' : 'mental_commit',
				committed: true,
				options_revealed: true
			};
			state.recallRevealed = true;
			render();
		});
		var reveal = el('button', { class: 'lrc-btn lrc-btn--ghost', type: 'button', text: t('Show options without committing') });
		reveal.addEventListener('click', function () {
			state.recall = { mode: 'reveal_without_commit', committed: false, options_revealed: true };
			state.recallRevealed = true;
			render();
		});
		actions.appendChild(commit);
		actions.appendChild(reveal);
		section.appendChild(actions);
		return section;
	}

	function render() {
		var qHost = document.getElementById('lrc-session-question');
		var nav = document.getElementById('lrc-session-nav');
		var status = document.getElementById('lrc-session-status');
		if (state.done) return;
		var q = state.questions[state.idx];
		qHost.hidden = false; nav.hidden = false;
		qHost.textContent = ''; nav.textContent = '';
		clearValidation();
		if (!q) {
			status.textContent = '';
			qHost.appendChild(el('div', { class: 'lrc-empty-state' }, [
				el('h2', { class: 'lrc-empty-state__title', text: t('No questions') }),
				el('p', { class: 'lrc-empty-state__text', text: t('This session does not contain any questions.') })
			]));
			return;
		}
		status.textContent = t('Question') + ' ' + (state.idx + 1) + ' / ' + state.questions.length;
		var heading = el('h2', { class: 'lrc-question__stem', text: q.stem, tabindex: '-1' });
		qHost.appendChild(heading);
		var recallGate = q.recall_first === true && !state.recallRevealed && !state.answered;
		if (recallGate) {
			qHost.appendChild(recallPanel(q));
		} else {
			var form = el('form', { class: 'lrc-question__form', id: 'lrc-session-form' });
			form.addEventListener('submit', function (ev) { ev.preventDefault(); submitAnswer(); });
			var confidence = confidenceView();
			if (confidence) form.appendChild(confidence);
			if (q.type === 'single' || q.type === 'multi' || q.type === 'truefalse') form.appendChild(buildChoices(q));
			else if (q.type === 'numeric' || q.type === 'freetext') form.appendChild(buildTextAnswer(q));
			else if (q.type === 'ordering') form.appendChild(buildOrdering(q));
			else form.appendChild(el('p', { class: 'lrc-callout lrc-callout--warning', text: t('This question type is not supported here.') }));
			qHost.appendChild(form);
			if (q.recall_first === true && state.recallRevealed && !state.answered) {
				qHost.appendChild(el('p', {
					class: 'lrc-sr-only', role: 'status', 'aria-live': 'polite',
					text: t('Options revealed')
				}));
				setTimeout(function () {
					var first = form.querySelector('input, textarea, .lrc-ordering__item button');
					if (first) first.focus();
				}, 0);
			}
		}
		var fb = feedbackView();
		if (fb) qHost.appendChild(fb);

		var flagBtn = el('button', {
			class: 'lrc-btn lrc-btn--ghost', type: 'button',
			text: q._flagged ? t('Question reported') : t('Report this question'),
			disabled: state.answering || q._flagged === true,
			'aria-label': t('Report this question') + ': ' + q.stem
		});
		flagBtn.addEventListener('click', function () { reportQuestion(q, flagBtn); });
		nav.appendChild(flagBtn);

		if (!state.answered && !recallGate) {
			if (q.type !== 'single' && q.type !== 'truefalse') {
				var check = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'submit', form: 'lrc-session-form', text: t('Check answer'), disabled: state.answering });
				nav.appendChild(check);
			} else {
				nav.appendChild(el('p', { class: 'lrc-hint', text: t('Tap an answer to check it.') }));
			}
		} else {
			var last = state.idx >= state.questions.length - 1;
			var next = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: last ? t('Finish and review') : t('Next question') });
			next.addEventListener('click', function () {
				if (last) finish();
				else {
					state.idx++; state.answered = false; state.feedback = null; state.questionStartedAt = Date.now();
					state.confidence = null; state.recall = null; state.recallRevealed = false;
					render();
				}
			});
			nav.appendChild(next);
			setTimeout(function () { next.focus(); }, 0);
		}
	}

	function collectAnswer() {
		var q = state.questions[state.idx];
		var form = document.getElementById('lrc-session-form');
		if (!form) return { valid: false, message: t('The answer form is not available.') };
		if (q.type === 'single') {
			var c = form.querySelector('input[type="radio"]:checked');
			return c ? { valid: true, answer: c.value } : { valid: false, message: t('Pick an answer first') };
		}
		if (q.type === 'multi') {
			var selected = Array.prototype.map.call(form.querySelectorAll('input[type="checkbox"]:checked'), function (i) { return i.value; });
			return selected.length ? { valid: true, answer: selected } : { valid: false, message: t('Pick at least one answer') };
		}
		if (q.type === 'truefalse') {
			var tf = form.querySelector('input[type="radio"]:checked');
			return tf ? { valid: true, answer: tf.value === 'true' } : { valid: false, message: t('Pick true or false first') };
		}
		if (q.type === 'numeric' || q.type === 'freetext') {
			var input = form.querySelector('[name="lrc-answer-text"]');
			var val = input ? input.value.trim() : '';
			return val !== '' ? { valid: true, answer: { text: val } } : { valid: false, message: t('Enter an answer first'), input: input };
		}
		if (q.type === 'ordering') {
			var items = Array.prototype.map.call(form.querySelectorAll('.lrc-ordering__item'), function (li) { return li.dataset.item; });
			return items.length ? { valid: true, answer: items } : { valid: false, message: t('There are no ordering items to submit') };
		}
		return { valid: false, message: t('This question type is not supported here.') };
	}

	function submitAnswer() {
		var q = state.questions[state.idx];
		if (!q || state.answering || state.answered || state.done) return;
		var collected = collectAnswer();
		if (!collected.valid) { showValidation(collected.message, collected.input); return; }
		if (!q._uuid) q._uuid = uuid('resp');
		state.answering = true;
		clearValidation();
		setControlsDisabled(true);
		var payload = {
			question_id: q.question_id,
			answer: collected.answer,
			client_uuid: q._uuid,
			elapsed_ms: Math.max(0, Date.now() - state.questionStartedAt)
		};
		if (state.confidence !== null) payload.confidence = state.confidence;
		if (state.recall) payload.recall = state.recall;
		LRC.api('/attempts/' + attemptId + '/responses', {
			method: 'POST',
			json: payload
		}).then(function (r) {
			state.answering = false;
			state.answered = true;
			state.feedback = r || {};
			render();
		}).catch(function (e) {
			state.answering = false;
			setControlsDisabled(false);
			LRC.handleError(e);
		});
	}

	function reportQuestion(q, btn) {
		if (!LRC.inputDialog) return;
		LRC.inputDialog(t('Report this question'), t('What is wrong with this question?'), {
			submitLabel: t('Send report'),
			placeholder: t('For example: wrong answer, typo, unclear wording')
		}).then(function (reason) {
			if (!reason) return;
			btn.disabled = true;
			LRC.api('/questions/' + q.question_id + '/flag', { method: 'POST', json: { reason: reason } })
				.then(function () {
					q._flagged = true;
					btn.textContent = t('Question reported');
					LRC.toast(t('Thank you — the question was reported.'), 'success');
				})
				.catch(function (e) { btn.disabled = false; LRC.handleError(e); });
		});
	}

	function finish() {
		if (state.finishing) return;
		state.finishing = true;
		var learningDebrief = null;
		LRC.api('/attempts/' + attemptId + '/submit', { method: 'POST', json: {} })
			.then(function (submitResult) {
				learningDebrief = (submitResult && submitResult.learning_debrief) || null;
				return LRC.api('/attempts/' + attemptId);
			})
			.then(function (r) {
				state.finishing = false;
				state.done = true;
				stopTimer();
				renderResult(r.attempt || {}, (r.attempt && r.attempt.questions) || [], null, learningDebrief);
			})
			.catch(function (e) {
				state.finishing = false;
				LRC.handleError(e);
			});
	}

	function resultBadge(q) {
		var r = q.response;
		if (!r) return el('span', { class: 'lrc-badge lrc-badge--neutral' }, [el('span', { class: 'lrc-badge__dot' }), textNode(t('Unanswered'))]);
		if (r.needs_review) return el('span', { class: 'lrc-badge lrc-badge--warn' }, [el('span', { class: 'lrc-badge__dot' }), textNode(t('Needs review'))]);
		if (r.correct === 1 || r.correct === true) return el('span', { class: 'lrc-badge lrc-badge--success' }, [el('span', { class: 'lrc-badge__dot' }), textNode(t('Correct'))]);
		return el('span', { class: 'lrc-badge lrc-badge--danger' }, [el('span', { class: 'lrc-badge__dot' }), textNode(t('Incorrect'))]);
	}

	function textNode(s) {
		return document.createTextNode(s);
	}

	function dlRow(term, value) {
		return el('div', { class: 'lrc-dl__row' }, [el('dt', { text: term }), el('dd', { text: value })]);
	}

	function selectedOptionFeedback(q) {
		var options = (q.payload && q.payload.options) || [];
		var answer = q.response ? q.response.payload : null;
		var selected = {};
		if (q.type === 'single') selected[String(answer)] = true;
		else if (q.type === 'multi') (Array.isArray(answer) ? answer : []).forEach(function (id) { selected[String(id)] = true; });
		else return [];
		return options.filter(function (o) { return selected[String(o.id)] === true; }).map(function (o) {
			return {
				option_id: o.id,
				selected: true,
				correct: o.correct === true,
				feedback: o.feedback || null,
				misconception: o.misconception_code ? { code: o.misconception_code, title: o.misconception_code } : null
			};
		});
	}

	function reviewCard(q, i) {
		var card = el('article', { class: 'lrc-card' });
		var body = el('div', { class: 'lrc-card__body' });
		body.appendChild(el('h3', { class: 'lrc-card__title', text: (i + 1) + '. ' + text(q.stem) }));
		body.appendChild(resultBadge(q));
		var dl = el('dl', { class: 'lrc-dl' });
		dl.appendChild(dlRow(t('Your answer'), fmtAnswer(q, q.response ? q.response.payload : null)));
		dl.appendChild(dlRow(t('Correct answer'), fmtCorrect(q)));
		body.appendChild(dl);
		if (q.explanation) {
			body.appendChild(el('div', { class: 'lrc-callout lrc-callout--info' }, [
				el('p', { class: 'lrc-callout__title', text: t('Explanation') }),
				el('p', { text: q.explanation })
			]));
		} else {
			body.appendChild(el('p', { class: 'lrc-hint', text: t('No explanation was provided for this question.') }));
		}
		var reviewFeedback = optionFeedbackList(selectedOptionFeedback(q));
		if (reviewFeedback) body.appendChild(reviewFeedback);
		if (q.response && q.response.id) {
			var reviewHelp = learningHelpButton(q.response.id, 'debrief');
			if (reviewHelp) body.appendChild(el('div', { class: 'lrc-actions' }, [reviewHelp]));
		}
		card.appendChild(body);
		return card;
	}

	function learningDebriefView(debrief) {
		if (!debrief || !debrief.next_action) return null;
		var body = el('div', { class: 'lrc-card__body' }, [
			el('h2', { class: 'lrc-card__title', text: t('Learning debrief') })
		]);
		var results = Array.isArray(debrief.objective_results) ? debrief.objective_results : [];
		if (results.length) {
			var list = el('div', { class: 'lrc-debrief__objectives' });
			results.forEach(function (row) {
				var bits = [el('h3', { class: 'lrc-card__title', text: row.title || t('Objective') })];
				bits.push(el('p', { text: t('%s correct, %s incorrect', [String(row.correct || 0), String(row.incorrect || 0)]) }));
				if (row.top_misconception && row.top_misconception.title) {
					bits.push(el('p', { class: 'lrc-option-feedback__misconception', text: t('Most frequent misconception') + ': ' + row.top_misconception.title }));
				}
				list.appendChild(el('section', { class: 'lrc-debrief__objective' }, bits));
			});
			body.appendChild(list);
		}
		var action = debrief.next_action;
		var labels = {
			practice_objective: t('Practice this objective'),
			open_lesson: t('Open the lesson'),
			review_deferred_feedback: t('Review the feedback'),
			continue_course: t('Continue the course')
		};
		if (action.type && action.type !== 'none' && action.deeplink) {
			body.appendChild(el('div', { class: 'lrc-actions' }, [
				el('a', { class: 'lrc-btn lrc-btn--primary', href: appLink(action.deeplink), text: labels[action.type] || t('Continue learning'), 'data-next-action': action.type })
			]));
		} else if (action.type === 'none') {
			body.appendChild(el('p', { class: 'lrc-hint', text: t('No targeted practice is available yet. Continue with the course path.') }));
		}
		return el('section', { class: 'lrc-card lrc-learning-debrief', 'aria-label': t('Learning debrief') }, [body]);
	}

	function renderResult(a, questions, reviewError, learningDebrief) {
		var qHost = document.getElementById('lrc-session-question');
		var nav = document.getElementById('lrc-session-nav');
		var res = document.getElementById('lrc-session-result');
		var status = document.getElementById('lrc-session-status');
		qHost.hidden = true; nav.hidden = true;
		status.textContent = t('Session complete');
		res.hidden = false; res.textContent = '';
		var total = questions.length || state.questions.length;
		var title = a.passed === true ? t('Passed') : (a.passed === false ? t('Not passed') : t('Session complete'));
		if (a.state === 'expired') title = t('Time expired');
		var summaryBody = el('div', { class: 'lrc-card__body' }, [
			el('h2', { class: 'lrc-card__title', text: title }),
			el('p', { text: text(a.score_percent !== null && a.score_percent !== undefined ? a.score_percent : 0) + '% — ' + total + ' ' + t('questions') }),
			el('a', { class: 'lrc-btn lrc-btn--secondary', href: a.course_id ? LRC.appBase() + '/course/' + a.course_id : LRC.appBase() + '/library', text: a.course_id ? t('Back to course') : t('Back to my courses') })
		]);
		res.appendChild(el('section', { class: 'lrc-card', 'aria-label': t('Session result') }, [summaryBody]));
		var debriefView = learningDebriefView(learningDebrief);
		if (debriefView) res.appendChild(debriefView);
		if (reviewError) {
			var err = el('div', { class: 'lrc-empty-state lrc-empty-state--error' }, [
				el('h2', { class: 'lrc-empty-state__title', text: t('Review could not be loaded') }),
				el('p', { class: 'lrc-empty-state__text', text: reviewError })
			]);
			res.appendChild(err);
			return;
		}
		res.appendChild(el('h2', { class: 'lrc-section-title', text: t('Question review') }));
		questions.forEach(function (q, i) { res.appendChild(reviewCard(q, i)); });
		res.focus && res.focus();
	}

	function stopTimer() {
		if (state.timerIv) clearInterval(state.timerIv);
		state.timerIv = null;
	}

	function announceTimer(id, msg) {
		var region = document.getElementById(id);
		if (region) {
			region.textContent = '';
			region.textContent = msg;
		}
	}

	function startTimer(deadline) {
		var timer = document.getElementById('lrc-session-timer');
		timer.hidden = false;
		var end = new Date(deadline).getTime();
		if (!isFinite(end)) return;
		var thresholds = [
			{ sec: 600, key: 'ten', msg: t('10 minutes remaining') },
			{ sec: 300, key: 'five', msg: t('5 minutes remaining') },
			{ sec: 60, key: 'one', msg: t('1 minute remaining') },
			{ sec: 30, key: 'thirty', msg: t('30 seconds remaining') }
		];
		state.timerIv = setInterval(function () {
			var left = Math.max(0, Math.ceil((end - Date.now()) / 1000));
			timer.textContent = t('Time left') + ': ' + Math.floor(left / 60) + ':' + ('0' + left % 60).slice(-2);
			thresholds.forEach(function (th) {
				if (left <= th.sec && left > 0 && !state.announced[th.key]) {
					state.announced[th.key] = true;
					announceTimer('lrc-session-timer-announce', th.msg);
				}
			});
			if (left <= 0 && !state.done) {
				stopTimer();
				announceTimer('lrc-session-timer-alert', t('Time is up. The session is being submitted.'));
				finish();
			}
		}, 1000);
	}

	function load() {
		var err = document.getElementById('lrc-session-error');
		if (err) err.hidden = true;
		LRC.api('/attempts/' + attemptId).then(function (r) {
			var a = r.attempt || {};
			state.questions = a.questions || [];
			state.confidenceEnabled = a.confidence_enabled === true;
			state.recallFirst = a.recall_first === true;
			if (a.deadline_at && !a.submitted) startTimer(a.deadline_at);
			if (a.submitted) {
				state.done = true;
				renderResult(a, a.questions || [], null);
				return;
			}
			state.questionStartedAt = Date.now();
			render();
		}).catch(function (e) {
			var box = document.getElementById('lrc-session-error');
			if (box) {
				box.hidden = false;
				var msg = box.querySelector('.lrc-empty-state__text');
				if (msg) msg.textContent = (e && e.message) ? e.message : t('The session could not be loaded.');
			}
			LRC.handleError(e);
		});
	}

	var retry = document.getElementById('lrc-session-retry');
	if (retry) retry.addEventListener('click', load);
	load();
})();
