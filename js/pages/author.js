(function () {
	'use strict';
	if (!window.LRC) return;
	var el = LRC.el, t = LRC.t;

	var courses = [];
	var panel = null;
	var loadGeneration = 0;
	var host = document.getElementById('lrc-author-list');
	var count = document.getElementById('lrc-author-count');
	var empty = document.getElementById('lrc-author-empty');
	var error = document.getElementById('lrc-author-error');
	var filterForm = document.getElementById('lrc-author-filter-form');
	var createForm = document.getElementById('lrc-author-create-form');
	var titleInput = document.getElementById('lrc-new-title');
	var titleError = document.getElementById('lrc-new-title-error');
	var createButton = document.getElementById('lrc-new-course');
	var createStatus = document.getElementById('lrc-author-create-status');
	if (!host || !filterForm || !createForm) return;

	function text(value) {
		return String(value || '').toLocaleLowerCase();
	}

	function visibilityLabel(value) {
		if (value === 'instance') return t('Instance');
		if (value === 'shared') return t('Shared');
		return t('Private');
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
		if (q && text(course.title + ' ' + course.description).indexOf(q) === -1) return false;
		if (visibility && course.visibility !== visibility) return false;
		if (published === 'published' && !course.published) return false;
		if (published === 'draft' && course.published) return false;
		return true;
	}

	function updatedText(course) {
		if (!course.updated_at) return '';
		var formatted = LRC.fmtDate(course.updated_at);
		return formatted && formatted !== '—' ? t('Updated %s', [formatted]) : '';
	}

	function courseCard(course) {
		var badges = [
			statusBadge(course),
			LRC.badge('neutral', visibilityLabel(course.visibility))
		];
		if (course.cert_track) badges.push(LRC.badge('info', t('Certificate')));
		var updated = updatedText(course);
		return el('a', {
			class: 'lrc-card lrc-course-card lrc-course-card--compact lrc-author-course-card',
			href: LRC.appBase() + '/author/course/' + course.id,
			'aria-label': t('Continue authoring') + ': ' + course.title
		}, [
			el('div', { class: 'lrc-course-card__top' }, [
				el('h2', { class: 'lrc-course-card__title', text: course.title })
			]),
			course.description
				? el('p', { class: 'lrc-course-card__desc', text: course.description })
				: el('p', { class: 'lrc-course-card__desc lrc-course-card__desc--empty', text: t('No description yet.') }),
			el('span', { class: 'lrc-course-card__footer' }, [
				el('span', { class: 'lrc-course-card__meta' }, badges),
				el('span', { class: 'lrc-course-card__bottom' }, [
					updated ? el('span', { class: 'lrc-course-card__updated', text: updated }) : null,
					el('span', { class: 'lrc-course-card__cta', text: t('Continue authoring') + ' →' })
				])
			])
		]);
	}

	function render(params) {
		var effectiveParams = params || new URLSearchParams();
		var visible = courses.filter(function (course) { return matches(course, effectiveParams); });
		host.textContent = '';
		count.textContent = courses.length
			? t('Showing %s of %s courses', [String(visible.length), String(courses.length)])
			: '';
		visible.forEach(function (course) { host.appendChild(courseCard(course)); });

		var clearButton = document.getElementById('lrc-author-clear-empty');
		empty.hidden = visible.length !== 0;
		if (!empty.hidden) {
			var title = empty.querySelector('.lrc-empty-state__title');
			var copy = empty.querySelector('.lrc-empty-state__text');
			if (!courses.length) {
				title.textContent = t('No editable courses yet');
				copy.textContent = t('Create your first course above. It will appear here as soon as it exists.');
				clearButton.hidden = true;
			} else {
				title.textContent = t('No courses match your filters');
				copy.textContent = t('Try different filters or clear them to see more courses.');
				clearButton.hidden = false;
			}
		}
	}

	function courseTime(course) {
		var value = Date.parse(course.updated_at || '');
		return Number.isFinite(value) ? value : 0;
	}

	function load() {
		var generation = ++loadGeneration;
		error.hidden = true;
		empty.hidden = true;
		host.textContent = '';
		host.appendChild(el('p', { class: 'lrc-loading', role: 'status', text: t('Loading…') }));
		LRC.api('/courses?author=1').then(function (data) {
			if (generation !== loadGeneration) return;
			courses = (data.courses || []).slice().sort(function (a, b) {
				var byTime = courseTime(b) - courseTime(a);
				return byTime || String(a.title || '').localeCompare(String(b.title || ''));
			});
			if (panel) panel.apply(); else render(new URLSearchParams(location.search));
		}).catch(function (e) {
			if (generation !== loadGeneration) return;
			host.textContent = '';
			var copy = error.querySelector('.lrc-empty-state__text');
			copy.textContent = (e && e.message) || t('Check your connection and try again.');
			error.hidden = false;
			LRC.handleError(e);
		});
	}

	function setTitleError(message) {
		titleInput.setAttribute('aria-invalid', 'true');
		titleError.textContent = message;
		titleError.hidden = false;
	}

	function clearTitleError() {
		titleInput.setAttribute('aria-invalid', 'false');
		titleError.textContent = '';
		titleError.hidden = true;
	}

	function setCreateStatus(kind, message) {
		createStatus.textContent = message || '';
		createStatus.className = 'lrc-author-create__status' + (kind ? ' lrc-author-create__status--' + kind : '');
	}

	createForm.addEventListener('submit', function (ev) {
		ev.preventDefault();
		clearTitleError();
		setCreateStatus('', '');
		var title = titleInput.value.trim();
		if (!title) {
			setTitleError(t('Enter a course title.'));
			titleInput.focus();
			return;
		}
		var payload = {
			title: title,
			visibility: document.getElementById('lrc-new-visibility').value || 'private'
		};
		var description = document.getElementById('lrc-new-description').value.trim();
		if (description) payload.description = description;

		createButton.disabled = true;
		setCreateStatus('saving', t('Creating…'));
		LRC.api('/courses', { method: 'POST', json: payload })
			.then(function (r) {
				location.href = LRC.appBase() + '/author/course/' + r.course.id;
			})
			.catch(function (e) {
				setCreateStatus('error', (e && e.message) || t('Course could not be created.'));
				if (e && e.fields && e.fields.title) setTitleError(t('Enter a valid course title.'));
				else LRC.handleError(e);
			})
			.finally(function () {
				createButton.disabled = false;
			});
	});
	titleInput.addEventListener('input', clearTitleError);

	panel = LRC.initFilterPanel({
		form: filterForm,
		onApply: function (params) { render(params); }
	});
	document.getElementById('lrc-author-retry').addEventListener('click', load);
	document.getElementById('lrc-author-clear-empty').addEventListener('click', function () { panel.reset(); });
	load();
})();
