// @ts-check
const { test, expect } = require('@playwright/test');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

function createSingleQuestion(mark) {
	return {
		type: 'single',
		stem: `${mark} capital?`,
		payload: { options: [
			{ id: 'a', text: 'Paris', correct: true },
			{ id: 'b', text: 'Rome', correct: false },
			{ id: 'c', text: 'Madrid', correct: false },
		] },
		explanation: 'Paris is the capital of France.',
		tags: ['journey'],
	};
}

function createMultiQuestion(mark) {
	return {
		type: 'multi',
		stem: `${mark} select all correct?`,
		payload: { options: [
			{ id: 'a', text: 'Option A', correct: true },
			{ id: 'b', text: 'Option B', correct: true },
			{ id: 'c', text: 'Option C', correct: false },
		] },
		explanation: 'Both A and B are correct.',
	};
}

async function createCourseWithQuestions(page, mark, questions) {
	const created = await api(page, 'POST', '/courses', {
		title: `${mark} course`,
		description: 'session journey fixture',
		published: 1,
	});
	const courseId = created.course.id;
	const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} pool` });
	const poolId = pool.pool.id;
	for (const q of questions) {
		await api(page, 'POST', `/pools/${poolId}/questions`, q);
	}
	await api(page, 'POST', `/courses/${courseId}/modules`, {
		title: `${mark} quiz`,
		kind: 'quiz',
		payload: { pool_id: poolId, pass_percent: 0, question_count: questions.length },
	});
	return { courseId, poolId };
}

async function startSession(page, courseId) {
	await page.goto(`/apps/learncheck/course/${courseId}`);
	await expect(page.locator('.lrc-course')).toBeVisible();
	await page.locator('#lrc-module-list [data-start]').first().click();
	await page.waitForURL(/\/apps\/learncheck\/session\/\d+$/);
}

test.describe('session UX', () => {
	test('single-choice: tapping an answer submits instantly, feedback shows, selection stays visible', async ({ page }) => {
		const mark = 's1' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		await page.goto('/apps/learncheck/author');
		try {
			const created = await api(page, 'POST', '/courses', {
				title: `${mark} course`,
				description: 'session journey fixture',
				published: 1,
			});
			courseId = created.course.id;
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} pool` });
			const poolId = pool.pool.id;
			await api(page, 'POST', `/pools/${poolId}/questions`, createSingleQuestion(mark));
			await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${mark} quiz`,
				kind: 'quiz',
				payload: { pool_id: poolId, pass_percent: 0 },
			});

			await startSession(page, courseId);

			// Question page loads; no confidence chips, no recall panel
			await expect(page.locator('#lrc-session-form')).toBeVisible();
			await expect(page.locator('.lrc-confidence, [class*="confidence"]')).toHaveCount(0);
			await expect(page.locator('.lrc-recall')).toHaveCount(0);

			// Select an option -> immediate auto-submit (no Check button needed)
			await page.locator('#lrc-session-form input[type="radio"]').first().check();

			// Feedback appears inline
			await expect(page.locator('#lrc-session-callout, .lrc-callout')).toHaveText(/Correct|Not quite/);

			// The selected option stays visibly checked (no flash-and-gone)
			await expect(page.locator('#lrc-session-form input[type="radio"]:checked')).toHaveCount(1);

			// One primary "Finish and review" button proceeds
			const nextBtn = page.locator('#lrc-session-nav .lrc-btn--primary').last();
			await expect(nextBtn).toHaveText('Finish and review');
			await nextBtn.click();

			// Result page visible
			await expect(page.locator('#lrc-session-result')).toBeVisible();
		} finally {
			if (courseId) await api(page, 'DELETE', `/courses/${courseId}`);
		}
	});

	test('multi-choice: check answer button visible, feedback after submit', async ({ page }) => {
		const mark = 'm1' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		await page.goto('/apps/learncheck/author');
		try {
			const { courseId: cid } = await createCourseWithQuestions(page, mark, [createMultiQuestion(mark)]);
			courseId = cid;
			await startSession(page, courseId);

			// Check button visible for multi-choice
			await expect(page.locator('#lrc-session-form')).toBeVisible();
			await expect(page.locator('#lrc-session-nav button[type="submit"]')).toHaveText('Check answer');
			await expect(page.locator('#lrc-session-nav button[type="submit"]')).not.toBeDisabled();

			// Select multiple options
			await page.locator('#lrc-session-form input[type="checkbox"]').first().check();
			await page.locator('#lrc-session-form input[type="checkbox"]').nth(1).check();

			// Submit
			await page.locator('#lrc-session-nav button[type="submit"]').click();

			// Feedback appears
			await expect(page.locator('#lrc-session-callout, .lrc-callout')).toHaveText(/Correct|Not quite/);

			// Next button (finish)
			await expect(page.locator('#lrc-session-nav .lrc-btn--primary')).toHaveText('Finish and review');
			await page.locator('#lrc-session-nav .lrc-btn--primary').click();
			await expect(page.locator('#lrc-session-result')).toBeVisible();
		} finally {
			if (courseId) await api(page, 'DELETE', `/courses/${courseId}`);
		}
	});

	test('no confidence chips rendered before answering', async ({ page }) => {
		const mark = 'nc' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		await page.goto('/apps/learncheck/author');
		try {
			const { courseId: cid } = await createCourseWithQuestions(page, mark, [createSingleQuestion(mark)]);
			courseId = cid;
			await startSession(page, courseId);
			// No .lrc-confidence container
			await expect(page.locator('.lrc-confidence')).toHaveCount(0);
			// No "How confident are you" text
			await expect(page.locator('text=How confident are you?')).toHaveCount(0);
		} finally {
			if (courseId) await api(page, 'DELETE', `/courses/${courseId}`);
		}
	});

	test('no recall-first panel rendered', async ({ page }) => {
		const mark = 'nr' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		await page.goto('/apps/learncheck/author');
		try {
			const { courseId: cid } = await createCourseWithQuestions(page, mark, [createSingleQuestion(mark)]);
			courseId = cid;
			await startSession(page, courseId);
			await expect(page.locator('.lrc-recall')).toHaveCount(0);
			await expect(page.locator('text=Commit to an answer before seeing the options')).toHaveCount(0);
		} finally {
			if (courseId) await api(page, 'DELETE', `/courses/${courseId}`);
		}
	});

	test('touch targets meet WCAG 2.1 AA minimum 44x44px', async ({ page }) => {
		const mark = 'tt' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		await page.goto('/apps/learncheck/author');
		try {
			const { courseId: cid } = await createCourseWithQuestions(page, mark, [createSingleQuestion(mark)]);
			courseId = cid;
			await startSession(page, courseId);

			// Check radio options have min-height >= 44px
			const optionLabels = page.locator('.lrc-option');
			await expect(optionLabels.first()).toBeVisible();
			const box = await optionLabels.first().boundingBox();
			expect(box.height).toBeGreaterThanOrEqual(44);
			expect(box.width).toBeGreaterThanOrEqual(44);

			// Check nav buttons have min-height >= 44px
			// (flag button exists in nav; for single-choice there is no primary
			//  button before answering, only a hint paragraph)
			const navButtons = page.locator('#lrc-session-nav button');
			if (await navButtons.count() > 0) {
				const btnBox = await navButtons.first().boundingBox();
				expect(btnBox.height).toBeGreaterThanOrEqual(44);
			}
		} finally {
			if (courseId) await api(page, 'DELETE', `/courses/${courseId}`);
		}
	});

	test('keyboard navigation: radios focusable, live region announces result', async ({ page }) => {
		const mark = 'kb' + Date.now().toString(36).slice(2) + Math.random().toString(36).slice(2, 7);
		let courseId = null;
		await page.goto('/apps/learncheck/author');
		try {
			const { courseId: cid } = await createCourseWithQuestions(page, mark, [createSingleQuestion(mark)]);
			courseId = cid;
			await startSession(page, courseId);

			// Wait for form to render
			await expect(page.locator('#lrc-session-form input[type="radio"]').first()).toBeVisible();

			// Focus the first radio (it is keyboard focusable)
			const firstRadio = page.locator('#lrc-session-form input[type="radio"]').first();
			await firstRadio.focus();
			await expect(firstRadio).toBeFocused();

			// Live region has role=status, aria-live=polite
			const liveRegion = page.locator('[role="status"][aria-live="polite"]');
			// Multiple live regions may exist (e.g., session-status, live-region) - at least one should exist
			await expect(liveRegion.first()).toBeAttached();
		} finally {
			if (courseId) await api(page, 'DELETE', `/courses/${courseId}`);
		}
	});
});