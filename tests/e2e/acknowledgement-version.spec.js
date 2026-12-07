// @ts-check
/** Acknowledgement version contract: the web client signs exactly the statement version it rendered. */
const { test, expect } = require('@playwright/test');

const STATEMENT = 'I have taken note of the safety training.';
const VERSION = '0123456789abcdef';

async function installCourseRoutes(page, capture) {
	await page.route('**/api/v1/courses/7', (route) => route.fulfill({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify({ course: { id: 7, title: 'Safety course', path_mode: 'free' } }),
	}));
	await page.route('**/api/v1/courses/7/modules', (route) => route.fulfill({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify({
			modules: [{
				id: 33,
				course_id: 7,
				kind: 'ack',
				title: 'Safety acknowledgement',
				position: 0,
				required: true,
				pretest: false,
				min_dwell_seconds: 0,
				ref_pool_id: null,
				payload: { statement: STATEMENT },
				ack_text_version: VERSION,
				unlocked: true,
				progress: null,
			}],
		}),
	}));
	await page.route('**/api/v1/courses/7/readiness', (route) => route.fulfill({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify({ readiness: { score: null, seen: 0, total: 0 } }),
	}));
	await page.route('**/api/v1/courses/7/objective-mastery', (route) => route.fulfill({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify({ objectives: [], unmapped_coverage: { response_count: 0 } }),
	}));
	await page.route('**/api/v1/modules/33/ack', async (route) => {
		capture.body = route.request().postDataJSON();
		await route.fulfill({
			status: 200,
			contentType: 'application/json',
			body: JSON.stringify({ status: 'done' }),
		});
	});
}

test.describe('acknowledgement statement versioning', () => {
	test('renders the statement and posts its exact version with the acknowledgement', async ({ page }) => {
		const capture = {};
		await installCourseRoutes(page, capture);
		await page.goto('/apps/learncheck/course/7');
		await expect(page.locator('#lrc-module-33 [data-ack]')).toBeVisible();
		await expect(page.locator('#lrc-module-33 .lrc-module__title .lrc-hint')).toHaveText(STATEMENT);
		await page.locator('#lrc-module-33 [data-ack]').click();
		await expect.poll(() => capture.body || null).not.toBeNull();
		expect(capture.body).toEqual({ ack_text_version: VERSION });
	});
});
