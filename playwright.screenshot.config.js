// @ts-check
const { defineConfig, devices } = require('@playwright/test');
const fs = require('fs');
const path = require('path');

function loadDotEnv(filePath) {
	if (!fs.existsSync(filePath)) return;
	for (const line of fs.readFileSync(filePath, 'utf8').split('\n')) {
		const trimmed = line.trim();
		if (trimmed === '' || trimmed.startsWith('#')) continue;
		const eq = trimmed.indexOf('=');
		if (eq === -1) continue;
		const key = trimmed.slice(0, eq).trim();
		let value = trimmed.slice(eq + 1).trim();
		if ((value.startsWith('"') && value.endsWith('"')) || (value.startsWith("'") && value.endsWith("'"))) {
			value = value.slice(1, -1);
		}
		if (process.env[key] === undefined) process.env[key] = value;
	}
}

loadDotEnv(path.join(__dirname, 'tests', 'e2e', '.env'));

module.exports = defineConfig({
	testDir: './e2e',
	testMatch: /capture-screenshot-matrix\.spec\.js/,
	globalSetup: './tests/e2e/global-setup.js',
	globalTeardown: './tests/e2e/global-teardown.mjs',
	fullyParallel: false,
	forbidOnly: !!process.env.CI,
	retries: 0,
	workers: 1,
	reporter: [['list']],
	use: {
		baseURL: (process.env.E2E_BASE || process.env.BASE_URL || 'http://localhost:8081').replace(/\/$/, ''),
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [
		{
			name: 'chromium-matrix',
			use: {
				...devices['Desktop Chrome'],
				deviceScaleFactor: 1,
			},
		},
	],
});
