// @ts-check
const { test, expect } = require('@playwright/test');
const { createFixtureUser, beginSessionFromIntro, loginAs, teardownFixtureActorCourse, occ, deleteFixtureUser } = require('./fixture-user');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

function question(mark, n) {
	return {
		type: 'single',
		stem: `${mark} stem ${n}?`,
		payload: { options: [
			{ id: 'a', text: 'Alpha', correct: true },
			{ id: 'b', text: 'Beta', correct: false },
			{ id: 'c', text: 'Gamma', correct: false },
		] },
		tags: ['journey'],
	};
}

async function createCourseWithQuiz(page, mark, questions) {
	const created = await api(page, 'POST', '/courses', {
		title: `${mark} course`,
		description: 'test-v2 journey fixture',
		published: 1,
	});
	const courseId = created.course.id;
	const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} pool` });
	const poolId = pool.pool.id;
	for (const q of questions) {
		await api(page, 'POST', `/pools/${poolId}/questions`, q);
	}
	const mod = await api(page, 'POST', `/courses/${courseId}/modules`, {
		title: `${mark} quiz`,
		kind: 'quiz',
		required: 0,
		payload: { pool_id: poolId, pass_percent: 0, question_count: questions.length },
	});
	return { courseId, poolId, moduleId: mod.module.id };
}

async function fixtureActor(browser, mark) {
	const actor = createFixtureUser(mark, 'actor', ['lrc_authors']);
	const session = await loginAs(browser, actor);
	await session.page.goto('/apps/learncheck/author');
	return { actor, session };
}

test.describe('test-v2 feedback journeys', () => {
	// These journeys drive a shared dev instance: setup + body + fixture
	// teardown (course delete, user deletion) share one clock, and a busy
	// instance easily exceeds the 30s default. The body itself completes in
	// ~20s when idle; the budget is for the teardown tail, not for retries.
	test.describe.configure({ timeout: 90_000 });
	// FM-02 + FM-03 (T8/T9): leave mid-quiz -> honest "In progress" + Continue
	// -> lands on the first unanswered question -> explicit "Start over"
	// destroys progress behind a named-loss dialog.
	test('resume at first unanswered question, then explicit restart', async ({ page, browser }) => {
		const mark = 'rv' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		const adminPage = page;
		let actor = null, actorSession = null;
		await adminPage.goto('/apps/learncheck/author');
		try {
			({ actor, session: actorSession } = await fixtureActor(browser, mark));
			page = actorSession.page;
			const fx = await createCourseWithQuiz(page, mark, [question(mark, 1), question(mark, 2), question(mark, 3)]);
			courseId = fx.courseId;

			// Start the quiz and answer the first rendered question.
			await page.goto(`/apps/learncheck/course/${courseId}`);
			await page.locator('#lrc-module-list [data-start]').first().click();
			await page.waitForURL(/\/apps\/learncheck\/session\/\d+$/);
			const attemptId = Number(page.url().match(/session\/(\d+)/)[1]);
			await beginSessionFromIntro(page);
			const firstStem = (await page.locator('.lrc-question__stem').innerText()).trim();
			await page.locator('#lrc-session-form input[type="radio"]').first().check();
			await expect(page.locator('#lrc-session-callout, .lrc-callout')).toHaveText(/Correct|Not quite/);

			// Leave without submitting — back on the course page the module
			// must say "In progress" with a Continue CTA, not "Not started".
			await page.goto(`/apps/learncheck/course/${courseId}`);
			await expect(page.locator('.lrc-badge--warn', { hasText: 'In progress' })).toHaveCount(1);
			const cont = page.locator(`a.lrc-module__action[href*="/session/${attemptId}"]`, { hasText: 'Continue' });
			await expect(cont).toBeVisible();

			// Resume: intro names the progress, then lands on the next
			// unanswered question — never silently replaying answered ones.
			await cont.click();
			await page.waitForURL(new RegExp(`/apps/learncheck/session/${attemptId}$`));
			await expect(page.locator('.lrc-session-intro__title')).toHaveText(/Continue/);
			await expect(page.locator('.lrc-session-intro')).toContainText('1 of 3 questions answered');
			await expect(page.locator('.lrc-session-intro .lrc-btn--secondary', { hasText: 'Start over' })).toBeVisible();
			const attempt = await api(page, 'GET', `/attempts/${attemptId}`);
			const expectedStem = attempt.attempt.questions.find((q) => q.answered !== true).stem;
			await page.locator('.lrc-session-intro .lrc-btn--primary', { hasText: 'Continue' }).click();
			await expect(page.locator('.lrc-question__stem')).toHaveText(expectedStem);
			expect(expectedStem).not.toBe(firstStem);

			// Restart: reload -> intro -> "Start over" -> named-loss dialog
			// -> fresh attempt id, fresh order, intro back to Start session.
			await page.reload();
			await page.locator('.lrc-session-intro .lrc-btn--secondary', { hasText: 'Start over' }).click();
			const dialog = page.locator('dialog.lrc-dialog');
			await expect(dialog).toBeVisible();
			await expect(dialog).toContainText('answered questions will be lost');
			await dialog.locator('button[type="submit"]', { hasText: 'Start over' }).click();
			// The current URL already matches /session/N — wait for a DIFFERENT
			// attempt id, not just the pattern.
			await page.waitForURL(
				(url) => /\/apps\/learncheck\/session\/\d+$/.test(url.pathname) && !url.pathname.endsWith(`/${attemptId}`)
			);
			const newAttemptId = Number(page.url().match(/session\/(\d+)/)[1]);
			expect(newAttemptId).not.toBe(attemptId);
			await expect(page.locator('.lrc-session-intro')).toBeVisible();
			await expect(page.locator('.lrc-session-intro')).not.toContainText('questions answered');
			await expect(page.locator('.lrc-session-intro .lrc-btn--secondary', { hasText: 'Start over' })).toHaveCount(0);
		} finally {
			await teardownFixtureActorCourse({
				api, adminPage, actorPage: actorSession ? actorSession.page : null,
				actorSession, actor, courseId,
			});
		}
	});

	// FM-07 (T11): dashboard hide removes the course from "Your courses";
	// the library Hidden filter surfaces it with a Re-enroll control.
	test('dashboard hide filters course; library Hidden filter restores', async ({ page, browser }) => {
		const mark = 'hv' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		const adminPage = page;
		let actor = null, actorSession = null;
		await adminPage.goto('/apps/learncheck/author');
		try {
			({ actor, session: actorSession } = await fixtureActor(browser, mark));
			page = actorSession.page;
			const fx = await createCourseWithQuiz(page, mark, [question(mark, 1)]);
			courseId = fx.courseId;

			await page.goto('/apps/learncheck/');
			const wrap = page.locator('.lrc-home-course-row-wrap', { hasText: `${mark} course` });
			await expect(wrap).toBeVisible();
			await wrap.locator('.lrc-course-card__enroll', { hasText: 'Unenroll' }).click();
			await expect(page.locator('.lrc-home-course-row', { hasText: `${mark} course` })).toHaveCount(0);

			// Library default hides it; the Hidden filter surfaces it.
			await page.goto('/apps/learncheck/library');
			await expect(page.locator('.lrc-course-card', { hasText: `${mark} course` })).toHaveCount(0);
			await page.locator('#lrc-library-enrollment').selectOption('hidden');
			const card = page.locator('.lrc-course-card', { hasText: `${mark} course` });
			await expect(card).toBeVisible();
			await page.locator('.lrc-course-card__enroll', { hasText: 'Re-enroll' }).click();
			await page.locator('#lrc-library-enrollment').selectOption('all');
			await expect(page.locator('.lrc-course-card', { hasText: `${mark} course` })).toBeVisible();

			// Pref is server truth — reads back as csv on the user. The PUT is
			// async and the card re-renders only after it resolves; poll the
			// server instead of asserting immediately (loaded instance).
			await expect.poll(async () => String((await api(page, 'GET', '/me/preferences')).preferences.hidden_course_ids || ''), { timeout: 15_000 }).toBe('');
		} finally {
			await teardownFixtureActorCourse({
				api, adminPage, actorPage: actorSession ? actorSession.page : null,
				actorSession, actor, courseId,
			});
		}
	});

	// FM-08 (T4 ask): author previews a locked module read-only —
	// quiz preview is metadata-only (no stems), nothing is written.
	test('author preview of locked module is read-only metadata', async ({ page, browser }) => {
		const mark = 'pv' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		const adminPage = page;
		let actor = null, actorSession = null;
		await adminPage.goto('/apps/learncheck/author');
		try {
			({ actor, session: actorSession } = await fixtureActor(browser, mark));
			page = actorSession.page;
			const created = await api(page, 'POST', '/courses', {
				title: `${mark} course`, published: 1, path_mode: 'sequential',
			});
			courseId = created.course.id;
			// Required lesson first (never completed) -> quiz behind it is locked.
			await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${mark} gate`, kind: 'lesson', required: 1,
				payload: { body_markdown: 'Gate lesson.' },
			});
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} preview pool` });
			const poolId = pool.pool.id;
			await api(page, 'POST', `/pools/${poolId}/questions`, question(mark, 1));
			await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${mark} locked quiz`, kind: 'quiz', required: 0,
				payload: { pool_id: poolId, pass_percent: 80, question_count: 1 },
			});

			await page.goto(`/apps/learncheck/course/${courseId}`);
			const row = page.locator('#lrc-module-list .lrc-module', { hasText: `${mark} locked quiz` });
			await expect(row.locator('.lrc-badge--neutral', { hasText: 'Locked' })).toBeVisible();
			const previewBtn = row.locator('[data-preview]', { hasText: 'Preview' });
			await expect(previewBtn).toBeVisible();
			await previewBtn.click();

			const pane = page.locator('.lrc-lesson--preview');
			await expect(pane).toBeVisible();
			await expect(pane).toContainText('Preview — read-only. No progress is recorded.');
			await expect(pane).toContainText(`${mark} preview pool`);
			await expect(pane).toContainText('80');
			// Metadata only — the stem must never render outside an attempt.
			await expect(pane).not.toContainText(`${mark} stem`);
			await expect(pane.locator('[data-start], [data-ack], #lrc-session-form')).toHaveCount(0);
			await previewBtn.click();
			await expect(pane).toHaveCount(0);
		} finally {
			await teardownFixtureActorCourse({
				api, adminPage, actorPage: actorSession ? actorSession.page : null,
				actorSession, actor, courseId,
			});
		}
	});

	// FM-04 (T10): a question authored in English shows True/False in
	// English even when the learner's UI runs in German — content language
	// beats viewer locale everywhere it is rendered.
	test('en-authored true/false labels stay English for a de-locale viewer', async ({ page, browser }) => {
		const mark = 'tf' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		const adminPage = page;
		let actor = null, actorSession = null;
		await adminPage.goto('/apps/learncheck/author');
		try {
			({ actor, session: actorSession } = await fixtureActor(browser, mark));
			page = actorSession.page;
			occ(['-u', 'www-data', process.env.LRC_E2E_COMPOSE_SERVICE || 'nextcloud', 'php', 'occ', 'user:setting', actor.uid, 'core', 'locale', 'de']);

			const created = await api(page, 'POST', '/courses', { title: `${mark} course`, published: 1 });
			courseId = created.course.id;
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} pool` });
			const poolId = pool.pool.id;
			await api(page, 'POST', `/pools/${poolId}/questions`, {
				type: 'truefalse', stem: `${mark} statement`, lang: 'en',
				payload: { correct: true }, tags: ['journey'],
			});
			await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${mark} quiz`, kind: 'quiz', required: 0,
				payload: { pool_id: poolId, pass_percent: 0, question_count: 1 },
			});

			await page.goto(`/apps/learncheck/course/${courseId}`);
			await page.locator('#lrc-module-list [data-start]').first().click();
			await page.waitForURL(/\/apps\/learncheck\/session\/\d+$/);
			await beginSessionFromIntro(page);

			const options = page.locator('#lrc-session-form .lrc-option');
			await expect(options).toHaveCount(2);
			await expect(options.nth(0)).toContainText('True');
			await expect(options.nth(1)).toContainText('False');
			await expect(options.nth(0)).not.toContainText('Wahr');
			await expect(options.nth(1)).not.toContainText('Falsch');
		} finally {
			await teardownFixtureActorCourse({
				api, adminPage, actorPage: actorSession ? actorSession.page : null,
				actorSession, actor, courseId,
			});
		}
	});

	// FM-05 + NN-04: a plain learner (no author/admin role) reaches the
	// privacy settings section and finds the export card — the GDPR export
	// must never become unreachable.
	test('learner reaches privacy export card; certificates links there', async ({ page, browser }) => {
		const mark = 'xp' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		const adminPage = page;
		let actor = null, actorSession = null;
		await adminPage.goto('/apps/learncheck/author');
		try {
			({ actor, session: actorSession } = await fixtureActor(browser, mark));
			page = actorSession.page;

			await page.goto('/apps/learncheck/settings/privacy');
			const card = page.locator('#lrc-privacy-export-card');
			await expect(card).toBeVisible();
			await expect(card.locator('#lrc-privacy-transcript-csv')).toBeEnabled();
			await expect(card.locator('#lrc-privacy-gdpr-export')).toBeEnabled();
			// Admin retention form stays hidden from learners.
			await expect(page.locator('#lrc-settings-root')).toHaveCount(0);

			await page.goto('/apps/learncheck/certificates');
			const hint = page.locator('#lrc-cert-export-hint a');
			await expect(hint).toBeVisible();
			await expect(hint).toHaveAttribute('href', /settings\/privacy/);
			// The old card must not linger on the wallet page.
			await expect(page.locator('#lrc-privacy-export-card, #lrc-cert-export-card')).toHaveCount(0);
		} finally {
			if (actorSession) await actorSession.context.close();
			if (actor) deleteFixtureUser(actor.uid);
		}
	});
});
