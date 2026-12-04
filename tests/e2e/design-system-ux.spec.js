// @ts-check
const { test, expect } = require('@playwright/test');

test.describe('design-system UX contracts', () => {
	test('library uses a canonical live filter panel with result counts', async ({ page }) => {
		await page.setViewportSize({ width: 1440, height: 900 });
		await page.goto('/apps/learncheck/library');
		await expect(page.locator('#lrc-library-filter-form')).toBeVisible();
		await expect(page.locator('#lrc-library-filter-form .lrc-filter-actions')).toBeVisible();
		await expect(page.locator('#lrc-library-count')).toContainText(/Showing \d+ of \d+ courses/);
		await expect(page.locator('.lrc-course-card__chevron')).toHaveCount(0);
		const ctaMetrics = await page.locator('.lrc-course-card__cta').first().evaluate((node) => {
			const box = node.getBoundingClientRect();
			return { height: box.height, width: box.width };
		});
		expect(ctaMetrics.height).toBeLessThan(28);
		expect(ctaMetrics.width).toBeGreaterThan(90);
		const cards = page.locator('#lrc-library-list .lrc-course-card');
		const total = await cards.count();
		expect(total).toBeGreaterThan(0);
		await page.locator('#lrc-library-search').fill('zzzz-no-such-course');
		await expect(page.locator('#lrc-library-count')).toContainText(`Showing 0 of ${total} courses`);
		await expect(page.locator('#lrc-library-empty')).toBeVisible();
		await expect(page.locator('[data-filter-summary] .lrc-chip--filter')).toHaveCount(1);
		await page.locator('#lrc-library-clear-empty').click();
		await expect(page.locator('#lrc-library-count')).toContainText(`Showing ${total} of ${total} courses`);
		await expect(page.locator('#lrc-library-empty')).toBeHidden();
	});

	test('library content uses the available desktop width', async ({ page }) => {
		await page.setViewportSize({ width: 1440, height: 900 });
		await page.goto('/apps/learncheck/library');
		await expect(page.locator('#lrc-library-list .lrc-course-card').first()).toBeVisible();
		const width = await page.locator('.lrc-library').evaluate((el) => el.getBoundingClientRect().width);
		expect(width).toBeGreaterThan(950);
	});

	test('course detail does not render the copied course-filter panel', async ({ page }) => {
		await page.goto('/apps/learncheck/library');
		await page.locator('#lrc-library-list .lrc-course-card').first().click();
		await expect(page.locator('.lrc-course .lrc-module-list, .lrc-course ol, .lrc-course ul')).toBeVisible();
		await expect(page.locator('.lrc-course .lrc-filter-panel')).toHaveCount(0);
	});

	test('pages do not duplicate page heading or control IDs', async ({ page }) => {
		for (const path of ['/apps/learncheck/library', '/apps/learncheck/preferences', '/apps/learncheck/reports']) {
			await page.goto(path);
			await expect(page.locator('#lrc-page-title')).toHaveCount(1);
			const duplicates = await page.evaluate(() => {
				const seen = new Set();
				const dupes = [];
				document.querySelectorAll('#lrc-main-content [id], .lrc-filter-panel [id], .lrc-card [id]').forEach((node) => {
					const id = node.getAttribute('id');
					if (seen.has(id)) dupes.push(id);
					seen.add(id);
				});
				return dupes;
			});
			expect(duplicates).toEqual([]);
		}
	});
});
