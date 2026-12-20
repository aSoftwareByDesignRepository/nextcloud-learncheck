// @ts-check
/**
 * FOCUS_PRESERVATION_CONTRACT — learncheck permanent harness.
 *
 * Exercises the synced shared focus-rescue observer with DOM surgery on the
 * real app shell, independent of course fixtures.
 */
const { test } = require('@playwright/test');
const {
	assertRebuildPreservesFocus,
	assertLeaveThenWipeDoesNotSteal,
	assertInterimDecoyDoesNotEndRescue,
	assertUniqueLandmarks,
} = require('../../../_shared/e2e/focus-preservation-contract.js');

const FOCUSABLE = ['button', 'summary', 'a[href]', 'input:not([type="hidden"])', 'select', 'textarea', '[tabindex]:not([tabindex="-1"])']
	.map((s) => `#lrc-main-content ${s}`).join(', ');
const SURGERY_CONTAINER = `a.closest('ul, ol, tbody, [role="list"], [role="group"], .lrc-card, .lrc-page-stack') || a.parentElement`;
const REBUILD = `(() => {
	const a = document.activeElement;
	const container = ${SURGERY_CONTAINER};
	const clone = container.cloneNode(true);
	container.replaceWith(clone);
	return true;
})()`;

test.describe('FOCUS_PRESERVATION_CONTRACT', () => {
	test.beforeEach(async ({ page }) => {
		await page.setViewportSize({ width: 1280, height: 900 });
		await page.goto('/apps/learncheck/dashboard');
		await page.waitForSelector('#lrc-main-content');
		await page.locator(FOCUSABLE).first().waitFor({ state: 'attached' });
		// The dashboard paints asynchronously (stats/courses/prefs/transcript).
		// Wait for the DOM to be stable across consecutive frames instead of a
		// fixed delay, so the first focusable and the clone used by the surgery
		// are the settled ones.
		await page.waitForFunction(() => {
			const root = document.querySelector('#lrc-main-content');
			if (!root || root.querySelectorAll('*').length < 10) return false;
			const w = /** @type {any} */ (window);
			const len = root.querySelectorAll('*').length;
			w.__lrcSettleN = w.__lrcSettleLen === len ? (w.__lrcSettleN || 0) + 1 : 0;
			w.__lrcSettleLen = len;
			return w.__lrcSettleN >= 10;
		});
	});

	test('rebuild under focus rescues to rebuilt equivalent (never body)', async ({ page }) => {
		await assertRebuildPreservesFocus(page, {
			target: FOCUSABLE,
			rebuild: () => page.evaluate(REBUILD),
		});
	});

	test('genuine leave then wipe does not steal focus back', async ({ page }) => {
		await assertLeaveThenWipeDoesNotSteal(page, {
			target: FOCUSABLE,
			leave: async () => {
				await page.mouse.click(10, 8);
				await page.waitForFunction(() => document.activeElement === document.body || document.activeElement === null);
			},
			rebuild: () => page.evaluate(REBUILD),
		});
	});

	test('interim decoy inside wiped hood does not end the rescue', async ({ page }) => {
		const sig = await page.evaluate(`(() => {
			const el = document.querySelector(${JSON.stringify(FOCUSABLE)});
			if (!el) return null;
			el.focus();
			return el.getAttribute('aria-label') || (el.textContent || '').trim().slice(0, 80);
		})()`);
		test.skip(!sig, 'no focusable target in main content');
		await assertInterimDecoyDoesNotEndRescue(page, {
			target: FOCUSABLE,
			wipe: () => page.evaluate(`(() => {
				const a = document.activeElement;
				const container = ${SURGERY_CONTAINER};
				window.__probeClone = container.cloneNode(true);
				window.__probeContainer = container;
				container.textContent = '';
				return true;
			})()`),
			paintInterim: () => page.evaluate(`(() => {
				const decoy = document.createElement('button');
				decoy.textContent = 'Loading…';
				decoy.setAttribute('aria-label', 'probe decoy');
				window.__probeContainer.appendChild(decoy);
				return true;
			})()`),
			rebuild: () => page.evaluate(`(() => {
				window.__probeContainer.replaceChildren(...window.__probeClone.childNodes);
				return true;
			})()`),
			expectSignature: sig,
		});
	});

	test('landmark uniqueness: no in-app banner, no top-level footer', async ({ page }) => {
		await assertUniqueLandmarks(page);
	});
});
