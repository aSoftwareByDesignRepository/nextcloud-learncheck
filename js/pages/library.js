(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	LRC.api('/courses').then(function (data) {
		var host = document.getElementById('lrc-library-list');
		host.textContent = '';
		var courses = data.courses || [];
		document.getElementById('lrc-library-empty').hidden = courses.length > 0;
		courses.forEach(function (c) {
			host.appendChild(el('a', { class: 'lrc-card lrc-course-card', href: LRC.appBase() + '/course/' + c.id }, [
				el('h2', { class: 'lrc-course-card__title', text: c.title }),
				c.description ? el('p', { class: 'lrc-course-card__desc', text: c.description }) : null,
				el('span', { class: 'lrc-badge lrc-badge--neutral', text: c.visibility })
			]));
		});
	}).catch(LRC.handleError);
})();
