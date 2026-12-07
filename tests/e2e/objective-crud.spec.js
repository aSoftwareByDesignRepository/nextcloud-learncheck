// @ts-check
/**
 * FM-01 objective backbone browser proof. The browser drives the real author
 * dialogs; API rereads assert durable postconditions. Selectors are structural
 * and locale-safe.
 */
const { test, expect } = require('@playwright/test');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

async function apiStatus(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		try {
			const opts = { method };
			if (body !== undefined) opts.json = body;
			return { status: 200, body: await window.LRC.api(path, opts) };
		} catch (error) {
			return { status: error.status || 0, code: error.code || 'error' };
		}
	}, { method, path, body });
}

test.describe('objective CRUD dialogs', () => {
	test('author creates, edits, maps, prerequisites, and deletes objectives durably', async ({ page }) => {
		const marker = `lrpo${Date.now()}${Math.random().toString(36).slice(2, 7)}`;
		let courseId = null;
		let poolId = null;
		let questionId = null;
		let moduleId = null;
		let objectiveId = null;
		let secondObjectiveId = null;

		await page.goto('/apps/learncheck/author');
		await expect(page.locator('.lrc-author')).toBeVisible();
		try {
			const created = await api(page, 'POST', '/courses', {
				title: `${marker} course`,
				description: 'objective browser CRUD fixture',
			});
			courseId = created.course.id;
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${marker} pool` });
			poolId = pool.pool.id;
			const question = await api(page, 'POST', `/pools/${poolId}/questions`, {
				type: 'truefalse',
				stem: `${marker} evidence question`,
				payload: { correct: true },
			});
			questionId = question.question.id;
			const module = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${marker} lesson`,
				kind: 'lesson',
				payload: { body_markdown: 'Objective evidence lesson' },
			});
			moduleId = module.module.id;

			await page.goto(`/apps/learncheck/author/course/${courseId}`);
			await expect(page.locator('.lrc-author-course')).toBeVisible();
			await expect(page.locator('#lrc-ac-course h2')).toBeVisible();

			await page.locator('#lrc-ac-objective-add').click();
			let dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog).toBeVisible();
			// Bachus create shape: title + learner statement are the primary fields;
			// weights/parent metadata live behind progressive disclosure.
			await expect(dialog.locator('input[name="title"]')).toBeVisible();
			await expect(dialog.locator('textarea[name="learner_statement"]')).toBeVisible();
			await expect(dialog.locator('input[name="mastery_threshold"]')).toBeHidden();
			await dialog.locator('input[name="title"]').fill(`${marker} foundation`);
			await dialog.locator('textarea[name="learner_statement"]').fill('I can explain the foundation.');
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();

			let objectives = await api(page, 'GET', `/courses/${courseId}/objectives`);
			let objective = (objectives.objectives || []).find((o) => o.title === `${marker} foundation`);
			expect(objective).toBeTruthy();
			objectiveId = objective.id;
			expect(objective.learner_statement).toBe('I can explain the foundation.');
			await expect(page.locator(`[data-objective-id="${objectiveId}"]`)).toBeVisible();

			await page.locator(`[data-objective-id="${objectiveId}"] [data-action="edit-objective"]`).click();
			dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog).toBeVisible();
			await dialog.locator('summary').click();
			await dialog.locator('input[name="mastery_threshold"]').fill('90');
			await dialog.locator('input[name="blueprint_weight"]').fill('40');
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();
			objective = (await api(page, 'GET', `/objectives/${objectiveId}`)).objective;
			expect(objective).toMatchObject({ mastery_threshold: 90, blueprint_weight: 40, revision: 2 });

			await page.locator(`[data-objective-id="${objectiveId}"] [data-action="map-objective"]`).click();
			dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog).toBeVisible();
			await dialog.locator('select[name="target_type"]').selectOption('module');
			await dialog.locator('select[name="target_id"]').selectOption(String(moduleId));
			await dialog.locator('input[name="weight"]').fill('4');
			await dialog.locator('[data-action="add-objective-link"]').click();
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();
			objective = (await api(page, 'GET', `/objectives/${objectiveId}`)).objective;
			expect(objective.links).toEqual([{ target_type: 'module', target_id: moduleId, weight: 4 }]);
			expect(objective.revision).toBe(3);

			const second = await api(page, 'POST', `/courses/${courseId}/objectives`, {
				title: `${marker} advanced`,
				learner_statement: 'I can apply the foundation.',
			});
			secondObjectiveId = second.objective.id;
			await page.reload();
			await expect(page.locator(`[data-objective-id="${secondObjectiveId}"]`)).toBeVisible();
			await page.locator(`[data-objective-id="${secondObjectiveId}"] button`).nth(2).click();
			dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog).toBeVisible();
			await dialog.locator(`input[value="${objectiveId}"]`).check();
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();
			const secondRead = (await api(page, 'GET', `/objectives/${secondObjectiveId}`)).objective;
			expect(secondRead.prereq_objective_ids).toEqual([objectiveId]);

			// Clear graph dependencies before cleanup so the product's hard-delete
			// path (not merely archival) is also browser-proven.
			await api(page, 'PUT', `/objectives/${secondObjectiveId}/prereqs`, {
				expected_revision: secondRead.revision,
				prereq_objective_ids: [],
			});
			await page.reload();
			await expect(page.locator(`[data-objective-id="${secondObjectiveId}"]`)).toBeVisible();
			await page.locator(`[data-objective-id="${secondObjectiveId}"] button`).last().click();
			dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog).toBeVisible();
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();
			// The confirmation dialog closes before the delete request finishes;
			// the row disappearing after reload is the browser-visible completion signal.
			await expect(page.locator(`[data-objective-id="${secondObjectiveId}"]`)).toHaveCount(0);
			const missing = await apiStatus(page, 'GET', `/objectives/${secondObjectiveId}`);
			expect(missing.status).toBe(404);
			secondObjectiveId = null;

			// Remove the fixture link through the same atomic replacement endpoint,
			// then hard-delete the now-unused first objective to leave no orphans.
			objective = (await api(page, 'GET', `/objectives/${objectiveId}`)).objective;
			await api(page, 'PUT', `/objectives/${objectiveId}/links`, {
				expected_revision: objective.revision,
				links: [],
			});
			objective = (await api(page, 'GET', `/objectives/${objectiveId}`)).objective;
			await api(page, 'DELETE', `/objectives/${objectiveId}`, { expected_revision: objective.revision });
			objectiveId = null;
		} finally {
			if (secondObjectiveId) {
				const read = await apiStatus(page, 'GET', `/objectives/${secondObjectiveId}`);
				if (read.status === 200) {
					await api(page, 'DELETE', `/objectives/${secondObjectiveId}`, { expected_revision: read.body.objective.revision }).catch((error) => console.warn('objective second cleanup refused', error));
				}
			}
			if (objectiveId) {
				const read = await apiStatus(page, 'GET', `/objectives/${objectiveId}`);
				if (read.status === 200) {
					await api(page, 'DELETE', `/objectives/${objectiveId}`, { expected_revision: read.body.objective.revision }).catch((error) => console.warn('objective cleanup refused', error));
				}
			}
			if (moduleId) await api(page, 'DELETE', `/modules/${moduleId}`).catch((error) => console.warn('objective module cleanup refused', error));
			if (questionId) await api(page, 'DELETE', `/questions/${questionId}`).catch((error) => console.warn('objective question cleanup refused', error));
			if (poolId) await api(page, 'DELETE', `/pools/${poolId}`).catch((error) => console.warn('objective pool cleanup refused', error));
			if (courseId) await api(page, 'DELETE', `/courses/${courseId}`).catch((error) => console.warn('objective course cleanup refused', error));
		}
	});
});
