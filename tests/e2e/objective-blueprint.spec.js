// @ts-check
/**
 * FM-02 author blueprint browser proof. The surface is driven through the
 * real author page; API rereads prove the same validation contract and the
 * fixture is mutated only through product endpoints.
 */
const { test, expect } = require('@playwright/test');

function marker(prefix) {
	return `${prefix}${Date.now()}${Math.random().toString(36).slice(2, 7)}`;
}

async function api(page, method, path, body) {
	return page.evaluate(async ({ method, path, body }) => {
		const opts = { method };
		if (body !== undefined) opts.json = body;
		return await window.LRC.api(path, opts);
	}, { method, path, body });
}

test.describe('objective blueprint author surface', () => {
	test('author sees unmapped, uncovered, duplicate, and valid coverage states', async ({ page }) => {
		const mark = marker('lrpb');
		let courseId = null;
		let objectiveId = null;
		try {
			await page.goto('/apps/learncheck/author');
			await expect(page.locator('.lrc-author')).toBeVisible();
			const created = await api(page, 'POST', '/courses', {
				title: `${mark} course`,
				description: 'blueprint browser fixture',
			});
			courseId = created.course.id;
			const practicePool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} practice` });
			const examPool = await api(page, 'POST', `/courses/${courseId}/pools`, { title: `${mark} exam` });
			const practiceQuestion = await api(page, 'POST', `/pools/${practicePool.pool.id}/questions`, {
				type: 'truefalse', stem: `${mark} practice stem`, payload: { correct: true },
			});
			const examQuestion = await api(page, 'POST', `/pools/${examPool.pool.id}/questions`, {
				type: 'truefalse', stem: `${mark} exam stem`, payload: { correct: true },
			});
			expect(practiceQuestion.question.id).toBeGreaterThan(0);
			expect(examQuestion.question.id).toBeGreaterThan(0);
			const lesson = await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${mark} lesson`, kind: 'lesson', payload: { body_markdown: 'Blueprint lesson' },
			});
			await api(page, 'POST', `/courses/${courseId}/modules`, {
				title: `${mark} exam`,
				kind: 'exam',
				payload: { pool_id: examPool.pool.id, pass_percent: 60, duration_minutes: 30 },
			});

			await page.goto(`/apps/learncheck/author/course/${courseId}`);
			await expect(page.locator('.lrc-author-course')).toBeVisible();
			await expect(page.locator('#lrc-ac-blueprint-card')).toBeVisible();
			await expect(page.locator('[data-warning-code="objectives_unmapped"]')).toBeVisible();
			let blueprint = (await api(page, 'GET', `/courses/${courseId}/blueprint`)).blueprint;
			expect(blueprint.status).toBe('warnings');
			expect(blueprint.course_warnings).toContain('objectives_unmapped');
			expect(blueprint.stale).toBe(false);

			const objective = await api(page, 'POST', `/courses/${courseId}/objectives`, {
				title: `${mark} objective`,
				learner_statement: 'I can demonstrate blueprint coverage.',
				blueprint_weight: 100,
			});
			objectiveId = objective.objective.id;
			await page.locator('#lrc-ac-blueprint-refresh').click();
			const objectiveRow = page.locator(`[data-blueprint-objective-id="${objectiveId}"]`);
			await expect(objectiveRow).toBeVisible();
			await expect(objectiveRow.locator('[data-warning-code="objective_uncovered"]')).toBeVisible();
			await expect(objectiveRow.locator('[data-warning-code="not_taught"]')).toBeVisible();
			await expect(objectiveRow.locator('[data-warning-code="not_practiced"]')).toBeVisible();
			await expect(objectiveRow.locator('[data-warning-code="not_assessed"]')).toBeVisible();

			const duplicate = await api(page, 'POST', `/pools/${practicePool.pool.id}/questions`, {
				type: 'truefalse', stem: `${mark} practice stem`, payload: { correct: true },
			});
			await page.locator('#lrc-ac-blueprint-refresh').click();
			await expect(page.locator('[data-warning-code="duplicate_stem_risk"]')).toBeVisible();
			blueprint = (await api(page, 'GET', `/courses/${courseId}/blueprint`)).blueprint;
			expect(blueprint.course_warnings).toContain('duplicate_stem_risk');
			await api(page, 'PUT', `/questions/${duplicate.question.id}`, { active: false });

			await api(page, 'PUT', `/objectives/${objectiveId}/links`, {
				expected_revision: objective.objective.revision,
				links: [
					{ target_type: 'module', target_id: lesson.module.id, weight: 3 },
					{ target_type: 'pool', target_id: practicePool.pool.id, weight: 3 },
					{ target_type: 'pool', target_id: examPool.pool.id, weight: 3 },
				],
			});
			await page.locator('#lrc-ac-blueprint-refresh').click();
			await expect(page.locator('[data-blueprint-status="valid"]')).toBeVisible();
			await expect(objectiveRow.locator('[data-warning-code]')).toHaveCount(0);
			blueprint = (await api(page, 'GET', `/courses/${courseId}/blueprint`)).blueprint;
			expect(blueprint.status).toBe('valid');
			expect(blueprint.objectives[0]).toMatchObject({
				objective_id: objectiveId,
				taught: true,
				practiced: true,
				assessed: true,
				active_question_count: 2,
				intended_exam_percent: 100,
				actual_exam_percent: 100,
			});
		} finally {
			if (courseId) await api(page, 'DELETE', `/courses/${courseId}`).catch((error) => console.warn('blueprint course cleanup refused', error));
		}
	});
});
