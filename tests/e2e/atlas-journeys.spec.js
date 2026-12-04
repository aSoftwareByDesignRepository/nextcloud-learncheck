// @ts-check
/**
 * Browser happy-path journeys with durable API postconditions.
 * API calls seed/cleanup fixtures; the journey mutations under proof happen
 * through the real browser controls. Selectors are structural/locale-safe.
 */
const { test, expect } = require('@playwright/test');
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

async function cleanupCourse(page, courseId) {
	if (courseId) {
		await api(page, 'DELETE', `/courses/${courseId}`).catch(() => {});
	}
}

async function seedQuizCourse(page, mark) {
	const created = await api(page, 'POST', '/courses', {
		title: `${mark} course`,
		description: 'journey fixture',
		published: 1,
	});
	const courseId = created.course.id;
	const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} pool` });
	const poolId = pool.pool.id;
	await api(page, 'POST', `/pools/${poolId}/questions`, {
		type: 'single',
		stem: `${mark} capital?`,
		payload: { options: [
			{ id: 'a', text: 'Paris', correct: true },
			{ id: 'b', text: 'Rome', correct: false },
		] },
		explanation: 'Paris is the capital.',
		tags: ['journey'],
	});
	const module = await api(page, 'POST', `/courses/${courseId}/modules`, {
		title: `${mark} quiz`,
		kind: 'quiz',
		required: 1,
		payload: { pool_id: poolId, pass_percent: 50, question_count: 1 },
	});
	return { courseId, poolId, moduleId: module.module.id };
}

test.describe('ATLAS happy-path journeys', () => {
	test('author creates course, pool, question, and module with correction path', async ({ page }) => {
		const mark = marker('lrja');
		let courseId = null;
		await page.goto('/apps/learncheck/author');
		await expect(page.locator('.lrc-author')).toBeVisible();
		try {
			await page.locator('#lrc-new-title').fill(`${mark} course`);
			await page.locator('#lrc-new-course').click();
			await page.waitForURL(/\/apps\/learncheck\/author\/course\/\d+$/);
			courseId = Number((page.url().match(/(\d+)$/) || [])[1]);
			expect(courseId).toBeGreaterThan(0);
			await expect(page.locator('.lrc-author-course')).toBeVisible();
			await expect(page.locator('#lrc-ac-course h2')).toBeVisible();

			await page.locator('#lrc-ac-pool-title').fill(`${mark} pool`);
			await page.locator('#lrc-ac-pool-add').click();
			await expect(page.locator('#lrc-ac-pools [data-action="add-question"]')).toHaveCount(1);

			await page.locator('#lrc-ac-pools [data-action="add-question"]').first().click();
			const dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog.locator('.lrc-qe-stem')).toBeVisible();
			await dialog.locator('.lrc-qe-stem').fill(`${mark} capital?`);
			await dialog.locator('.lrc-qe-option__text').nth(0).fill('Paris');
			await dialog.locator('.lrc-qe-option__text').nth(1).fill('Rome');
			await dialog.locator('.lrc-qe-option__correct').nth(0).check();
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();
			const pools = await api(page, 'GET', `/courses/${courseId}/pools`);
			const poolId = pools.pools[0].id;
			const questions = await api(page, 'GET', `/pools/${poolId}/questions`);
			expect((questions.questions || []).some((q) => q.stem === `${mark} capital?`)).toBe(true);

			await page.locator('#lrc-ac-mod-title').fill(`${mark} quiz`);
			await page.locator('#lrc-ac-mod-kind').selectOption('quiz');
			await expect(page.locator('#lrc-ac-mod-pool-row')).toBeVisible();
			await page.locator('#lrc-ac-mod-pass').fill('50');
			await page.locator('#lrc-ac-mod-add').click();
			await expect(page.locator('#lrc-ac-modules [data-action="edit-module"]')).toHaveCount(1);
			let modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect((modules.modules || []).some((m) => m.kind === 'quiz' && m.title === `${mark} quiz`)).toBe(true);

			// Mutation correction path: invalid edit is rejected inline, then the
			// corrected value saves and persists on API re-read.
			await page.locator('#lrc-ac-modules [data-action="edit-module"]').first().click();
			const edit = page.locator('dialog.lrc-dialog').last();
			await expect(edit).toBeVisible();
			await edit.locator('input').first().fill('');
			await edit.locator('button[type="submit"]').click();
			await expect(edit).toBeVisible();
			await expect(edit.locator('.lrc-field-error')).toBeVisible();
			await edit.locator('input').first().fill(`${mark} quiz corrected`);
			await edit.locator('button[type="submit"]').click();
			await expect(edit).toBeHidden();
			modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect((modules.modules || []).some((m) => m.title === `${mark} quiz corrected`)).toBe(true);
		} finally {
			await cleanupCourse(page, courseId);
		}
	});

	test('learner starts, answers, submits, and reviews a quiz session', async ({ page }) => {
		const mark = marker('lrjl');
		let fixture = null;
		await page.goto('/apps/learncheck/author');
		try {
			fixture = await seedQuizCourse(page, mark);
			await page.goto(`/apps/learncheck/course/${fixture.courseId}`);
			await expect(page.locator('.lrc-course')).toBeVisible();
			await expect(page.locator('#lrc-module-list [data-start]')).toHaveCount(1);
			await page.locator('#lrc-module-list [data-start]').first().click();
			await page.waitForURL(/\/apps\/learncheck\/session\/\d+$/);
			const attemptId = Number((page.url().match(/(\d+)$/) || [])[1]);
			await expect(page.locator('#lrc-session-form')).toBeVisible();
			await page.locator('#lrc-session-form input[type="radio"]').first().check();
			await expect(page.locator('#lrc-session-nav .lrc-btn--primary')).toBeVisible();
			await page.locator('#lrc-session-nav .lrc-btn--primary').click();
			await expect(page.locator('#lrc-session-result')).toBeVisible();
			await expect(page.locator('#lrc-session-result .lrc-card').first()).toBeVisible();
			const reread = await api(page, 'GET', `/attempts/${attemptId}`);
			expect(['submitted', 'expired']).toContain(reread.attempt.state);
			expect(reread.attempt.questions[0].response).toBeTruthy();
		} finally {
			await cleanupCourse(page, fixture && fixture.courseId);
		}
	});


});
