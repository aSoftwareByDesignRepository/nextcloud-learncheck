// @ts-check
/**
 * L8 diagnostic-pretest authoring proof. The browser drives the real module
 * forms; API rereads prove durable pretest/required state. Selectors are
 * structural ids/classes/data-actions so the spec is locale-safe.
 */
const { test, expect } = require('@playwright/test');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

test.describe('diagnostic pretest module authoring', () => {
	test('author creates and edits a pretest with durable server state', async ({ page }) => {
		const marker = `lrpt${Date.now()}${process.pid}${Math.random().toString(36).slice(2, 7)}`;
		let courseId = null;
		let moduleId = null;
		await page.goto('/apps/learncheck/author');
		await expect(page.locator('.lrc-author')).toBeVisible();
		try {
			const created = await api(page, 'POST', '/courses', {
				title: `${marker} course`,
				description: 'diagnostic pretest browser fixture',
			});
			courseId = created.course.id;
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${marker} pool` });
			await page.goto(`/apps/learncheck/author/course/${courseId}`);
			await expect(page.locator('.lrc-author-course')).toBeVisible();
			await expect(page.locator('#lrc-ac-course h2')).toBeVisible();

			const pretestRow = page.locator('#lrc-ac-mod-pretest-row');
			await expect(pretestRow).toBeHidden();
			await page.locator('#lrc-ac-mod-kind').selectOption('quiz');
			await expect(pretestRow).toBeVisible();
			await page.locator('#lrc-ac-mod-title').fill(`${marker} diagnostic`);
			await page.locator('#lrc-ac-mod-pretest').check();
			await page.locator('#lrc-ac-mod-add').click();
			await expect(page.locator('#lrc-ac-mod-title')).toHaveValue('');
			await expect(page.locator('#lrc-ac-mod-pretest')).not.toBeChecked();

			let modules = [];
			for (let i = 0; i < 30; i++) {
				modules = (await api(page, 'GET', `/courses/${courseId}/modules`)).modules || [];
				if (modules.some((m) => m.title === `${marker} diagnostic`)) break;
				await page.waitForTimeout(200);
			}
			const createdModule = modules.find((m) => m.title === `${marker} diagnostic`);
			expect(createdModule).toBeTruthy();
			moduleId = createdModule.id;
			expect(createdModule.pretest).toBe(true);
			expect(createdModule.required).toBe(false);
			await expect(page.locator('.lrc-module')).toHaveCount(1);

			await page.locator('.lrc-module [data-action="edit-module"]').click();
			const dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog).toBeVisible();
			const pretest = dialog.locator(`#lrc-ac-mpretest-${moduleId}`);
			const required = dialog.locator(`#lrc-ac-mreq-${moduleId}`);
			await expect(pretest).toBeChecked();
			await expect(required).toBeDisabled();
			await pretest.uncheck();
			await expect(required).toBeEnabled();
			await required.check();
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();

			const reread = (await api(page, 'GET', `/courses/${courseId}/modules`)).modules || [];
			const updated = reread.find((m) => m.id === moduleId);
			expect(updated).toBeTruthy();
			expect(updated.pretest).toBe(false);
			expect(updated.required).toBe(true);
		} finally {
			if (moduleId) {
				await api(page, 'DELETE', `/modules/${moduleId}`).catch((error) => console.warn('pretest-crud module cleanup refused', error));
			}
			if (courseId) {
				await api(page, 'DELETE', `/courses/${courseId}`).catch((error) => console.warn('pretest-crud course cleanup refused', error));
			}
		}
	});
});
