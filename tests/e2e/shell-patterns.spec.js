const { test } = require('@playwright/test');
const { shellPatterns } = require('../../../_shared/check-shell/e2e/check-shell-patterns');

const patterns = shellPatterns('lrc');

test.describe('check-shell pattern contract', () => {
	test('no banned filter patterns', async ({ page }) => {
		await page.goto('/apps/learncheck/dashboard');
		await patterns.assertNoBannedPatterns(page);
	});
});
