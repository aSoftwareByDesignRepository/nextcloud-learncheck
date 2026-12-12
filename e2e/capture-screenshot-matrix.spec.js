// @ts-check
/**
 * Reproducible LearnCheck web screenshot matrix.
 *
 * The spec seeds one unique lrcds_* course/pool/question/module/share/attempt
 * through product APIs, captures every manifest cell at the declared widths,
 * then revokes/deletes the fixture through product APIs and deletes the
 * temporary users. Public proof PNGs are written only to the farm artifact
 * tree, never into this repository.
 */
const { test, expect } = require('@playwright/test');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const manifest = require('./screenshot-matrix.json');
const APP = '/apps/learncheck';
const OUT = path.resolve(__dirname, '../../../../.cursor/atlas-farm-v3/artifacts/learncheck/craft/web');
const COMPOSE_ROOT = path.resolve(__dirname, '..', '..', '..');
const MATRIX_TIMEOUT = 45_000;

fs.mkdirSync(OUT, { recursive: true });

const seed = {
	mark: '',
	user: null,
	learner: null,
	session: null,
	storageState: null,
	courseId: 0,
	poolId: 0,
	questionId: 0,
	moduleId: 0,
	attemptId: 0,
	shareId: 0,
	shareToken: '',
};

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
	const uid = `${mark}_${role}`.toLowerCase().replace(/[^a-z0-9_.@-]/g, '').slice(0, 58);
	const password = `LrcMatrix!${Math.random().toString(36).slice(2, 10)}9`;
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

function deleteFixtureUser(user) {
	if (!user || !user.uid) return;
	try {
		occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:delete', user.uid]);
	} catch (_) {
		// Cleanup is best-effort; capture assertions are never masked by teardown.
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
	await page.waitForFunction(
		() => Array.from(document.querySelectorAll('button[type="submit"], input[type="submit"]')).some((el) => !el.disabled),
		undefined,
		{ timeout: 15_000 },
	);
	await page.waitForTimeout(500);
	await submit.click();
	await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 90_000 });
	await page.evaluate(async () => {
		const token = (typeof window.OC !== 'undefined' && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		await fetch('/apps/firstrunwizard/wizard', {
			method: 'DELETE', credentials: 'same-origin', headers: { requesttoken: token },
		}).catch((err) => console.warn('firstrunwizard dismissal failed during visual-matrix login', err));
	});
	return { context, page };
}

async function api(page, method, apiPath, body) {
	return page.evaluate(async ({ method, apiPath, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(apiPath, opts);
	}, { method, apiPath, body });
}

async function applyPersistedTheme(page, themeId) {
	const ids = ['light', 'dark', 'dark-highcontrast', 'light-highcontrast'];
	const failures = await page.evaluate(async ({ target, ids }) => {
		const token = (typeof window.OC !== 'undefined' && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		const headers = { requesttoken: token, 'OCS-APIRequest': 'true', Accept: 'application/json' };
		const problems = [];
		for (const id of ids.filter((item) => item !== target)) {
			const res = await fetch(`/ocs/v2.php/apps/theming/api/v1/theme/${id}`, {
				method: 'DELETE', credentials: 'same-origin', headers,
			});
			if (!res.ok && res.status !== 400) problems.push(`disable ${id}: HTTP ${res.status}`);
		}
		const res = await fetch(`/ocs/v2.php/apps/theming/api/v1/theme/${target}/enable`, {
			method: 'PUT', credentials: 'same-origin', headers,
		});
		if (!res.ok && res.status !== 400) problems.push(`enable ${target}: HTTP ${res.status}`);
		return problems;
	}, { target: themeId, ids });
	expect(failures, 'server-side theme persistence must succeed').toEqual([]);
	await page.reload({ waitUntil: 'domcontentloaded' });
	const rendered = await page.evaluate(() => ({
		attrs: ['data-theme-light', 'data-theme-dark', 'data-theme-dark-highcontrast'].filter((attr) => document.body.hasAttribute(attr)),
		dataThemes: document.body.getAttribute('data-themes') || '',
	}));
	const darkActive = rendered.attrs.some((attr) => attr.includes('dark'))
		|| rendered.dataThemes.split(/\s+/).some((item) => item.startsWith('dark'));
	expect(
		themeId === 'dark' ? darkActive : !darkActive,
		`${themeId} theme did not survive navigation: ${JSON.stringify(rendered)}`,
	).toBe(true);
}

function routeFor(surface, state) {
	let route = surface.route
		.replace('{courseId}', String(seed.courseId))
		.replace('{questionId}', String(seed.questionId))
		.replace('{attemptId}', String(seed.attemptId))
		.replace('{shareToken}', seed.shareToken);
	if (state === 'empty') {
		route += `${route.includes('?') ? '&' : '?'}q=lrcds-no-match-${seed.mark}`;
	}
	return `${APP}${route === '/' ? '' : route}`;
}

const settleSelectors = {
	'home': ['.lrc-dashboard', '.lrc-home-hero', '#lrc-main-content'],
	'dashboard': ['.lrc-dashboard .lrc-card', '.lrc-home-hero'],
	'library': ['#lrc-library-list .lrc-course-card', '#lrc-library-empty'],
	'course': ['#lrc-module-list [data-start]', '#lrc-module-list li'],
	'practice': ['#lrc-targeted-practice'],
	'learn': ['#lrc-module-list [data-start]', '#lrc-module-list li'],
	'author': ['#lrc-author-list .lrc-author-course-card', '#lrc-author-empty'],
	'author-course': ['#lrc-ac-course h2', '.lrc-author-course'],
	'author-question': ['#lrc-aq-editor .lrc-qe-stem', '#lrc-aq-editor form'],
	'review': ['#lrc-review-course', '#lrc-review-no-courses'],
	'assignments': ['#lrc-asg-list .lrc-card', '#lrc-asg-empty', '.lrc-create-panel'],
	'certificates': ['.lrc-certificates', '#lrc-main-content'],
	'preferences': ['.lrc-preferences form', '.lrc-preferences .lrc-card'],
	'reports': ['#lrc-report-transcript table', '#lrc-report-transcript .lrc-empty-state', '#lrc-report-transcript'],
	'settings-general': ['.lrc-settings form', '.lrc-settings input', '.lrc-settings select'],
	'settings-access': ['.lrc-settings form', '.lrc-settings input', '.lrc-settings select'],
	'settings-gamification': ['.lrc-settings form', '.lrc-settings input', '.lrc-settings select'],
	'settings-ai': ['.lrc-settings form', '.lrc-settings input', '.lrc-settings select'],
	'settings-privacy': ['.lrc-settings form', '.lrc-settings input', '.lrc-settings select'],
	'settings-integrations': ['.lrc-settings form', '.lrc-settings input', '.lrc-settings select'],
	'settings-transfer': ['#lrc-transfer-file', '#lrc-transfer-export-card'],
	'license': ['.lrc-license', '.lrc-license-section', '#lrc-main-content'],
	'session': ['#lrc-session-form', '#lrc-session-question .lrc-session-intro', '#lrc-session-question .lrc-question', '#lrc-session-result'],
	'flashcards': ['#lrc-fc-card .lrc-flashcard', '#lrc-fc-card > *', '#lrc-fc-done'],
	'public-share': ['#lrc-ps-question .lrc-question', '#lrc-ps-question > *', '#lrc-ps-result'],
	'verify-invalid': ['.lrc-verify .lrc-card'],
	'denied': ['.lrc-denied .lrc-empty-state'],
};

async function waitForFirstVisible(page, selectors, timeout = 15_000) {
	const deadline = Date.now() + timeout;
	let lastError = null;
	while (Date.now() < deadline) {
		for (const selector of selectors) {
			try {
				if (await page.locator(selector).first().isVisible()) return selector;
			} catch (error) {
				lastError = error;
			}
		}
		await page.waitForTimeout(100);
	}
	throw new Error(`no settle selector became visible: ${selectors.join(', ')}${lastError ? ` (${lastError.message})` : ''}`);
}

async function captureCell(browser, surface, state, viewport, dark) {
	const context = await browser.newContext({
		viewport: { width: viewport.width, height: viewport.height },
		deviceScaleFactor: 1,
		...(surface.public ? {} : { storageState: seed.storageState }),
	});
	const page = await context.newPage();
	try {
		await page.goto(routeFor(surface, state), { waitUntil: 'domcontentloaded' });
		if (!surface.public) {
			await applyPersistedTheme(page, dark ? 'dark' : 'light');
		}
		const selector = await waitForFirstVisible(page, settleSelectors[surface.id] || ['#lrc-main-content', 'main']);
		expect(selector, `${surface.id} did not render a known surface marker`).toBeTruthy();
		if (surface.id === 'session') {
			const introStart = page.locator('.lrc-session-intro .lrc-btn--primary').first();
			if (await introStart.isVisible().catch(() => false)) {
				await introStart.click();
				await expect(page.locator('#lrc-session-form')).toBeVisible({ timeout: 10_000 });
			}
		}
		if (['course', 'practice', 'learn'].includes(surface.id)) {
			await expect(page.locator('#lrc-course-summary')).toContainText(seed.mark);
		}
		if (surface.id === 'author-question' && viewport.name === 'desktop' && !dark) {
			const correct = await page.locator('.lrc-qe-option__correctwrap').first().boundingBox();
			const optionText = await page.locator('.lrc-qe-option__text').first().boundingBox();
			expect(correct, 'option correctness control exists').toBeTruthy();
			expect(optionText, 'option text control exists').toBeTruthy();
			const correctCenter = correct.y + correct.height / 2;
			const textCenter = optionText.y + optionText.height / 2;
			expect(Math.abs(correctCenter - textCenter), 'desktop option correctness control aligns with its answer input').toBeLessThanOrEqual(8);
		}
		if (surface.id === 'author') {
			const stateProof = page.locator(state === 'empty' ? '#lrc-author-empty' : '#lrc-author-list .lrc-author-course-card').first();
			await expect(stateProof).toBeVisible({ timeout: 10_000 });
			await stateProof.scrollIntoViewIfNeeded();
		}
		await page.waitForTimeout(650);
		const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
		expect(overflow, `${surface.id} ${state} ${viewport.name} has horizontal overflow`).toBeLessThanOrEqual(1);
		const name = `${manifest.prefix}-${surface.id}-${state}-${viewport.name}${dark ? '-dark' : ''}.png`;
		const file = path.join(OUT, name);
		await page.screenshot({ path: file, fullPage: false });
		expect(fs.statSync(file).size, `${name} is too small to be a real rendered capture`).toBeGreaterThan(4096);
	} finally {
		await context.close().catch(() => {});
	}
}

test.beforeAll(async ({ browser }) => {
	test.setTimeout(120_000);
	seed.mark = `lrcds${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
	seed.user = createFixtureUser(seed.mark, 'capture', ['lrc_authors', 'lrc_managers', 'lrc_admins']);
	seed.session = await loginAs(browser, seed.user);
	const page = seed.session.page;
	await page.goto(`${APP}/author`, { waitUntil: 'domcontentloaded' });
	await expect(page.locator('.lrc-author')).toBeVisible({ timeout: 20_000 });

	const created = await api(page, 'POST', '/courses', {
		title: `${seed.mark} matrix course`,
		description: 'temporary screenshot matrix fixture',
		visibility: 'instance',
		published: 1,
		path_mode: 'free',
	});
	seed.courseId = created.course.id;
	const pool = await api(page, 'POST', `/courses/${seed.courseId}/pools`, { title: `${seed.mark} pool` });
	seed.poolId = pool.pool.id;
	const question = await api(page, 'POST', `/pools/${seed.poolId}/questions`, {
		type: 'single',
		stem: `${seed.mark} capital?`,
		payload: { options: [
			{ id: 'a', text: 'Paris', correct: true },
			{ id: 'b', text: 'Rome', correct: false },
		] },
		explanation: 'Paris is the capital.',
		tags: ['matrix'],
	});
	seed.questionId = question.question.id;
	const module = await api(page, 'POST', `/courses/${seed.courseId}/modules`, {
		title: `${seed.mark} quiz`,
		kind: 'quiz',
		required: 1,
		payload: { pool_id: seed.poolId, pass_percent: 50, question_count: 1 },
	});
	seed.moduleId = module.module.id;
	const share = await api(page, 'POST', `/pools/${seed.poolId}/shares`, { label: `${seed.mark} share` });
	seed.shareId = share.share_id;
	seed.shareToken = share.token;
	await api(page, 'POST', `/questions/${seed.questionId}/review`, { correct: false, client_uuid: `${seed.mark.slice(0, 20)}rev1` });
	const started = await api(page, 'POST', `/modules/${seed.moduleId}/attempts`, { request_id: `${seed.mark.slice(0, 20)}start` });
	seed.attemptId = started.attempt.id;
	seed.storageState = await seed.session.context.storageState();
});

function cleanupFixtureRows() {
	const ids = [seed.shareId, seed.moduleId, seed.questionId, seed.poolId];
	if (!ids.every((id) => Number.isInteger(id) && id > 0)) return;
	const sql = [
		`DELETE FROM oc_lrc_pubshare WHERE id=${seed.shareId}`,
		`DELETE FROM oc_lrc_module WHERE id=${seed.moduleId}`,
		`DELETE FROM oc_lrc_question WHERE id=${seed.questionId}`,
		`DELETE FROM oc_lrc_pool WHERE id=${seed.poolId}`,
	].join('; ');
	execFileSync('docker', [
		'compose', 'exec', '-T', 'mariadb', 'sh', '-c',
		`mariadb -u "$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" -e '${sql}'`,
	], {
		cwd: COMPOSE_ROOT,
		encoding: 'utf8',
		stdio: ['ignore', 'pipe', 'pipe'],
		timeout: 30_000,
	});
}

test.afterAll(async () => {
	const page = seed.session && seed.session.page;
	if (page) {
		if (seed.shareId) {
			await api(page, 'POST', `/shares/${seed.shareId}/revoke`).catch((err) => console.warn(`visual-matrix share revoke failed for ${seed.shareId}`, err));
		}
		if (seed.courseId) {
			await api(page, 'DELETE', `/courses/${seed.courseId}`).catch((err) => console.warn(`visual-matrix course delete failed for ${seed.courseId}`, err));
		}
	}
	try {
		cleanupFixtureRows();
	} catch (_) {
	}
	if (seed.session) await seed.session.context.close().catch(() => {});
	deleteFixtureUser(seed.user);
	deleteFixtureUser(seed.learner);
});

for (const surface of manifest.surfaces) {
	for (const state of surface.states || ['current']) {
		for (const viewport of manifest.viewports) {
			test(`capture ${surface.id} ${state} ${viewport.name}`, async ({ browser }) => {
				test.setTimeout(MATRIX_TIMEOUT);
				await captureCell(browser, surface, state, viewport, false);
			});
		}
	}
	if (surface.dark) {
		const state = (surface.states || ['current'])[0];
		const viewport = manifest.viewports.find((item) => item.name === 'desktop');
		test(`capture ${surface.id} ${state} desktop dark`, async ({ browser }) => {
			test.setTimeout(MATRIX_TIMEOUT);
			await captureCell(browser, surface, state, viewport, true);
		});
	}
}

test('field error render proof desktop', async ({ browser }) => {
	test.setTimeout(MATRIX_TIMEOUT);
	const context = await browser.newContext({ storageState: seed.storageState, viewport: { width: 1280, height: 800 } });
	const page = await context.newPage();
	try {
		await page.goto(`${APP}/author`, { waitUntil: 'domcontentloaded' });
		await expect(page.locator('.lrc-author')).toBeVisible({ timeout: 20_000 });
		await page.locator('#lrc-new-course').click();
		await expect(page.locator('#lrc-new-title-error')).toBeVisible();
		await expect(page.locator('#lrc-new-title')).toHaveAttribute('aria-invalid', 'true');
		await page.screenshot({ path: path.join(OUT, 'lrc-field-error-author-empty-title-desktop.png'), fullPage: false });
	} finally {
		await context.close().catch(() => {});
	}
});

test('open dialog render proof desktop', async ({ browser }) => {
	test.setTimeout(MATRIX_TIMEOUT);
	const context = await browser.newContext({ storageState: seed.storageState, viewport: { width: 1280, height: 800 } });
	const page = await context.newPage();
	try {
		await page.goto(`${APP}/author/course/${seed.courseId}`, { waitUntil: 'domcontentloaded' });
		await expect(page.locator('.lrc-author-course')).toBeVisible({ timeout: 20_000 });
		await expect(page.locator(`[data-pool-id="${seed.poolId}"]`)).toBeVisible({ timeout: 20_000 });
		await page.locator(`[data-pool-id="${seed.poolId}"] [data-action="edit-pool"]`).click();
		const dialog = page.locator('dialog.lrc-dialog').last();
		await expect(dialog).toBeVisible();
		await expect(dialog.locator('input[name="title"]')).toBeVisible();
		await page.screenshot({ path: path.join(OUT, 'lrc-dialog-pool-edit-open-desktop.png'), fullPage: false });
		await page.keyboard.press('Escape');
		await expect(dialog).toBeHidden();
	} finally {
		await context.close().catch(() => {});
	}
});

for (const width of [320, 1280]) {
	test(`native file input rendered proof ${width}`, async ({ browser }) => {
		test.setTimeout(MATRIX_TIMEOUT);
		const context = await browser.newContext({ storageState: seed.storageState, viewport: { width, height: 800 } });
		const page = await context.newPage();
		try {
			await page.goto(`${APP}/settings/transfer`, { waitUntil: 'domcontentloaded' });
			const input = page.locator('#lrc-transfer-file');
			const zone = page.locator('#lrc-transfer-dropzone');
			await expect(input).toBeAttached({ timeout: 20_000 });
			await expect(zone).toBeVisible({ timeout: 20_000 });
			await zone.scrollIntoViewIfNeeded();
			await page.waitForTimeout(250);
			const metrics = await zone.evaluate((el) => {
				const inputEl = document.querySelector('#lrc-transfer-file');
				const inputCs = inputEl ? getComputedStyle(inputEl) : null;
				const inputRect = inputEl ? inputEl.getBoundingClientRect() : null;
				const cs = getComputedStyle(el);
				const row = el.closest('.lrc-form-row');
				const rowCs = row ? getComputedStyle(row) : null;
				const r = el.getBoundingClientRect();
				const rowRect = row.getBoundingClientRect();
				return {
					input: inputEl && inputRect ? {
						width: inputRect.width,
						height: inputRect.height,
						position: inputCs.position,
						clip: inputCs.clip,
						overflow: inputCs.overflow,
						className: inputEl.className,
					} : null,
					zone: { x: r.x, width: r.width, height: r.height, bottom: r.bottom },
					rowContentWidth: rowRect.width - parseFloat(rowCs.paddingLeft) - parseFloat(rowCs.paddingRight),
					rowX: rowRect.x,
					display: cs.display,
					minHeight: parseFloat(cs.minHeight),
					borderStyle: cs.borderStyle,
					borderWidth: parseFloat(cs.borderWidth),
					cursor: cs.cursor,
					role: el.getAttribute('role'),
					tabIndex: el.tabIndex,
					ariaLabelledby: el.getAttribute('aria-labelledby'),
					ariaDescribedby: el.getAttribute('aria-describedby'),
					labelFor: document.querySelector('#lrc-transfer-file-label')?.getAttribute('for'),
					liveRegion: document.querySelector('#lrc-transfer-file-name')?.getAttribute('aria-live'),
					viewportOverflow: document.documentElement.scrollWidth - window.innerWidth,
				};
			});
			expect(metrics.input).toBeTruthy();
			expect(metrics.input.className).toContain('lrc-visually-hidden');
			expect(metrics.input.position).toBe('absolute');
			expect(metrics.input.width).toBeLessThanOrEqual(2);
			expect(metrics.input.clip).not.toBe('auto');
			expect(['hidden', 'clip']).toContain(metrics.input.overflow);
			expect(metrics.display).toBe('flex');
			expect(metrics.minHeight).toBeGreaterThanOrEqual(44);
			expect(metrics.borderStyle).toContain('dashed');
			expect(metrics.borderWidth).toBeGreaterThanOrEqual(1);
			expect(metrics.cursor).toBe('pointer');
			expect(metrics.role).toBe('button');
			expect(metrics.tabIndex).toBe(0);
			expect(metrics.labelFor).toBe('lrc-transfer-file');
			expect(metrics.ariaLabelledby).toBe('lrc-transfer-file-label');
			expect(metrics.ariaDescribedby).toBe('lrc-transfer-file-name');
			expect(metrics.liveRegion).toBe('polite');
			expect(metrics.zone.width).toBeGreaterThan(metrics.rowContentWidth - 3);
			expect(metrics.zone.width).toBeLessThanOrEqual(metrics.rowContentWidth + 3);
			expect(metrics.zone.x).toBeGreaterThanOrEqual(metrics.rowX - 1);
			expect(metrics.zone.x + metrics.zone.width).toBeLessThanOrEqual(width + 1);
			expect(metrics.viewportOverflow).toBeLessThanOrEqual(1);
			const below = await page.locator('#lrc-transfer-import-passphrase').boundingBox();
			expect(below).toBeTruthy();
			expect(metrics.zone.bottom).toBeLessThanOrEqual(below.y + 1);
			await input.evaluate((el) => {
				el.__lrcMatrixClicks = 0;
				el.click = () => { el.__lrcMatrixClicks += 1; };
			});
			await zone.click();
			await zone.press('Enter');
			expect(await input.evaluate((el) => el.__lrcMatrixClicks)).toBe(2);
			await input.setInputFiles({
				name: 'matrix-proof.nctransfer',
				mimeType: 'application/json',
				buffer: Buffer.from('{"ok":true}', 'utf8'),
			});
			await expect(page.locator('#lrc-transfer-file-name')).toContainText('matrix-proof.nctransfer');
			await expect(page.locator('#lrc-transfer-file-name')).toHaveClass(/lrc-transfer-dropzone__subtitle--has-file/);
			await page.screenshot({ path: path.join(OUT, `lrc-native-file-input-rendered-${width}.png`), fullPage: false });
		} finally {
			await context.close().catch(() => {});
		}
	});
}
