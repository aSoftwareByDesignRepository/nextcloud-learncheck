(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var courseSel = document.getElementById('lrc-review-course');
	var courses = [];

	function load() {
		var id = courseSel.value;
		if (!id) return;
		LRC.api('/courses/' + id + '/reviews').then(function (r) {
			var host = document.getElementById('lrc-review-list');
			host.textContent = '';
			(r.reviews || []).forEach(function (rv) {
				var card = el('div', { class: 'lrc-card' }, [
					el('strong', { text: t('Response') + ' #' + rv.response_id }),
					el('span', { text: ' · ' + rv.created_at })
				]);
				var ok = el('button', { class: 'lrc-btn lrc-btn--primary', type: 'button', text: t('Mark correct') });
				var no = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: t('Mark wrong') });
				ok.addEventListener('click', function () { resolve(rv.id, true, card); });
				no.addEventListener('click', function () { resolve(rv.id, false, card); });
				card.appendChild(ok); card.appendChild(no);
				host.appendChild(card);
			});
			if ((r.reviews || []).length === 0) host.appendChild(el('p', { class: 'lrc-empty', text: t('Queue is empty.') }));
		}).catch(LRC.handleError);
		LRC.api('/courses/' + id + '/flags').then(function (r) {
			var host = document.getElementById('lrc-flag-list');
			host.textContent = '';
			(r.flags || []).forEach(function (f) {
				var card = el('div', { class: 'lrc-card' }, [
					el('strong', { text: t('Question') + ' #' + f.question_id }),
					el('p', { text: f.reason || '' })
				]);
				var res = el('button', { class: 'lrc-btn lrc-btn--secondary', type: 'button', text: t('Resolve') });
				res.addEventListener('click', function () {
					LRC.api('/flags/' + f.id + '/resolve', { method: 'POST', json: {} }).then(function () { card.remove(); }).catch(LRC.handleError);
				});
				card.appendChild(res);
				host.appendChild(card);
			});
		}).catch(LRC.handleError);
	}

	function resolve(id, correct, card) {
		LRC.api('/reviews/' + id, { method: 'POST', json: { correct: correct } })
			.then(function () { card.remove(); LRC.toast(t('Resolved'), 'success'); })
			.catch(LRC.handleError);
	}

	LRC.api('/courses?author=1').then(function (r) {
		courses = r.courses || [];
		courses.forEach(function (c) { courseSel.appendChild(el('option', { value: c.id, text: c.title })); });
		courseSel.addEventListener('change', load);
		load();
	}).catch(LRC.handleError);
})();
