// @ts-check
/**
 * Bachus release contracts that need executable browser proof: a complete
 * keyboard-only learner happy path, forced-colors control visibility,
 * tap-count-by-question-type, visible-link dead-end crawl, and the one-primary
 * action hierarchy. Fixture strings are data, never selector keys.
 */
const { test, expect } = require('@playwright/test');
const { createFixtureUser, beginSessionFromIntro, loginAs, teardownFixtureActorCourse } = require('./fixture-user');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

function marker(prefix) {
	return `${prefix}${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`;
}

function questionSet(mark) {
	return [
		{
			type: 'single',
			stem: `${mark} single`,
			payload: { options: [
				{ id: 'a', text: 'Alpha', correct: true },
				{ id: 'b', text: 'Beta', correct: false },
			] },
			explanation: 'single explanation',
		},
		{
			type: 'multi',
			stem: `${mark} multi`,
			payload: { options: [
				{ id: 'a', text: 'Alpha', correct: true },
				{ id: 'b', text: 'Beta', correct: true },
				{ id: 'c', text: 'Gamma', correct: false },
			] },
			explanation: 'multi explanation',
		},
		{
			type: 'truefalse',
			stem: `${mark} truefalse`,
			payload: { correct: true },
			explanation: 'truefalse explanation',
		},
		{
			type: 'numeric',
			stem: `${mark} numeric`,
			payload: { value: 42, tolerance: { amount: 0, mode: 'abs' } },
			explanation: 'numeric explanation',
		},
		{
			type: 'freetext',
			stem: `${mark} freetext`,
			payload: { accepted: ['correct response'] },
			explanation: 'freetext explanation',
		},
		{
			type: 'ordering',
			stem: `${mark} ordering`,
			payload: { items: ['first step', 'second step'] },
			explanation: 'ordering explanation',
		},
	];
}

async function seedQuizCourse(page, mark, questions) {
	const created = await api(page, 'POST', '/courses', {
		title: `${mark} course`,
		description: 'bachus contract fixture',
		published: 1,
	});
	const courseId = created.course.id;
	const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} pool` });
	const poolId = pool.pool.id;
	for (const question of questions) {
		await api(page, 'POST', `/pools/${poolId}/questions`, question);
	}
	await api(page, 'POST', `/courses/${courseId}/modules`, {
		title: `${mark} quiz`,
		kind: 'quiz',
		required: 0,
		payload: { pool_id: poolId, pass_percent: 0, question_count: questions.length },
	});
	await api(page, 'POST', `/courses/${courseId}/modules`, {
		title: `${mark} incomplete required lesson`,
		kind: 'lesson',
		required: 1,
		payload: { body_markdown: 'Fixture lesson intentionally left incomplete.' },
	});
	return { courseId, poolId };
}

async function startFirstModule(page, courseId) {
	await page.goto(`/apps/learncheck/course/${courseId}`);
	await expect(page.locator('.lrc-course')).toBeVisible();
	await page.locator('#lrc-module-list [data-start]').first().click();
	await page.waitForURL(/\/apps\/learncheck\/session\/\d+$/);
	await beginSessionFromIntro(page);
}

async function tabTo(page, locator, maxPresses = 160) {
	for (let i = 0; i < maxPresses; i++) {
		if (await locator.evaluate((node) => node === document.activeElement).catch(() => false)) {
			return;
		}
		await page.keyboard.press('Tab');
	}
	throw new Error('keyboard focus did not reach the required control');
}

async function resetTapProbe(page) {
	await page.evaluate(() => {
		if (!window.__lrcTapProbe) {
			window.__lrcTapProbe = { count: 0 };
			document.addEventListener('pointerdown', () => {
				window.__lrcTapProbe.count += 1;
			}, true);
		}
		window.__lrcTapProbe.count = 0;
	});
}

async function tapCount(page) {
	return page.evaluate(() => window.__lrcTapProbe ? window.__lrcTapProbe.count : -1);
}

async function visiblePrimaryCount(page) {
	return page.evaluate(() => {
		const visible = (node) => Boolean(node.offsetWidth || node.offsetHeight || node.getClientRects().length)
			&& getComputedStyle(node).visibility !== 'hidden';
		return Array.from(document.querySelectorAll('#lrc-main-content .lrc-btn--primary')).filter(visible).length;
	});
}

test.describe('Bachus release contracts', () => {
	test('keyboard-only happy path completes a practice session and forced-colors keeps controls bounded', async ({ page, browser }) => {
		test.setTimeout(90_000);
		const mark = marker('lrkb');
		const adminPage = page;
		let actor = null;
		let actorSession = null;
		let courseId = null;
		await adminPage.goto('/apps/learncheck/author');
		try {
			actor = createFixtureUser(mark, 'actor', ['lrc_authors']);
			actorSession = await loginAs(browser, actor);
			page = actorSession.page;
			await page.goto('/apps/learncheck/author');
			const seeded = await seedQuizCourse(page, mark, [questionSet(mark)[0]]);
			courseId = seeded.courseId;
			await page.goto(`/apps/learncheck/course/${courseId}`);
			await expect(page.locator('.lrc-course')).toBeVisible();

			await tabTo(page, page.locator('#lrc-module-list [data-start]').first());
			await page.keyboard.press('Enter');
			await page.waitForURL(/\/apps\/learncheck\/session\/\d+$/);
			const introStart = page.locator('.lrc-session-intro .lrc-btn--primary');
			await expect(introStart).toBeVisible();
			await expect(introStart).toBeFocused();
			await page.keyboard.press('Enter');
			await expect(page.locator('.lrc-session-intro')).toHaveCount(0);
			await expect(page.locator('#lrc-session-form input[type="radio"]').first()).toBeVisible();

			await page.emulateMedia({ forcedColors: 'active' });
			expect(await page.evaluate(() => matchMedia('(forced-colors: active)').matches)).toBe(true);
			const controlMetrics = await page.locator('#lrc-session-form input[type="radio"]').first().evaluate((node) => {
				const style = getComputedStyle(node);
				const box = node.getBoundingClientRect();
				return {
					borderWidth: parseFloat(style.borderWidth),
					width: box.width,
					height: box.height,
					color: style.color,
				};
			});
			expect(controlMetrics.width).toBeGreaterThan(0);
			expect(controlMetrics.height).toBeGreaterThan(0);
			expect(controlMetrics.borderWidth).toBeGreaterThanOrEqual(1);
			expect(controlMetrics.color).not.toBe('rgba(0, 0, 0, 0)');

			await tabTo(page, page.locator('#lrc-session-form input[type="radio"]').first());
			await page.keyboard.press('Space');
			await expect(page.locator('#lrc-session-question .lrc-callout')).toBeVisible({ timeout: 15_000 });
			await expect(page.locator('#lrc-session-nav .lrc-btn--primary')).toHaveCount(1);

			const primaryMetrics = await page.locator('#lrc-session-nav .lrc-btn--primary').evaluate((node) => {
				const style = getComputedStyle(node);
				return {
					borderWidth: parseFloat(style.borderWidth),
					borderStyle: style.borderStyle,
					color: style.color,
					backgroundColor: style.backgroundColor,
				};
			});
			expect(primaryMetrics.borderWidth).toBeGreaterThanOrEqual(1);
			expect(primaryMetrics.borderStyle).not.toBe('none');
			expect(primaryMetrics.color).not.toBe('rgba(0, 0, 0, 0)');

			await tabTo(page, page.locator('#lrc-session-nav .lrc-btn--primary'));
			await page.keyboard.press('Enter');
			await expect(page.locator('#lrc-session-result')).toBeVisible({ timeout: 15_000 });
		} finally {
			await teardownFixtureActorCourse({
				api, adminPage, actorPage: actorSession ? actorSession.page : null,
				actorSession, actor, courseId,
			});
		}
	});

	test('tap-count matrix proves instant committal types and bounded explicit-check types', async ({ page, browser }, testInfo) => {
		test.setTimeout(120_000);
		const mark = marker('lrtp');
		const adminPage = page;
		let actor = null;
		let actorSession = null;
		let courseId = null;
		const matrix = {};
		await adminPage.goto('/apps/learncheck/author');
		try {
			actor = createFixtureUser(mark, 'actor', ['lrc_authors']);
			actorSession = await loginAs(browser, actor);
			page = actorSession.page;
			await page.goto('/apps/learncheck/author');
			const questions = questionSet(mark);
			const seeded = await seedQuizCourse(page, mark, questions);
			courseId = seeded.courseId;
			await startFirstModule(page, courseId);

			for (let index = 0; index < questions.length; index++) {
				await expect(page.locator('#lrc-session-form')).toBeVisible();
				await resetTapProbe(page);
				const kind = await page.evaluate(() => {
					if (document.querySelector('.lrc-ordering')) return 'ordering';
					if (document.querySelector('#lrc-session-form textarea[name="lrc-answer-text"]')) return 'freetext';
					if (document.querySelector('#lrc-session-form input[name="lrc-answer-text"]')) return 'numeric';
					if (document.querySelector('#lrc-session-form input[type="checkbox"]')) return 'multi';
					const radioValues = Array.from(document.querySelectorAll('#lrc-session-form input[type="radio"]')).map((node) => node.value);
					return radioValues.includes('true') && radioValues.includes('false') ? 'truefalse' : 'single';
				});

				if (kind === 'single' || kind === 'truefalse') {
					await page.locator('#lrc-session-form input[type="radio"]').first().click();
				} else if (kind === 'multi') {
					await page.locator('#lrc-session-form input[type="checkbox"]').nth(0).click();
					await page.locator('#lrc-session-form input[type="checkbox"]').nth(1).click();
					await page.locator('#lrc-session-nav button[type="submit"]').click();
				} else if (kind === 'numeric') {
					const input = page.locator('#lrc-session-form input[name="lrc-answer-text"]');
					await input.click();
					await input.fill('42');
					await page.locator('#lrc-session-nav button[type="submit"]').click();
				} else if (kind === 'freetext') {
					const input = page.locator('#lrc-session-form textarea[name="lrc-answer-text"]');
					await input.click();
					await input.fill('correct response');
					await page.locator('#lrc-session-nav button[type="submit"]').click();
				} else if (kind === 'ordering') {
					const order = await page.locator('.lrc-ordering__item .lrc-ordering__text').allTextContents();
					if (order.length === 2 && order[0] !== 'first step') {
						await page.locator('.lrc-ordering__item').first().locator('[data-move="down"]').click();
					}
					await page.locator('#lrc-session-nav button[type="submit"]').click();
				}

				await expect(page.locator('#lrc-session-question .lrc-callout')).toBeVisible({ timeout: 15_000 });
				matrix[kind] = await tapCount(page);
				expect(await visiblePrimaryCount(page)).toBeLessThanOrEqual(1);

				const stem = await page.locator('.lrc-question__stem').textContent();
				await page.locator('#lrc-session-nav .lrc-btn--primary').click();
				if (index < questions.length - 1) {
					await expect(page.locator('.lrc-question__stem')).not.toHaveText(stem || '', { timeout: 15_000 });
				}
			}

			await expect(page.locator('#lrc-session-result')).toBeVisible({ timeout: 15_000 });
			expect(matrix.single).toBe(1);
			expect(matrix.truefalse).toBe(1);
			expect(matrix.multi).toBe(3);
			expect(matrix.numeric).toBe(2);
			expect(matrix.freetext).toBe(2);
			expect(matrix.ordering).toBeGreaterThanOrEqual(1);
			expect(matrix.ordering).toBeLessThanOrEqual(2);
			await testInfo.attach('tap-count-matrix', {
				body: JSON.stringify(matrix, null, 2),
				contentType: 'application/json',
			});
		} finally {
			await teardownFixtureActorCourse({
				api, adminPage, actorPage: actorSession ? actorSession.page : null,
				actorSession, actor, courseId,
			});
		}
	});

	test('visible app links on core learner and author surfaces resolve without dead ends', async ({ page }) => {
		const surfaces = [
			'/apps/learncheck/dashboard',
			'/apps/learncheck/library',
			'/apps/learncheck/preferences',
			'/apps/learncheck/certificates',
			'/apps/learncheck/author',
		];
		const checked = new Set();
		for (const surface of surfaces) {
			await page.goto(surface);
			await expect(page.locator('#lrc-main-content')).toBeVisible();
			expect(await visiblePrimaryCount(page)).toBeLessThanOrEqual(1);
			const hrefs = await page.locator('#lrc-main-content a[href]').evaluateAll((nodes) => nodes
				.filter((node) => Boolean(node.offsetWidth || node.offsetHeight || node.getClientRects().length))
				.map((node) => node.getAttribute('href'))
				.filter((href) => href && !href.startsWith('#') && !href.startsWith('javascript:')));
			expect(await page.locator('#app-navigation a[href]').count()).toBeGreaterThan(0);
			for (const href of hrefs.slice(0, 12)) {
				const url = new URL(href, page.url());
				if (!url.pathname.startsWith('/apps/learncheck') || checked.has(url.pathname + url.search)) continue;
				checked.add(url.pathname + url.search);
				const response = await page.context().request.get(url.toString());
				expect(response.status(), `${url.pathname}${url.search} must not be a dead end`).toBeLessThan(400);
			}
		}
		expect(checked.size).toBeGreaterThan(0);
	});
});
