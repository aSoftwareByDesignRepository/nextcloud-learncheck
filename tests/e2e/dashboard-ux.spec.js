// @ts-check
/**
 * Dashboard UX contracts: one dominant next action, honest deep links,
 * collapsed optional practice, keyboard/a11y structure, responsive layout,
 * and retryable loading failure. Selectors are structural where possible;
 * user-facing labels intentionally pin the simplified information hierarchy.
 */
const { test, expect } = require('@playwright/test');
const { AxeBuilder } = require('@axe-core/playwright');
const { createFixtureUser, deleteFixtureUser, loginAs } = require('./fixture-user');

async function openDashboard(page) {
	await page.goto('/apps/learncheck/dashboard');
	await expect(page.locator('.lrc-home-hero')).toBeVisible();
	await expect(page.locator('.lrc-home-hero__title')).not.toContainText('Loading', { timeout: 20000 });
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

test.describe('dashboard user experience', () => {
	test('uses one dominant next-action hierarchy before secondary information', async ({ page }) => {
		await page.setViewportSize({ width: 1440, height: 900 });
		await openDashboard(page);

		await expect(page.locator('.lrc-home-hero__eyebrow')).toHaveText(/Your next step|Welcome to LearnCheck|Your course|Well done/);
		await expect(page.locator('.lrc-home-hero__actions .lrc-btn--primary')).toHaveCount(1);
		await expect(page.locator('.lrc-progress-strip')).toBeVisible();
		await expect(page.locator('#lrc-dashboard-due')).toBeVisible();
		await expect(page.locator('#lrc-dashboard-courses')).toBeVisible();

		const order = await page.evaluate(() => {
			const hero = document.querySelector('#lrc-dashboard-hero');
			const stats = document.querySelector('#lrc-dashboard-stats');
			const grid = document.querySelector('.lrc-dashboard__grid');
			const daily = document.querySelector('#lrc-daily-challenge');
			const follows = (a, b) => Boolean(a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING);
			return {
				heroBeforeStats: follows(hero, stats),
				statsBeforeCards: follows(stats, grid),
				cardsBeforeDaily: follows(grid, daily),
			};
		});
		expect(order).toEqual({ heroBeforeStats: true, statsBeforeCards: true, cardsBeforeDaily: true });

		const ctaBox = await page.locator('.lrc-home-hero__actions .lrc-btn--primary').boundingBox();
		expect(ctaBox.height).toBeGreaterThanOrEqual(44);
		expect(ctaBox.width).toBeGreaterThanOrEqual(44);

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

		const progress = page.locator('.lrc-home-hero [role="progressbar"]').first();
		await expect(progress).toBeVisible();
		const value = Number(await progress.getAttribute('aria-valuenow'));
		expect(value).toBeGreaterThanOrEqual(0);
		expect(value).toBeLessThanOrEqual(100);
		await expect(progress).toHaveAttribute('aria-valuetext', `${value}%`);
	});

	test('fresh learner first paint owns one demo CTA that opens the real demo path', async ({ browser }) => {
		test.setTimeout(120_000);
		const mark = `lrcres9demo${Date.now()}${Math.random().toString(36).slice(2, 7)}`;
		const learner = createFixtureUser(mark, 'learner');
		let session = null;
		try {
			session = await loginAs(browser, learner);
			const learnerPage = session.page;
			let demoCourse = null;
			await learnerPage.route('**/api/v1/courses*', async (route) => {
				const request = route.request();
				const url = new URL(request.url());
				if (request.method() !== 'GET' || !url.pathname.endsWith('/api/v1/courses') || url.searchParams.has('author')) {
					await route.continue();
					return;
				}
				const response = await route.fetch();
				const payload = await response.json();
				const courses = payload.courses || [];
				demoCourse = courses.find((course) => course.is_demo === true) || null;
				await route.fulfill({
					response,
					json: { ...payload, courses: demoCourse ? [demoCourse] : [] },
				});
			});

			await learnerPage.goto('/apps/learncheck/dashboard');
			await expect(learnerPage.locator('.lrc-home-hero')).toBeVisible({ timeout: 20_000 });
			expect(demoCourse, 'seeded demo course must be exposed by the live courses API').toBeTruthy();

			const hero = learnerPage.locator('.lrc-home-hero');
			await expect(hero).toHaveAttribute('data-course-id', String(demoCourse.id));
			const primary = hero.locator('.lrc-home-hero__actions .lrc-btn--primary');
			await expect(primary).toHaveCount(1);
			await expect(primary).toHaveAttribute('data-demo-cta', 'true');
			expect((await primary.innerText()).trim().length).toBeGreaterThan(0);
			const secondary = hero.locator('.lrc-home-hero__actions .lrc-btn--secondary');
			await expect(secondary).toHaveCount(1);
			await expect(secondary).toHaveAttribute('href', /\/library$/);

			const href = await primary.getAttribute('href');
			expect(href).toContain(`/course/${demoCourse.id}?module=`);
			await primary.click();
			await expect(learnerPage).toHaveURL(new RegExp(`/apps/learncheck/course/${demoCourse.id}\\?module=\\d+`));
			await expect(learnerPage.locator('#lrc-module-list')).toBeVisible({ timeout: 20_000 });
		} finally {
			if (session) await session.context.close().catch(() => undefined);
			deleteFixtureUser(learner.uid);
		}
	});

	test('study-plan server projection renders its computed band and target structurally', async ({ page }) => {
		await openDashboard(page);
		const heroCourseId = await page.locator('.lrc-home-hero').getAttribute('data-course-id');
		expect(heroCourseId, 'dashboard fixture must expose the selected hero course').toBeTruthy();
		const course = { id: Number(heroCourseId) };
		const targetDate = new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10);
		const before = await page.evaluate((courseId) => window.LRC.api('/courses/' + courseId + '/study-plan').catch(() => null), course.id);
		let saved = null;
		try {
			saved = await page.evaluate(async ({ courseId, target }) => window.LRC.api('/courses/' + courseId + '/study-plan', {
				method: 'PUT',
				json: { target_date: target, daily_target: 99 },
			}), { courseId: course.id, target: targetDate });
			const plan = saved.study_plan || {};
			expect(Number.isInteger(plan.daily_target)).toBe(true);
			expect(plan.daily_target).not.toBe(99);
			expect(['on_track', 'behind', 'at_risk', 'ready']).toContain(plan.band);

			await page.goto('/apps/learncheck/dashboard');
			await expect(page.locator('.lrc-home-hero__progress-note')).toHaveAttribute('data-daily-target', String(plan.daily_target), { timeout: 20000 });
			await expect(page.locator('.lrc-home-hero__progress-note')).toHaveAttribute('data-plan-band', plan.band);
			await expect(page.locator('.lrc-home-hero__progress-note')).toContainText(/\d/);
		} finally {
			if (saved) {
				if (before && before.study_plan) {
					await page.evaluate(({ courseId, target }) => window.LRC.api('/courses/' + courseId + '/study-plan', {
						method: 'PUT',
						json: { target_date: target },
					}), { courseId: course.id, target: before.study_plan.target_date }).catch(() => undefined);
				} else {
					await page.evaluate((courseId) => window.LRC.api('/courses/' + courseId + '/study-plan', { method: 'DELETE' }), course.id).catch(() => undefined);
				}
			}
		}
	});

	test('primary next action reaches a real lesson, course step, or resumed session without a dead end', async ({ page }) => {
		await openDashboard(page);
		const primary = page.locator('.lrc-home-hero__actions .lrc-btn--primary');
		const label = (await primary.innerText()).trim();
		const href = await primary.getAttribute('href');

		if (href) {
			await primary.click();
			if (href.includes('/session/')) {
				await expect(page).toHaveURL(/\/apps\/learncheck\/session\/\d+/);
				await expect(page.locator('#lrc-main-content')).toBeVisible();
				return;
			}
			await expect(page).toHaveURL(/\/apps\/learncheck\/course\/\d+/);
			const moduleId = new URL(page.url()).searchParams.get('module');
			if (moduleId) {
				const row = page.locator(`#lrc-module-${String(moduleId).replace(/[^0-9a-zA-Z_-]/g, "")}`);
				await expect(row).toBeVisible();
				if (await row.locator('[data-open]').count()) {
					await expect(row.locator('.lrc-lesson')).toBeVisible();
					await expect(row.locator('[data-open]')).toHaveAttribute('aria-expanded', 'true');
				} else {
					const action = row.locator('[data-start], [data-ack]').first();
					await expect(action).toBeFocused();
				}
			} else {
				await expect(page.locator('#lrc-module-list')).toBeVisible();
			}
			return;
		}

		await primary.click();
		await expect(page).toHaveURL(/\/apps\/learncheck\/session\/\d+/, { timeout: 15000 });
		await expect(page.locator('#lrc-main-content')).toBeVisible();
	});


	test('due work uses human assignment and course labels and links to the visible course', async ({ page }) => {
		await page.route('**/api/v1/me/stats', async (route) => {
			await route.fulfill({
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify({
					xp: 20,
					streak: 2,
					ledger: [],
					obligations: [{
						assignment_id: 42,
						assignment_title: 'Annual safety refresh',
						course_id: 7,
						course_title: 'Safety basics',
						status: 'overdue',
						window_due: '2026-02-03T12:00:00+00:00',
					}],
				}),
			});
		});
		await openDashboard(page);
		const row = page.locator('.lrc-due-row').first();
		await expect(row).toBeVisible();
		await expect(row).toContainText('Annual safety refresh');
		await expect(row).toContainText('Safety basics');
		await expect(row).toContainText('Overdue');
		await expect(row).toHaveAttribute('href', /\/apps\/learncheck\/course\/7$/);
	});

	test('earned streak freezes render as a shield stat without relying on copy', async ({ page }) => {
		await page.route('**/api/v1/me/stats', async (route) => {
			await route.fulfill({
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify({
					xp: 20,
					streak: 8,
					freezes: { earned: 2, used: 1, available: 1 },
					ledger: [],
					obligations: [],
				}),
			});
		});
		await openDashboard(page);
		const freezeStat = page.locator('[data-stat="streak-freezes"]');
		await expect(freezeStat).toBeVisible();
		await expect(freezeStat.locator('.lrc-progress-strip__value')).toHaveText('1');
		await expect(freezeStat.locator('svg')).toHaveCount(1);
	});

	test('learner privacy opt-outs hide XP and streak without hiding required work count', async ({ page }) => {
		await page.route('**/api/v1/me/preferences', async (route) => {
			await route.fulfill({
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify({ preferences: { xp_opt_out: '1', streaks_opt_out: '1' } }),
			});
		});
		await openDashboard(page);
		await expect(page.locator('.lrc-progress-strip')).toBeVisible();
		await expect(page.locator('.lrc-progress-strip')).not.toContainText('XP earned');
		await expect(page.locator('.lrc-progress-strip')).not.toContainText('day streak');
		await expect(page.locator('.lrc-progress-strip')).toContainText('tasks due');
	});

	test('daily challenge is secondary, collapsed, and expands into labeled controls', async ({ page }) => {
		await openDashboard(page);
		const daily = page.locator('#lrc-daily-challenge');
		if (await daily.evaluate((node) => node.hidden)) {
			test.skip(true, 'No daily challenge is available for the selected course fixture');
		}
		await expect(daily).not.toHaveAttribute('open', '');
		const summary = daily.locator('summary');
		const summaryBox = await summary.boundingBox();
		expect(summaryBox.height).toBeGreaterThanOrEqual(44);
		await summary.click();
		await expect(daily).toHaveJSProperty('open', true);

		if (await daily.locator('.lrc-daily-form').count()) {
			await expect(daily.locator('.lrc-daily-question').first()).toBeVisible();
			await expect(daily.locator('.lrc-daily-question legend').first()).toBeVisible();
			const unlabeled = await daily.locator('input, select, textarea, button').evaluateAll((nodes) => nodes.filter((node) => {
				if (node.type === 'hidden') return false;
				const id = node.getAttribute('id');
				const hasLabel = (id && document.querySelector(`label[for="${CSS.escape(id)}"]`)) || node.closest('label');
				return !hasLabel && !node.getAttribute('aria-label') && !node.getAttribute('aria-labelledby') && !node.textContent.trim();
			}).length);
			expect(unlabeled).toBe(0);
		} else {
			await expect(daily.locator('.lrc-home-positive')).toBeVisible();
		}
	});

	test('daily challenge completion refreshes the server-owned streak strip', async ({ page }) => {
		// Deterministic client contract proof: the submit handler must refetch
		// /me/stats and re-render the strip — before the fix the streak chip
		// lagged the server-owned ledger until a full page reload. Server-side
		// truth (qualifying day, exactly-once claim) is covered by the live
		// probe; this test isolates the web surface behavior.
		const questions = [1, 2, 3, 4, 5].map((n) => ({
			question_id: n,
			type: 'single',
			stem: 'Contract question ' + n,
			payload: { options: [{ id: 'a', text: 'correct' }, { id: 'b', text: 'wrong' }] },
		}));
		let streakValue = 0;
		const respond = (body) => (route) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) });
		await page.route('**/api/v1/me/preferences', respond({ preferences: {} }));
		await page.route('**/api/v1/me/transcript', respond({ modules: [], courses: [] }));
		await page.route('**/api/v1/courses', respond({ courses: [{ id: 7, title: 'Contract course', published: true }] }));
		await page.route('**/api/v1/courses?*', respond({ courses: [{ id: 7, title: 'Contract course', published: true }] }));
		await page.route('**/api/v1/courses/7/modules', respond({ modules: [] }));
		await page.route('**/api/v1/courses/7/learning/summary', respond({ daily_challenge_available: true, due_count: 0 }));
		await page.route('**/api/v1/courses/7/daily-challenge', respond({ daily_challenge: { day: '2026-01-05', questions, completed: false } }));
		await page.route('**/api/v1/courses/7/daily-challenge/submit', async (route) => {
			streakValue = 1;
			await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ daily_challenge: { completed: true, correct: 5, total: 5 } }) });
		});
		let statsRequests = 0;
		await page.route('**/api/v1/me/stats', async (route) => {
			statsRequests += 1;
			await route.fulfill({
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify({ xp: streakValue * 15, streak: streakValue, freezes: { earned: 0, used: 0, available: 0 }, ledger: [], obligations: [] }),
			});
		});

		await openDashboard(page);
		const initialFetches = statsRequests;
		expect(initialFetches).toBeGreaterThanOrEqual(1);
		await expect(page.locator('[data-stat="tasks-due"] .lrc-progress-strip__value')).toHaveText('0');
		await expect(page.locator('[data-stat="streak"]')).toHaveCount(0);

		const daily = page.locator('#lrc-daily-challenge');
		await expect(daily).toBeVisible();
		await daily.locator('summary').click();
		const form = daily.locator('.lrc-daily-form');
		await expect(form).toBeVisible({ timeout: 20000 });
		const boxes = form.locator('.lrc-daily-question');
		const count = await boxes.count();
		expect(count).toBe(5);
		for (let i = 0; i < count; i++) {
			await boxes.nth(i).locator('input[type="radio"]').first().check();
		}
		await form.locator('button[type="submit"]').click();
		await expect(daily.locator('.lrc-home-positive')).toBeVisible({ timeout: 20000 });
		await expect.poll(() => statsRequests, { timeout: 20000 }).toBeGreaterThan(initialFetches);
		await expect(page.locator('[data-stat="streak"] .lrc-progress-strip__value')).toHaveText('1');
	});

	test('retry control recovers from a dashboard data failure', async ({ page }) => {
		let failStats = true;
		await page.route('**/api/v1/me/stats', async (route) => {
			if (failStats) {
				await route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: 'forced dashboard test failure' }) });
				return;
			}
			await route.continue();
		});
		await page.goto('/apps/learncheck/dashboard');
		await expect(page.locator('#lrc-dashboard-status-card')).toBeVisible();
		await expect(page.getByRole('button', { name: 'Try again' })).toBeVisible();
		failStats = false;
		await page.getByRole('button', { name: 'Try again' }).click();
		await expect(page.locator('.lrc-home-hero__title')).not.toContainText('Loading', { timeout: 20000 });
		await expect(page.locator('#lrc-dashboard-status-card')).toBeHidden();
	});

	for (const viewport of [
		{ width: 375, height: 812, name: 'mobile' },
		{ width: 768, height: 900, name: 'tablet' },
		{ width: 1440, height: 900, name: 'desktop' },
	]) {
		test(`has no horizontal overflow and keeps key touch targets usable on ${viewport.name}`, async ({ page }) => {
			await page.setViewportSize({ width: viewport.width, height: viewport.height });
			await openDashboard(page);
			const metrics = await page.evaluate(() => ({
				overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
				contentOverflow: document.querySelector('#app-content').scrollWidth - document.querySelector('#app-content').clientWidth,
			}));
			expect(metrics.overflow).toBeLessThanOrEqual(1);
			expect(metrics.contentOverflow).toBeLessThanOrEqual(1);

			const primaryBox = await page.locator('.lrc-home-hero__actions .lrc-btn--primary').boundingBox();
			expect(primaryBox.height).toBeGreaterThanOrEqual(44);
			if (await page.locator('.lrc-home-course-row').count()) {
				const rowBox = await page.locator('.lrc-home-course-row').first().boundingBox();
				expect(rowBox.height).toBeGreaterThanOrEqual(44);
			}
		});
	}


	test('dashboard tokens and WCAG scan survive light, dark, high-contrast, and custom accent themes', async ({ page }) => {
		await page.setViewportSize({ width: 1440, height: 900 });
		await openDashboard(page);
		for (const theme of ['light', 'dark', 'light-highcontrast', 'dark-highcontrast']) {
			await applySimulatedTheme(page, theme);
			const tokens = await page.evaluate(() => {
				const hero = document.querySelector('.lrc-home-hero');
				const text = getComputedStyle(hero).color;
				const border = getComputedStyle(hero).borderInlineStartColor;
				const progress = getComputedStyle(document.querySelector('.lrc-progress-bar__fill')).backgroundColor;
				return { text, border, progress };
			});
			expect(tokens.text, `${theme} text color`).not.toMatch(/rgba\(0, 0, 0, 0\)/);
			expect(tokens.border, `${theme} hero accent border`).not.toMatch(/rgba\(0, 0, 0, 0\)/);
			expect(tokens.progress, `${theme} progress fill`).not.toMatch(/rgba\(0, 0, 0, 0\)/);
			const results = await new AxeBuilder({ page })
				.include('#lrc-main-content')
				.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
				.analyze();
			expect(results.violations.map((v) => `${theme}/${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join('; ')}`)).toEqual([]);
		}

		// Native custom-accent inheritance is covered by the dedicated fresh-page test below.

	});


	test('primary actions follow a native custom accent color', async ({ page }) => {
		await openDashboard(page);
		const primary = page.locator('.lrc-home-hero__actions .lrc-btn--primary');
		const originalAccent = await primary.evaluate((node) => getComputedStyle(node).backgroundColor);
		await page.evaluate(() => {
			for (const node of [document.documentElement, document.body, document.querySelector('#app-content')]) {
				if (!node) continue;
				node.style.setProperty('--color-primary-element', 'rgb(112, 48, 160)');
				node.style.setProperty('--color-primary-element-text', 'rgb(255, 255, 255)');
			}
		});
		await expect.poll(() => primary.evaluate((node) => getComputedStyle(node).backgroundColor)).not.toBe(originalAccent);
		const accent = await primary.evaluate((node) => getComputedStyle(node).backgroundColor);
		expect(accent).not.toMatch(/rgba\(0, 0, 0, 0\)/);
	});

	test('passes an automated WCAG scan inside the app content', async ({ page }) => {
		await page.setViewportSize({ width: 1440, height: 900 });
		await openDashboard(page);
		const results = await new AxeBuilder({ page })
			.include('#lrc-main-content')
			.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
			.analyze();
		expect(results.violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join('; ')}`)).toEqual([]);
	});
});
