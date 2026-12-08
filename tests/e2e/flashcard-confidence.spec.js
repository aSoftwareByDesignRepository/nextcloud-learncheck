// @ts-check
/** Flashcard confidence capture contract: optional pre-feedback chip is sent with the self-grade. */
const { test, expect } = require('@playwright/test');

function cardQueue(confidenceEnabled) {
	return {
		queue: [{
			question_id: 41,
			type: 'single',
			stem: 'Which equipment protects your head?',
			payload: { options: [{ id: 'a', text: 'Helmet', correct: true }, { id: 'b', text: 'Cap', correct: false }] },
			explanation: 'Head injuries are severe.',
			mnemonic: null,
			box: 1,
			due_at: '2026-12-07T08:00:00+00:00',
		}],
		count: 1,
		confidence_enabled: confidenceEnabled,
	};
}

async function installRoutes(page, confidenceEnabled, capture) {
	await page.route('**/api/v1/courses/7/cardqueue', (route) => route.fulfill({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify(cardQueue(confidenceEnabled)),
	}));
	await page.route('**/api/v1/questions/41/review', async (route) => {
		capture.body = route.request().postDataJSON();
		await route.fulfill({
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify({ box: 2, due_at: '2026-12-08T08:00:00+00:00' }),
		});
	});
}

test.describe('flashcard confidence capture', () => {
	test('sends selected confidence and self-grade recall metadata with the review', async ({ page }) => {
		const capture = {};
		await installRoutes(page, true, capture);
		await page.goto('/apps/learncheck/flashcards/7');
		await expect(page.locator('.lrc-confidence')).toBeVisible();
		await page.locator('.lrc-confidence__chip').nth(2).click();
		await expect(page.locator('.lrc-confidence__chip').nth(2)).toHaveAttribute('aria-pressed', 'true');
		await page.locator('#lrc-fc-actions .lrc-btn--primary').click();
		await page.locator('#lrc-fc-actions .lrc-btn--primary').click();
		await expect.poll(() => capture.body || null).not.toBeNull();
		expect(capture.body.correct).toBe(true);
		expect(capture.body.confidence).toBe(2);
		expect(capture.body.recall).toEqual({ mode: 'self_grade', committed: true, options_revealed: true, grade: 'right' });
		expect(capture.body.client_uuid).toMatch(/^fc-[A-Za-z0-9_-]+/);
	});

	test('keeps confidence chrome hidden when the server disables capture', async ({ page }) => {
		const capture = {};
		await installRoutes(page, false, capture);
		await page.goto('/apps/learncheck/flashcards/7');
		await expect(page.locator('#lrc-fc-card')).toBeVisible();
		await expect(page.locator('.lrc-confidence')).toHaveCount(0);
	});
});
