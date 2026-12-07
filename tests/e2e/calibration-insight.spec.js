// @ts-check
/**
 * L4 transcript calibration rendering proof. The API payload shape is the
 * server contract; assertions use structural selectors and locale-independent
 * fixture tags/numbers, never EN/DE chrome text.
 */
const { test, expect } = require('@playwright/test');

function transcriptPayload(calibration) {
	return {
		generated_at: '2026-12-07T03:00:00+00:00',
		data_protection_notice: 'own record only',
		streak_days: 2,
		courses: [{
			course_id: 7,
			course_title: 'Calibration fixture course',
			progress_pct: 50,
			mastery: 0.5,
			readiness_score: null,
			readiness_band: 'insufficient_data',
			best_exam_score: null,
			baseline_final_status: 'pending_baseline',
		}],
		modules: [],
		attempts: [],
		certificates: [],
		calibration,
	};
}

function buckets() {
	return [
		{ confidence: 0, label: 'low', answers: 4, accuracy: 0.5, calibration_gap: 0.1667 },
		{ confidence: 1, label: 'medium', answers: 12, accuracy: 0.75, calibration_gap: 0.0833 },
		{ confidence: 2, label: 'high', answers: 14, accuracy: 0.6429, calibration_gap: -0.3571 },
	];
}

async function installTranscript(page, calibration) {
	await page.route('**/api/v1/me/transcript', (route) => route.fulfill({
		status: 200,
		contentType: 'application/json',
		body: JSON.stringify(transcriptPayload(calibration)),
	}));
}

test.describe('transcript calibration insight', () => {
	test('renders the confidence curve and evidence-backed overconfident topics', async ({ page }) => {
		await installTranscript(page, {
			buckets: buckets(),
			avg_answer_seconds: 3.4,
			confidence_answers: 30,
			required_confidence_answers: 30,
			sufficient_data: true,
			overconfident_tags: [{
				tag: 'fire safety',
				answers: 6,
				accuracy: 0.5,
				high_confidence_answers: 3,
				high_confidence_accuracy: 0.3333,
				confident_wrong: 2,
			}],
		});
		await page.goto('/apps/learncheck/reports');
		const section = page.locator('[data-testid="transcript-calibration"]');
		await expect(section).toBeVisible();
		await expect(section.locator('tbody tr')).toHaveCount(3);
		await expect(section.locator('ul li')).toHaveCount(1);
		const itemText = await section.locator('ul li').first().innerText();
		expect(itemText).toContain('fire safety');
		expect(itemText).toMatch(/\b2\b[\s\S]*\b3\b/);
	});

	test('withholds the diagnostic curve and topic diagnoses below the thirty-answer threshold', async ({ page }) => {
		await installTranscript(page, {
			buckets: buckets(),
			avg_answer_seconds: null,
			confidence_answers: 12,
			required_confidence_answers: 30,
			sufficient_data: false,
			overconfident_tags: [],
		});
		await page.goto('/apps/learncheck/reports');
		const section = page.locator('[data-testid="transcript-calibration"]');
		await expect(section).toBeVisible();
		await expect(section.locator('tbody tr')).toHaveCount(0);
		await expect(section.locator('ul li')).toHaveCount(0);
		await expect(section.locator('p.lrc-muted')).toHaveCount(1);
		const text = await section.innerText();
		expect(text).toContain('30');
		expect(text).toContain('12');
	});
});
