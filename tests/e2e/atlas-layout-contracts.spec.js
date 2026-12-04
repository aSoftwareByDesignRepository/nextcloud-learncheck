// @ts-check
/**
 * ATLAS layout contracts — learncheck permanent harness.
 *
 * Covers the shared rendered-surface, mobile-navigation, and vertical-scroll
 * invariants on representative learner surfaces. Selectors are structural so
 * the specs remain valid under every instance locale.
 */
const { test } = require('@playwright/test');
const { assertAtlasRenderedSurface } = require('../../../_shared/e2e/atlas-rendered-surface-contract.js');
const { assertAtlasMobileNav } = require('../../../_shared/e2e/atlas-mobile-nav-contract.js');
const { assertAtlasVerticalScrollReachable } = require('../../../_shared/e2e/atlas-vertical-scroll-contract.js');

const CONTENT = '#lrc-main-content';
const NAV_EXCLUDE = '#app-navigation, nav';

test.describe('ATLAS layout contracts', () => {
	test('ATLAS_RENDERED_SURFACE_CONTRACT dashboard', async ({ page }) => {
		await page.goto('/apps/learncheck/dashboard');
		await assertAtlasRenderedSurface(page, {
			content: CONTENT,
			navExclude: NAV_EXCLUDE,
			listAllow: '.lrc-btn-row, .lrc-page-actions, .lrc-module__actions, .lrc-question-row__actions, .lrc-progress-strip, .lrc-home-course-list, .lrc-due-list',
			controlAllow: '.lrc-input--compact',
		});
	});

	test('ATLAS_RENDERED_SURFACE_CONTRACT preferences form surface', async ({ page }) => {
		await page.goto('/apps/learncheck/preferences');
		await assertAtlasRenderedSurface(page, {
			content: CONTENT,
			navExclude: NAV_EXCLUDE,
			listAllow: '.lrc-btn-row, .lrc-page-actions',
		});
	});

	test('ATLAS_RENDERED_SURFACE_CONTRACT certificates list surface', async ({ page }) => {
		await page.goto('/apps/learncheck/certificates');
		await assertAtlasRenderedSurface(page, {
			content: CONTENT,
			navExclude: NAV_EXCLUDE,
			listAllow: '.lrc-btn-row, .lrc-page-actions',
		});
	});

	test('ATLAS_MOBILE_NAV_CONTRACT dashboard drawer', async ({ page }) => {
		await page.setViewportSize({ width: 375, height: 812 });
		await page.goto('/apps/learncheck/dashboard');
		await assertAtlasMobileNav(page, {
			toggle: page.locator('#lrc-nav-toggle'),
			nav: page.locator('#app-navigation'),
			openClass: /lrc-nav--open/,
		});
	});

	test('ATLAS_VERTICAL_SCROLL_CONTRACT certificates bottom reachable', async ({ page }) => {
		await page.setViewportSize({ width: 1280, height: 640 });
		await page.goto('/apps/learncheck/certificates');
		await assertAtlasVerticalScrollReachable(page, {
			scrollport: '#app-content',
			target: '#lrc-cert-wallet',
		});
	});
});
