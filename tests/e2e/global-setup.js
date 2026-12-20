#!/usr/bin/env node
'use strict';

const fs = require('fs');
const path = require('path');
const { chromium } = require('@playwright/test');

function loadDotEnv(filePath) {
	if (!fs.existsSync(filePath)) {
		return;
	}
	for (const line of fs.readFileSync(filePath, 'utf8').split('\n')) {
		const trimmed = line.trim();
		if (trimmed === '' || trimmed.startsWith('#')) {
			continue;
		}
		const eq = trimmed.indexOf('=');
		if (eq === -1) {
			continue;
		}
		const key = trimmed.slice(0, eq).trim();
		let value = trimmed.slice(eq + 1).trim();
		if ((value.startsWith('"') && value.endsWith('"')) || (value.startsWith("'") && value.endsWith("'"))) {
			value = value.slice(1, -1);
		}
		if (process.env[key] === undefined) {
			process.env[key] = value;
		}
	}
}

loadDotEnv(path.join(__dirname, '.env'));

module.exports = async function globalSetup() {
	if (process.env.LRC_E2E_ISOLATED !== '1') {
		const { acquireSharedInstanceLock } = await import('./shared-instance-lock.mjs')
		await acquireSharedInstanceLock('learncheck')
		const { resetE2eUserState } = await import('../../../_shared/e2e/reset-e2e-user-state.mjs')
		resetE2eUserState()
	}
	const user = process.env.E2E_USER;
	const pass = process.env.E2E_PASS || process.env.E2E_PASSWORD;
	if (!user || !pass) {
		console.warn('[learncheck:e2e] Skipping auth setup: set E2E_USER and E2E_PASS in e2e/.env');
		return;
	}

	const base = (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
	const loginUrl = process.env.E2E_LOGIN_URL || `${base}/index.php/login`;
	const outputPath = process.env.E2E_STORAGE_STATE
		? path.resolve(process.env.E2E_STORAGE_STATE)
		: path.resolve(__dirname, '..', '.auth', 'storage-state.json');

	fs.mkdirSync(path.dirname(outputPath), { recursive: true });

	const browser = await chromium.launch({ headless: true });
	const context = await browser.newContext();
	const page = await context.newPage();
	await page.goto(loginUrl, { waitUntil: 'domcontentloaded' });

	const accountField = page.locator('input#user, input[name="user"]').first();
	const passwordField = page.locator('input#password, input[name="password"]').first();
	try {
		await accountField.waitFor({ state: 'visible', timeout: 30_000 });
	} catch {
		await browser.close();
		console.warn('[learncheck:e2e] Login form not ready — tests may skip.');
		return;
	}
	const loginHeading = page.getByRole('heading', { name: /log in to nextcloud|bei nextcloud anmelden/i });
	let loggedIn = false;
	for (let attempt = 0; attempt < 2 && !loggedIn; attempt++) {
		if (attempt > 0) {
			// NC bruteforce throttling can delay a correct login by seconds;
			// wait briefly, then re-submit if the form is still up. Inherently
			// time-based: the server owns the delay and exposes no event.
			await page.waitForTimeout(5000);
			if (!(await loginHeading.isVisible({ timeout: 2000 }).catch(() => false))) {
				loggedIn = true;
				break;
			}
			await accountField.fill(user);
			await passwordField.fill(pass);
		} else {
			await accountField.fill(user);
			await passwordField.fill(pass);
		}
		const submitButton = page.locator('button[type="submit"], input[type="submit"]').first();
		// NC ≥28 renders the login button disabled until Vue hydrates and the
		// input events settle; clicking before the enabled flip retries forever.
		await submitButton.waitFor({ state: 'visible', timeout: 15000 });
		await page.waitForFunction(
			() => Array.from(document.querySelectorAll('button[type="submit"], input[type="submit"]')).some((el) => !el.disabled),
			undefined,
			{ timeout: 15000 },
		);
		await submitButton.click();
		try {
			await page.waitForURL((url) => !url.pathname.includes('/login'), { timeout: 30_000 });
			loggedIn = true;
		} catch {
			// Redirect raced the timeout — verify actual state via the login form.
			loggedIn = !(await loginHeading.isVisible({ timeout: 3000 }).catch(() => false));
		}
	}
	if (!loggedIn) {
		await browser.close();
		console.warn('[learncheck:e2e] Login failed — check credentials.');
		return;
	}
	// Post-login page may still be settling; give it a moment for cookies/session.
	await page.waitForLoadState('domcontentloaded').catch(() => {});

	// Nextcloud's first-run wizard is instance chrome, not app UI. Left enabled
	// for a fresh fixture user it steals focus and intercepts pointer events,
	// poisoning every navigation/focus contract before the app under test even
	// runs. Dismiss it through the platform endpoint for this fixture account.
	const wizardDismissed = await page.evaluate(async () => {
		const token = (typeof window.OC !== 'undefined' && window.OC.requestToken)
			|| document.querySelector('head[data-requesttoken]')?.getAttribute('data-requesttoken')
			|| '';
		const res = await fetch('/apps/firstrunwizard/wizard', {
			method: 'DELETE',
			credentials: 'same-origin',
			headers: { requesttoken: token, 'OCS-APIRequest': 'true' },
		});
		return res.status;
	}).catch(() => 0);
	if (wizardDismissed !== 200) {
		console.warn('[learncheck:e2e] first-run wizard dismissal returned', wizardDismissed);
	}

	await context.storageState({ path: outputPath });
	await browser.close();
	process.env.E2E_STORAGE_STATE = outputPath;
	console.log('[learncheck:e2e] storage state written:', outputPath);
};
