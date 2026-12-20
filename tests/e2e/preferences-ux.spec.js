// @ts-check
/**
 * Preferences UX contracts: only behavior-bearing settings, automatic save,
 * inline validation, real accessibility effects, keyboard operation, theme
 * adaptability, responsive layout, and retryable failures.
 */
const { test, expect } = require('@playwright/test');
const { AxeBuilder } = require('@axe-core/playwright');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
const API_ROOT = `${BASE}/index.php/apps/learncheck/api/v1`;

async function openPreferences(page) {
	await page.goto('/apps/learncheck/preferences');
	await expect(page.locator('.lrc-prefs-intro__title')).toBeVisible({ timeout: 20000 });
}

async function api(page, method, path, body) {
	return page.evaluate(async ({ method: m, url, body: b }) => {
		const token = (typeof window.OC !== 'undefined' && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		const res = await fetch(url, {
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
		return { status: res.status, body: await res.json().catch(() => ({})) };
	}, { method, url: `${API_ROOT}${path}`, body });
}

async function applySimulatedTheme(page, themeId) {
	await page.evaluate((id) => {
		const body = document.body;
		['theme--light', 'theme--dark', 'theme--dark-highcontrast', 'theme--light-highcontrast'].forEach((cls) => body.classList.remove(cls));
		['data-theme-default', 'data-theme-light', 'data-theme-dark', 'data-theme-dark-highcontrast', 'data-theme-light-highcontrast'].forEach((attr) => body.removeAttribute(attr));
		if (id === 'dark') {
			body.classList.add('theme--dark');
			body.setAttribute('data-theme-dark', 'true');
			body.setAttribute('data-themes', 'dark');
		} else if (id === 'light-highcontrast') {
			body.classList.add('theme--light', 'theme--light-highcontrast');
			body.setAttribute('data-theme-light-highcontrast', 'true');
			body.setAttribute('data-themes', 'light-highcontrast');
		} else if (id === 'dark-highcontrast') {
			body.classList.add('theme--dark', 'theme--dark-highcontrast');
			body.setAttribute('data-theme-dark-highcontrast', 'true');
			body.setAttribute('data-themes', 'dark-highcontrast');
		} else {
			body.classList.add('theme--light');
			body.setAttribute('data-theme-default', 'true');
			body.setAttribute('data-themes', 'default');
		}
		document.documentElement.style.colorScheme = id.includes('dark') ? 'dark' : 'light';
	}, themeId);
	await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
}

test.describe('preferences user experience', () => {
	test('shows behavior-bearing controls in clearly grouped sections', async ({ page }) => {
		await openPreferences(page);
		await expect(page.locator('.lrc-prefs-intro')).toBeVisible();
		await expect(page.locator('.lrc-pref-section')).toHaveCount(4);
		await expect(page.locator('#lrc-pref-routine-title')).toHaveText('Your routine');
		await expect(page.locator('#lrc-pref-authoring-title')).toHaveText('Authoring');
		await expect(page.locator('#lrc-pref-privacy-title')).toHaveText('Motivation and privacy');
		await expect(page.locator('#lrc-pref-access-title')).toHaveText('Accessibility');

		// Dead or redundant settings must not come back. editor_mode is live
		// again because §10.9e gives it a real authoring consumer.
		await expect(page.locator('[name="editor_mode"]')).toHaveCount(3);
		await expect(page.locator('[name="editor_mode"]:checked')).toHaveCount(1);
		await expect(page.locator('[name="reminder_time"]')).toHaveCount(0);
		await expect(page.locator('[name="leaderboard_opt_out"]')).toHaveCount(0);
		await expect(page.locator('[name="gamification_off"]')).toHaveCount(0);

		await expect(page.locator('.lrc-choice-card')).toHaveCount(5);
		await expect(page.locator('.lrc-choice-card input:checked')).toHaveCount(2);
		await expect(page.locator('.lrc-pref-switch')).toHaveCount(6);
		await expect(page.locator('.lrc-switch-field__hint')).toHaveCount(6);
		await expect(page.locator('.lrc-prefs-status')).toContainText('Changes save automatically');

		const duplicateIds = await page.evaluate(() => {
			const seen = new Set();
			const duplicates = [];
			document.querySelectorAll('#lrc-main-content [id]').forEach((node) => {
				if (seen.has(node.id)) duplicates.push(node.id);
				seen.add(node.id);
			});
			return duplicates;
		});
		expect(duplicateIds).toEqual([]);
	});

	test('initial load failure is explicit and retry recovers without reloading', async ({ page }) => {
		let fail = true;
		await page.route('**/api/v1/me/preferences', async (route) => {
			if (route.request().method() !== 'GET') {
				await route.continue();
				return;
			}
			if (fail) {
				await route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: 'forced load failure' }) });
				return;
			}
			await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ preferences: {} }) });
		});
		await page.goto('/apps/learncheck/preferences');
		await expect(page.getByText('Preferences could not be loaded')).toBeVisible();
		await expect(page.getByText('forced load failure')).toBeVisible();
		fail = false;
		await page.getByRole('button', { name: 'Try again' }).click();
		await expect(page.locator('.lrc-prefs-intro__title')).toBeVisible();
		await expect(page.getByText('Preferences could not be loaded')).toBeHidden();
	});

	test('autosaves motivation toggles to the real API and restores the original value', async ({ page }) => {
		await openPreferences(page);
		const before = await api(page, 'GET', '/me/preferences');
		expect(before.status).toBe(200);
		const original = before.body.preferences || {};
		const originalXp = original.xp_opt_out || '0';
		try {
			const response = page.waitForResponse((res) => res.url().includes('/api/v1/me/preferences') && res.request().method() === 'PUT');
			await page.locator('label[for="lrc-pref-show_xp"]').click();
			await response;
			await expect(page.locator('.lrc-prefs-status')).toHaveText('Saved');
			const expected = originalXp === '1' ? '0' : '1';
			const after = await api(page, 'GET', '/me/preferences');
			expect(after.body.preferences.xp_opt_out).toBe(expected);
		} finally {
			await api(page, 'PUT', '/me/preferences', { preferences: original });
		}
	});

	test('legacy master gamification opt-out is represented honestly and cleared by granular choices', async ({ page }) => {
		const puts = [];
		await page.route('**/api/v1/me/preferences', async (route) => {
			const request = route.request();
			if (request.method() === 'GET') {
				await route.fulfill({
					status: 200,
					contentType: 'application/json',
					body: JSON.stringify({ preferences: { gamification_off: '1', xp_opt_out: '0', streaks_opt_out: '0' } }),
				});
				return;
			}
			const payload = request.postDataJSON().preferences;
			puts.push(payload);
			await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ preferences: payload }) });
		});
		await openPreferences(page);
		await expect(page.locator('[name="show_xp"]')).not.toBeChecked();
		await expect(page.locator('[name="show_streaks"]')).not.toBeChecked();
		await page.locator('label[for="lrc-pref-show_streaks"]').click();
		await expect.poll(() => puts.length).toBeGreaterThan(0);
		expect(puts.at(-1).gamification_off).toBe('0');
		expect(puts.at(-1).xp_opt_out).toBe('1');
		expect(puts.at(-1).streaks_opt_out).toBe('0');
		expect(puts.at(-1).editor_mode).toMatch(/^(auto|rich|markdown)$/);
		expect(puts.at(-1)).not.toHaveProperty('reminder_time');
		expect(puts.at(-1)).not.toHaveProperty('leaderboard_opt_out');
	});

	test('lesson editor preference autosaves the spec vocabulary', async ({ page }) => {
		const puts = [];
		await page.route('**/api/v1/me/preferences', async (route) => {
			const request = route.request();
			if (request.method() !== 'PUT') {
				await route.continue();
				return;
			}
			const payload = request.postDataJSON().preferences;
			puts.push(payload);
			await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ preferences: payload }) });
		});
		await openPreferences(page);
		await page.locator('input[name="editor_mode"][value="markdown"]').check();
		await expect.poll(() => puts.length).toBeGreaterThan(0);
		expect(puts.at(-1).editor_mode).toBe('markdown');
		await expect(page.locator('.lrc-prefs-status')).toHaveText('Saved');
	});

	test('choice cards are keyboard-operable and autosave the selected review timing', async ({ page }) => {
		const puts = [];
		await page.route('**/api/v1/me/preferences', async (route) => {
			const request = route.request();
			if (request.method() !== 'PUT') {
				await route.continue();
				return;
			}
			const payload = request.postDataJSON().preferences;
			puts.push(payload);
			await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ preferences: payload }) });
		});
		await openPreferences(page);
		const simple = page.locator('input[name="srs_engine"][value="leitner"]');
		const adaptive = page.locator('input[name="srs_engine"][value="fsrs"]');
		await simple.focus();
		await page.keyboard.press('ArrowRight');
		await expect(adaptive).toBeChecked();
		await expect.poll(() => puts.length).toBeGreaterThan(0);
		expect(puts.at(-1).srs_engine).toBe('fsrs');
		await expect(page.locator('.lrc-prefs-status')).toHaveText('Saved');
	});

	test('daily goal validates inline, blocks invalid autosave, and saves a corrected value', async ({ page }) => {
		const puts = [];
		await page.route('**/api/v1/me/preferences', async (route) => {
			const request = route.request();
			if (request.method() !== 'PUT') {
				await route.continue();
				return;
			}
			const payload = request.postDataJSON().preferences;
			puts.push(payload);
			await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ preferences: payload }) });
		});
		await openPreferences(page);
		const goal = page.locator('#lrc-pref-goal');
		const before = puts.length;
		await goal.fill('0');
		await expect(page.locator('#lrc-pref-goal-error')).toBeVisible();
		await expect(goal).toHaveAttribute('aria-invalid', 'true');
		// Deliberate fixed wait: this asserts a NEGATIVE (invalid input must not
		// trigger autosave). A timer that must not fire has no event to await,
		// so the debounce window itself is the condition.
		await page.waitForTimeout(650);
		expect(puts.length).toBe(before);

		await goal.fill('25');
		await expect(page.locator('#lrc-pref-goal-error')).toBeHidden();
		await expect.poll(() => puts.length).toBeGreaterThan(before);
		expect(puts.at(-1).daily_goal).toBe('25');
		await expect(page.locator('.lrc-prefs-status')).toHaveText('Saved');
	});

	test('accessibility preferences have real effects and are bootstrapped on later page loads', async ({ page }) => {
		await openPreferences(page);
		const before = await api(page, 'GET', '/me/preferences');
		const original = before.body.preferences || {};
		try {
			const updated = Object.assign({}, original, {
				accessibility_large_text: '1',
				accessibility_reduced_motion: '1',
			});
			const write = await api(page, 'PUT', '/me/preferences', { preferences: updated });
			expect(write.status).toBe(200);
			await page.reload();
			await expect(page.locator('.lrc-prefs-intro__title')).toBeVisible();
			await expect(page.locator('html')).toHaveClass(/lrc-large-text/);
			await expect(page.locator('html')).toHaveClass(/lrc-reduced-motion/);
			const sizes = await page.evaluate(() => ({
				app: parseFloat(getComputedStyle(document.querySelector('#app-content')).fontSize),
				body: parseFloat(getComputedStyle(document.body).fontSize),
			}));
			expect(sizes.app).toBeGreaterThan(sizes.body);
		} finally {
			await api(page, 'PUT', '/me/preferences', { preferences: original });
		}
	});

	test('failed autosave is explicit and retry recovers without reloading', async ({ page }) => {
		let fail = true;
		await page.route('**/api/v1/me/preferences', async (route) => {
			const request = route.request();
			if (request.method() !== 'PUT') {
				await route.continue();
				return;
			}
			if (fail) {
				await route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: 'forced preference test failure' }) });
				return;
			}
			const payload = request.postDataJSON().preferences;
			await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ preferences: payload }) });
		});
		await openPreferences(page);
		await page.locator('label[for="lrc-pref-show_streaks"]').click();
		await expect(page.locator('.lrc-prefs-status')).toContainText('forced preference test failure');
		await expect(page.getByRole('button', { name: 'Retry saving' })).toBeVisible();
		fail = false;
		await page.getByRole('button', { name: 'Retry saving' }).click();
		await expect(page.locator('.lrc-prefs-status')).toHaveText('Saved');
		await expect(page.getByRole('button', { name: 'Retry saving' })).toBeHidden();
	});

	for (const viewport of [
		{ width: 320, height: 740, name: 'narrow mobile' },
		{ width: 375, height: 812, name: 'mobile' },
		{ width: 768, height: 900, name: 'tablet' },
		{ width: 1024, height: 820, name: 'small desktop' },
		{ width: 1440, height: 900, name: 'desktop' },
	]) {
		test(`has no horizontal overflow and keeps controls usable on ${viewport.name}`, async ({ page }) => {
			await page.setViewportSize({ width: viewport.width, height: viewport.height });
			await openPreferences(page);
			const metrics = await page.evaluate(() => ({
				overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
				contentOverflow: document.querySelector('#app-content').scrollWidth - document.querySelector('#app-content').clientWidth,
			}));
			expect(metrics.overflow).toBeLessThanOrEqual(1);
			expect(metrics.contentOverflow).toBeLessThanOrEqual(1);
			for (const locator of [page.locator('.lrc-choice-card').first(), page.locator('.lrc-pref-switch label').first()]) {
				const box = await locator.boundingBox();
				expect(box.height).toBeGreaterThanOrEqual(44);
				expect(box.width).toBeGreaterThanOrEqual(44);
			}
		});
	}

	test('selected choices and switches follow a native custom accent color', async ({ page }) => {
		await openPreferences(page);
		const before = await page.evaluate(() => ({
			border: getComputedStyle(document.querySelector('.lrc-choice-card:has(input:checked)')).borderColor,
			accent: getComputedStyle(document.querySelector('.lrc-choice-card input:checked')).accentColor,
		}));
		await page.evaluate(() => {
			for (const node of [document.documentElement, document.body, document.querySelector('#app-content')]) {
				if (!node) continue;
				node.style.setProperty('--color-primary-element', 'rgb(112, 48, 160)');
				node.style.setProperty('--color-primary-element-text', 'rgb(255, 255, 255)');
			}
		});
		await expect.poll(() => page.evaluate(() => getComputedStyle(document.querySelector('.lrc-choice-card:has(input:checked)')).borderColor)).not.toBe(before.border);
		const after = await page.evaluate(() => ({
			border: getComputedStyle(document.querySelector('.lrc-choice-card:has(input:checked)')).borderColor,
			accent: getComputedStyle(document.querySelector('.lrc-choice-card input:checked')).accentColor,
		}));
		expect(after.border).not.toBe(before.border);
		expect(after.border).not.toMatch(/rgba\(0, 0, 0, 0\)/);
		expect(after.accent).not.toBe(before.accent);
		expect(after.accent).not.toMatch(/rgba\(0, 0, 0, 0\)/);
	});

	test('passes WCAG scans in light, dark, and high-contrast themes', async ({ page }) => {
		await page.setViewportSize({ width: 1440, height: 900 });
		await openPreferences(page);
		for (const theme of ['light', 'dark', 'light-highcontrast', 'dark-highcontrast']) {
			await applySimulatedTheme(page, theme);
			const results = await new AxeBuilder({ page })
				.include('#lrc-main-content')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.analyze();
			expect(results.violations.map((v) => `${theme}/${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join('; ')}`)).toEqual([]);
		}
	});
});
