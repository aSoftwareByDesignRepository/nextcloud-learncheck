// @ts-check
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
	const password = `LrcHeatmap!${Math.random().toString(36).slice(2, 10)}9`;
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
		// Best-effort cleanup must never mask the product assertion.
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
		await fetch('/apps/firstrunwizard/wizard', { method: 'DELETE', credentials: 'same-origin', headers: { requesttoken: token } }).catch((error) => console.warn('first-run wizard cleanup refused', error));
	});
	return { context, page };
}

test.describe('instructor learning heatmap', () => {
	test('manager sees objective evidence and creates focused reteach practice', async ({ page, browser }) => {
		test.setTimeout(90_000);
		const marker = `lrhm${Date.now()}${Math.random().toString(36).slice(2, 7)}`;
		const manager = createFixtureUser(marker, 'manager', ['lrc_managers']);
		let managerSession = null;
		let courseId = null;
		try {
			let objectiveId; let quizId; let assignmentId; let attemptId;
			await page.goto('/apps/learncheck/reports');
			await expect(page.locator('.lrc-reports')).toBeVisible();

			const created = await api(page, 'POST', '/courses', { title: `${marker} course`, visibility: 'instance' });
			courseId = created.course.id;
			await api(page, 'PUT', `/courses/${courseId}`, { published: true });
			managerSession = await loginAs(browser, manager);
			const managerPage = managerSession.page;
			await managerPage.goto('/apps/learncheck/reports');
			await expect(managerPage.locator('.lrc-reports')).toBeVisible();
			const objective = await api(page, 'POST', `/courses/${courseId}/objectives`, {
				title: `${marker} objective`, learner_statement: 'I can use the heatmap objective.'
			});
			objectiveId = objective.objective.id;
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${marker} pool`, feedback: 'immediate' });
			const question = await api(page, 'POST', `/pools/${pool.pool.id}/questions`, {
				type: 'single', stem: `${marker} question`, payload: { options: [
					{ id: 'a', text: 'correct', correct: true },
					{ id: 'b', text: 'wrong', correct: false },
				] },
			});
			const quiz = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${marker} quiz`, kind: 'quiz', position: 1,
				payload: { pool_id: pool.pool.id, question_count: 1, pass_percent: 0 },
			});
			quizId = quiz.module.id;
			await api(page, 'PUT', `/objectives/${objectiveId}/links`, {
				expected_revision: 1,
				links: [{ target_type: 'question', target_id: question.question.id, weight: 2 }],
			});
			const assignment = await api(managerPage, 'POST', '/assignments', {
				course_id: courseId, title: `${marker} assignment`,
				targets: [{ target_type: 'user', target_id: manager.uid }],
			});
			assignmentId = assignment.assignment.id;
			const attempt = await api(managerPage, 'POST', `/modules/${quizId}/attempts`, { request_id: `${marker}-attempt` });
			attemptId = attempt.attempt.id;
			await api(managerPage, 'POST', `/attempts/${attemptId}/responses`, {
				question_id: question.question.id, answer: 'b', client_uuid: `${marker}-r1`,
			});
			await api(managerPage, 'POST', `/attempts/${attemptId}/submit`);
			await api(managerPage, 'GET', `/courses/${courseId}/objective-mastery`);

			await managerPage.goto('/apps/learncheck/reports');
			await expect(managerPage.locator('.lrc-reports')).toBeVisible();
			const courseSelect = managerPage.locator('.lrc-report-cohort__body select').first();
			await expect(courseSelect).toBeVisible();
			await courseSelect.selectOption(String(courseId));
			const assignmentSelect = managerPage.locator('#lrc-report-assignment-select');
			await expect(assignmentSelect).toBeVisible();
			await assignmentSelect.selectOption(String(assignmentId));

			const row = managerPage.locator(`[data-lrc-list="objective-heatmap"] [data-objective-id="${objectiveId}"]`);
			await expect(row).toBeVisible();
			await expect(row).toContainText(String(1));
			await expect(row.locator('.lrc-badge').first()).toBeVisible();
			const reteach = row.locator('[data-reteach-objective]');
			await expect(reteach).toBeVisible();
			await reteach.click();
			await expect(managerPage.locator('.lrc-reteach-result .lrc-empty-state')).toBeVisible({ timeout: 10000 });
			const open = managerPage.locator('.lrc-reteach-result a.lrc-btn--primary');
			await expect(open).toHaveAttribute('href', new RegExp(`/apps/learncheck/courses/${courseId}/practice\\?objective_id=${objectiveId}&size=10`));
			const server = await api(managerPage, 'POST', `/assignments/${assignmentId}/learning-heatmap/reteach`, { objective_id: objectiveId, size: 10 });
			expect(server.reteach.session_plan.items).toHaveLength(1);
			expect(server.reteach.session_plan.items[0].question_id).toBe(question.question.id);
			expect(server.reteach.session_plan.items[0].objective_ids).toContain(objectiveId);
		} finally {
			if (managerSession) await managerSession.context.close().catch(() => {});
			if (courseId) await api(page, 'DELETE', `/courses/${courseId}`);
			deleteFixtureUser(manager.uid);
		}
	});
});
