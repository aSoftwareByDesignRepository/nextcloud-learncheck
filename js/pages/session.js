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
		confidence: null, confidenceEnabled: false,
		recall: null, recallRevealed: false
	};

	// Track the last selected option id so the chosen answer stays
	// visibly checked across re-renders (no flash, no lost selection).
	var lastSelected = null;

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
		return text(answer);
	}

	function fmtCorrect(q) {
		var correct = correctAnswerValue(q);
		if (correct === null || correct === undefined) return '';
		if (q.type === 'single') return optionText(q, correct);
		if (q.type === 'multi') return (Array.isArray(correct) ? correct : [correct]).map(function (id) { return optionText(q, id); }).join(', ');
		if (q.type === 'truefalse') {
			var v = correct;
			if (typeof v === 'string') v = v.toLowerCase() === 'true' || v === '1' || v.toLowerCase() === 'yes';
			return v ? t('True') : t('False');
		}
		if (q.type === 'ordering') return (Array.isArray(correct) ? correct : [correct]).map(text).join(' → ');
		if (q.type === 'freetext') return (Array.isArray(correct) ? correct : [correct]).map(text).join(', ');
		if (q.type === 'numeric' && typeof correct === 'object' && correct !== null) return text(correct.value);
		return text(correct);
	}

	function clearValidation() {
		var err = document.getElementById('lrc-validation-error');
		if (err) err.hidden = true;
		var form = document.getElementById('lrc-session-form');
		if (form) Array.prototype.forEach.call(form.querySelectorAll('.lrc-field-error'), function (e) { e.classList.remove('lrc-field-error'); });
	}

	function showValidation(message, input) {
		var err = document.getElementById('lrc-validation-error');
		if (!err) return;
		err.hidden = false;
		var msg = err.querySelector('.lrc-empty-state__text');
		if (msg) msg.textContent = message;
		if (input) {
			input.classList.add('lrc-field-error');
			input.focus();
		}
	}

	function setControlsDisabled(disabled) {
		var form = document.getElementById('lrc-session-form');
		if (form) Array.prototype.forEach.call(form.querySelectorAll('input,textarea,button'), function (c) { c.disabled = disabled; });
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
			var alreadySelected = state.answered && lastSelected !== null
				? lastSelected === o.id
				: false;
			var input = el('input', {
				type: inputType, name: 'lrc-answer-' + state.idx, value: o.id, id: id,
				disabled: state.answering || state.answered,
				checked: alreadySelected ? true : null
			});
			if (q.type !== 'multi') {
				input.addEventListener('change', function () {
					lastSelected = o.id;
					submitAnswer();
				});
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
		return el('div', { class: 'lrc-field' }, [label, input]);
	}

	function refreshOrderingButtons(ol) {
		Array.prototype.forEach.call(ol.querySelectorAll('.lrc-ordering__item'), function (li, i) {
			var up = li.querySelector('[data-move="up"]');
			var down = li.querySelector('[data-move="down"]');
			if (up) up.disabled = i === 0;
			if (down) down.disabled = i === ol.children.length - 1;
		});
	}

	function buildOrdering(q) {
		var items = (q.payload && q.payload.items) || [];
		var ol = el('ol', { class: 'lrc-ordering' });
		items.forEach(function (item, i) {
			var li = el('li', { class: 'lrc-ordering__item', 'data-item': item });
			li.appendChild(el('span', { class: 'lrc-ordering__handle', 'aria-hidden': 'true', text: '☰' }));
			li.appendChild(el('span', { class: 'lrc-ordering__text', text: text(item) }));
			var up = el('button', { class: 'lrc-btn lrc-btn--ghost lrc-btn--sm', type: 'button', 'data-move': 'up', 'aria-label': t('Move up') + ': ' + text(item), text: t('Up') });
			var down = el('button', { class: 'lrc-btn lrc-btn--ghost lrc-btn--sm', type: 'button', 'data-move': 'down', 'aria-label': t('Move down') + ': ' + text(item), text: t('Down') });
			up.addEventListener('click', function () { moveOrdering(ol, li, -1); });
			down.addEventListener('click', function () { moveOrdering(ol, li, 1); });
			li.appendChild(up); li.appendChild(down);
			ol.appendChild(li);
		});
		refreshOrderingButtons(ol);
		return el('div', { class: 'lrc-field' }, [ol]);
	}

	function moveOrdering(ol, li, dir) {
		var index = Array.prototype.indexOf.call(ol.children, li);
		var target = index + dir;
		if (target < 0 || target >= ol.children.length) return;
		ol.insertBefore(li, dir === -1 ? ol.children[target] : ol.children[target + 1]);
		refreshOrderingButtons(ol);
	}

	function appLink(path) {
		var base = (window.OC && OC.linkTo) ? OC.linkTo('apps', 'learncheck') : '/apps/learncheck';
		return base + path;
	}

	function remediationView(remediation) {
		if (!remediation) return null;
		var box = el('div', { class: 'lrc-callout lrc-callout--info lrc-remediation', role: 'status', 'aria-live': 'polite' });
		box.appendChild(el('p', { class: 'lrc-callout__title', text: t('Additional help') }));
		if (remediation.objective && remediation.objective.title) {
			box.appendChild(el('p', { text: remediation.objective.title }));
		}
		if (remediation.practice_deeplink) {
			box.appendChild(el('a', {
				class: 'lrc-btn lrc-btn--secondary',
				href: remediation.practice_deeplink,
				'data-remediation-action': 'practice',
				text: t('Practice this objective')
			}));
		}
		return box;
	}

	function optionFeedbackList(rows) {
		if (!rows || !rows.length) return null;
		var ul = el('ul', { class: 'lrc-option-feedback' });
		rows.forEach(function (r) {
			var li = el('li', { class: 'lrc-option-feedback__item' });
			if (r.feedback) li.appendChild(el('p', { text: r.feedback }));
			if (r.misconception && r.misconception.title) {
				li.appendChild(el('p', { class: 'lrc-option-feedback__misconception', text: r.misconception.title }));
			}
			if (li.childNodes.length) ul.appendChild(li);
		});
		return ul.childNodes.length ? ul : null;
	}

	function learningHelpButton(responseId, source) {
		if (!responseId) return null;
		var btn = el('button', {
			class: 'lrc-btn lrc-btn--secondary', type: 'button',
			text: t('Why is this wrong?'),
			'data-response-id': responseId,
			'data-source': source,
			'data-learning-help': source
		});
		btn.addEventListener('click', function () {
			btn.disabled = true;
			LRC.api('/responses/' + responseId + '/learning-help', { method: 'POST', json: { source: source } })
				.then(function (r) {
					var modal = LRC.openDialog({
						title: t('Learning help'),
						body: el('p', { text: r.duplicate ? t('Your confusion was already noted for this answer.') : t('Your confusion was noted. Use the additional help and targeted practice to review this objective.') }),
						submitLabel: t('Close'),
						onSubmit: function () { return true; }
					});
				})
				.catch(function (e) { btn.disabled = false; LRC.handleError(e); });
		});
		return btn;
	}

	function feedbackView() {
		var r = state.feedback;
		if (!r) return null;
		var kind = 'info', title = '';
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
		if (!state.confidenceEnabled || state.answered) return null;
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
				disabled: state.answering,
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

	function revealRecall(meta, buttons) {
		var q = state.questions[state.idx];
		if (!q) return;
		Array.prototype.forEach.call(buttons || [], function (b) { b.disabled = true; });
		LRC.api('/attempts/' + attemptId + '/recall-reveal', {
			method: 'POST',
			json: { question_id: q.question_id, recall: meta }
		}).then(function (r) {
			if (r && r.question && r.question.payload) q.payload = r.question.payload;
			state.recall = meta;
			state.recallRevealed = true;
			render();
			focusFirstAnswerControl();
		}).catch(function (e) {
			Array.prototype.forEach.call(buttons || [], function (b) { b.disabled = false; });
			LRC.handleError(e);
		});
	}

	function recallPanel() {
		var sid = 'lrc-recall-' + state.idx;
		var section = el('section', { class: 'lrc-recall', 'aria-labelledby': sid });
		section.appendChild(el('h3', { class: 'lrc-recall__title', id: sid, text: t('Answer from memory before seeing the options') }));
		section.appendChild(el('p', { class: 'lrc-hint', text: t('Say or type your answer from memory first. The options stay hidden until you are ready.') }));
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
			revealRecall({
				mode: typed !== '' ? 'typed_recall' : 'mental_commit',
				committed: true,
				options_revealed: true
			}, [commit, reveal]);
		});
		var reveal = el('button', { class: 'lrc-btn lrc-btn--ghost', type: 'button', text: t('Show options without committing') });
		reveal.addEventListener('click', function () {
			revealRecall({ mode: 'reveal_without_commit', committed: false, options_revealed: true }, [commit, reveal]);
		});
		actions.appendChild(commit);
		actions.appendChild(reveal);
		section.appendChild(actions);
		return section;
	}

	function focusFirstAnswerControl() {
		setTimeout(function () {
			var form = document.getElementById('lrc-session-form');
			var first = form ? form.querySelector('input, textarea, .lrc-ordering__item button') : null;
			if (first) first.focus();
		}, 0);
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
			qHost.appendChild(recallPanel());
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

		if (!state.answered) {
			if (!recallGate) {
				if (q.type !== 'single' && q.type !== 'truefalse') {
					var check = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'submit', form: 'lrc-session-form', text: t('Check answer'), disabled: state.answering });
					nav.appendChild(check);
				} else {
					nav.appendChild(el('p', { class: 'lrc-hint', text: t('Tap an answer to check it.') }));
				}
			}
		} else {
			var last = state.idx >= state.questions.length - 1;
			var next = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: last ? t('Finish and review') : t('Next question') });
			next.addEventListener('click', function () {
				if (last) finish();
				else {
					state.idx++; state.answered = false; state.feedback = null; state.questionStartedAt = Date.now();
					state.confidence = null; state.recall = null; state.recallRevealed = false;
					lastSelected = null;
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
		if (state.confidenceEnabled && state.confidence !== null) payload.confidence = state.confidence;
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
		LRC.inputDialog({
			title: t('Report question'),
			label: t('Reason (optional)'),
			placeholder: t('What is wrong with this question?'),
			submitLabel: t('Send report'),
			onSubmit: function (val) {
				var payload = { question_id: q.question_id, reason: val || '' };
				LRC.api('/questions/' + q.question_id + '/report', { method: 'POST', json: payload })
					.then(function () {
						q._flagged = true;
						btn.disabled = true;
						btn.textContent = t('Question reported');
						LRC.toast(t('Report sent. Thank you!'), 'success');
					})
					.catch(LRC.handleError);
			}
		});
	}

	function finish() {
		var qHost = document.getElementById('lrc-session-question');
		var nav = document.getElementById('lrc-session-nav');
		var status = document.getElementById('lrc-session-status');
		var result = document.getElementById('lrc-session-result');
		qHost.hidden = true; nav.hidden = true; status.textContent = '';
		LRC.api('/attempts/' + attemptId + '/submit', { method: 'POST' })
			.then(function (r) {
				state.done = true;
				renderResult(r.attempt, (r.attempt && r.attempt.questions) || r.questions || [], null, r.learning_debrief);
				result.hidden = false;
				result.focus();
			})
			.catch(function (e) {
				LRC.handleError(e);
				LRC.toast(t('Could not submit session. Please try again.'), 'error');
			});
	}

	function responseAnswer(response) {
		if (!response) return null;
		if (response.answer !== undefined) return response.answer;
		return response.payload !== undefined ? response.payload : null;
	}

	function responseCorrect(response) {
		if (!response || response.correct === null || response.correct === undefined) return null;
		return response.correct === true || response.correct === 1;
	}

	function correctAnswerValue(q) {
		return q.correct_answer !== undefined ? q.correct_answer : q.correct;
	}

	function resultBadge(q) {
		var correct = responseCorrect(q.response);
		if (!q.response) return el('span', { class: 'lrc-badge lrc-badge--info', text: t('No answer') });
		if (correct === true) return el('span', { class: 'lrc-badge lrc-badge--success', text: t('Correct') });
		if (correct === false) return el('span', { class: 'lrc-badge lrc-badge--warning', text: t('Not quite') });
		if (q.response.needs_review) return el('span', { class: 'lrc-badge lrc-badge--info', text: t('Under review') });
		return el('span', { class: 'lrc-badge lrc-badge--info', text: t('Answered') });
	}

	function textNode(s) {
		return document.createTextNode(s === null || s === undefined ? '' : String(s));
	}

	function dlRow(term, value) {
		var dt = el('dt', { text: term });
		var dd = el('dd', { text: value });
		return [dt, dd];
	}

	function selectedOptionFeedback(q) {
		if (!q.response || !q.response.option_feedback) return null;
		var answer = responseAnswer(q.response);
		var fb = q.response.option_feedback.filter(function (r) { return r.id === answer; });
		return fb.length ? optionFeedbackList(fb) : null;
	}

	function reviewCard(q, i) {
		var card = el('div', { class: 'lrc-result-card' });
		card.appendChild(el('h3', { class: 'lrc-result-card__title', text: t('Question') + ' ' + (i + 1) }));
		card.appendChild(el('p', { class: 'lrc-result-card__stem', text: q.stem }));
		card.appendChild(el('p', { class: 'lrc-result-card__answer', text: t('Your answer') + ': ' + fmtAnswer(q, responseAnswer(q.response)) }));
		card.appendChild(resultBadge(q));
		var correctText = fmtCorrect(q);
		if (correctText !== '') {
			card.appendChild(el('p', { class: 'lrc-hint', text: t('Correct answer') + ': ' + correctText }));
		}
		if (q.explanation) card.appendChild(el('p', { class: 'lrc-hint', text: q.explanation }));
		var fb = selectedOptionFeedback(q);
		if (fb) card.appendChild(fb);
		if (q.remediation) card.appendChild(remediationView(q.remediation));
		return card;
	}

	function learningDebriefView(debrief) {
		if (!debrief) return null;
		var body = el('div', { class: 'lrc-debrief-body' });
		var rows = Array.isArray(debrief.objective_results) ? debrief.objective_results : [];
		var weakRows = rows.filter(function (row) { return (row.incorrect || 0) > 0; });
		if (weakRows.length) {
			body.appendChild(el('h3', { class: 'lrc-debrief-title', text: t('Areas to review') }));
			weakRows.forEach(function (row) {
				var item = el('div', { class: 'lrc-debrief__objective', 'data-objective-id': String(row.objective_id || '') });
				item.appendChild(el('strong', { text: row.title || t('Untitled objective') }));
				item.appendChild(el('p', { class: 'lrc-hint', text: t('%s of %s correct', [String(row.correct || 0), String(row.answered || 0)]) }));
				if (row.top_misconception && row.top_misconception.title) {
					item.appendChild(el('p', { class: 'lrc-debrief__misconception', text: t('Most frequent misconception: %s', [row.top_misconception.title]) }));
				}
				body.appendChild(item);
			});
		}
		if (debrief.calibration && (debrief.calibration.confidence_answered || 0) > 0) {
			body.appendChild(el('p', { class: 'lrc-hint', text: t('Confidence signals recorded for %s answers.', [String(debrief.calibration.confidence_answered)]) }));
		}
		var action = debrief.next_action || null;
		if (action && action.type && action.type !== 'none' && action.deeplink) {
			var labels = {
				practice_objective: t('Practice this objective'),
				open_lesson: t('Review the linked lesson'),
				review_deferred_feedback: t('Review feedback'),
				continue_course: t('Continue the course')
			};
			body.appendChild(el('h3', { class: 'lrc-debrief-title', text: t('Next step') }));
			body.appendChild(el('div', { class: 'lrc-actions' }, [el('a', {
				class: 'lrc-btn lrc-btn--primary',
				href: action.deeplink,
				'data-next-action': action.type,
				text: labels[action.type] || t('Continue the course')
			})]));
		}
		// Backward-compatible rendering for the original weak_spots/next_steps
		// projection while old cached clients or tests exercise it.
		if (!weakRows.length && debrief.weak_spots && debrief.weak_spots.length) {
			body.appendChild(el('h3', { class: 'lrc-debrief-title', text: t('Areas to review') }));
			debrief.weak_spots.forEach(function (ws) {
				body.appendChild(el('p', { class: 'lrc-hint', text: ws }));
			});
		}
		if ((!action || !action.deeplink) && debrief.next_steps && debrief.next_steps.length) {
			body.appendChild(el('h3', { class: 'lrc-debrief-title', text: t('Next steps') }));
			debrief.next_steps.forEach(function (ns) {
				body.appendChild(el('p', { class: 'lrc-hint', text: ns }));
			});
		}
		return el('section', { class: 'lrc-card lrc-learning-debrief', 'aria-label': t('Learning debrief') }, [body]);
	}

	function renderResult(a, questions, reviewError, learningDebrief) {
		var res = document.getElementById('lrc-session-result');
		res.hidden = false;
		res.textContent = '';
		var score = (a.score_percent !== null && a.score_percent !== undefined) ? a.score_percent : ((a.score !== null && a.score !== undefined) ? a.score : 0);
		var total = questions.length;
		var passed = a.passed ? t('Passed') : t('Not passed');
		var summary = el('div', { class: 'lrc-result-summary' }, [
			el('h2', { text: t('Session complete') }),
			el('p', { class: 'lrc-result-score', text: t('Accuracy') + ': ' + String(score) + '% — ' + passed + ' · ' + String(total) + ' ' + t('questions') }),
			el('p', { class: 'lrc-hint', text: t('Time') + ': ' + LRC.fmtDateTime(a.submitted_at || a.finished_at || a.completed_at) })
		]);
		res.appendChild(summary);
		if (a.session_capped === true) {
			res.appendChild(el('section', { class: 'lrc-result-card', 'data-session-break': 'true', role: 'status', 'aria-live': 'polite' }, [
				el('h3', { class: 'lrc-result-card__title', text: t('Time for a spaced break') }),
				el('p', { text: t('Session cap reached. Come back in about 4 hours instead of grinding through the whole course at once.') })
			]));
		}
		if (reviewError) {
			res.appendChild(el('p', { class: 'lrc-callout lrc-callout--warning', role: 'alert', text: reviewError }));
		}
		var list = el('div', { class: 'lrc-result-list' });
		questions.forEach(function (q, i) { list.appendChild(reviewCard(q, i)); });
		res.appendChild(list);
		var db = learningDebriefView(learningDebrief);
		if (db) res.appendChild(db);
		res.focus && res.focus();
	}

	function stopTimer() {
		if (state.timerIv) { clearInterval(state.timerIv); state.timerIv = null; }
	}

	function announceTimer(id, msg) {
		var box = document.getElementById(id);
		if (box) { box.textContent = msg; }
	}

	function startTimer(deadline) {
		stopTimer();
		var timerEl = document.getElementById('lrc-session-timer');
		var announceEl = document.getElementById('lrc-session-timer-announce');
		var alertEl = document.getElementById('lrc-session-timer-alert');
		if (!timerEl) return;
		timerEl.hidden = false;
		function tick() {
			var now = new Date();
			var target = new Date(deadline);
			var diff = Math.max(0, Math.ceil((target - now) / 1000));
			var m = Math.floor(diff / 60);
			var s = diff % 60;
			var txt = m + ':' + (s < 10 ? '0' : '') + s;
			timerEl.textContent = txt;
			// UX-11: screen-reader users get exam time only at meaningful
			// milestones. The visible timer remains quiet (aria-live=off); announcing
			// every second would swamp the question and feedback output.
			var minuteMarks = [600, 300, 60];
			if (minuteMarks.indexOf(diff) !== -1 && !state.announced['minute' + diff]) {
				state.announced['minute' + diff] = true;
				var minuteMessage = diff === 600 ? t('10 minutes remaining')
					: diff === 300 ? t('5 minutes remaining')
					: t('1 minute remaining');
				announceTimer(diff === 60 ? 'lrc-session-timer-alert' : 'lrc-session-timer-announce', minuteMessage);
			}
			if (diff <= 30 && diff > 0 && !state.announced.alert30) {
				state.announced.alert30 = true;
				announceTimer('lrc-session-timer-alert', t('Less than 30 seconds remaining'));
			}
			if (diff === 0) { stopTimer(); announceTimer('lrc-session-timer-alert', t('Time is up')); }
		}
		tick();
		state.timerIv = setInterval(tick, 1000);
	}

	function load() {
		var err = document.getElementById('lrc-session-error');
		if (err) err.hidden = true;
		LRC.api('/attempts/' + attemptId).then(function (r) {
			var a = r.attempt || {};
			state.questions = a.questions || [];
			state.confidenceEnabled = a.confidence_enabled === true;
			state.confidence = null;
			state.recall = null;
			state.recallRevealed = false;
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
