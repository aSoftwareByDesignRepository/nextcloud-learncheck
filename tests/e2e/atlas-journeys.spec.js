// @ts-check
/**
 * Browser happy-path journeys with durable API postconditions.
 * API calls seed/cleanup fixtures; the journey mutations under proof happen
 * through the real browser controls. Selectors are structural/locale-safe.
 */
const { test, expect } = require('@playwright/test');
// shared-state-safe: transfer preview writes are dry-run/pending-id scoped; fixture users use unique random UIDs, and assertions never depend on instance-global counts.
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const COMPOSE_ROOT = path.resolve(__dirname, '..', '..', '..', '..');
function marker(prefix) {
	return `${prefix}${Date.now()}${Math.random().toString(36).slice(2, 7)}`;
}

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

async function cleanupCourse(page, courseId) {
	if (courseId) {
		await api(page, 'DELETE', `/courses/${courseId}`);
	}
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
	const password = `LrcJourney!${Math.random().toString(36).slice(2, 10)}9`;
	occ(['-e', `OC_PASS=${password}`, '-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:add', '--password-from-env', '--display-name', `Atlas ${uid}`, uid]);
	for (const group of groups) {
		try {
			occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'group:add', group]);
		} catch (_) {
			// Existing role group is the normal case on the shared dev instance.
		}
		occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'group:adduser', group, uid]);
	}
	return { uid, password };
}

function deleteFixtureUser(uid) {
	try {
		occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:delete', uid]);
	} catch (_) {
		// Cleanup is best-effort; test assertions must not be masked by teardown.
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
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		await fetch('/apps/firstrunwizard/wizard', {
			method: 'DELETE', credentials: 'same-origin', headers: { requesttoken: token },
		}).catch((error) => { console.warn('firstrunwizard dismiss failed', error); });
	});
	return { context, page };
}

async function seedQuizCourse(page, mark, overrides = {}) {
	const created = await api(page, 'POST', '/courses', {
		title: `${mark} course`,
		description: 'journey fixture',
		published: 1,
		...overrides,
	});
	const courseId = created.course.id;
	const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} pool` });
	const poolId = pool.pool.id;
	await api(page, 'POST', `/pools/${poolId}/questions`, {
		type: 'single',
		stem: `${mark} capital?`,
		payload: { options: [
			{ id: 'a', text: 'Paris', correct: true },
			{ id: 'b', text: 'Rome', correct: false },
		] },
		explanation: 'Paris is the capital.',
		tags: ['journey'],
	});
	const module = await api(page, 'POST', `/courses/${courseId}/modules`, {
		title: `${mark} quiz`,
		kind: 'quiz',
		required: 1,
		payload: { pool_id: poolId, pass_percent: 50, question_count: 1 },
	});
	return { courseId, poolId, moduleId: module.module.id };
}

test.describe('ATLAS happy-path journeys', () => {
	test('author creates course, pool, question, and module with correction path', async ({ page }) => {
		const mark = marker('lrja');
		let courseId = null;
		await page.goto('/apps/learncheck/author');
		await expect(page.locator('.lrc-author')).toBeVisible();
		try {
			await page.locator('#lrc-new-title').fill(`${mark} course`);
			await page.locator('#lrc-new-course').click();
			await page.waitForURL(/\/apps\/learncheck\/author\/course\/\d+$/);
			courseId = Number((page.url().match(/(\d+)$/) || [])[1]);
			expect(courseId).toBeGreaterThan(0);
			await expect(page.locator('.lrc-author-course')).toBeVisible();
			await expect(page.locator('#lrc-ac-course h2')).toBeVisible();

			await page.locator('#lrc-ac-pool-title').fill(`${mark} pool`);
			await page.locator('#lrc-ac-pool-add').click();
			await expect(page.locator('#lrc-ac-pools [data-action="add-question"]')).toHaveCount(1);

			await page.locator('#lrc-ac-pools [data-action="add-question"]').first().click();
			const dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog.locator('.lrc-qe-stem')).toBeVisible();
			await dialog.locator('.lrc-qe-stem').fill(`${mark} capital?`);
			await dialog.locator('.lrc-qe-option__text').nth(0).fill('Paris');
			await dialog.locator('.lrc-qe-option__text').nth(1).fill('Rome');
			await dialog.locator('.lrc-qe-option__correct').nth(0).check();
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();
			const pools = await api(page, 'GET', `/courses/${courseId}/pools`);
			const poolId = pools.pools[0].id;
			const questions = await api(page, 'GET', `/pools/${poolId}/questions`);
			expect((questions.questions || []).some((q) => q.stem === `${mark} capital?`)).toBe(true);

			await page.locator('#lrc-ac-mod-title').fill(`${mark} quiz`);
			await page.locator('#lrc-ac-mod-kind').selectOption('quiz');
			await expect(page.locator('#lrc-ac-mod-pool-row')).toBeVisible();
			await page.locator('#lrc-ac-mod-pass').fill('50');
			await page.locator('#lrc-ac-mod-add').click();
			await expect(page.locator('#lrc-ac-modules [data-action="edit-module"]')).toHaveCount(1);
			let modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect((modules.modules || []).some((m) => m.kind === 'quiz' && m.title === `${mark} quiz`)).toBe(true);

			// Mutation correction path: invalid edit is rejected inline, then the
			// corrected value saves and persists on API re-read.
			await page.locator('#lrc-ac-modules [data-action="edit-module"]').first().click();
			const edit = page.locator('dialog.lrc-dialog').last();
			await expect(edit).toBeVisible();
			await edit.locator('input').first().fill('');
			await edit.locator('button[type="submit"]').click();
			await expect(edit).toBeVisible();
			await expect(edit.locator('.lrc-field-error')).toBeVisible();
			await edit.locator('input').first().fill(`${mark} quiz corrected`);
			await edit.locator('button[type="submit"]').click();
			await expect(edit).toBeHidden();
			modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect((modules.modules || []).some((m) => m.title === `${mark} quiz corrected`)).toBe(true);
		} finally {
			await cleanupCourse(page, courseId);
		}
	});

	test('learner starts, answers, submits, and reviews a quiz session', async ({ page }) => {
		const mark = marker('lrjl');
		let fixture = null;
		await page.goto('/apps/learncheck/author');
		try {
			fixture = await seedQuizCourse(page, mark);
			await page.goto(`/apps/learncheck/course/${fixture.courseId}`);
			await expect(page.locator('.lrc-course')).toBeVisible();
			await expect(page.locator('#lrc-course-summary')).toContainText(`${mark} course`);
			await expect(page.locator('#lrc-module-list [data-start]')).toHaveCount(1);
			await page.locator('#lrc-module-list [data-start]').first().click();
			await page.waitForURL(/\/apps\/learncheck\/session\/\d+$/);
			const attemptId = Number((page.url().match(/(\d+)$/) || [])[1]);
			await expect(page.locator('#lrc-session-form')).toBeVisible();
			await page.locator('#lrc-session-form input[type="radio"]').first().check();
			await expect(page.locator('#lrc-session-nav .lrc-btn--primary')).toBeVisible();
			await page.locator('#lrc-session-nav .lrc-btn--primary').click();
			await expect(page.locator('#lrc-session-result')).toBeVisible();
			await expect(page.locator('#lrc-session-result .lrc-card').first()).toBeVisible();
			const reread = await api(page, 'GET', `/attempts/${attemptId}`);
			expect(['submitted', 'expired']).toContain(reread.attempt.state);
			expect(reread.attempt.questions[0].response).toBeTruthy();
		} finally {
			await cleanupCourse(page, fixture && fixture.courseId);
		}
	});


	test('manager creates an assignment and sees the compliance surface', async ({ page, browser }) => {
		test.setTimeout(90_000);
		const mark = marker('lrjm');
		let fixture = null;
		let managerSession = null;
		const manager = createFixtureUser(mark, 'manager', ['lrc_managers']);
		const learner = createFixtureUser(mark, 'learner');
		try {
			await page.goto('/apps/learncheck/author');
			fixture = await seedQuizCourse(page, mark, { visibility: 'instance' });
			managerSession = await loginAs(browser, manager);
			const managerPage = managerSession.page;
			await managerPage.goto('/apps/learncheck/assignments');
			await expect(managerPage.locator('.lrc-assignments')).toBeVisible();
			await managerPage.locator('.lrc-create-panel > summary').click();
			const courseSelect = managerPage.locator('#lrc-asg-course');
			await expect(courseSelect).toBeVisible();
			await expect(courseSelect.locator(`option[value="${fixture.courseId}"]`)).toHaveCount(1);
			await courseSelect.selectOption(String(fixture.courseId));
			await managerPage.locator('#lrc-asg-target-type').selectOption('users');
			await managerPage.locator('#lrc-asg-target-search').fill(learner.uid);
			const targetOption = managerPage.locator('#lrc-asg-target-results [role="option"]').filter({ hasText: learner.uid }).first();
			await expect(targetOption).toBeVisible({ timeout: 15_000 });
			await targetOption.click();
			await managerPage.locator('#lrc-asg-due').fill('2099-12-31');
			const createResponse = managerPage.waitForResponse((response) =>
				response.url().includes('/apps/learncheck/api/v1/assignments')
				&& response.request().method() === 'POST',
			{ timeout: 15_000 });
			await managerPage.locator('#lrc-asg-create').click();
			expect((await createResponse).status()).toBe(201);

			const assignments = await api(managerPage, 'GET', `/courses/${fixture.courseId}/assignments`);
			const assignment = (assignments.assignments || []).find((row) => row.course_id === fixture.courseId);
			expect(assignment).toBeTruthy();
			const card = managerPage.locator('#lrc-asg-list .lrc-card').filter({ hasText: mark }).first();
			await expect(card).toBeVisible();
			await card.locator('button').first().click();
			await expect(managerPage.locator('#lrc-asg-matrix')).toBeVisible();
			await expect(managerPage.locator('#lrc-asg-matrix table')).toContainText(learner.uid);
			const matrix = await api(managerPage, 'GET', `/assignments/${assignment.id}/matrix`);
			expect((matrix.rows || []).some((row) => row.user_id === learner.uid)).toBe(true);

			await managerPage.goto('/apps/learncheck/reports');
			const compliance = managerPage.locator('#lrc-report-compliance');
			await expect(compliance).toBeVisible();
			await expect(compliance).toContainText(mark, { timeout: 15_000 });
			const dashboard = await api(managerPage, 'GET', '/reports/compliance');
			expect((dashboard.assignments || []).some((row) => row.assignment_id === assignment.id)).toBe(true);

			await managerPage.goto('/apps/learncheck/assignments');
			const archiveCard = managerPage.locator('#lrc-asg-list .lrc-card').filter({ hasText: mark }).first();
			await expect(archiveCard).toBeVisible();
			const archiveResponse = managerPage.waitForResponse((response) =>
				response.url().includes(`/apps/learncheck/api/v1/assignments/${assignment.id}/archive`)
				&& response.request().method() === 'POST',
			{ timeout: 15_000 });
			await archiveCard.locator('.lrc-assignment-card__archive').click();
			await expect(managerPage.locator('.lrc-dialog')).toBeVisible();
			await managerPage.locator('.lrc-dialog button[type="submit"]').click();
			expect((await archiveResponse).status()).toBe(200);
			await expect(managerPage.locator('#lrc-asg-list .lrc-card').filter({ hasText: mark })).toHaveCount(0);
			const reread = await api(managerPage, 'GET', `/courses/${fixture.courseId}/assignments`);
			const archived = (reread.assignments || []).find((row) => row.id === assignment.id);
			expect(archived).toBeTruthy();
			expect(archived.active).toBe(false);
		} finally {
			if (managerSession) await managerSession.context.close().catch(() => {});
			deleteFixtureUser(manager.uid);
			deleteFixtureUser(learner.uid);
			await cleanupCourse(page, fixture && fixture.courseId);
		}
	});

	test('app admin exports and re-reads an encrypted transfer file', async ({ browser }) => {
		test.setTimeout(90_000);
		const mark = marker('lrjx');
		let adminSession = null;
		const admin = createFixtureUser(mark, 'admin', ['lrc_admins']);
		try {
			adminSession = await loginAs(browser, admin);
			const adminPage = adminSession.page;
			await adminPage.goto('/apps/learncheck/settings/transfer');
			await expect(adminPage.locator('#lrc-transfer-export-card')).toBeVisible();
			const passphrase = `Atlas transfer ${mark} 2026!`;
			await adminPage.locator('#lrc-transfer-passphrase').fill(passphrase);
			const downloadPromise = adminPage.waitForEvent('download', { timeout: 20_000 });
			await adminPage.locator('#lrc-transfer-export-btn').click();
			const download = await downloadPromise;
			expect(download.suggestedFilename()).toMatch(/^learncheck-transfer-.*\.nctransfer$/);
			const downloadPath = await download.path();
			const raw = fs.readFileSync(downloadPath, 'utf8');
			const envelope = JSON.parse(raw);
			expect(envelope.format).toBe('checkapp-config-transfer/2');
			expect(envelope.app).toBe('learncheck');
			expect(raw.length).toBeGreaterThan(500);

			await adminPage.locator('#lrc-transfer-file').setInputFiles(downloadPath);
			const wrongPreviewResponse = adminPage.waitForResponse((response) =>
				response.url().includes('/apps/learncheck/api/admin/transfer/preview')
				&& response.request().method() === 'POST',
			{ timeout: 30_000 });
			await adminPage.locator('#lrc-transfer-import-passphrase').fill(`${passphrase}-wrong`);
			expect((await wrongPreviewResponse).status()).toBe(422);
			await expect(adminPage.locator('#lrc-transfer-report')).toBeHidden();

			const previewResponse = adminPage.waitForResponse((response) =>
				response.url().includes('/apps/learncheck/api/admin/transfer/preview')
				&& response.request().method() === 'POST'
				&& response.status() === 200,
			{ timeout: 30_000 });
			await adminPage.locator('#lrc-transfer-import-passphrase').fill(passphrase);
			expect((await previewResponse).status()).toBe(200);
			await expect(adminPage.locator('#lrc-transfer-report')).toBeVisible();
			await expect(adminPage.locator('#lrc-transfer-report-groups')).toBeVisible();
			await adminPage.locator('#lrc-transfer-cancel').click();
			await expect(adminPage.locator('#lrc-transfer-report')).toBeHidden();
		} finally {
			if (adminSession) await adminSession.context.close().catch(() => {});
			deleteFixtureUser(admin.uid);
		}
	});


});
