// @ts-check
const { test, expect } = require('@playwright/test');
const { createFixtureUser, loginAs, teardownFixtureActorCourse } = require('./fixture-user');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

test.describe('exam timer accessibility', () => {
	test('announces 10, 5, and 1 minute thresholds instead of every second', async ({ page, browser }) => {
		const mark = 'tm' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		const adminPage = page;
		let courseId = null;
		let actor = null;
		let actorSession = null;
		await adminPage.goto('/apps/learncheck/author');
		try {
			actor = createFixtureUser(mark, 'actor', ['lrc_authors']);
			actorSession = await loginAs(browser, actor);
			page = actorSession.page;
			await page.goto('/apps/learncheck/author');
			const created = await api(page, 'POST', '/courses', {
				title: `${mark} course`,
				description: 'exam timer fixture',
				published: 1,
			});
			courseId = created.course.id;
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} exam pool` });
			await api(page, 'POST', `/pools/${pool.pool.id}/questions`, {
				type: 'truefalse',
				stem: `${mark} exam question`,
				payload: { correct: true },
			});
			const moduleResult = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${mark} exam`,
				kind: 'exam',
				required: 0,
				payload: { pool_id: pool.pool.id, pass_percent: 60, duration_minutes: 10, question_count: 1 },
			});
			const started = await api(page, 'POST', `/modules/${moduleResult.module.id}/attempts`, {});
			const attemptId = started.attempt.id;
			let mockedSecondsRemaining = 600;
			await page.route(new RegExp(`/apps/learncheck/api/v1/attempts/${attemptId}(?:\\?.*)?$`), async (route) => {
				if (route.request().method() !== 'GET') {
					await route.continue();
					return;
				}
				const response = await route.fetch();
				const body = await response.json();
				body.attempt.deadline_at = new Date(Date.now() + mockedSecondsRemaining * 1000).toISOString();
				await route.fulfill({
					status: response.status(),
					contentType: 'application/json',
					body: JSON.stringify(body),
				});
			});

			const cases = [
				{ seconds: 600, target: '#lrc-session-timer-announce', message: '10 minutes remaining' },
				{ seconds: 300, target: '#lrc-session-timer-announce', message: '5 minutes remaining' },
				{ seconds: 60, target: '#lrc-session-timer-alert', message: '1 minute remaining' },
			];
			for (const item of cases) {
				mockedSecondsRemaining = item.seconds;
				await page.goto(`/apps/learncheck/session/${attemptId}`, { waitUntil: 'domcontentloaded' });
				await expect(page.locator(item.target)).toHaveText(item.message, { timeout: 5000 });
			}
		} finally {
			await teardownFixtureActorCourse({
				api, adminPage, actorPage: actorSession ? actorSession.page : null,
				actorSession, actor, courseId,
			});
		}
	});
});
