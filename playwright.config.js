// @ts-check
const { defineConfig, devices } = require('@playwright/test');
const path = require('path');
const fs = require('fs');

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

loadDotEnv(path.join(__dirname, 'tests', 'e2e', '.env'));

const baseURL = (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, '');
const storageState = process.env.E2E_STORAGE_STATE
	? path.resolve(process.env.E2E_STORAGE_STATE)
	: path.join(__dirname, '.auth', 'storage-state.json');

module.exports = defineConfig({
	testDir: './tests/e2e',
	globalTeardown: './tests/e2e/global-teardown.mjs',
	// Shared dev instance: setup + body + fixture teardown share one clock and
	// a loaded instance can push a single journey past the 30s default. This
	// is a budget, not a retry or a relaxed assertion.
	timeout: 60_000,

	globalSetup: './tests/e2e/global-setup.js',
	fullyParallel: false,
	forbidOnly: !!process.env.CI,
	retries: process.env.CI ? 1 : 0,
	workers: 1,
	reporter: [['list']],
	use: {
		baseURL,
		trace: 'on-first-retry',
		screenshot: 'only-on-failure',
		...(process.env.E2E_USER && (process.env.E2E_PASS || process.env.E2E_PASSWORD)
			? { storageState }
			: {}),
	},
	projects: [
		{
			name: 'chromium',
			use: { ...devices['Desktop Chrome'] },
			testIgnore: /capture-store-screenshots\.spec\.js|capture-ux-audit\.spec\.js|capture-screenshot-matrix\.spec\.js/,
		},
		{
			name: 'chromium-store',
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 1920, height: 1040 },
				deviceScaleFactor: 1,
			},
			testMatch: /capture-store-screenshots\.spec\.js/,
		},
		{
			name: 'chromium-ux-audit',
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 1440, height: 900 },
				deviceScaleFactor: 1,
			},
			testMatch: /capture-ux-audit\.spec\.js/,
		},
		{
			name: 'chromium-ux-audit-mobile',
			use: {
				...devices['Desktop Chrome'],
				viewport: { width: 390, height: 844 },
				deviceScaleFactor: 2,
				isMobile: true,
				hasTouch: true,
			},
			testMatch: /capture-ux-audit\.spec\.js/,
		},
	],
});
