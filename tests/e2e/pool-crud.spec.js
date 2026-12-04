// @ts-check
/**
 * Pool update/delete product CRUD proof. Browser executes the real author
 * dialogs; API rereads provide the durable postconditions. Selectors are
 * structural (ids/classes/data-action/name) so the spec is locale-safe.
 */
const { test, expect } = require('@playwright/test');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

async function findPool(page, courseId, title) {
	for (let i = 0; i < 30; i++) {
		const result = await api(page, 'GET', `/courses/${courseId}/pools`);
		const pool = (result.pools || []).find((p) => p.title === title);
		if (pool) return pool;
		await page.waitForTimeout(200);
	}
	throw new Error('created pool did not persist/list');
}

test.describe('pool CRUD dialogs', () => {
	test('author edits, guard-blocks, and deletes a pool durably', async ({ page }) => {
		const marker = `lrpw${Date.now()}${Math.random().toString(36).slice(2, 7)}`;
		let courseId = null;
		let moduleId = null;
		await page.goto('/apps/learncheck/author');
		await expect(page.locator('.lrc-author')).toBeVisible();
		try {
			const created = await api(page, 'POST', '/courses', {
				title: `${marker} course`,
				description: 'browser CRUD fixture',
			});
			courseId = created.course.id;
			await page.goto(`/apps/learncheck/author/course/${courseId}`);
			await expect(page.locator('.lrc-author-course')).toBeVisible();
			// The template paints before author-course.js finishes its initial
			// course/module/pool loads and attaches the quick-add listener.
			await expect(page.locator('#lrc-ac-course h2')).toBeVisible();

			const poolTitle = `${marker} pool`;
			await page.locator('#lrc-ac-pool-title').fill(poolTitle);
			await page.locator('#lrc-ac-pool-add').click();
			await expect(page.locator('#lrc-ac-pool-title')).toHaveValue('');
			const pool = await findPool(page, courseId, poolTitle);
			const card = page.locator(`[data-pool-id="${pool.id}"]`);
			await expect(card).toBeVisible();

			await card.locator('[data-action="edit-pool"]').click();
			const dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog).toBeVisible();
			const updatedTitle = `${marker} pool v2`;
			await dialog.locator('input[name="title"]').fill(updatedTitle);
			await dialog.locator('textarea[name="description"]').fill('browser durable description');
			await dialog.locator('select[name="feedback"]').selectOption('deferred');
			await dialog.locator('.lrc-switch-field__label').click();
			await dialog.locator('input[name="session_cap"]').fill('7');
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();

			const listed = await api(page, 'GET', `/courses/${courseId}/pools`);
			const updated = (listed.pools || []).find((p) => p.id === pool.id);
			expect(updated).toMatchObject({
				title: updatedTitle,
				description: 'browser durable description',
				feedback: 'deferred',
				recall_first: true,
				session_cap: 7,
			});

			const module = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${marker} guard module`,
				kind: 'quiz',
				required: 0,
				payload: { pool_id: pool.id, pass_percent: 50 },
			});
			moduleId = module.module.id;
			await page.reload();
			await expect(page.locator(`[data-pool-id="${pool.id}"]`)).toBeVisible();
			await page.locator(`[data-pool-id="${pool.id}"] [data-action="delete-pool"]`).click();
			const confirm = page.locator('dialog.lrc-dialog').last();
			await expect(confirm).toBeVisible();
			await confirm.locator('button[type="submit"]').click();
			await expect(page.locator('.lrc-toast--error')).toBeVisible();
			const afterConflict = await api(page, 'GET', `/courses/${courseId}/pools`);
			expect((afterConflict.pools || []).some((p) => p.id === pool.id)).toBe(true);

			await api(page, 'DELETE', `/modules/${moduleId}`);
			moduleId = null;
			await page.reload();
			await expect(page.locator(`[data-pool-id="${pool.id}"]`)).toBeVisible();
			await page.locator(`[data-pool-id="${pool.id}"] [data-action="delete-pool"]`).click();
			const confirmDelete = page.locator('dialog.lrc-dialog').last();
			await expect(confirmDelete).toBeVisible();
			await confirmDelete.locator('button[type="submit"]').click();
			await expect(page.locator(`[data-pool-id="${pool.id}"]`)).toHaveCount(0);
			const afterDelete = await api(page, 'GET', `/courses/${courseId}/pools`);
			expect((afterDelete.pools || []).some((p) => p.id === pool.id)).toBe(false);
		} finally {
			if (moduleId) {
				await api(page, 'DELETE', `/modules/${moduleId}`).catch((error) => console.warn('pool-crud module cleanup refused', error));
			}
			if (courseId) {
				await api(page, 'DELETE', `/courses/${courseId}`).catch((error) => console.warn('pool-crud course cleanup refused', error));
			}
		}
	});
});
