// @ts-check
const { test, expect } = require('@playwright/test');

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

async function apiStatus(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		try {
			const opts = { method };
			if (body !== undefined) opts.json = body;
			return { status: 200, body: await window.LRC.api(path, opts) };
		} catch (error) {
			return { status: error.status || 0, code: error.code || 'error' };
		}
	}, { method, path, body });
}

test.describe('misconception-aware feedback', () => {
	test('wrong distractor leads through remediation into targeted practice', async ({ page }) => {
		const marker = `lrmc${Date.now()}${Math.random().toString(36).slice(2, 7)}`;
		const code = `x_y_${Math.random().toString(36).slice(2, 8)}`;
		const misconceptionTitle = `${marker} misconception`;
		const misconceptionTitleEdited = `${marker} misconception edited`;
		const distractorFeedback = `${marker} distractor explanation`;
		const objectiveTitle = `${marker} objective`;
		let courseId = null;
		let poolId = null;
		let questionId = null;
		let quizModuleId = null;
		let lessonModuleId = null;
		let objectiveId = null;
		let misconceptionId = null;
		let attemptId = null;
		let followupAttemptId = null;

		await page.goto('/apps/learncheck/author');
		await expect(page.locator('.lrc-author')).toBeVisible();
		try {
			const created = await api(page, 'POST', '/courses', {
				title: `${marker} course`,
				description: 'misconception browser proof fixture',
			});
			courseId = created.course.id;
			const objective = await api(page, 'POST', `/courses/${courseId}/objectives`, {
				title: objectiveTitle,
				learner_statement: 'I can distinguish the correct concept from the confusion.',
			});
			objectiveId = objective.objective.id;
			const pool = await api(page, 'POST', `/courses/${courseId}/pools`, {
				title: `${marker} immediate pool`,
				feedback: 'immediate',
			});
			poolId = pool.pool.id;
			const quiz = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${marker} quiz`,
				kind: 'quiz',
				position: 1,
				payload: { pool_id: poolId, question_count: 1, pass_percent: 0 },
			});
			quizModuleId = quiz.module.id;
			const lesson = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${marker} lesson`,
				kind: 'lesson',
				position: 2,
				payload: { body_markdown: 'Remediation lesson body' },
			});
			lessonModuleId = lesson.module.id;

			await page.goto(`/apps/learncheck/author/course/${courseId}`);
			await expect(page.locator('.lrc-author-course')).toBeVisible();
			await expect(page.locator(`[data-objective-id="${objectiveId}"]`)).toBeVisible();
			await page.locator('#lrc-ac-misconception-add').click();
			let dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog).toBeVisible();
			await dialog.locator('input[name="code"]').fill(code);
			await dialog.locator('input[name="title"]').fill(misconceptionTitle);
			await dialog.locator('select[name="objective_id"]').selectOption(String(objectiveId));
			await dialog.locator('textarea[name="description"]').fill('Initial browser-created description');
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();

			let misconceptions = await api(page, 'GET', `/courses/${courseId}/misconceptions`);
			let row = (misconceptions.misconceptions || []).find((m) => m.code === code);
			expect(row).toBeTruthy();
			misconceptionId = row.id;
			expect(row).toMatchObject({ title: misconceptionTitle, objective_id: objectiveId, revision: 1, active: true });
			const rowLocator = page.locator(`[data-misconception-id="${misconceptionId}"]`);
			await expect(rowLocator).toBeVisible();

			await rowLocator.locator('button').first().click();
			dialog = page.locator('dialog.lrc-dialog').last();
			await expect(dialog).toBeVisible();
			await dialog.locator('input[name="title"]').fill(misconceptionTitleEdited);
			await dialog.locator('button[type="submit"]').click();
			await expect(dialog).toBeHidden();
			row = (await api(page, 'GET', `/courses/${courseId}/misconceptions`)).misconceptions.find((m) => m.id === misconceptionId);
			expect(row).toMatchObject({ title: misconceptionTitleEdited, revision: 2, active: true });

			await page.locator(`[data-misconception-id="${misconceptionId}"] [data-action="archive-misconception"]`).click();
			await expect(page.locator(`[data-misconception-id="${misconceptionId}"][data-active="0"]`)).toBeVisible();
			await expect.poll(async () => {
				const reread = await api(page, 'GET', `/courses/${courseId}/misconceptions`);
				return reread.misconceptions.find((m) => m.id === misconceptionId).active;
			}).toBe(false);
			await page.locator(`[data-misconception-id="${misconceptionId}"] [data-action="reactivate-misconception"]`).click();
			await expect(page.locator(`[data-misconception-id="${misconceptionId}"][data-active="1"]`)).toBeVisible();
			await expect.poll(async () => {
				const reread = await api(page, 'GET', `/courses/${courseId}/misconceptions`);
				return reread.misconceptions.find((m) => m.id === misconceptionId).active;
			}).toBe(true);

			const question = await api(page, 'POST', `/pools/${poolId}/questions`, {
				type: 'single',
				stem: `${marker} choose the correct concept`,
				explanation: `${marker} general explanation`,
				payload: {
					options: [
						{ id: 'a', text: `${marker} correct`, correct: true },
						{ id: 'b', text: `${marker} wrong`, correct: false, feedback: distractorFeedback, misconception_code: code },
					],
				},
			});
			questionId = question.question.id;
			const objectiveRead = (await api(page, 'GET', `/objectives/${objectiveId}`)).objective;
			await api(page, 'PUT', `/objectives/${objectiveId}/links`, {
				expected_revision: objectiveRead.revision,
				links: [
					{ target_type: 'question', target_id: questionId, weight: 3 },
					{ target_type: 'module', target_id: lessonModuleId, weight: 1 },
				],
			});

			const attempt = await api(page, 'POST', `/modules/${quizModuleId}/attempts`, {
				request_id: `${marker}-attempt`,
			});
			attemptId = attempt.attempt.id;
			await page.goto(`/apps/learncheck/session/${attemptId}`);
			await expect(page.locator('.lrc-session')).toBeVisible();
			await page.locator('input[value="b"]').check();

			const optionFeedback = page.locator('.lrc-option-feedback__item').first();
			await expect(optionFeedback).toBeVisible();
			await expect(optionFeedback).toContainText(distractorFeedback);
			await expect(optionFeedback).toContainText(misconceptionTitleEdited);
			await expect(page.locator('.lrc-remediation')).toContainText(objectiveTitle);
			await expect(page.locator('[data-remediation-action="practice"]')).toHaveAttribute('href', new RegExp(`/courses/${courseId}/practice`));

			await page.locator('[data-learning-help="immediate"]').click();
			await expect(page.locator('[data-learning-help="immediate"]')).toBeDisabled();
			await page.locator('dialog.lrc-dialog button[type="submit"]').click();
			await expect(page.locator('dialog.lrc-dialog')).toBeHidden();

			await page.locator('#lrc-session-nav button.lrc-btn--primary').click();
			const debrief = page.locator('.lrc-learning-debrief');
			await expect(debrief).toBeVisible();
			await expect(debrief).toContainText(objectiveTitle);
			await expect(debrief).toContainText(misconceptionTitleEdited);

			await page.locator('[data-next-action="practice_objective"]').click();
			await expect(page).toHaveURL(new RegExp(`/apps/learncheck/course/${courseId}`));
			const targeted = page.locator('#lrc-targeted-practice');
			await expect(targeted).toBeVisible();
			await targeted.locator('button.lrc-btn--primary').click();
			await expect(page).toHaveURL(/\/apps\/learncheck\/session\/\d+/);
			expect(page.url()).not.toContain(`/session/${attemptId}`);
			followupAttemptId = parseInt(page.url().match(/\/session\/(\d+)/)[1], 10);
			await expect(page.locator('#lrc-session-form')).toBeVisible();
		} finally {
			for (const id of [attemptId, followupAttemptId]) {
				if (!id) continue;
				const read = await apiStatus(page, 'GET', `/attempts/${id}`);
				if (read.status === 200 && read.body.attempt && read.body.attempt.state === 'in_progress') {
					await api(page, 'POST', `/attempts/${id}/submit`, {}).catch((error) => console.warn('attempt cleanup refused', error));
				}
			}
			if (misconceptionId) {
				const rows = await apiStatus(page, 'GET', `/courses/${courseId}/misconceptions`);
				const current = rows.status === 200 ? (rows.body.misconceptions || []).find((m) => m.id === misconceptionId) : null;
				if (current && current.active) {
					await api(page, 'PUT', `/misconceptions/${misconceptionId}`, { expected_revision: current.revision, active: false }).catch((error) => console.warn('misconception cleanup refused', error));
				}
			}
			if (objectiveId) {
				const read = await apiStatus(page, 'GET', `/objectives/${objectiveId}`);
				if (read.status === 200) {
					const objective = read.body.objective;
					await api(page, 'PUT', `/objectives/${objectiveId}/links`, { expected_revision: objective.revision, links: [] }).catch((error) => console.warn('objective links cleanup refused', error));
					const reread = await apiStatus(page, 'GET', `/objectives/${objectiveId}`);
					if (reread.status === 200) {
						await api(page, 'DELETE', `/objectives/${objectiveId}`, { expected_revision: reread.body.objective.revision }).catch((error) => console.warn('objective cleanup refused', error));
					}
				}
			}
			if (lessonModuleId) await api(page, 'DELETE', `/modules/${lessonModuleId}`).catch((error) => console.warn('lesson cleanup refused', error));
			if (quizModuleId) await api(page, 'DELETE', `/modules/${quizModuleId}`).catch((error) => console.warn('quiz cleanup refused', error));
			if (questionId) await api(page, 'DELETE', `/questions/${questionId}`).catch((error) => console.warn('question cleanup refused', error));
			if (poolId) await apiStatus(page, 'DELETE', `/pools/${poolId}`);
			if (courseId) await apiStatus(page, 'DELETE', `/courses/${courseId}`);
		}
	});
});
