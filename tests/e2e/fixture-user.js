// @ts-check
const path = require('path');
const { execFileSync, execSync: __apx_exec } = require('child_process');
// argus SF-01: revoke app-passwords minted by this run (admin uid)
const __apxIds = () => ([...(__apx_exec('docker compose -f /home/alex/Development/nextcloud-dev/nextcloud/docker-compose.yml exec -T -u www-data nextcloud php occ user:auth-tokens:list admin', {encoding:'utf8'}).matchAll(/\|\s*(\d+)\s*\|/g))].map(m => +m[1]));
const __apxPre = new Set(__apxIds());
process.on('exit', () => { try { for (const i of __apxIds()) if (!__apxPre.has(i)) __apx_exec('docker compose -f /home/alex/Development/nextcloud-dev/nextcloud/docker-compose.yml exec -T -u www-data nextcloud php occ user:auth-tokens:delete admin ' + i); } catch {} });


const COMPOSE_ROOT = process.env.LRC_E2E_COMPOSE_CWD
	? path.resolve(process.env.LRC_E2E_COMPOSE_CWD)
	: path.resolve(__dirname, '..', '..', '..', '..');
const COMPOSE_SERVICE = process.env.LRC_E2E_COMPOSE_SERVICE || 'nextcloud';

function composeBaseArgs() {
	const project = process.env.LRC_E2E_COMPOSE_PROJECT;
	if (!project) {
		return ['compose'];
	}
	const args = ['compose', '--project-name', project];
	if (process.env.LRC_E2E_COMPOSE_ENV_FILE) {
		args.push('--env-file', process.env.LRC_E2E_COMPOSE_ENV_FILE);
	}
	for (const file of (process.env.LRC_E2E_COMPOSE_FILES || '').split(',').map((item) => item.trim()).filter(Boolean)) {
		args.push('-f', file);
	}
	return args;
}

function occ(args, env = {}) {
	return execFileSync('docker', [...composeBaseArgs(), 'exec', '-T', ...args], {
		cwd: COMPOSE_ROOT,
		env: { ...process.env, ...env },
		encoding: 'utf8',
		stdio: ['ignore', 'pipe', 'pipe'],
		timeout: 60_000,
	});
}

function createFixtureUser(mark, role, groups = []) {
	const uid = `${mark}_${role}`.toLowerCase().replace(/[^a-z0-9_.@-]/g, '').slice(0, 60);
	const password = `LrcFixture!${Math.random().toString(36).slice(2, 10)}9`;
	occ(['-e', `OC_PASS=${password}`, '-u', 'www-data', COMPOSE_SERVICE, 'php', 'occ', 'user:add', '--password-from-env', '--display-name', `Atlas ${uid}`, uid]);
	for (const group of groups) {
		try {
			occ(['-u', 'www-data', COMPOSE_SERVICE, 'php', 'occ', 'group:add', group]);
		} catch (error) {
			const detail = `${error && error.stdout ? error.stdout : ''}${error && error.stderr ? error.stderr : ''}${error && error.message ? error.message : error}`;
			if (!detail.includes(`Group "${group}" already exists`)) {
				throw error;
			}
		}
		occ(['-u', 'www-data', COMPOSE_SERVICE, 'php', 'occ', 'group:adduser', group, uid]);
	}
	return { uid, password };
}

function createAppPassword(uid, name = 'e2e-contract') {
	const out = occ(['-u', 'www-data', COMPOSE_SERVICE, 'php', 'occ', 'user:auth-tokens:add', '--name', name, '--no-interaction', uid]);
	const lines = out.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
	const marker = lines.findIndex((line) => line === 'app password:');
	const token = marker !== -1 ? lines[marker + 1] : lines[lines.length - 1];
	if (!token || token.length < 32 || token.includes(' ')) {
		throw new Error(`app-password creation for ${uid} did not return a token`);
	}
	return token;
}

function readAppConfig(key) {
	return occ(['-u', 'www-data', COMPOSE_SERVICE, 'php', 'occ', 'config:app:get', 'learncheck', key]).trim();
}

function deleteFixtureUser(uid) {
	occ(['-u', 'www-data', COMPOSE_SERVICE, 'php', 'occ', 'user:delete', uid]);
}

async function beginSessionFromIntro(page) {
	const start = page.locator('.lrc-session-intro .lrc-btn--primary');
	await start.waitFor({ state: 'visible', timeout: 10000 });
	await start.click();
	await page.locator('.lrc-session-intro').waitFor({ state: 'detached', timeout: 10000 });
}

async function loginAs(browser, credentials) {
	const baseURL = (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
	const context = await browser.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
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
		await fetch('/apps/firstrunwizard/wizard', {
			method: 'DELETE', credentials: 'same-origin', headers: { requesttoken: token },
		}).catch((error) => { console.warn('firstrunwizard dismiss failed', error); });
	});
	return { context, page };
}

/**
 * Give the long-lived harness account author access before the fixture account
 * is erased. User deletion correctly erases that fixture user's learning
 * evidence; this share is what lets teardown remove the now-unused scaffold.
 */
async function shareCourseWithHarnessUser(page, api, courseId) {
	const uid = process.env.E2E_USER;
	if (!uid) {
		throw new Error('E2E_USER is required for fixture course teardown');
	}
	await api(page, 'POST', `/courses/${courseId}/shares`, {
		target_type: 'user',
		target_id: uid,
		role: 'author',
	});
}

/**
 * Explicit lifecycle teardown for isolated fixture actors. Account deletion is
 * the product's GDPR erasure path; only after that erasure may the harness
 * delete the unused authoring scaffold through its author share. Cleanup errors
 * are aggregated and rethrown — never swallowed.
 */
async function teardownFixtureActorCourse({ api, adminPage, actorPage, actorSession, actor, courseId }) {
	const errors = [];
	if (courseId && actorPage) {
		try {
			await shareCourseWithHarnessUser(actorPage, api, courseId);
		} catch (error) {
			errors.push(`share fixture course: ${error && error.message ? error.message : error}`);
		}
	}
	if (actorSession) {
		try {
			await actorSession.context.close();
		} catch (error) {
			errors.push(`close fixture session: ${error && error.message ? error.message : error}`);
		}
	}
	if (actor) {
		try {
			deleteFixtureUser(actor.uid);
		} catch (error) {
			errors.push(`delete fixture user: ${error && error.message ? error.message : error}`);
		}
	}
	if (courseId) {
		try {
			await api(adminPage, 'DELETE', `/courses/${courseId}`);
		} catch (error) {
			errors.push(`delete fixture course: ${error && error.message ? error.message : error}`);
		}
	}
	if (errors.length > 0) {
		throw new Error(`fixture teardown failed: ${errors.join('; ')}`);
	}
}

module.exports = {
	occ,
	createFixtureUser,
	beginSessionFromIntro,
	createAppPassword,
	readAppConfig,
	deleteFixtureUser,
	loginAs,
	shareCourseWithHarnessUser,
	teardownFixtureActorCourse,
};
