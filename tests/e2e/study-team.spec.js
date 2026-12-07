// @ts-check
/**
 * E6 study-team browser proof. Circle fixtures are created through Circles'
 * own occ commands, while the mutation under proof happens through the real
 * author-course select. Assertions use structural ids/roles (locale-safe).
 */
const { test, expect } = require('@playwright/test');
const path = require('path');
const { execFileSync } = require('child_process');

const COMPOSE_ROOT = path.resolve(__dirname, '..', '..', '..', '..');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

async function apiFailure(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		try {
			await window.LRC.api(path, opts);
			return { status: 0, code: 'unexpected_success', fields: {} };
		} catch (e) {
			return { status: e.status || 0, code: e.code || 'unknown', fields: e.fields || {} };
		}
	}, { method, path, body });
}

function occ(args, env = {}) {
	return execFileSync('docker', ['compose', 'exec', '-T', ...args], {
		cwd: COMPOSE_ROOT,
		env: { ...process.env, ...env },
		encoding: 'utf8',
		stdio: ['ignore', 'pipe', 'pipe'],
		timeout: 60_000,
	});
}

function createFixtureUser(mark, role, groups = []) {
	const uid = `${mark}_${role}`.toLowerCase().replace(/[^a-z0-9_.@-]/g, '').slice(0, 60);
	const password = `LrcStudy!${Math.random().toString(36).slice(2, 10)}9`;
	occ(['-e', `OC_PASS=${password}`, '-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:add', '--password-from-env', '--display-name', `Atlas ${uid}`, uid]);
	for (const group of groups) {
		try {
			occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'group:add', group]);
		} catch (_) {
			// Existing role group is normal on the shared dev instance.
		}
		occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'group:adduser', group, uid]);
	}
	return { uid, password };
}

function deleteFixtureUser(uid) {
	try {
		occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:delete', uid]);
	} catch (_) {
		// Best-effort cleanup must never mask product assertions.
	}
}

function createCircle(ownerUid, name) {
	const raw = occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'circles:manage:create', '--type', 'user', '--output=json', ownerUid, name]);
	const parsed = JSON.parse(raw);
	if (!parsed.id) throw new Error('circle create output lacked id');
	return String(parsed.id);
}

function destroyCircle(circleId) {
	if (!circleId) return;
	try {
		occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'circles:manage:destroy', circleId]);
	} catch (_) {
		// Best-effort cleanup only.
	}
}

async function loginAs(browser, credentials) {
	const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
	const page = await context.newPage();
	await page.goto('/index.php/login', { waitUntil: 'domcontentloaded' });
	await page.locator('input#user, input[name="user"]').first().fill(credentials.uid);
	await page.locator('input#password, input[name="password"]').first().fill(credentials.password);
	const submit = page.locator('button[type="submit"], input[type="submit"]').first();
	await submit.waitFor({ state: 'visible', timeout: 15_000 });
	await page.waitForFunction((el) => el && !el.disabled, await submit.elementHandle(), { timeout: 15_000 });
	await submit.click();
	await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
	await page.evaluate(async () => {
		const token = (typeof window.OC !== 'undefined' && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken') || '';
		await fetch('/apps/firstrunwizard/wizard', { method: 'DELETE', credentials: 'same-origin', headers: { requesttoken: token } }).catch((error) => console.warn('firstrunwizard cleanup refused', error));
	});
	return { context, page };
}

test.describe('study team card', () => {
	test('author selects a Circle and member/outsider states render honestly', async ({ browser }) => {
		test.setTimeout(120_000);
		const marker = `lrst${Date.now()}${Math.random().toString(36).slice(2, 7)}`;
		const author = createFixtureUser(marker, 'author', ['lrc_authors']);
		const outsider = createFixtureUser(marker, 'outsider');
		let circleId = '';
		let courseId = null;
		let authorSession = null;
		let outsiderSession = null;
		try {
			circleId = createCircle(author.uid, `${marker}-team`);
			authorSession = await loginAs(browser, author);
			const authorPage = authorSession.page;
			await authorPage.goto('/apps/learncheck/author');
			await expect(authorPage.locator('.lrc-author')).toBeVisible();
			const created = await api(authorPage, 'POST', '/courses', {
				title: `${marker} course`,
				visibility: 'instance',
				published: true,
			});
			courseId = created.course.id;
			await api(authorPage, 'POST', `/courses/${courseId}/modules`, {
				kind: 'lesson',
				title: `${marker} required lesson`,
				payload: { body_markdown: 'Study team browser fixture.' },
				required: 1,
			});

			await authorPage.goto(`/apps/learncheck/author/course/${courseId}`);
			await expect(authorPage.locator('.lrc-author-course')).toBeVisible();
			const circlesPayload = await api(authorPage, 'GET', '/study-circles');
			expect(circlesPayload.available).toBe(true);
			expect((circlesPayload.circles || []).map((circle) => circle.id)).toContain(circleId);
			expect(JSON.stringify(circlesPayload)).not.toContain(outsider.uid);

			const select = authorPage.locator('#lrc-ac-course-study-team');
			await expect(select).toBeEnabled({ timeout: 15_000 });
			await expect(select.locator(`option[value="${circleId}"]`)).toHaveCount(1);
			await select.selectOption(circleId);
			await expect(select).toHaveValue(circleId);
			let persisted = null;
			for (let i = 0; i < 30; i++) {
				persisted = (await api(authorPage, 'GET', `/courses/${courseId}`)).course;
				if (persisted.team_circle_id === circleId) break;
				await authorPage.waitForTimeout(200);
			}
			expect(persisted.team_circle_id).toBe(circleId);
			expect(persisted.team_configured).toBe(true);

			await authorPage.goto(`/apps/learncheck/course/${courseId}`);
			const memberCard = authorPage.locator('[data-testid="study-team-card"]');
			await expect(memberCard).toBeVisible({ timeout: 15_000 });
			await expect(memberCard.locator('[role="progressbar"]')).toHaveCount(1);
			await expect(memberCard.locator('[role="progressbar"]')).toHaveAttribute('aria-valuenow', '0');
			const memberPayload = await api(authorPage, 'GET', `/courses/${courseId}/study-team`);
			expect(memberPayload.study_team.state).toBe('active');
			expect(memberPayload.study_team.privacy).toBe('aggregate_only');
			expect(JSON.stringify(memberPayload)).not.toContain(outsider.uid);

			outsiderSession = await loginAs(browser, outsider);
			const outsiderPage = outsiderSession.page;
			await outsiderPage.goto(`/apps/learncheck/course/${courseId}`);
			const outsiderCard = outsiderPage.locator('[data-testid="study-team-card"]');
			await expect(outsiderCard).toBeVisible({ timeout: 15_000 });
			await expect(outsiderCard.locator('[role="progressbar"]')).toHaveCount(0);
			const outsiderCourse = (await api(outsiderPage, 'GET', `/courses/${courseId}`)).course;
			expect(outsiderCourse.team_configured).toBe(true);
			expect(outsiderCourse.team_circle_id).toBeUndefined();
			const outsiderPayload = await api(outsiderPage, 'GET', `/courses/${courseId}/study-team`);
			expect(outsiderPayload.study_team.state).toBe('not_member');
			expect(outsiderPayload.study_team.progress).toBeUndefined();
			expect(outsiderPayload.study_team.team_streak).toBeUndefined();
			const outsiderCircles = await api(outsiderPage, 'GET', '/study-circles');
			expect((outsiderCircles.circles || []).map((circle) => circle.id)).not.toContain(circleId);
			const invalidCard = await apiFailure(outsiderPage, 'GET', '/courses/not-a-number/study-team');
			expect(invalidCard.status).toBe(404);

			const invalid = await apiFailure(authorPage, 'PUT', `/courses/${courseId}`, { team_circle_id: `${circleId}-ghost` });
			expect(invalid.status).toBe(422);
			expect(invalid.fields.team_circle_id).toBeTruthy();
			persisted = (await api(authorPage, 'GET', `/courses/${courseId}`)).course;
			expect(persisted.team_circle_id).toBe(circleId);

			await api(authorPage, 'PUT', `/courses/${courseId}`, { team_circle_id: null });
			persisted = (await api(authorPage, 'GET', `/courses/${courseId}`)).course;
			expect(persisted.team_circle_id).toBeNull();
			expect(persisted.team_configured).toBe(false);
		} finally {
			if (authorSession) {
				if (courseId) {
					await api(authorSession.page, 'DELETE', `/courses/${courseId}`).catch((error) => console.warn('study-team course cleanup refused', error));
				}
				await authorSession.context.close().catch(() => {});
			}
			if (outsiderSession) {
				await outsiderSession.context.close().catch(() => {});
			}
			destroyCircle(circleId);
			deleteFixtureUser(author.uid);
			deleteFixtureUser(outsider.uid);
		}
	});
});
