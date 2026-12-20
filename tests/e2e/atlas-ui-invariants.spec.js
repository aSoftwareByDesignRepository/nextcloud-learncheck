// @ts-check
/**
 * Atlas UI invariants — shared-contract coverage for learncheck web surfaces.
 *
 * Wires nextcloud/apps/_shared/e2e/atlas-ui-invariants.js onto representative
 * surfaces. Covered classes: a11y-dom (icon-only names, sub-24px targets,
 * focusable-in-aria-hidden), stored-xss escape, console errors, raw i18n keys,
 * and O(1) list request counts. Selectors stay structural (locale-safe).
 */
const { test, expect } = require('@playwright/test');
const {
	assertA11yDom,
	assertNoConsoleErrors,
	assertNoInjection,
	assertNoRawI18nKeys,
	countApiRequests,
	trackConsoleErrors,
} = require('../../../_shared/e2e/atlas-ui-invariants');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
const APP = `${BASE}/index.php/apps/learncheck`;
const CONTENT = '#lrc-main-content';

/** session-cookie JSON call into the app API. */
async function api(page, method, path, body) {
	return page.evaluate(async ({ method: m, path: p, body: b }) => {
		const token = (typeof window.OC !== 'undefined' && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		const res = await fetch(p, {
			method: m,
			credentials: 'same-origin',
			headers: {
				requesttoken: token,
				'OCS-APIRequest': 'true',
				Accept: 'application/json',
				'Content-Type': 'application/json',
			},
			body: b === undefined ? undefined : JSON.stringify(b),
		});
		return { status: res.status, body: await res.text() };
	}, { method, path: `${APP}${path}`, body });
}

const SURFACES = [
	['dashboard', `${APP}/dashboard`],
	['library', `${APP}/library`],
	['certificates', `${APP}/certificates`],
	['preferences', `${APP}/preferences`],
	['assignments', `${APP}/assignments`],
	['review', `${APP}/review`],
];

test.describe('LearnCheck UI invariants (atlas-ui-invariants)', () => {
	test.beforeEach(async ({ page }) => {
		test.skip(!process.env.E2E_USER, 'Set E2E_USER + E2E_PASS in tests/e2e/.env');
		await page.setViewportSize({ width: 1280, height: 800 });
	});

	for (const [label, url] of SURFACES) {
		test(`a11y-dom sweep /${label}`, async ({ page }) => {
			await page.goto(url, { waitUntil: 'domcontentloaded' });
			await page.locator(CONTENT).waitFor({ state: 'visible', timeout: 20000 });
			const findings = await assertA11yDom(page, { content: CONTENT });
			expect(findings, `a11y-dom findings on /${label}:\n${findings.join('\n')}`).toEqual([]);
		});

		test(`console errors + raw i18n keys /${label}`, async ({ page }) => {
			const errs = trackConsoleErrors(page);
			await page.goto(url, { waitUntil: 'domcontentloaded' });
			await page.locator(CONTENT).waitFor({ state: 'visible', timeout: 20000 });
			assertNoConsoleErrors(errs);
			await assertNoRawI18nKeys(page, { content: CONTENT });
		});

		test(`O(1) list requests /${label}`, async ({ page }) => {
			const hits = await countApiRequests(page, async () => {
				await page.goto(url, { waitUntil: 'domcontentloaded' });
				await page.locator(CONTENT).waitFor({ state: 'visible', timeout: 20000 });
				// Measurement window: counts requests over a window to catch
				// late N+1 bursts. There is no "all requests done" event
				// (notifications keep polling), so the window is the condition.
				await page.waitForTimeout(1500);
			}, '/apps/learncheck/api/');
			expect(hits.length, `/${label} fired ${hits.length} api requests on load (n+1 suspect): ${hits.map((h) => h.url).join(', ')}`).toBeLessThan(12);
		});
	}

	test('stored-xss escape: course title payload renders as text', async ({ page }) => {
		await page.goto(`${APP}/dashboard`, { waitUntil: 'domcontentloaded' });
		await page.locator(CONTENT).waitFor({ state: 'visible', timeout: 20000 });
		const payload = '<img src=x onerror="window.__lrcXss=1">';
		const marker = `lrc-xss-${Date.now()}`;
		const created = await api(page, 'POST', '/api/v1/courses', {
			title: `${marker} ${payload}`,
			description: 'atlas xss probe',
		});
		expect(created.status, `create status ${created.status}: ${created.body.slice(0, 200)}`).toBe(201);
		let courseId = null;
		try { courseId = JSON.parse(created.body).course.id; } catch { /* fallthrough */ }
		try {
			await page.goto(`${APP}/library`, { waitUntil: 'domcontentloaded' });
			await page.locator(CONTENT).waitFor({ state: 'visible', timeout: 20000 });
			// Real condition: the injected-title course card has rendered.
			await page.getByText(marker, { exact: false }).first().waitFor({ state: 'visible', timeout: 20000 });
			await assertNoInjection(page);
			const executed = await page.evaluate(() => Boolean(window.__lrcXss));
			expect(executed, 'xss payload executed').toBe(false);
		} finally {
			if (courseId) {
				await api(page, 'DELETE', `/api/v1/courses/${courseId}`);
			}
		}
	});

	test('double-submit guard: settings toggles repeat is idempotent', async ({ page }) => {
		test.skip(true, 'admin-only surface: covered by live_settings_probe durable legs');
	});
});
