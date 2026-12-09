// @ts-check
/** §10.9e dual-mode lesson editor browser contracts. */
const { test, expect } = require('@playwright/test');
const path = require('path');
const { execFileSync } = require('child_process');

const COMPOSE_ROOT = path.resolve(__dirname, '..', '..', '..', '..');

const BASE = (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
const API_ROOT = `${BASE}/index.php/apps/learncheck/api/v1`;
const MARK = `lrce${Date.now()}${Math.random().toString(36).slice(2, 7)}`;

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

async function createFixture(page, markdown) {
	// API helpers run inside the page context; about:blank has no origin and
	// CORS-blocks even absolute same-host fetches. Land in the app first.
	await page.goto('/apps/learncheck/author');
	const course = await api(page, 'POST', '/courses', { title: `${MARK} editor course`, description: 'dual-mode editor fixture' });
	expect(course.status).toBe(201);
	const courseId = course.body.course.id;
	const module = await api(page, 'POST', `/courses/${courseId}/modules`, {
		title: `${MARK} lesson`,
		kind: 'lesson',
		payload: { body_markdown: markdown },
	});
	expect(module.status).toBe(201);
	return { courseId, moduleId: module.body.module.id };
}

async function deleteCourseQuietly(page, courseId) {
	if (!courseId) return;
	const modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`).catch((err) => {
		console.warn('learncheck editor module cleanup listing failed', err);
		return { status: 0, body: {} };
	});
	for (const module of (modules.body.modules || [])) {
		await api(page, 'DELETE', `/modules/${module.id}`).catch((err) => console.warn(`learncheck editor module cleanup failed for ${module.id}`, err));
	}
	await api(page, 'DELETE', `/courses/${courseId}`).catch((err) => console.warn('learncheck editor course cleanup failed', err));
}

async function davUrl(page, path) {
	return page.evaluate((rawPath) => {
		const uid = window.OC?.getCurrentUser?.()?.uid || '';
		const base = (window.OC?.linkToRemoteBase?.('dav') || '/remote.php/dav').replace(/\/$/, '');
		return `${base}/files/${encodeURIComponent(uid)}/${rawPath.split('/').map(encodeURIComponent).join('/')}`;
	}, path);
}

async function putDavPng(page, path) {
	const url = await davUrl(page, path);
	const result = await page.evaluate(async (url) => {
		const bytes = Uint8Array.from(atob('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='), (c) => c.charCodeAt(0));
		const res = await fetch(url, {
			method: 'PUT',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'image/png', requesttoken: window.OC?.requestToken || '' },
			body: bytes,
		});
		return { status: res.status };
	}, url);
	expect([201, 204]).toContain(result.status);
}

async function davFileId(page, path) {
	const url = await davUrl(page, path);
	return page.evaluate(async (url) => {
		const body = '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>';
		const res = await fetch(url, {
			method: 'PROPFIND', credentials: 'same-origin',
			headers: { Depth: '0', 'Content-Type': 'application/xml; charset=utf-8', requesttoken: window.OC?.requestToken || '' },
			body,
		});
		const xml = await res.text();
		const match = xml.match(/<(?:[\w-]+:)?fileid[^>]*>\s*(\d+)\s*<\/(?:[\w-]+:)?fileid>/i);
		return { status: res.status, fileId: match ? parseInt(match[1], 10) : 0, xml: xml.slice(0, 300) };
	}, url);
}

async function deleteDavQuietly(page, path) {
	if (!path) return;
	const url = await davUrl(page, path).catch(() => '');
	if (!url) return;
	await page.evaluate((url) => fetch(url, { method: 'DELETE', credentials: 'same-origin', headers: { requesttoken: window.OC?.requestToken || '' } }).catch((err) => console.warn('learncheck editor DAV cleanup failed', err)), url);
}

function occ(args) {
	return execFileSync('docker', ['compose', 'exec', '-T', ...args], {
		cwd: COMPOSE_ROOT,
		env: process.env,
		encoding: 'utf8',
		stdio: ['ignore', 'pipe', 'pipe'],
		timeout: 60_000,
	});
}

function createUserFixture(kind) {
	const uid = `${MARK}_${kind}`.toLowerCase().replace(/[^a-z0-9_.@-]/g, '').slice(0, 60);
	const password = `LrcEditor!${Math.random().toString(36).slice(2, 10)}9`;
	occ(['-e', `OC_PASS=${password}`, '-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:add', '--password-from-env', '--display-name', `Atlas ${uid}`, uid]);
	return { uid, password };
}

function createAdminFixture() {
	const uid = `${MARK}_admin`.toLowerCase().replace(/[^a-z0-9_.@-]/g, '').slice(0, 60);
	const password = `LrcEditor!${Math.random().toString(36).slice(2, 10)}9`;
	occ(['-e', `OC_PASS=${password}`, '-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:add', '--password-from-env', '--display-name', `Atlas ${uid}`, uid]);
	try { occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'group:add', 'lrc_admins']); } catch (_) {}
	occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'group:adduser', 'lrc_admins', uid]);
	return { uid, password };
}

function deleteFixtureUser(uid) {
	try { occ(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'user:delete', uid]); } catch (_) {}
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
	return { context, page };
}

async function openEditor(page, courseId) {
	await page.goto(`/apps/learncheck/author/course/${courseId}`);
	await expect(page.locator('.lrc-author-course')).toBeVisible({ timeout: 20000 });
	await expect(page.locator('.lrc-module').first()).toBeVisible({ timeout: 20000 });
	await page.locator('.lrc-module [data-action="edit-module"]').first().click();
	await expect(page.locator('dialog.lrc-dialog')).toBeVisible();
}

test.describe('dual-mode lesson editor', () => {
	test('rich mode round-trips canonical markdown, protects raw fragments, sanitizes pasted HTML, and persists last_edited_mode', async ({ page }) => {
		await page.goto('/apps/learncheck/author');
		const originalPrefs = await api(page, 'GET', '/me/preferences');
		const markdown = '# Safety\n\nIntro **bold** text.\n\n| Name | Score |\n| --- | --- |\n| Ada | 5 |\n\n<div data-legacy="1">keep raw</div>\n';
		let courseId = 0;
		try {
			await api(page, 'PUT', '/me/preferences', { preferences: { editor_mode: 'rich' } });
			const fixture = await createFixture(page, markdown);
			courseId = fixture.courseId;
			await openEditor(page, courseId);

			await expect(page.locator('.lrc-lesson-editor')).toBeVisible();
			await expect(page.locator('.lrc-lesson-editor')).toHaveAttribute('data-editor-mode', 'rich');
			await expect(page.locator('.lrc-lesson-editor__rich')).toBeVisible();
			await expect(page.locator('.lrc-lesson-editor__raw pre')).toContainText('keep raw');
			await expect(page.locator('.lrc-lesson-editor__rich table')).toBeVisible();

			await page.locator('.lrc-lesson-editor__rich').click();
			await page.evaluate(() => {
				const target = document.querySelector('.lrc-lesson-editor__rich');
				const range = document.createRange();
				range.selectNodeContents(target);
				range.collapse(false);
				const selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange(range);
			});
			const pasteResult = await page.evaluate(() => {
				const target = document.querySelector('.lrc-lesson-editor__rich');
				const data = new DataTransfer();
				data.setData('text/html', '<h1>Pasted title</h1><script>alert(1)</script><p onclick="x()"><strong>Safe paste</strong><iframe src="https://evil.example"></iframe></p>');
				const event = new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true });
				target.dispatchEvent(event);
				return { defaultPrevented: event.defaultPrevented, html: target.innerHTML };
			});
			expect(pasteResult.defaultPrevented).toBe(true);
			expect(pasteResult.html).toContain('Pasted title');
			expect(pasteResult.html).toContain('Safe paste');
			expect(pasteResult.html).not.toContain('<script>');
			expect(pasteResult.html).not.toContain('<iframe>');
			expect(pasteResult.html).not.toContain('onclick');

			await page.locator('.lrc-dialog__actions .lrc-btn--primary').click();
			await expect(page.locator('dialog.lrc-dialog')).toBeHidden({ timeout: 10000 });
			const modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect(modules.status).toBe(200);
			const saved = modules.body.modules.find((row) => row.id === fixture.moduleId);
			expect(saved.last_edited_mode).toBe('rich');
			expect(saved.payload.body_markdown).toContain('Intro **bold** text.');
			expect(saved.payload.body_markdown).toContain('| Name | Score |');
			expect(saved.payload.body_markdown).toContain('<div data-legacy="1">keep raw</div>');
			expect(saved.payload.body_markdown).toContain('# Pasted title');
			expect(saved.payload.body_markdown).toContain('**Safe paste**');
			expect(saved.payload.body_markdown).not.toContain('<script>');
			expect(saved.payload.body_markdown).not.toContain('<iframe>');
			expect(saved.payload.body_markdown).not.toContain('onclick');
		} finally {
			await deleteCourseQuietly(page, courseId);
			if (originalPrefs.status === 200) await api(page, 'PUT', '/me/preferences', { preferences: originalPrefs.body.preferences || {} }).catch((err) => console.warn('learncheck editor preference restore failed', err));
		}
	});

	test('markdown mode remains a full-control path and becomes the per-lesson reopening mode', async ({ page }) => {
		await page.goto('/apps/learncheck/author');
		const originalPrefs = await api(page, 'GET', '/me/preferences');
		let courseId = 0;
		try {
			await api(page, 'PUT', '/me/preferences', { preferences: { editor_mode: 'rich' } });
			const fixture = await createFixture(page, 'Start\n');
			courseId = fixture.courseId;
			await openEditor(page, courseId);
			await page.locator('.lrc-lesson-editor__switch input[value="markdown"]').check();
			const area = page.locator('.lrc-lesson-editor__markdown');
			await expect(area).toBeVisible();
			await area.fill('Start');
			await area.click();
			await page.keyboard.press('Control+A');
			await page.locator('[data-editor-command="bold"]').click();
			await expect(area).toHaveValue('**Start**');
			await area.fill('Manual **markdown**\n\n- direct\n');
			await expect(page.locator('.lrc-lesson-editor__preview-wrap')).toBeVisible();
			await expect(page.locator('.lrc-lesson-editor__preview strong')).toHaveText('markdown', { timeout: 10000 });
			await expect(page.locator('.lrc-lesson-editor__preview li')).toHaveText('direct');
			await expect(page.locator('.lrc-lesson-editor__preview script')).toHaveCount(0);
			await page.locator('.lrc-dialog__actions .lrc-btn--primary').click();
			await expect(page.locator('dialog.lrc-dialog')).toBeHidden({ timeout: 10000 });
			const modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect(modules.body.modules[0].last_edited_mode).toBe('markdown');
			expect(modules.body.modules[0].payload.body_markdown).toBe('Manual **markdown**\n\n- direct\n');
			const preview = await api(page, 'POST', '/lesson-preview', { markdown: 'Manual **markdown**\n\n- direct\n' });
			expect(preview.status).toBe(200);
			const learnerBody = await api(page, 'GET', `/modules/${fixture.moduleId}/body`);
			expect(learnerBody.status).toBe(200);
			expect(preview.body.html).toBe(learnerBody.body.html);
			console.log('write_oracle.lesson_preview.stateless_effect');

			await page.locator('.lrc-module [data-action="edit-module"]').first().click();
			await expect(page.locator('.lrc-lesson-editor')).toHaveAttribute('data-editor-mode', 'markdown');
			await expect(page.locator('.lrc-lesson-editor__markdown')).toHaveValue('Manual **markdown**\n\n- direct\n');
		} finally {
			await deleteCourseQuietly(page, courseId);
			if (originalPrefs.status === 200) await api(page, 'PUT', '/me/preferences', { preferences: originalPrefs.body.preferences || {} }).catch((err) => console.warn('learncheck editor preference restore failed', err));
		}
	});

	test('protected raw fragments are directly editable in rich mode without becoming executable HTML', async ({ page }) => {
		let courseId = 0;
		try {
			const fixture = await createFixture(page, 'Before\n\n<div data-legacy="1">keep raw</div>\n\nAfter\n');
			courseId = fixture.courseId;
			await openEditor(page, courseId);
			await page.locator('[data-action="edit-raw"]').click();
			const rawEditor = page.locator('.lrc-lesson-editor__raw-edit textarea');
			await expect(rawEditor).toBeVisible();
			await rawEditor.fill('<div data-legacy="2">edited raw</div>');
			await page.locator('[data-action="done-raw"]').click();
			await expect(page.locator('.lrc-lesson-editor__raw pre')).toContainText('edited raw');
			await page.locator('.lrc-dialog__actions .lrc-btn--primary').click();
			await expect(page.locator('dialog.lrc-dialog')).toBeHidden({ timeout: 10000 });
			const modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect(modules.body.modules[0].payload.body_markdown).toContain('<div data-legacy="2">edited raw</div>');
			expect(modules.body.modules[0].payload.body_markdown).not.toContain('data-legacy="1"');
			const body = await api(page, 'GET', `/modules/${fixture.moduleId}/body`);
			expect(body.status).toBe(200);
			expect(body.body.html).not.toContain('<div data-legacy');
			expect(body.body.html).toContain('&lt;div data-legacy=&quot;2&quot;&gt;');
		} finally {
			await deleteCourseQuietly(page, courseId);
		}
	});

	test('deleting a protected raw fragment blocks the destructive save instead of silently dropping it', async ({ page }) => {
		let courseId = 0;
		let putCount = 0;
		try {
			const fixture = await createFixture(page, 'Before\n\n<div data-legacy="1">keep raw</div>\n');
			courseId = fixture.courseId;
			await page.route(`**/api/v1/modules/${fixture.moduleId}`, async (route) => {
				if (route.request().method() === 'PUT') putCount++;
				await route.continue();
			});
			await openEditor(page, courseId);
			await page.locator('.lrc-lesson-editor__raw').evaluate((node) => node.remove());
			await page.locator('.lrc-dialog__actions .lrc-btn--primary').click();
			await expect(page.locator('dialog.lrc-dialog')).toBeVisible();
			expect(putCount).toBe(0);
			await expect(page.locator('.lrc-lesson-editor')).toHaveAttribute('data-editor-mode', 'markdown');
			await expect(page.locator('.lrc-lesson-editor__markdown')).toHaveValue(/<div data-legacy="1">keep raw<\/div>/);
		} finally {
			await deleteCourseQuietly(page, courseId);
		}
	});

	test('emptying a protected raw fragment is treated as destructive deletion, not a valid correction', async ({ page }) => {
		let courseId = 0;
		let putCount = 0;
		try {
			const fixture = await createFixture(page, 'Before\n\n<div data-legacy="1">keep raw</div>\n');
			courseId = fixture.courseId;
			await page.route(`**/api/v1/modules/${fixture.moduleId}`, async (route) => {
				if (route.request().method() === 'PUT') putCount++;
				await route.continue();
			});
			await openEditor(page, courseId);
			await page.locator('[data-action="edit-raw"]').click();
			await page.locator('.lrc-lesson-editor__raw-edit textarea').fill('');
			await page.locator('[data-action="done-raw"]').click();
			await page.locator('.lrc-dialog__actions .lrc-btn--primary').click();
			await expect(page.locator('dialog.lrc-dialog')).toBeVisible();
			expect(putCount).toBe(0);
			await expect(page.locator('.lrc-lesson-editor')).toHaveAttribute('data-editor-mode', 'markdown');
			await expect(page.locator('.lrc-lesson-editor__markdown')).toHaveValue(/<div data-legacy="1">keep raw<\/div>/);
		} finally {
			await deleteCourseQuietly(page, courseId);
		}
	});

	test('rich-editor asset failure falls back to editable markdown with content intact', async ({ page }) => {
		let courseId = 0;
		try {
			await page.route('**/js/common/lesson-editor.js*', async (route) => {
				await route.fulfill({ status: 404, contentType: 'application/javascript', body: '' });
			});
			const fixture = await createFixture(page, 'Fallback **content**\n');
			courseId = fixture.courseId;
			await openEditor(page, courseId);
			await expect(page.locator('.lrc-lesson-editor')).toHaveCount(0);
			await expect(page.locator('.lrc-lesson-field textarea')).toBeVisible();
			await expect(page.locator('.lrc-lesson-field textarea')).toHaveValue('Fallback **content**\n');
			await expect(page.locator('.lrc-lesson-field .lrc-field-error')).toBeVisible();
			await page.locator('.lrc-lesson-field textarea').fill('Fallback edited\n');
			await page.locator('.lrc-dialog__actions .lrc-btn--primary').click();
			await expect(page.locator('dialog.lrc-dialog')).toBeHidden({ timeout: 10000 });
			const modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect(modules.body.modules[0].payload.body_markdown).toBe('Fallback edited\n');
			expect(modules.body.modules[0].last_edited_mode).toBe('markdown');
		} finally {
			await deleteCourseQuietly(page, courseId);
		}
	});
	test('Nextcloud Files media embeds round-trip and stream through the ACL-aware app endpoint with range support', async ({ page, browser }) => {
		let courseId = 0;
		let mediaId = 0;
		let outsider = null;
		let outsiderSession = null;
		const mediaPath = `lrc-e2e-media-${MARK}.png`;
		try {
			const fixture = await createFixture(page, 'Media lesson\n');
			courseId = fixture.courseId;
			await putDavPng(page, mediaPath);
			const probe = await davFileId(page, mediaPath);
			expect(probe.status).toBe(207);
			expect(probe.fileId).toBeGreaterThan(0);

			await openEditor(page, courseId);
			await page.evaluate(({ fileId }) => {
				window.CheckFilesPicker = {
					pickFile: () => Promise.resolve({ fileId, path: '/fixture.png', name: 'fixture.png', size: 68 }),
				};
			}, { fileId: probe.fileId });
			await page.locator('[data-editor-command="media"]').click();
			await page.locator('.lrc-lesson-editor__media input').fill('One pixel fixture');
			await page.locator('.lrc-lesson-editor__media button').click();
			await expect(page.locator('.lrc-lesson-editor__rich img[data-nc-file-id]')).toBeVisible();

			const mediaRows = await api(page, 'GET', '/media');
			expect(mediaRows.status).toBe(200);
			const registered = mediaRows.body.media.find((row) => row.file_id === probe.fileId);
			expect(registered).toBeTruthy();
			mediaId = registered.id;

			await page.locator('.lrc-dialog__actions .lrc-btn--primary').click();
			await expect(page.locator('dialog.lrc-dialog')).toBeHidden({ timeout: 10000 });
			const modules = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect(modules.body.modules[0].payload.body_markdown).toContain(`![One pixel fixture](nc:file/${probe.fileId})`);

			const body = await api(page, 'GET', `/modules/${fixture.moduleId}/body`);
			expect(body.status).toBe(200);
			expect(body.body.html).toContain(`/media/file/${probe.fileId}`);
			const src = await page.evaluate((html) => {
				const doc = new DOMParser().parseFromString(html, 'text/html');
				return doc.querySelector('img')?.getAttribute('src') || '';
			}, body.body.html);
			expect(src).toBeTruthy();
			const streamed = await page.evaluate(async (src) => {
				const res = await fetch(src, { credentials: 'same-origin', headers: { Range: 'bytes=0-0' } });
				const buf = await res.arrayBuffer();
				return {
					status: res.status,
					bytes: buf.byteLength,
					snippet: new TextDecoder().decode(buf.slice(0, 180)),
					contentType: res.headers.get('content-type') || '',
					contentRange: res.headers.get('content-range') || '',
					acceptRanges: res.headers.get('accept-ranges') || '',
				};
			}, src);
			expect(streamed.status).toBe(206);
			expect(streamed.bytes).toBe(1);
			expect(streamed.contentType).toContain('image/png');
			expect(streamed.contentRange).toMatch(/^bytes 0-0\/\d+$/);
			expect(streamed.acceptRanges).toBe('bytes');

			outsider = createUserFixture('viewer');
			outsiderSession = await loginAs(browser, outsider);
			const rangeAsOutsider = async () => outsiderSession.page.evaluate(async (mediaSrc) => {
				const res = await fetch(mediaSrc, { credentials: 'same-origin', headers: { Range: 'bytes=0-0' } });
				return { status: res.status, bytes: (await res.arrayBuffer()).byteLength };
			}, src);
			expect((await rangeAsOutsider()).status).toBe(404);
			const publish = await api(page, 'PUT', `/courses/${courseId}`, { visibility: 'instance', published: true });
			expect(publish.status).toBe(200);
			const allowed = await rangeAsOutsider();
			expect(allowed.status).toBe(206);
			expect(allowed.bytes).toBe(1);
			const unpublish = await api(page, 'PUT', `/courses/${courseId}`, { visibility: 'private', published: false });
			expect(unpublish.status).toBe(200);
			expect((await rangeAsOutsider()).status).toBe(404);
		} finally {
			if (mediaId) await api(page, 'DELETE', `/media/${mediaId}`).catch((err) => console.warn('learncheck editor media cleanup failed', err));
			await deleteCourseQuietly(page, courseId);
			await deleteDavQuietly(page, mediaPath);
			if (outsiderSession) await outsiderSession.context.close().catch(() => {});
			if (outsider) deleteFixtureUser(outsider.uid);
		}
	});

	test('admin editor_default and allow_external_media settings gate the server write path honestly', async ({ browser }) => {
		test.setTimeout(60_000);
		let courseId = 0;
		let originalToggles = null;
		let session = null;
		const admin = createAdminFixture();
		try {
			session = await loginAs(browser, admin);
			const page = session.page;
			await page.goto('/apps/learncheck/author');
			const settings = await api(page, 'GET', '/settings');
			expect(settings.status).toBe(200);
			originalToggles = settings.body.toggles;
			expect(['rich', 'markdown']).toContain(originalToggles.editor_default);

			const invalidDefault = await api(page, 'POST', '/settings/toggles', { editor_default: 'guided' });
			expect(invalidDefault.status).toBe(422);
			const unchanged = await api(page, 'GET', '/settings');
			expect(unchanged.body.toggles.editor_default).toBe(originalToggles.editor_default);

			const off = await api(page, 'POST', '/settings/toggles', { allow_external_media: false, editor_default: 'markdown' });
			expect(off.status).toBe(200);
			const course = await api(page, 'POST', '/courses', { title: `${MARK} media policy` });
			expect(course.status).toBe(201);
			courseId = course.body.course.id;
			const blocked = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${MARK} external blocked`, kind: 'lesson',
				payload: { body_markdown: '![remote](https://example.com/pixel.png)' },
			});
			expect(blocked.status).toBe(422);
			const afterBlocked = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect(afterBlocked.body.modules).toHaveLength(0);

			const on = await api(page, 'POST', '/settings/toggles', { allow_external_media: true });
			expect(on.status).toBe(200);
			const allowed = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${MARK} external allowed`, kind: 'lesson',
				payload: { body_markdown: '![remote](https://example.com/pixel.png)' },
			});
			expect(allowed.status).toBe(201);
			const afterAllowed = await api(page, 'GET', `/courses/${courseId}/modules?author=1`);
			expect(afterAllowed.body.modules).toHaveLength(1);
			expect(afterAllowed.body.modules[0].payload.body_markdown).toContain('https://example.com/pixel.png');

			const effective = await api(page, 'GET', '/settings');
			expect(effective.body.toggles.editor_default).toBe('markdown');
			expect(effective.body.toggles.allow_external_media).toBe(true);
		} finally {
			const page = session?.page;
			if (originalToggles && page) {
				await api(page, 'POST', '/settings/toggles', {
					allow_external_media: originalToggles.allow_external_media === true,
					editor_default: originalToggles.editor_default,
				}).catch((err) => console.warn('learncheck editor settings restore failed', err));
			}
			if (page) await deleteCourseQuietly(page, courseId);
			if (session) await session.context.close().catch(() => {});
			deleteFixtureUser(admin.uid);
		}
	});
});
