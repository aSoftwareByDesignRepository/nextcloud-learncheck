(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var root = document.querySelector('.lrc-flashcards');
	if (!root) return;
	var courseId = root.dataset.courseId;
	var state = {
		queue: [], idx: 0, flipped: false, reviewed: 0, known: 0, close: 0, missed: 0,
		nextDue: null, answering: false, confidence: null, confidenceEnabled: false
	};

	function text(v) {
		return (v === null || v === undefined) ? '' : String(v);
	}

	function answerText(q) {
		var p = q.payload || {};
		if (p.back) return text(p.back);
		if (p.answer) return text(p.answer);
		if (p.correct_answer) return Array.isArray(p.correct_answer) ? p.correct_answer.map(text).join(', ') : text(p.correct_answer);
		var correct = (p.options || []).filter(function (o) { return o.correct === true; }).map(function (o) { return text(o.text || o.id); }).join(', ');
		if (correct) return correct;
		if (p.accepted && p.accepted.length) return p.accepted.map(text).join(', ');
		if (q.type === 'truefalse' && typeof p.correct === 'boolean') { var tf = LRC.tfLabels(q); return p.correct ? tf['true'] : tf['false']; }
		if (p.value !== undefined) return text(p.value);
		if (q.type === 'ordering' && p.items) return p.items.map(text).join(' → ');
		return '';
	}

	function rememberDue(iso) {
		if (!iso) return;
		var time = new Date(iso).getTime();
		if (!isFinite(time)) return;
		if (!state.nextDue || time < new Date(state.nextDue).getTime()) state.nextDue = iso;
	}

	function doneCopy() {
		var pieces = [];
		if (state.reviewed > 0) {
			pieces.push(t('Cards reviewed') + ': ' + state.reviewed);
			pieces.push(t('Right') + ': ' + state.known);
			pieces.push(t('Close (partial recall)') + ': ' + state.close);
			pieces.push(t('Wrong') + ': ' + state.missed);
		} else {
			pieces.push(t('No cards are due right now.'));
		}
		if (state.nextDue) pieces.push(t('Next card due') + ': ' + LRC.fmtDateTime(state.nextDue));
		else if (state.reviewed === 0) pieces.push(t('Check back later for new review cards.'));
		return pieces;
	}

	function renderDone() {
		var card = document.getElementById('lrc-fc-card');
		var actions = document.getElementById('lrc-fc-actions');
		var prog = document.getElementById('lrc-fc-progress');
		var done = document.getElementById('lrc-fc-done');
		card.hidden = true; actions.hidden = true;
		prog.textContent = state.reviewed ? t('Session complete') : '';
		done.hidden = false;
		done.textContent = '';
		done.appendChild(el('h2', { class: 'lrc-empty-state__title', text: state.reviewed ? t('Session complete') : t('All caught up') }));
		doneCopy().forEach(function (line) {
			done.appendChild(el('p', { class: 'lrc-empty-state__text', text: line }));
		});
		var row = el('div', { class: 'lrc-btn-row' });
		row.appendChild(el('a', { class: 'lrc-btn lrc-btn--secondary', href: LRC.appBase() + '/course/' + courseId, text: t('Back to course') }));
		var refresh = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Check for due cards') });
		refresh.addEventListener('click', load);
		row.appendChild(refresh);
		done.appendChild(row);
		refresh.focus();
	}

	function confidenceView() {
		if (!state.confidenceEnabled) return null;
		var fs = el('fieldset', { class: 'lrc-confidence' });
		fs.addEventListener('click', function (ev) { ev.stopPropagation(); });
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
			btn.addEventListener('click', function (ev) {
				ev.stopPropagation();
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

	function render() {
		var card = document.getElementById('lrc-fc-card');
		var actions = document.getElementById('lrc-fc-actions');
		var prog = document.getElementById('lrc-fc-progress');
		var done = document.getElementById('lrc-fc-done');
		var q = state.queue[state.idx];
		if (!q) { renderDone(); return; }
		done.hidden = true;
		card.hidden = false; actions.hidden = false;
		prog.textContent = t('Card') + ' ' + (state.idx + 1) + ' / ' + state.queue.length;
		card.textContent = '';
		actions.textContent = '';
		card.onclick = null;
		if (!state.flipped) {
			card.appendChild(el('p', { class: 'lrc-flashcard__stem', text: q.stem }));
			card.appendChild(el('p', { class: 'lrc-hint', text: t('Think of the answer, then show it.') }));
			var confidence = confidenceView();
			if (confidence) card.appendChild(confidence);
			card.onclick = function () { state.flipped = true; render(); };
			var flip = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Show answer') });
			flip.addEventListener('click', function () { state.flipped = true; render(); });
			actions.appendChild(flip);
		} else {
			var answer = answerText(q);
			card.appendChild(el('p', { class: 'lrc-flashcard__stem', text: q.stem }));
			if (answer) {
				card.appendChild(el('p', { class: 'lrc-flashcard__answer', text: answer }));
			} else {
				card.appendChild(el('div', { class: 'lrc-callout lrc-callout--warning', role: 'status' }, [
					el('p', { class: 'lrc-callout__title', text: t('Answer unavailable') }),
					el('p', { text: t('This card does not include answer data. Compare it with your course material and rate yourself honestly.') })
				]));
			}
			if (q.explanation) card.appendChild(el('p', { class: 'lrc-hint', text: q.explanation }));
			if (q.mnemonic) card.appendChild(el('p', { class: 'lrc-hint', text: q.mnemonic }));
			card.appendChild(el('p', { class: 'lrc-hint', text: t('Grade your recall honestly. Close means partially remembered and does not count as correct.') }));
			var wrong = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: t('Wrong'), disabled: state.answering });
			var close = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: t('Close (partial recall)'), disabled: state.answering });
			var right = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Right'), disabled: state.answering });
			wrong.addEventListener('click', function () { review('wrong'); });
			close.addEventListener('click', function () { review('close'); });
			right.addEventListener('click', function () { review('right'); });
			actions.appendChild(wrong); actions.appendChild(close); actions.appendChild(right);
		}
	}

	function setAnswerButtons(disabled) {
		var actions = document.getElementById('lrc-fc-actions');
		Array.prototype.forEach.call(actions.querySelectorAll('button'), function (b) { b.disabled = disabled; });
	}

	function review(grade) {
		var correct = grade === 'right';
		var q = state.queue[state.idx];
		if (!q || state.answering) return;
		state.answering = true;
		setAnswerButtons(true);
		if (!q._uuid) {
			q._uuid = (window.crypto && crypto.randomUUID) ? ('fc-' + crypto.randomUUID().replace(/-/g, '')).slice(0, 64) : ('fc-' + Date.now() + '-' + state.idx).slice(0, 64);
		}
		var body = {
			correct: correct,
			client_uuid: q._uuid,
			recall: { mode: 'self_grade', committed: true, options_revealed: true, grade: grade }
		};
		if (state.confidenceEnabled && state.confidence !== null) body.confidence = state.confidence;
		LRC.api('/questions/' + q.question_id + '/review', { method: 'POST', json: body })
			.then(function (r) {
				state.answering = false;
				state.reviewed++;
				if (grade === 'right') state.known++; else if (grade === 'close') state.close++; else state.missed++;
				rememberDue(r && r.due_at);
				state.idx++;
				state.flipped = false;
				state.confidence = null;
				render();
			})
			.catch(function (e) {
				state.answering = false;
				setAnswerButtons(false);
				LRC.handleError(e);
			});
	}

	function load() {
		var errorBox = document.getElementById('lrc-fc-error');
		if (errorBox) errorBox.hidden = true;
		document.getElementById('lrc-fc-done').hidden = true;
		document.getElementById('lrc-fc-progress').textContent = t('Loading…');
		LRC.api('/courses/' + courseId + '/cardqueue').then(function (r) {
			state.queue = r.queue || [];
			state.confidenceEnabled = r.confidence_enabled === true;
			state.confidence = null;
			state.idx = 0;
			state.flipped = false;
			state.reviewed = 0;
			state.known = 0;
			state.missed = 0;
			state.close = 0;
			state.nextDue = r.next_due || r.next_due_at || null;
			render();
		}).catch(function (e) {
			document.getElementById('lrc-fc-progress').textContent = '';
			document.getElementById('lrc-fc-card').hidden = true;
			document.getElementById('lrc-fc-actions').hidden = true;
			if (errorBox) {
				errorBox.hidden = false;
				var msg = errorBox.querySelector('.lrc-empty-state__text');
				if (msg) msg.textContent = (e && e.message) ? e.message : t('Cards could not be loaded.');
			}
			LRC.handleError(e);
		});
	}

	var retry = document.getElementById('lrc-fc-retry');
	if (retry) retry.addEventListener('click', load);
	load();
})();
