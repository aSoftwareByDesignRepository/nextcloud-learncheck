(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var root = document.querySelector('.lrc-pubshare');
	if (!root) return;
	var token = root.dataset.token;
	var base = LRC.appBase() + '/s/' + token;
	var state = {
		questions: [], idx: 0, correct: 0, answered: false, answering: false,
		feedback: null, uuid: guestUuid()
	};

	function guestUuid() {
		if (window.crypto && crypto.randomUUID) return ('g' + crypto.randomUUID().replace(/-/g, '')).slice(0, 64);
		return ('guest' + Date.now() + Math.random().toString(36).slice(2)).replace(/[^A-Za-z0-9_-]/g, '').slice(0, 64);
	}

	function text(v) {
		return (v === null || v === undefined) ? '' : String(v);
	}

	function fetchJson(url, opts) {
		opts = opts || {};
		return fetch(url, opts).then(function (res) {
			return res.json().catch(function () { return {}; }).then(function (body) {
				if (!res.ok) {
					var err = new Error(body.message || body.error || t('The practice questions could not be reached.'));
					err.status = res.status;
					throw err;
				}
				return body;
			});
		});
	}

	function shuffle(items) {
		var out = items.slice();
		for (var i = out.length - 1; i > 0; i--) {
			var j = Math.floor(Math.random() * (i + 1));
			var tmp = out[i]; out[i] = out[j]; out[j] = tmp;
		}
		return out;
	}

	function setDisabled(disabled) {
		var form = document.getElementById('lrc-ps-form');
		if (form) Array.prototype.forEach.call(form.querySelectorAll('input,textarea,button'), function (c) { c.disabled = disabled; });
	}

	function localError(message) {
		var form = document.getElementById('lrc-ps-form');
		if (!form) return;
		var old = form.querySelector('[data-lrc-ps-error]');
		if (old) old.remove();
		form.appendChild(el('div', { class: 'lrc-callout lrc-callout--error', role: 'alert', 'data-lrc-ps-error': '1' }, [
			el('p', { class: 'lrc-callout__title', text: message })
		]));
	}

	function clearLocalError() {
		var old = document.querySelector('[data-lrc-ps-error]');
		if (old) old.remove();
	}

	function refreshOrderingButtons(ol) {
		Array.prototype.forEach.call(ol.children, function (li, i) {
			var up = li.querySelector('[data-move="up"]');
			var down = li.querySelector('[data-move="down"]');
			if (up) up.disabled = state.answering || state.answered || i === 0;
			if (down) down.disabled = state.answering || state.answered || i === ol.children.length - 1;
		});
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

	function orderingFieldset(q) {
		var fs = el('fieldset', { class: 'lrc-fieldset' });
		fs.appendChild(el('legend', { text: t('Put the items in the correct order') }));
		var live = el('p', { class: 'lrc-sr-only', role: 'status', 'aria-live': 'polite' });
		var ol = el('ol', { class: 'lrc-ordering' });
		((q.payload && q.payload.items) || []).map(text).forEach(function (item) {
			var li = el('li', { class: 'lrc-ordering__item', 'data-item': item });
			var up = el('button', { class: 'lrc-btn lrc-btn--ghost lrc-btn--sm', type: 'button', 'data-move': 'up', 'aria-label': t('Move up') + ': ' + item, text: t('Up') });
			var down = el('button', { class: 'lrc-btn lrc-btn--ghost lrc-btn--sm', type: 'button', 'data-move': 'down', 'aria-label': t('Move down') + ': ' + item, text: t('Down') });
			up.addEventListener('click', function () { moveOrdering(ol, li, -1, live); });
			down.addEventListener('click', function () { moveOrdering(ol, li, 1, live); });
			li.appendChild(el('span', { text: item })); li.appendChild(up); li.appendChild(down);
			ol.appendChild(li);
		});
		refreshOrderingButtons(ol);
		fs.appendChild(ol);
		fs.appendChild(el('p', { class: 'lrc-hint', text: t('Use the Up and Down buttons to arrange the items.') }));
		fs.appendChild(live);
		return fs;
	}

	function buildForm(q) {
		var form = el('form', { class: 'lrc-question__form', id: 'lrc-ps-form' });
		form.addEventListener('submit', function (ev) { ev.preventDefault(); submitCurrent(); });
		form.appendChild(el('input', {
			type: 'text', name: 'lrc_website', class: 'lrc-sr-only', tabindex: '-1',
			autocomplete: 'off', 'aria-hidden': 'true'
		}));
		if (q.type === 'single' || q.type === 'truefalse') {
			var tf = LRC.tfLabels(q);
			var opts = q.type === 'truefalse' ? [{ id: 'true', text: tf['true'] }, { id: 'false', text: tf['false'] }] : ((q.payload && q.payload.options) || []);
			var fs = el('fieldset', { class: 'lrc-fieldset' });
			fs.appendChild(el('legend', { text: q.type === 'truefalse' ? t('Choose true or false') : t('Choose one answer') }));
			opts.forEach(function (o) {
				var b = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: text(o.text || o.id), disabled: state.answering || state.answered });
				b.addEventListener('click', function () { answer(q.type === 'truefalse' ? o.id === 'true' : o.id); });
				fs.appendChild(b);
			});
			form.appendChild(fs);
		} else if (q.type === 'multi') {
			var multi = el('fieldset', { class: 'lrc-fieldset' });
			multi.appendChild(el('legend', { text: t('Choose every correct answer') }));
			((q.payload && q.payload.options) || []).forEach(function (o, i) {
				var id = 'lrc-ps-opt-' + state.idx + '-' + i;
				multi.appendChild(el('label', { class: 'lrc-option', 'for': id }, [
					el('input', { type: 'checkbox', id: id, value: o.id, disabled: state.answering || state.answered }),
					el('span', { text: text(o.text || o.id) })
				]));
			});
			form.appendChild(multi);
			form.appendChild(el('button', { class: 'lrc-btn lrc-btn--primary', type: 'submit', text: t('Check answer'), disabled: state.answering || state.answered }));
		} else if (q.type === 'numeric' || q.type === 'freetext') {
			var inputId = 'lrc-ps-answer-text';
			var input = q.type === 'freetext'
				? el('textarea', { class: 'lrc-textarea', id: inputId, name: 'answer', rows: '4', required: 'required', disabled: state.answering || state.answered })
				: el('input', { class: 'lrc-input', id: inputId, name: 'answer', type: 'text', inputmode: 'decimal', autocomplete: 'off', required: 'required', disabled: state.answering || state.answered });
			form.appendChild(el('div', { class: 'lrc-field' }, [
				el('label', { class: 'lrc-label', 'for': inputId, text: q.type === 'numeric' ? t('Numeric answer') : t('Your answer') }),
				input
			]));
			form.appendChild(el('button', { class: 'lrc-btn lrc-btn--primary', type: 'submit', text: t('Check answer'), disabled: state.answering || state.answered }));
		} else if (q.type === 'ordering') {
			form.appendChild(orderingFieldset(q));
			form.appendChild(el('button', { class: 'lrc-btn lrc-btn--primary', type: 'submit', text: t('Check answer'), disabled: state.answering || state.answered }));
		} else {
			form.appendChild(el('div', { class: 'lrc-callout lrc-callout--warning' }, [
				el('p', { class: 'lrc-callout__title', text: t('Unsupported question type') }),
				el('p', { text: t('This question cannot be answered in the public practice view.') })
			]));
		}
		return form;
	}

	function feedbackView() {
		var r = state.feedback;
		if (!r) return null;
		var kind = 'info', title = t('Answer recorded');
		if (r.correct === true) { kind = 'success'; title = t('Correct'); }
		else if (r.correct === false) { kind = 'warning'; title = t('Not quite'); }
		else if (r.needs_review) title = t('Thanks — this answer needs review');
		else if (r.deduplicated) title = t('This answer was already recorded');
		return el('div', { class: 'lrc-callout lrc-callout--' + kind, role: 'status', 'aria-live': 'polite' }, [
			el('p', { class: 'lrc-callout__title', text: title })
		]);
	}

	function render() {
		var qHost = document.getElementById('lrc-ps-question');
		var prog = document.getElementById('lrc-ps-progress');
		var result = document.getElementById('lrc-ps-result');
		var q = state.questions[state.idx];
		result.hidden = true;
		if (!q) {
			qHost.hidden = true;
			prog.textContent = '';
			result.hidden = false;
			result.textContent = '';
			result.appendChild(el('h2', { class: 'lrc-card__title', text: t('Done') }));
			result.appendChild(el('p', { text: state.correct + ' / ' + state.questions.length + ' ' + t('correct') }));
			var again = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Start again') });
			again.addEventListener('click', function () { location.reload(); });
			result.appendChild(again);
			return;
		}
		qHost.hidden = false;
		prog.textContent = t('Question') + ' ' + (state.idx + 1) + ' / ' + state.questions.length;
		qHost.textContent = '';
		qHost.appendChild(el('h2', { class: 'lrc-question__stem', text: q.stem }));
		qHost.appendChild(buildForm(q));
		var fb = feedbackView();
		if (fb) qHost.appendChild(fb);
		if (state.answered) {
			var row = el('div', { class: 'lrc-fc-actions' });
			var next = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: state.idx + 1 >= state.questions.length ? t('Finish') : t('Next question') });
			next.addEventListener('click', function () {
				state.idx++;
				state.answered = false;
				state.feedback = null;
				render();
			});
			row.appendChild(next);
			qHost.appendChild(row);
			setTimeout(function () { next.focus(); }, 0);
		}
	}

	function currentAnswer() {
		var q = state.questions[state.idx];
		var form = document.getElementById('lrc-ps-form');
		if (!form) return { valid: false, message: t('The answer form is not available.') };
		if (q.type === 'multi') {
			var selected = Array.prototype.map.call(form.querySelectorAll('input[type="checkbox"]:checked'), function (i) { return i.value; });
			return selected.length ? { valid: true, answer: selected } : { valid: false, message: t('Pick at least one answer') };
		}
		if (q.type === 'numeric' || q.type === 'freetext') {
			var input = form.querySelector('[name="answer"]');
			var val = input ? input.value.trim() : '';
			return val !== '' ? { valid: true, answer: { text: val } } : { valid: false, message: t('Enter an answer first') };
		}
		if (q.type === 'ordering') {
			return { valid: true, answer: Array.prototype.map.call(form.querySelectorAll('.lrc-ordering__item'), function (li) { return li.dataset.item; }) };
		}
		return { valid: false, message: t('Choose an answer first') };
	}

	function submitCurrent() {
		var collected = currentAnswer();
		if (!collected.valid) { localError(collected.message); return; }
		answer(collected.answer);
	}

	function answer(a) {
		var q = state.questions[state.idx];
		if (!q || state.answering || state.answered) return;
		state.answering = true;
		clearLocalError();
		setDisabled(true);
		fetchJson(base + '/answer', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
			body: JSON.stringify({
				question_id: q.question_id,
				answer: a,
				client_uuid: state.uuid,
				lrc_website: (document.querySelector('#lrc-ps-form [name="lrc_website"]') || {}).value || ''
			})
		}).then(function (r) {
			state.answering = false;
			state.answered = true;
			state.feedback = r || {};
			if (r && r.correct === true && !r.deduplicated) state.correct++;
			render();
		}).catch(function (e) {
			state.answering = false;
			setDisabled(false);
			localError((e && e.message) ? e.message : t('The answer could not be saved. Try again.'));
		});
	}

	function load() {
		var errBox = document.getElementById('lrc-ps-error');
		if (errBox) errBox.hidden = true;
		document.getElementById('lrc-ps-progress').textContent = t('Loading…');
		fetchJson(base + '/questions?client_uuid=' + encodeURIComponent(state.uuid), { headers: { 'Accept': 'application/json' } }).then(function (r) {
			state.questions = (r.questions || []).map(function (q) {
				if (q.type === 'ordering' && q.payload && Array.isArray(q.payload.items)) q.payload.items = shuffle(q.payload.items.map(text));
				return q;
			});
			if (!state.questions.length) {
				document.getElementById('lrc-ps-progress').textContent = '';
				var qHost = document.getElementById('lrc-ps-question');
				qHost.hidden = false;
				qHost.textContent = '';
				qHost.appendChild(el('div', { class: 'lrc-empty-state' }, [
					el('h2', { class: 'lrc-empty-state__title', text: t('No practice questions') }),
					el('p', { class: 'lrc-empty-state__text', text: t('This shared practice set is currently empty.') })
				]));
				return;
			}
			render();
		}).catch(function (e) {
			document.getElementById('lrc-ps-progress').textContent = '';
			document.getElementById('lrc-ps-question').hidden = true;
			if (errBox) {
				errBox.hidden = false;
				var msg = errBox.querySelector('.lrc-empty-state__text');
				if (msg) msg.textContent = (e && e.message) ? e.message : t('The practice questions could not be loaded.');
			}
		});
	}

	var retry = document.getElementById('lrc-ps-retry');
	if (retry) retry.addEventListener('click', load);
	load();
})();
