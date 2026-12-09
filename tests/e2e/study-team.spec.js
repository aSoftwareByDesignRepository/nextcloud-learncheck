// @ts-check
/**
 * E6 study-team browser proof. Circle fixtures are created through Circles'
 * own occ commands, while the mutation under proof happens through the real
 * author-course select. Assertions use structural ids/roles (locale-safe).
 */
const { test, expect } = require('@playwright/test');
const { createFixtureUser, deleteFixtureUser, loginAs } = require('./fixture-user');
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

function createCircle(ownerUid, name) {
	const raw = occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'circles:manage:create', '--type', 'user', '--output=json', ownerUid, name]);
	const parsed = JSON.parse(raw);
	if (!parsed.id) throw new Error('circle create output lacked id');
	return String(parsed.id);
}

function destroyCircle(circleId) {
	if (!circleId) return;
	occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'circles:manage:destroy', circleId]);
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
			const cleanupErrors = [];
			if (authorSession) {
				if (courseId) {
					try {
						await api(authorSession.page, 'DELETE', `/courses/${courseId}`);
					} catch (error) {
						cleanupErrors.push(`delete study-team course: ${error && error.message ? error.message : error}`);
					}
				}
				try {
					await authorSession.context.close();
				} catch (error) {
					cleanupErrors.push(`close author session: ${error && error.message ? error.message : error}`);
				}
			}
			if (outsiderSession) {
				try {
					await outsiderSession.context.close();
				} catch (error) {
					cleanupErrors.push(`close outsider session: ${error && error.message ? error.message : error}`);
				}
			}
			try {
				destroyCircle(circleId);
			} catch (error) {
				cleanupErrors.push(`destroy study-team circle: ${error && error.message ? error.message : error}`);
			}
			for (const user of [author, outsider]) {
				try {
					deleteFixtureUser(user.uid);
				} catch (error) {
					cleanupErrors.push(`delete ${user.uid}: ${error && error.message ? error.message : error}`);
				}
			}
			if (cleanupErrors.length > 0) {
				throw new Error(`study-team fixture teardown failed: ${cleanupErrors.join('; ')}`);
			}
		}
	});
});
