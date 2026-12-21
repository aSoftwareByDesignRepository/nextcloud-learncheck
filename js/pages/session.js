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
		recall: null, recallRevealed: false,
		// Learner's just-submitted answer (AC-2.1/AC-6.1: feedback and the
		// report context line name the pick explicitly).
		lastAnswer: null,
		// First-run usability FM-01: attempt projection (course/pass/intro
		// data) and whether the session intro card was dismissed.
		attempt: null, introDone: false
	};

	// Track the last selected option id so the chosen answer stays
	// visibly checked across re-renders (no flash, no lost selection).
	var lastSelected = null;

	function text(v) {
		return (v === null || v === undefined) ? '' : String(v);
	}

	// FM-03: resume position = first unanswered snapshot. All answered but
	// unsubmitted lands on the last question so the Finish affordance stays
	// reachable (AS-01). Exposed for behavioural tests.
	function resumeIndexFor(questions) {
		var idx = (questions || []).findIndex(function (q) { return q.answered !== true; });
		if (idx === -1) return Math.max(0, (questions || []).length - 1);
		return idx;
	}
	window.LRCSessionResumeIndex = resumeIndexFor;

	// FM-03 AC3: every question already has a response. On resume this must
	// render the question as answered so "Finish and review" is the visible
	// action instead of an answer form the learner would have to re-submit.
	// Exposed for behavioural tests.
	function resumeAnsweredFor(questions) {
		var list = questions || [];
		return list.length > 0 && list.every(function (q) { return q.answered === true; });
	}
	window.LRCSessionResumeAnswered = resumeAnsweredFor;

	// FM-03 AC9: a restart's request_id is generated once and reused across
	// retries, so a lost response cannot abandon a second attempt or burn a
	// second restart slot.
	function restartRequestIdFor(previous, moduleId, now) {
		return previous || ('restart-' + now + '-' + moduleId);
	}
	window.LRCSessionRestartRequestId = restartRequestIdFor;

	// FM-03: pass thresholds/scores are floats (60.0) — render "60", not "60.0".
	function fmtPct(v) {
		var n = Math.round((Number(v) || 0) * 10) / 10;
		return (n % 1 === 0 ? String(Math.round(n)) : String(n)) + '%';
	}

	function passMarkLine(a) {
		if (!a) return null;
		// FM-03 failure mode: a legacy attempt whose config carries no
		// pass_percent (null/undefined) still renders the no-threshold
		// sentence next to any verdict — never a bare verdict, and never
		// a fabricated number. Number(null/undefined) coerces to 0 below.
		var pass = Number(a.pass_percent) || 0;
		if (pass > 0) return t('Pass mark: %s', [fmtPct(pass)]);
		return t('No pass mark set for this course');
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
			var tf = LRC.tfLabels(q);
			return v ? tf['true'] : tf['false'];
		}
		if (q.type === 'ordering') {
			return (Array.isArray(answer) ? answer : [answer]).map(text).join(' → ');
		}
		// freetext/numeric answers travel as {text: "…"} — never render the
		// object itself ("[object Object]") as the learner's answer.
		if (answer && typeof answer === 'object' && !Array.isArray(answer)) {
			if (answer.text !== undefined) return text(answer.text);
			if (answer.value !== undefined) return text(answer.value);
		}
		return text(answer);
	}

	function fmtCorrect(q) {
		return fmtCorrectValue(q, correctAnswerValue(q));
	}

	// FM-02: format an explicitly supplied correct answer (immediate
	// feedback now carries it post-submit; result review carries it in the
	// snapshot). Same per-type shapes as fmtCorrect.
	function fmtCorrectValue(q, correct) {
		if (correct === null || correct === undefined) return '';
		if (q.type === 'single') return optionText(q, correct);
		if (q.type === 'multi') return (Array.isArray(correct) ? correct : [correct]).map(function (id) { return optionText(q, id); }).join(', ');
		if (q.type === 'truefalse') {
			var v = correct;
			if (typeof v === 'string') v = v.toLowerCase() === 'true' || v === '1' || v.toLowerCase() === 'yes';
			var tf = LRC.tfLabels(q);
			return v ? tf['true'] : tf['false'];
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
		var tf = LRC.tfLabels(q);
		var opts = q.type === 'truefalse'
			? [{ id: 'true', text: tf['true'] }, { id: 'false', text: tf['false'] }]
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

	// FM-02/MH-03: this control records the answer as unclear (append-only
	// learning-help signal). It is NOT an explanation — the feedback view
	// itself now shows the correct answer — so the label says what the
	// click actually does, the dialog states the concrete consequence
	// (saved with the answer history), and renderers only show it on
	// incorrect answers (see feedbackView).
	function learningHelpButton(responseId, source) {
		if (!responseId) return null;
		var btn = el('button', {
			class: 'lrc-btn lrc-btn--secondary', type: 'button',
			text: t('Mark this answer as unclear'),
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
						body: el('p', { text: r.duplicate ? t('Your confusion was already noted for this answer.') : t('Saved with your answer history.') }),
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
		// FM-02/MH-04: "Not quite" is reserved for partial multi-selects;
		// a fully-wrong answer (incl. every true/false miss) says "Incorrect".
		else if (r.correct === false && r.partial === true) { kind = 'warning'; title = t('Not quite'); }
		else if (r.correct === false) { kind = 'warning'; title = t('Incorrect'); }
		else if (r.needs_review) { title = t('Answer sent for review'); }
		else if (r.feedback_deferred) { title = t('Answer saved — feedback is available after submission'); }
		var box = el('div', { class: 'lrc-callout lrc-callout--' + kind, role: 'status', 'aria-live': 'polite' });
		box.appendChild(el('p', { class: 'lrc-callout__title', text: title }));
		if (r.explanation) box.appendChild(el('p', { text: r.explanation }));
		var curQ = state.questions[state.idx];
		if (!r.feedback_deferred && curQ && r.correct_answer !== undefined && r.correct_answer !== null) {
			var correctText = fmtCorrectValue(curQ, r.correct_answer);
			if (correctText !== '') box.appendChild(el('p', { class: 'lrc-feedback-correct', text: t('Correct answer') + ': ' + correctText }));
		}
		// AC-2.1: on a wrong/partial answer the learner's own pick is named
		// in the callout itself, not only by a ticked control above it.
		if (!r.feedback_deferred && r.correct === false && curQ && state.lastAnswer !== null && state.lastAnswer !== undefined) {
			var pickedText = fmtAnswer(curQ, state.lastAnswer);
			if (pickedText !== '') box.appendChild(el('p', { class: 'lrc-feedback-picked', text: t('Your answer') + ': ' + pickedText }));
		}
		if (r.mnemonic) box.appendChild(el('p', { class: 'lrc-hint', text: r.mnemonic }));
		var optionFeedback = optionFeedbackList(r.option_feedback);
		if (optionFeedback) box.appendChild(optionFeedback);
		var remediation = remediationView(r.remediation);
		if (remediation) box.appendChild(remediation);
		if (!r.feedback_deferred && r.correct === false) {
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
		var courseTitle = (state.attempt && state.attempt.course_title) ? state.attempt.course_title : null;
		status.textContent = (courseTitle ? courseTitle + ' · ' : '') + t('Question') + ' ' + (state.idx + 1) + ' / ' + state.questions.length;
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

		// FM-01: leave-and-keep exit (attempt stays resumable server-side).
		nav.appendChild(el('a', {
			class: 'lrc-btn lrc-btn--ghost',
			href: courseHref(state.attempt),
			text: t('Leave session')
		}));

		var flagBtn = el('button', {
			class: 'lrc-btn lrc-btn--ghost', type: 'button',
			text: q._flagged ? t('Question reported') : t('Report question'),
			disabled: state.answering || q._flagged === true,
			'aria-label': t('Report question') + ': ' + q.stem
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
					state.confidence = null; state.recall = null; state.recallRevealed = false; state.lastAnswer = null;
					lastSelected = null;
					render();
				}
			});
			nav.appendChild(next);
			setTimeout(function () { next.focus(); }, 0);
		}
		// Keyboard position: a newly rendered question moves focus to its
		// heading (tabindex -1) so "Next question" never drops focus to body.
		// When the answer is in, the nav's Next/Finish button takes focus.
		if (!state.answered) setTimeout(function () { heading.focus(); }, 0);
	}

	function collectAnswer() {
		var q = state.questions[state.idx];
		var form = document.getElementById('lrc-session-form');
		if (!form) return { valid: false, message: t('The answer form is not available.') };
		if (q.type === 'single') {
			var c = form.querySelector('input[type="radio"]:checked');
			return c ? { valid: true, answer: c.value } : { valid: false, message: t('Pick an answer first'), input: form.querySelector('input[type="radio"]') };
		}
		if (q.type === 'multi') {
			var selected = Array.prototype.map.call(form.querySelectorAll('input[type="checkbox"]:checked'), function (i) { return i.value; });
			return selected.length ? { valid: true, answer: selected } : { valid: false, message: t('Pick at least one answer'), input: form.querySelector('input[type="checkbox"]') };
		}
		if (q.type === 'truefalse') {
			var tf = form.querySelector('input[type="radio"]:checked');
			return tf ? { valid: true, answer: tf.value === 'true' } : { valid: false, message: t('Pick true or false first'), input: form.querySelector('input[type="radio"]') };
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
			state.lastAnswer = collected.answer;
			render();
		}).catch(function (e) {
			state.answering = false;
			setControlsDisabled(false);
			LRC.handleError(e);
		});
	}

	// FM-06: reporting happens in context — the dialog names the course and
	// the question, asks for a category, and requires a short description.
	// The entry lands in the existing review queue via the flag endpoint
	// (category stored as the flag reason token, description as comment).
	function reportQuestion(q, btn) {
		var stem = text(q.stem);
		if (stem.length > 140) stem = stem.slice(0, 140) + '…';
		var contextParts = [];
		if (state.attempt && state.attempt.course_title) contextParts.push(state.attempt.course_title);
		contextParts.push(stem);
		// AC-6.1: the context line the learner sees names course, question
		// and (once answered) their own pick — no ID typing anywhere.
		if (state.answered && state.lastAnswer !== null && state.lastAnswer !== undefined) {
			var picked = fmtAnswer(q, state.lastAnswer);
			if (picked.length > 140) picked = picked.slice(0, 140) + '…';
			if (picked !== '') contextParts.push(t('Your answer') + ': ' + picked);
		}
		var category = el('select', { class: 'lrc-input', id: 'lrc-report-category' }, [
			el('option', { value: 'unclear', text: t('Question is unclear') }),
			el('option', { value: 'wrong', text: t('Answer is wrong') }),
			el('option', { value: 'technical', text: t('Technical problem') })
		]);
		var reason = el('textarea', {
			// name="reason" so server field errors inline-mark this textarea
			// (shared renderer selects [name=reason] / [data-field=reason]).
			class: 'lrc-input', id: 'lrc-report-reason', name: 'reason', rows: '4',
			placeholder: t('What is wrong with this question?')
		});
		var err = el('p', { class: 'lrc-field-error', role: 'alert', hidden: 'hidden', text: t('Please describe the problem in a short sentence.') });
		var body = el('div', { class: 'lrc-report-form' }, [
			el('p', { class: 'lrc-hint', text: contextParts.join(' · ') }),
			el('label', { class: 'lrc-label', for: 'lrc-report-category', text: t('What is the problem?') }),
			category,
			el('label', { class: 'lrc-label', for: 'lrc-report-reason', text: t('Describe the problem') }),
			reason,
			err
		]);
		LRC.openDialog({
			title: t('Report question'),
			body: body,
			submitLabel: t('Send report'),
			onSubmit: function () {
				var val = text(reason.value).trim();
				if (val === '') {
					err.hidden = false;
					reason.focus();
					return false;
				}
				var payload = { question_id: q.question_id, reason: val, category: category.value };
				// Return the promise: openDialog keeps the dialog (and the
				// typed text) open on rejection and routes the error itself
				// — closing first would silently lose the report text on a
				// failed submit (FM-06 failure mode).
				// NOTE: the flag endpoint is /flag (reviewApi#flag) — a
				// /report sibling never existed; the old call 404'd and
				// every learner report was silently lost (found 2026-12-11).
				return LRC.api('/questions/' + q.question_id + '/flag', { method: 'POST', json: payload })
					.then(function () {
						q._flagged = true;
						btn.disabled = true;
						btn.textContent = t('Question reported');
						LRC.toast(t('Report sent. Thank you! Your question is saved for review.'), 'success');
					});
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
				// The question and its actions were hidden optimistically; a
				// failed submit must restore them or the learner dead-ends.
				qHost.hidden = false;
				nav.hidden = false;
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
		// FM-02/MH-04: partial multi-selects keep "Not quite"; fully-wrong
		// answers say "Incorrect". Server sends response.partial; older
		// payloads without it fall back to a client-side set check.
		if (correct === false) {
			var partial = q.response.partial === true || isPartialAnswer(q, responseAnswer(q.response));
			return el('span', { class: 'lrc-badge lrc-badge--warning', text: partial ? t('Not quite') : t('Incorrect') });
		}
		if (q.response.needs_review) return el('span', { class: 'lrc-badge lrc-badge--info', text: t('Under review') });
		return el('span', { class: 'lrc-badge lrc-badge--info', text: t('Answered') });
	}

	// Client fallback for partial detection on payloads that predate the
	// server response.partial field (FM-02). Multi-select only.
	function isPartialAnswer(q, answer) {
		if (!q || q.type !== 'multi') return false;
		var correct = correctAnswerValue(q);
		if (!Array.isArray(correct) || !correct.length) return false;
		var picked = pickedIds(answer).map(String);
		if (!picked.length) return false;
		var correctIds = correct.map(String);
		var hits = picked.filter(function (id) { return correctIds.indexOf(id) !== -1; });
		if (!hits.length) return false;
		var a = picked.slice().sort().join('|');
		var b = correctIds.slice().sort().join('|');
		return a !== b;
	}

	function pickedIds(answer) {
		if (answer === null || answer === undefined || answer === '') return [];
		if (Array.isArray(answer)) {
			return answer.map(function (a) {
				if (a && typeof a === 'object') return a.id !== undefined ? a.id : (a.option_id !== undefined ? a.option_id : a.value);
				return a;
			});
		}
		if (typeof answer === 'object') {
			if (answer.option_id !== undefined) return [answer.option_id];
			if (answer.value !== undefined) return [answer.value];
			if (answer.text !== undefined) return [answer.text];
		}
		return [answer];
	}

	// FM-03/AC-3.4: per-option verdict rows for choice questions. Each
	// option gets its own row with pick marker + verdict — never a
	// comma-joined "correct answer" string in which the learner's wrong
	// pick is indistinguishable from the correct ones.
	function verdictList(q) {
		var correct = correctAnswerValue(q);
		if (correct === null || correct === undefined) return null;
		var picked = pickedIds(responseAnswer(q.response)).map(String);
		var rows = [];
		if (q.type === 'truefalse') {
			var tf = LRC.tfLabels(q);
			rows = [
				{ id: 'true', label: tf['true'] },
				{ id: 'false', label: tf['false'] }
			];
			var correctIds = [String(correct === true || String(correct) === 'true')];
		} else if (q.type === 'single' || q.type === 'multi') {
			var opts = (q.payload && q.payload.options) || [];
			if (!opts.length) return null;
			rows = opts.map(function (o) { return { id: String(o.id), label: text(o.text || o.id) }; });
			var correctIds = (Array.isArray(correct) ? correct : [correct]).map(String);
		} else {
			return null;
		}
		var ul = el('ul', { class: 'lrc-verdict-list' });
		rows.forEach(function (row) {
			var isCorrect = correctIds.indexOf(row.id) !== -1;
			var isPicked = picked.indexOf(row.id) !== -1;
			var li = el('li', { class: 'lrc-verdict-row' + (isCorrect ? ' lrc-verdict-row--correct' : '') });
			li.appendChild(el('span', { class: 'lrc-verdict-row__text', text: row.label }));
			if (isPicked) li.appendChild(el('span', { class: 'lrc-verdict-row__picked lrc-hint', text: '· ' + t('Your answer') }));
			li.appendChild(el('span', {
				class: 'lrc-verdict-row__state ' + (isCorrect ? 'lrc-verdict-row__state--correct' : 'lrc-verdict-row__state--incorrect'),
				text: isCorrect ? t('Correct') : t('Incorrect')
			}));
			ul.appendChild(li);
		});
		return ul;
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
		var verdicts = verdictList(q);
		if (verdicts) {
			card.appendChild(verdicts);
		} else {
			var correctText = fmtCorrect(q);
			if (correctText !== '') {
				card.appendChild(el('p', { class: 'lrc-hint', text: t('Correct answer') + ': ' + correctText }));
			}
		}
		if (q.explanation) card.appendChild(el('p', { class: 'lrc-hint', text: q.explanation }));
		var fb = selectedOptionFeedback(q);
		if (fb) card.appendChild(fb);
		if (q.remediation) card.appendChild(remediationView(q.remediation));
		return card;
	}

	function learningDebriefView(debrief) {
		if (!debrief) return null;
		// FM-03/NN-04: a debrief with no weak objectives, no calibration
		// signal and no next action must render NOTHING — previously this
		// returned an empty bordered card (the "mystery box" in tester
		// screenshot 10). Track real content and bail out at the end.
		var hasContent = false;
		var body = el('div', { class: 'lrc-debrief-body' });
		var rows = Array.isArray(debrief.objective_results) ? debrief.objective_results : [];
		var weakRows = rows.filter(function (row) { return (row.incorrect || 0) > 0; });
		if (weakRows.length) {
			hasContent = true;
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
			hasContent = true;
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
			hasContent = true;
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
			hasContent = true;
			body.appendChild(el('h3', { class: 'lrc-debrief-title', text: t('Areas to review') }));
			debrief.weak_spots.forEach(function (ws) {
				body.appendChild(el('p', { class: 'lrc-hint', text: ws }));
			});
		}
		if ((!action || !action.deeplink) && debrief.next_steps && debrief.next_steps.length) {
			hasContent = true;
			body.appendChild(el('h3', { class: 'lrc-debrief-title', text: t('Next steps') }));
			debrief.next_steps.forEach(function (ns) {
				body.appendChild(el('p', { class: 'lrc-hint', text: ns }));
			});
		}
		if (!hasContent) return null;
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
			el('h2', { text: a.course_title ? a.course_title + ' · ' + t('Session complete') : t('Session complete') }),
			el('p', { class: 'lrc-result-score', text: t('Accuracy') + ': ' + fmtPct(score) + ' — ' + passed + ' · ' + String(total) + ' ' + (total === 1 ? t('question') : t('questions')) }),
			el('p', { class: 'lrc-hint', text: t('Time') + ': ' + LRC.fmtDateTime(a.submitted_at || a.finished_at || a.completed_at) })
		]);
		// FM-03/MH-06/NN-05: a verdict never stands without its threshold.
		// pass_percent comes from the attempt config (null = not carried,
		// 0 = practice courses without a pass mark by design).
		var passLine = passMarkLine(a);
		if (passLine) summary.appendChild(el('p', { class: 'lrc-hint', text: passLine }));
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
		// FM-03/AC-3.5: a result always ends with one primary next action.
		// The debrief deeplink is preferred; without one, fall back to the
		// course (or library) instead of a dead-end answer list.
		if (!res.querySelector('[data-next-action]')) {
			var backHref = a.course_id ? LRC.appBase() + '/course/' + a.course_id : LRC.appBase() + '/library';
			res.appendChild(el('div', { class: 'lrc-actions' }, [el('a', {
				class: 'lrc-btn lrc-btn--primary',
				href: backHref,
				'data-next-action': 'continue_course',
				text: t('Continue the course')
			})]));
		}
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

	function courseHref(a) {
		return a && a.course_id ? LRC.appBase() + '/course/' + a.course_id : LRC.appBase() + '/library';
	}

	// FM-01: first paint of a session names the course, the activity kind,
	// the question count and the pass mark BEFORE question 1 — and offers
	// the same leave-and-keep exit the running session chrome carries.
	// Leaving keeps the attempt server-side; starting the module again
	// resumes the open attempt (AttemptService::start findInProgress).
	function renderIntro() {
		var a = state.attempt || {};
		var qHost = document.getElementById('lrc-session-question');
		var nav = document.getElementById('lrc-session-nav');
		var status = document.getElementById('lrc-session-status');
		var kindLabel = a.kind === 'exam' ? t('Exam') : t('Practice');
		var resuming = (a.answered_count || 0) > 0;
		var title = resuming
			? (a.course_title ? a.course_title + ' · ' + t('Continue') : t('Continue'))
			: (a.course_title ? a.course_title + ' · ' + kindLabel : t('Session'));
		status.textContent = title;
		qHost.hidden = false; nav.hidden = false;
		qHost.textContent = ''; nav.textContent = '';
		var card = el('div', { class: 'lrc-card lrc-session-intro' });
		card.appendChild(el('h2', { class: 'lrc-session-intro__title', text: title }));
		card.appendChild(el('p', { class: 'lrc-hint', text: String(state.questions.length) + ' ' + (state.questions.length === 1 ? t('question') : t('questions')) }));
		if (resuming) {
			// FM-03: honest resume copy — the learner is told exactly how much
			// of this attempt is already done and where it will continue.
			card.appendChild(el('p', { class: 'lrc-hint', text: t('%s of %s questions answered', [String(a.answered_count), String(state.questions.length)]) }));
		}
		var passLine = passMarkLine(a);
		if (passLine) card.appendChild(el('p', { class: 'lrc-hint', text: passLine }));
		if (a.deadline_at) card.appendChild(el('p', { class: 'lrc-hint', text: t('Time') + ': ' + LRC.fmtDateTime(a.deadline_at) }));
		card.appendChild(el('p', { class: 'lrc-hint', text: t('Your progress is saved. You can continue later.') }));
		var start = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: resuming ? t('Continue') : t('Start session') });
		start.addEventListener('click', function () {
			state.introDone = true;
			render();
			announceTimer('lrc-session-timer-announce', t('Resuming at question %s', [String(state.idx + 1)]));
		});
		var leave = el('a', { class: 'lrc-btn lrc-btn--ghost', href: courseHref(a), text: t('Leave session') });
		var actions = [start];
		if (resuming && a.kind !== 'exam' && a.module_id) {
			// FM-03b "Neu beginnen": explicit, honest restart — the only place
			// progress destruction is offered, behind a named-loss dialog.
			// Exams never get it (server answers 409 restart_not_allowed).
			var restart = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: t('Start over') });
			var restartRequestId = null;
			restart.addEventListener('click', function () {
				LRC.confirmDialog(
					t('Start over?'),
					t(a.answered_count === 1 ? '%s answered question will be lost. Start over?' : '%s answered questions will be lost. Start over?', [String(a.answered_count)]),
					{ confirmLabel: t('Start over'), danger: true }
				).then(function (ok) {
					if (!ok) return;
					restartRequestId = restartRequestIdFor(restartRequestId, a.module_id, Date.now());
					restart.disabled = true;
					LRC.api('/modules/' + a.module_id + '/attempts', {
						method: 'POST',
						json: { request_id: restartRequestId, restart: true }
					}).then(function (r) {
						location.href = LRC.appBase() + '/session/' + r.attempt.id;
					}).catch(function (e) {
						restart.disabled = false;
						LRC.handleError(e);
					});
				});
			});
			actions.push(restart);
		}
		actions.push(leave);
		card.appendChild(el('div', { class: 'lrc-actions' }, actions));
		qHost.appendChild(card);
		setTimeout(function () { start.focus(); }, 0);
	}

	function load() {
		var err = document.getElementById('lrc-session-error');
		if (err) err.hidden = true;
		LRC.api('/attempts/' + attemptId).then(function (r) {
			var a = r.attempt || {};
			state.attempt = a;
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
			state.idx = resumeIndexFor(state.questions);
			state.answered = resumeAnsweredFor(state.questions);
			if (state.questions.length && !state.introDone) {
				renderIntro();
				return;
			}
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
