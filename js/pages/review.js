(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var courseSel = document.getElementById('lrc-review-course');
	var errorBox = document.getElementById('lrc-review-error');
	var noCourses = document.getElementById('lrc-review-no-courses');
	var summary = document.getElementById('lrc-review-summary');
	var reviewList = document.getElementById('lrc-review-list');
	var flagList = document.getElementById('lrc-flag-list');
	var reviewCount = document.getElementById('lrc-review-count');
	var flagCount = document.getElementById('lrc-flag-count');
	var loadGeneration = 0;
	if (!courseSel || !reviewList || !flagList) return;

	function dateText(value) {
		if (!value) return '';
		var formatted = LRC.fmtDate(value);
		return formatted && formatted !== '—' ? formatted : '';
	}

	function emptyState(title, text) {
		return el('div', { class: 'lrc-empty-state lrc-review-empty' }, [
			el('h3', { class: 'lrc-empty-state__title', text: title }),
			el('p', { class: 'lrc-empty-state__text', text: text })
		]);
	}

	function countText(count, singular, plural) {
		if (singular === 'answer') return count === 1 ? t('1 answer') : t('%s answers', [String(count)]);
		return count === 1 ? t('1 report') : t('%s reports', [String(count)]);
	}

	function setBusy(card, busy) {
		card.querySelectorAll('button').forEach(function (button) { button.disabled = busy; });
	}

	function removeAndUpdate(card, kind) {
		card.remove();
		updateCounts();
		if (kind === 'review' && !reviewList.querySelector('.lrc-review-card')) renderReviewEmpty();
		if (kind === 'flag' && !flagList.querySelector('.lrc-review-card')) renderFlagEmpty();
	}

	function updateCounts() {
		var reviews = reviewList.querySelectorAll('.lrc-review-card').length;
		var flags = flagList.querySelectorAll('.lrc-review-card').length;
		reviewCount.textContent = countText(reviews, 'answer', 'answers');
		flagCount.textContent = countText(flags, 'report', 'reports');
		summary.hidden = reviews + flags === 0;
		summary.textContent = reviews + flags === 0
			? ''
			: t('%s waiting: %s, %s', [String(reviews + flags), countText(reviews, 'answer'), countText(flags, 'report')]);
	}

	function renderReviewEmpty() {
		reviewList.textContent = '';
		reviewList.appendChild(emptyState(t('No answers need review'), t('Learner answers that need a human decision will appear here.')));
	}

	function renderFlagEmpty() {
		flagList.textContent = '';
		flagList.appendChild(emptyState(t('No question reports'), t('When learners report a broken or unclear question, it will appear here.')));
	}

	function reviewCard(rv) {
		var answered = dateText(rv.responded_at);
		var correct = el('button', { class: 'lrc-btn lrc-btn--primary lrc-review-card__action', type: 'button', text: t('Mark correct') });
		var wrong = el('button', { class: 'lrc-btn lrc-btn--secondary lrc-review-card__action', type: 'button', text: t('Mark incorrect') });
		var card = el('article', { class: 'lrc-card lrc-review-card' }, [
			el('div', { class: 'lrc-review-card__head' }, [
				el('div', { class: 'lrc-review-card__question' }, [
					el('span', { class: 'lrc-overline', text: t('Question') }),
					el('h3', { class: 'lrc-review-card__title', text: rv.question_stem || t('Question unavailable') })
				]),
				LRC.badge('warn', t('Needs decision'))
			]),
			el('dl', { class: 'lrc-review-facts' }, [
				el('div', {}, [el('dt', { text: t('Learner') }), el('dd', { text: rv.learner_uid || t('Unknown learner') })]),
				answered ? el('div', {}, [el('dt', { text: t('Answered') }), el('dd', { text: answered })]) : null,
				el('div', { class: 'lrc-review-facts__answer' }, [el('dt', { text: t('Learner answer') }), el('dd', { text: rv.answer_text || t('No answer text') })])
			]),
			el('div', { class: 'lrc-actions lrc-review-card__actions' }, [correct, wrong])
		]);
		correct.addEventListener('click', function () { resolveReview(rv.id, true, card); });
		wrong.addEventListener('click', function () { resolveReview(rv.id, false, card); });
		return card;
	}

	function flagCard(flag) {
		var created = dateText(flag.created_at);
		var resolve = el('button', { class: 'lrc-btn lrc-btn--secondary lrc-review-card__action', type: 'button', text: t('Mark resolved') });
		var edit = el('a', {
			class: 'lrc-btn lrc-btn--secondary lrc-review-card__action',
			href: LRC.appBase() + '/author/question/' + flag.question_id,
			text: t('Open question')
		});
		var card = el('article', { class: 'lrc-card lrc-review-card' }, [
			el('div', { class: 'lrc-review-card__head' }, [
				el('div', { class: 'lrc-review-card__question' }, [
					el('span', { class: 'lrc-overline', text: t('Reported question') }),
					el('h3', { class: 'lrc-review-card__title', text: flag.question_stem || t('Question unavailable') })
				]),
				LRC.badge('danger', t('Reported'))
			]),
			el('dl', { class: 'lrc-review-facts' }, [
				el('div', {}, [el('dt', { text: t('Reported by') }), el('dd', { text: flag.reporter_uid || t('Unknown learner') })]),
				created ? el('div', {}, [el('dt', { text: t('Reported') }), el('dd', { text: created })]) : null,
				el('div', { class: 'lrc-review-facts__answer' }, [el('dt', { text: t('Problem') }), el('dd', { text: flag.comment || flag.reason || t('No reason given') })])
			]),
			el('div', { class: 'lrc-actions lrc-review-card__actions' }, [edit, resolve])
		]);
		resolve.addEventListener('click', function () {
			setBusy(card, true);
			LRC.api('/flags/' + flag.id + '/resolve', { method: 'POST', json: {} })
				.then(function () { removeAndUpdate(card, 'flag'); LRC.toast(t('Report resolved'), 'success'); })
				.catch(function (e) { setBusy(card, false); LRC.handleError(e); });
		});
		return card;
	}

	function resolveReview(id, correct, card) {
		setBusy(card, true);
		LRC.api('/reviews/' + id, { method: 'POST', json: { correct: correct } })
			.then(function () {
				removeAndUpdate(card, 'review');
				LRC.toast(correct ? t('Answer marked correct') : t('Answer marked incorrect'), 'success');
			})
			.catch(function (e) { setBusy(card, false); LRC.handleError(e); });
	}

	function load() {
		var id = courseSel.value;
		if (!id) return;
		var generation = ++loadGeneration;
		errorBox.hidden = true;
		reviewList.textContent = '';
		flagList.textContent = '';
		reviewList.appendChild(el('p', { class: 'lrc-loading', role: 'status', text: t('Loading…') }));
		flagList.appendChild(el('p', { class: 'lrc-loading', role: 'status', text: t('Loading…') }));
		Promise.all([
			LRC.api('/courses/' + id + '/reviews'),
			LRC.api('/courses/' + id + '/flags')
		]).then(function (res) {
			if (generation !== loadGeneration) return;
			reviewList.textContent = '';
			flagList.textContent = '';
			var reviews = res[0].reviews || [];
			var flags = (res[1].flags || []).filter(function (flag) { return flag.status === 'open'; });
			if (reviews.length) reviews.forEach(function (rv) { reviewList.appendChild(reviewCard(rv)); });
			else renderReviewEmpty();
			if (flags.length) flags.forEach(function (flag) { flagList.appendChild(flagCard(flag)); });
			else renderFlagEmpty();
			updateCounts();
		}).catch(function (e) {
			if (generation !== loadGeneration) return;
			reviewList.textContent = '';
			flagList.textContent = '';
			summary.hidden = true;
			reviewCount.textContent = '';
			flagCount.textContent = '';
			var copy = errorBox.querySelector('.lrc-empty-state__text');
			copy.textContent = (e && e.message) || t('Check your connection and try again.');
			errorBox.hidden = false;
			LRC.handleError(e);
		});
	}

	courseSel.disabled = true;
	courseSel.appendChild(el('option', { value: '', text: t('Loading courses…') }));
	LRC.api('/courses?author=1').then(function (r) {
		var courses = r.courses || [];
		courseSel.textContent = '';
		if (!courses.length) {
			noCourses.hidden = false;
			courseSel.disabled = true;
			return;
		}
		courses.forEach(function (c) { courseSel.appendChild(el('option', { value: c.id, text: c.title })); });
		courseSel.disabled = false;
		courseSel.addEventListener('change', load);
		document.getElementById('lrc-review-retry').addEventListener('click', load);
		load();
	}).catch(function (e) {
		var copy = errorBox.querySelector('.lrc-empty-state__text');
		copy.textContent = (e && e.message) || t('Check your connection and try again.');
		errorBox.hidden = false;
		LRC.handleError(e);
	});
})();
