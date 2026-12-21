(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;
	var courses = [];
	var panel = null;
	var host = document.getElementById('lrc-library-list');
	var count = document.getElementById('lrc-library-count');
	var empty = document.getElementById('lrc-library-empty');
	var error = document.getElementById('lrc-library-error');
	var form = document.getElementById('lrc-library-filter-form');
	if (!host || !form) return;

	function text(value) {
		return String(value || '').toLocaleLowerCase();
	}

	function visibilityLabel(value) {
		return value === 'instance' ? t('Instance') : t('Private');
	}

	function statusBadge(course) {
		return course.published
			? LRC.badge('success', t('Published'))
			: LRC.badge('warn', t('Draft'));
	}

	function matches(course, params) {
		var q = text(params.get('q'));
		var visibility = params.get('visibility') || '';
		var published = params.get('published') || '';
		// FM-07: default view is enrolled only; 'all' keeps hidden courses
		// reachable, 'hidden' shows just them.
		var enrollment = params.get('enrollment') || '';
		if (enrollment === '' && course.hidden === true) return false;
		if (enrollment === 'hidden' && course.hidden !== true) return false;
		if (q && text(course.title + ' ' + course.description).indexOf(q) === -1) return false;
		if (visibility && course.visibility !== visibility) return false;
		if (published === 'published' && !course.published) return false;
		if (published === 'draft' && course.published) return false;
		return true;
	}

	function hiddenIds() {
		return courses.filter(function (c) { return c.hidden === true; }).map(function (c) { return c.id; });
	}

	function setHidden(course, hide, btn) {
		var ids = hiddenIds().filter(function (id) { return id !== course.id; });
		if (hide) ids.push(course.id);
		btn.disabled = true;
		LRC.api('/me/preferences', {
			method: 'PUT',
			json: { preferences: { hidden_course_ids: ids.join(',') } }
		}).then(function (r) {
			// Server truth wins: hidden_course_ids comes back roster-validated.
			var stored = String((r.preferences || {}).hidden_course_ids || '').split(',').filter(function (s) { return s !== ''; }).map(Number);
			courses.forEach(function (c) { c.hidden = stored.indexOf(c.id) !== -1; });
			render(new URLSearchParams(location.search));
			LRC.toast(hide ? t('Course hidden. Find it again under the Hidden filter.') : t('Course is back in your list.'), 'success');
		}).catch(function (e) {
			btn.disabled = false;
			LRC.handleError(e);
		});
	}

	function enrollToggle(course) {
		var hidden = course.hidden === true;
		var label = hidden ? t('Re-enroll') : t('Unenroll');
		var btn = el('button', {
			type: 'button',
			class: 'lrc-btn lrc-btn--ghost lrc-course-card__enroll',
			text: label,
			'aria-label': label + ': ' + course.title
		});
		if (course.obligated === true) {
			// Assigned compliance courses ignore the flag — the disabled
			// toggle is the honest reflection of the server-side rule, and
			// the reason is visible text (a title on a disabled control is
			// unreachable by keyboard, screen reader and touch).
			var reasonId = 'lrc-enroll-reason-' + course.id;
			btn.disabled = true;
			btn.setAttribute('aria-describedby', reasonId);
			return el('div', { class: 'lrc-course-card__enroll-col' }, [
				btn,
				el('p', {
					class: 'lrc-hint lrc-course-card__enroll-reason', id: reasonId,
					text: t('This course is assigned to you — it cannot be hidden.')
				})
			]);
		}
		btn.addEventListener('click', function () { setHidden(course, !hidden, btn); });
		return btn;
	}

	function courseCard(course) {
		var meta = el('span', { class: 'lrc-course-card__meta' }, [
			statusBadge(course),
			LRC.badge('neutral', visibilityLabel(course.visibility))
		]);
		// The open-card stays a plain link; the enroll toggle is a sibling —
		// interactive elements never nest inside anchors. No aria-label here:
		// a name that omits the visible badges/description fails WCAG 2.5.3,
		// so the card's own text is the accessible name.
		var open = el('a', {
			class: 'lrc-card lrc-course-card',
			href: LRC.appBase() + '/course/' + course.id
		}, [
			el('div', { class: 'lrc-course-card__top' }, [
				el('h2', { class: 'lrc-course-card__title', text: course.title })
			]),
			course.description ? el('p', { class: 'lrc-course-card__desc', text: course.description }) : null,
			el('span', { class: 'lrc-course-card__footer' }, [
				meta,
				el('span', { class: 'lrc-course-card__cta', text: t('Open course') + ' →' })
			])
		]);
		return el('div', { class: 'lrc-course-card-wrap' }, [open, enrollToggle(course)]);
	}

	function render(params) {
		var visible = courses.filter(function (course) { return matches(course, params || new URLSearchParams()); });
		host.textContent = '';
		empty.hidden = visible.length !== 0;
		count.textContent = courses.length
			? t('Showing %s of %s courses', [String(visible.length), String(courses.length)])
			: '';
		visible.forEach(function (course) { host.appendChild(courseCard(course)); });
		if (!courses.length) {
			empty.hidden = false;
			empty.querySelector('.lrc-empty-state__title').textContent = t('No courses yet.');
			empty.querySelector('.lrc-empty-state__text').textContent = t('When courses are shared with you, they will appear here.');
		} else {
			empty.querySelector('.lrc-empty-state__title').textContent = t('No courses match your filters');
			empty.querySelector('.lrc-empty-state__text').textContent = t('Try different filters or clear them to see more courses.');
		}
	}

	function load() {
		error.hidden = true;
		host.textContent = '';
		host.appendChild(el('p', { class: 'lrc-loading', role: 'status', text: t('Loading…') }));
		LRC.api('/courses').then(function (data) {
			courses = data.courses || [];
			if (panel) panel.apply(); else render(new URLSearchParams(location.search));
		}).catch(function (e) {
			host.textContent = '';
			error.hidden = false;
			LRC.handleError(e);
		});
	}

	panel = LRC.initFilterPanel({
		form: form,
		onApply: function (params) { render(params); }
	});
	document.getElementById('lrc-library-retry').addEventListener('click', load);
	document.getElementById('lrc-library-clear-empty').addEventListener('click', function () { panel.reset(); });
	load();
})();
