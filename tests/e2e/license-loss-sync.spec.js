// @ts-check
const { test, expect } = require('@playwright/test');
const { execFileSync } = require('child_process');
const { createFixtureUser, createAppPassword, readAppConfig, deleteFixtureUser } = require('./fixture-user');

function entropyMark() {
	return `lrcres8lic${Date.now().toString(36)}${process.pid.toString(36)}${Math.random().toString(36).slice(2, 5)}`
		.replace(/[^a-z0-9]/g, '')
		.slice(0, 30);
}

function curlJson(baseURL, method, path, uid, token, body) {
	const args = [
		'-sS', '-X', method,
		'-u', `${uid}:${token}`,
		'-H', 'OCS-APIRequest: true',
		'-H', 'Accept: application/json',
	];
	if (body !== undefined) {
		args.push('-H', 'Content-Type: application/json', '--data-binary', JSON.stringify(body));
	}
	args.push('-w', '\n%{http_code}', `${baseURL.replace(/\/$/, '')}${path}`);
	const out = execFileSync('curl', args, { encoding: 'utf8', timeout: 30_000, maxBuffer: 1024 * 1024 });
	const lines = out.trimEnd().split('\n');
	const status = Number.parseInt(lines.pop() || '0', 10);
	const text = lines.join('\n');
	let json = null;
	try { json = text === '' ? null : JSON.parse(text); } catch { /* non-JSON is a contract failure */ }
	return { status, json, text, ok: () => status >= 200 && status < 300 };
}

function expectCurlOk(response, label) {
	if (!response.ok()) {
		throw new Error(`${label} failed: HTTP ${response.status()} ${response.text.slice(0, 300)}`);
	}
	return response.json;
}

test('license loss denies offline sync without consuming it; license restore applies the retained event exactly once', async ({ baseURL }) => {
	test.setTimeout(120_000);
	const mark = entropyMark();
	const originalLicenseKey = readAppConfig('license_key');
	if (!originalLicenseKey || !originalLicenseKey.startsWith('LRC2.')) {
		throw new Error('license-loss sync contract requires a valid licensed instance baseline');
	}
	const admin = createFixtureUser(mark, 'admin', ['lrc_admins']);
	const learner = createFixtureUser(mark, 'learner');
	const adminToken = createAppPassword(admin.uid, 'license-contract-admin');
	const learnerToken = createAppPassword(learner.uid, 'license-contract-learner');

	let courseId = null;
	let licenseRemoved = false;
	const errors = [];
	try {
		const bootstrapBefore = curlJson(baseURL, 'GET', '/apps/learncheck/companion/api/v1/bootstrap', learner.uid, learnerToken);
		const beforeBody = expectCurlOk(bootstrapBefore, 'licensed companion bootstrap');
		expect(beforeBody.license?.valid).toBe(true);
		expect(beforeBody.toggles?.offline_sync).toBe(true);

		const course = expectCurlOk(curlJson(baseURL, 'POST', '/apps/learncheck/api/v1/courses', admin.uid, adminToken, {
			title: `${mark} license sync course`, description: 'license-loss sync contract fixture', visibility: 'instance',
		}), 'course create');
		courseId = course.course.id;
		expectCurlOk(curlJson(baseURL, 'PUT', `/apps/learncheck/api/v1/courses/${courseId}`, admin.uid, adminToken, { published: true }), 'course publish');
		const pool = expectCurlOk(curlJson(baseURL, 'POST', `/apps/learncheck/api/v1/courses/${courseId}/pools`, admin.uid, adminToken, {
			title: `${mark} practice pool`,
		}), 'pool create');
		const question = expectCurlOk(curlJson(baseURL, 'POST', `/apps/learncheck/api/v1/pools/${pool.pool.id}/questions`, admin.uid, adminToken, {
			type: 'single',
			stem: `${mark} license sync question`,
			payload: { options: [
				{ id: 'a', text: 'Correct', correct: true },
				{ id: 'b', text: 'Wrong', correct: false },
			] },
		}), 'question create');
		const questionId = question.question.id;
		const clientUuid = `${mark}-outbox-event`;
		const event = { question_id: questionId, correct: true, client_uuid: clientUuid, occurred_at: new Date().toISOString() };

		expectCurlOk(curlJson(baseURL, 'DELETE', '/apps/learncheck/api/v1/settings/license', admin.uid, adminToken), 'license removal');
		licenseRemoved = true;
		const denied = curlJson(baseURL, 'POST', '/apps/learncheck/companion/api/v1/sync', learner.uid, learnerToken, { events: [event] });
		expect(denied.status).toBe(402);
		const deniedCode = denied.json?.error?.code || denied.json?.error || denied.json?.error_code || denied.json?.code;
		expect(['license_required', 'license_expired']).toContain(deniedCode);

		expectCurlOk(curlJson(baseURL, 'POST', '/apps/learncheck/api/v1/settings/license', admin.uid, adminToken, { license_key: originalLicenseKey }), 'license restore');
		licenseRemoved = false;

		const appliedBody = expectCurlOk(curlJson(baseURL, 'POST', '/apps/learncheck/companion/api/v1/sync', learner.uid, learnerToken, { events: [event] }), 'post-restore sync');
		expect(appliedBody.applied).toBe(1);
		expect(appliedBody.deduped).toBe(0);
		expect(appliedBody.consumed).toContain(clientUuid);

		const replayBody = expectCurlOk(curlJson(baseURL, 'POST', '/apps/learncheck/companion/api/v1/sync', learner.uid, learnerToken, { events: [event] }), 'idempotent replay sync');
		expect(replayBody.applied).toBe(0);
		expect(replayBody.deduped).toBe(1);
		expect(replayBody.consumed).toContain(clientUuid);
	} finally {
		if (licenseRemoved) {
			try {
				curlJson(baseURL, 'POST', '/apps/learncheck/api/v1/settings/license', admin.uid, adminToken, { license_key: originalLicenseKey });
			} catch (error) {
				errors.push(`license restore: ${error && error.message ? error.message : error}`);
			}
		}
		try {
			deleteFixtureUser(learner.uid);
		} catch (error) {
			errors.push(`delete learner: ${error && error.message ? error.message : error}`);
		}
		if (courseId) {
			try {
				const deleted = curlJson(baseURL, 'DELETE', `/apps/learncheck/api/v1/courses/${courseId}`, admin.uid, adminToken);
				if (!deleted.ok() && deleted.status !== 404) {
					errors.push(`delete course: HTTP ${deleted.status} ${deleted.text.slice(0, 200)}`);
				}
			} catch (error) {
				errors.push(`delete course: ${error && error.message ? error.message : error}`);
			}
		}
		try {
			deleteFixtureUser(admin.uid);
		} catch (error) {
			errors.push(`delete admin: ${error && error.message ? error.message : error}`);
		}
	}
	if (errors.length > 0) {
		throw new Error(`license-sync fixture cleanup failed: ${errors.join('; ')}`);
	}
});
