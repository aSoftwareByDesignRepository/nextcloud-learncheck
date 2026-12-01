(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	document.getElementById('lrc-new-course').addEventListener('click', function () {
		var title = document.getElementById('lrc-new-title').value.trim();
		if (!title) { LRC.toast(t('Title required'), 'warn'); return; }
		LRC.api('/courses', { method: 'POST', json: { title: title } })
			.then(function (r) { location.href = LRC.appBase() + '/author/course/' + r.course.id; })
			.catch(LRC.handleError);
	});
	LRC.api('/courses?author=1').then(function (r) {
		var host = document.getElementById('lrc-author-list');
		host.textContent = '';
		(r.courses || []).forEach(function (c) {
			var card = el('a', { class: 'lrc-card lrc-course-card', href: LRC.appBase() + '/author/course/' + c.id }, [
				el('h2', { class: 'lrc-course-card__title', text: c.title }),
				el('span', { class: 'lrc-badge', text: c.published ? t('Published') : t('Draft') })
			]);
			host.appendChild(card);
		});
	}).catch(LRC.handleError);
})();
