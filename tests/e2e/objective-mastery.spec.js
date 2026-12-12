// @ts-check
/**
 * FM-03 learner mastery browser proof. The quiz mutation happens through the
 * real browser session; API rereads prove deterministic durable projection,
 * while the course surface proves honest uncertainty/readiness copy.
 */
const { test, expect } = require('@playwright/test');
const { createFixtureUser, beginSessionFromIntro, loginAs, teardownFixtureActorCourse } = require('./fixture-user');

function marker(prefix) {
	return `${prefix}${Date.now()}${Math.random().toString(36).slice(2, 7)}`;
}

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

test.describe('objective mastery learner surface', () => {
	test('learner sees no fake precision before evidence and fresh mastery after submit', async ({ page, browser }) => {
		const mark = marker('lrpm');
		let courseId = null;
		let objectiveId = null;
		const adminPage = page;
		let actor = null;
		let actorSession = null;
		await adminPage.goto('/apps/learncheck/author');
		try {
			actor = createFixtureUser(mark, 'actor', ['lrc_authors']);
			actorSession = await loginAs(browser, actor);
			page = actorSession.page;
			await page.goto('/apps/learncheck/author');
			await expect(page.locator('.lrc-author')).toBeVisible();
			const created = await api(page, 'POST', '/courses', {
				title: `${mark} course`,
				description: 'objective mastery browser fixture',
				published: 1,
			});
			courseId = created.course.id;
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} pool` });
			const poolId = pool.pool.id;
			const question = await api(page, 'POST', `/pools/${poolId}/questions`, {
				type: 'single',
				stem: `${mark} capital?`,
				payload: { options: [
					{ id: 'a', text: 'Paris', correct: true },
					{ id: 'b', text: 'Rome', correct: false },
				] },
			});
			const lesson = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${mark} lesson`,
				kind: 'lesson',
				required: 1,
				payload: { body_markdown: 'Mastery remediation lesson' },
			});
			const quiz = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${mark} quiz`,
				kind: 'quiz',
				required: 0,
				payload: { pool_id: poolId, pass_percent: 50, question_count: 1 },
			});
			expect(quiz.module.id).toBeGreaterThan(0);
			const objective = await api(page, 'POST', `/courses/${courseId}/objectives`, {
				title: `${mark} objective`,
				learner_statement: 'I can identify the capital.',
				mastery_threshold: 80,
			});
			objectiveId = objective.objective.id;
			await api(page, 'PUT', `/objectives/${objectiveId}/links`, {
				expected_revision: objective.objective.revision,
				links: [
					{ target_type: 'question', target_id: question.question.id, weight: 3 },
					{ target_type: 'module', target_id: lesson.module.id, weight: 1 },
				],
			});

			await page.goto(`/apps/learncheck/course/${courseId}`);
			await expect(page.locator('.lrc-course')).toBeVisible();
			const emptyCard = page.locator('#lrc-objective-mastery');
			await expect(emptyCard).toBeVisible();
			await expect(emptyCard).toContainText('Not started');
			await expect(emptyCard).toContainText('No evidence yet');
			await expect(emptyCard.locator('strong')).toHaveCount(0, { timeout: 5000 });
			const initial = await api(page, 'GET', `/courses/${courseId}/objective-mastery`);
			expect(initial.algorithm_version).toBe('objmast_v1');
			expect(initial.objectives[0]).toMatchObject({
				objective_id: objectiveId,
				state: 'not_started',
				mastery_score: null,
				evidence_count: 0,
			});

			await page.locator(`#lrc-module-list [data-start]`).first().click();
			await page.waitForURL(/\/apps\/learncheck\/session\/\d+$/);
			await beginSessionFromIntro(page);
			const attemptId = Number((page.url().match(/(\d+)$/) || [])[1]);
			await expect(page.locator('#lrc-session-form')).toBeVisible();
			await page.locator('#lrc-session-form input[type="radio"]').first().check();
			await page.locator('#lrc-session-nav .lrc-btn--primary').click();
			await expect(page.locator('#lrc-session-result')).toBeVisible();
			const attempt = await api(page, 'GET', `/attempts/${attemptId}`);
			expect(['submitted', 'expired']).toContain(attempt.attempt.state);

			await page.goto(`/apps/learncheck/course/${courseId}`);
			const masteryCard = page.locator('#lrc-objective-mastery');
			await expect(masteryCard).toBeVisible();
			await expect(masteryCard).toContainText('Building');
			await expect(masteryCard).toContainText('100%');
			await expect(masteryCard).toContainText('uncertain');
			await expect(masteryCard).toContainText('not a guaranteed exam result');
			const reread = await api(page, 'GET', `/courses/${courseId}/objective-mastery`);
			expect(reread.objectives[0]).toMatchObject({
				objective_id: objectiveId,
				state: 'building',
				mastery_score: 100,
				evidence_count: 1,
			});
			expect(reread.objectives[0].uncertainty).toBeCloseTo(0.707, 3);
			expect(reread.objectives[0].remediation.lesson_module_id).toBe(lesson.module.id);
		} finally {
			await teardownFixtureActorCourse({ api, adminPage, actorPage: actorSession && actorSession.page, actorSession, actor, courseId });
		}
	});
});
