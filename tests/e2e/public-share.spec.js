// @ts-check
/**
 * Public practice-link browser contract: hostile markup is inert in the guest
 * DOM, the hidden honeypot is present but not keyboard-visible, and a real
 * guest can complete the server-timed answer flow. Selectors are structural
 * so the spec remains locale-safe.
 */
const { test, expect } = require('@playwright/test');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

test.describe('public practice share surface', () => {
	test('guest practice escapes hostile markup and submits after the server-side minimum', async ({ page, browser }) => {
		const marker = `lrps${Date.now()}${process.pid}${Math.random().toString(36).slice(2, 7)}`;
		let courseId = null;
		let poolId = null;
		let shareId = null;
		let guestContext = null;
		await page.goto('/apps/learncheck/author');
		await expect(page.locator('.lrc-author')).toBeVisible();
		try {
			const created = await api(page, 'POST', '/courses', {
				title: `${marker} course`,
				description: 'public share browser fixture',
			});
			courseId = created.course.id;
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${marker} pool` });
			poolId = pool.pool.id;
			const stem = `${marker} <script>alert(1)</script><b>stem</b>`;
			const optionHtml = '<img src=x onerror=alert(1)>';
			const question = await api(page, 'POST', `/pools/${poolId}/questions`, {
				type: 'single',
				stem,
				payload: {
					options: [
						{ id: 'a', text: optionHtml, correct: true },
						{ id: 'b', text: `${marker} safe`, correct: false },
					],
				},
			});
			const share = await api(page, 'POST', `/pools/${poolId}/shares`, { label: `${marker} public` });
			expect(share.token).toBeTruthy();
			shareId = share.share_id;

			guestContext = await browser.newContext({ storageState: { cookies: [], origins: [] } });
			const guest = await guestContext.newPage();
			await guest.goto(`/apps/learncheck/s/${share.token}`);
			await expect(guest.locator('.lrc-pubshare')).toBeVisible();
			await expect(guest.locator('.lrc-question__stem')).toBeVisible();
			const stemText = await guest.locator('.lrc-question__stem').innerText();
			expect(stemText).toContain('<script>alert(1)</script>');
			await expect(guest.locator('.lrc-question__stem script')).toHaveCount(0);
			await expect(guest.locator('#lrc-ps-form img')).toHaveCount(0);
			const buttonText = await guest.locator('#lrc-ps-form button[type="button"]').first().innerText();
			expect(buttonText).toContain(optionHtml);
			const honeypot = guest.locator('#lrc-ps-form [name="lrc_website"]');
			await expect(honeypot).toHaveCount(1);
			await expect(honeypot).toHaveAttribute('tabindex', '-1');
			await expect(honeypot).toHaveAttribute('aria-hidden', 'true');
			const honeypotBox = await honeypot.boundingBox();
			expect(honeypotBox).toBeTruthy();
			expect(honeypotBox.width).toBeLessThanOrEqual(2);
			expect(honeypotBox.height).toBeLessThanOrEqual(2);

			const guestBtn = guest.locator('#lrc-ps-form button[type="button"]').first();
			await expect(guestBtn).toBeEnabled();
			await guestBtn.click();
			await expect(guest.locator('[role="status"]').first()).toBeVisible();
			await expect(guest.locator('#lrc-ps-progress')).toBeVisible();
		} finally {
			if (guestContext) await guestContext.close();
			// Retire the public link first: the guest's started attempt keeps the
			// pool/course undeletable until anonymous retention ages it out, but
			// an active share must never survive the test.
			if (shareId) {
				await api(page, 'POST', `/shares/${shareId}/revoke`).catch((error) => console.warn('public-share revoke refused', error));
			}
			if (poolId && courseId) {
				const pools = await api(page, 'GET', `/courses/${courseId}/pools`).catch(() => ({ pools: [] }));
				const found = (pools.pools || []).find((p) => p.id === poolId);
				if (found) await api(page, 'DELETE', `/pools/${poolId}`).catch((error) => console.warn('public-share pool cleanup refused', error));
			}
			if (courseId) {
				await api(page, 'DELETE', `/courses/${courseId}`).catch((error) => console.warn('public-share course cleanup refused', error));
			}
		}
	});
});
