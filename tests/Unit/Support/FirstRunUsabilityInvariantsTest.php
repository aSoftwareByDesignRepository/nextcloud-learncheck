<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

/**
 * First-run usability FM-09 invariants (a)-(f), executable form.
 *
 * Spec: planning/features/learncheck/first-run-usability-2026-12-10/SPEC.md (§FM-09)
 * and IMPLEMENTATION-MATRIX.md rows AC-9.1.
 *
 * Style follows the family footer contract test (source-contract assertions)
 * for the invariants that are render-side only; (a), (c) and (e) additionally
 * have behavioural tests (PageControllerSessionTitleTest, the
 * LearnApiControllerTest respond/submit tests, mobile ResultScreen jest).
 * Each check here was mutation-verified once: breaking the asserted token in
 * the source makes exactly this test fail (see matrix Gates section).
 */
final class FirstRunUsabilityInvariantsTest extends TestCase
{
	private function src(string $relative): string
	{
		$path = dirname(__DIR__, 3) . '/' . $relative;
		$content = file_get_contents($path);
		self::assertNotFalse($content, 'Missing source file: ' . $relative);
		return $content;
	}

	/** (a) Learner screen titles contain the entity name when one is in context. */
	public function testInvariantATitleNamesEntityWhenInContext(): void
	{
		$page = $this->src('lib/Controller/PageController.php');
		self::assertStringContainsString("requireVisibleAttempt(\$uid, \$attemptId)", $page);
		self::assertStringContainsString("\$courseTitle . ' · '", $page);

		$session = $this->src('js/pages/session.js');
		self::assertStringContainsString("a.course_title ? a.course_title + ' · '", $session);
		// Mid-session the status line still names the course (return-after-break
		// orientation, tester follow-up 2026-12-12) and the result heading
		// keeps it too — never a bare "Question x / n" / "Session complete".
		self::assertStringContainsString("(courseTitle ? courseTitle + ' · ' : '')", $session);
		self::assertStringContainsString("a.course_title ? a.course_title + ' · ' + t('Session complete')", $session);

		$navigatorRel = '../../../mobile/learncheck/src/navigation/RootNavigator.tsx';
		if (is_file(dirname(__DIR__, 3) . '/' . $navigatorRel)) {
			$navigator = $this->src($navigatorRel);
			// Companion parity: every session-family screen header names its
			// entity (Session: course, Exam: module, Result: course).
			self::assertStringContainsString("route.params.courseTitle", $navigator);
			self::assertStringContainsString("route.params.title", $navigator);
		}
	}

	/** (b) No rendered control from the first-run fix set lacks a handler/effect. */
	public function testInvariantBControlsHaveHandlers(): void
	{
		$session = $this->src('js/pages/session.js');
		// Learning-help button: label matches effect, click POSTs + dialog.
		self::assertStringContainsString("t('Mark this answer as unclear')", $session);
		self::assertStringContainsString("btn.addEventListener('click'", $session);
		// Report button opens the context report dialog.
		self::assertStringContainsString("flagBtn.addEventListener('click', function () { reportQuestion(q, flagBtn); });", $session);
		// Intro: start button handler + leave-and-keep link to the course.
		self::assertStringContainsString("start.addEventListener('click'", $session);
		self::assertStringContainsString("href: courseHref(a), text: t('Leave session')", $session);
	}

	/** (c) Verdict surfaces show the threshold-or-none sentence, never a bare verdict. */
	public function testInvariantCThresholdSentence(): void
	{
		$session = $this->src('js/pages/session.js');
		self::assertStringContainsString('function passMarkLine', $session);
		self::assertStringContainsString("t('Pass mark: %s'", $session);
		self::assertStringContainsString("t('No pass mark set for this course')", $session);
		// Legacy attempts without a pass_percent key (null/undefined) must
		// still render the no-threshold sentence — the coerced-0 line is
		// what keeps a bare verdict from ever standing alone (FM-03).
		self::assertStringContainsString('var pass = Number(a.pass_percent) || 0;', $session);

		$controller = $this->src('lib/Controller/LearnApiController.php');
		self::assertStringContainsString("\$out['pass_percent']", $controller);
	}

	/** (d) No empty card/section containers (V6 class) — the debrief guard. */
	public function testInvariantDNoEmptyDebriefCard(): void
	{
		$session = $this->src('js/pages/session.js');
		self::assertStringContainsString('function learningDebriefView', $session);
		self::assertStringContainsString('if (!hasContent) return null;', $session);
	}

	/**
	 * (e) Practice feedback carries the structured correct answer; the
	 * pre-submit learner payload still strips it (V12 direction).
	 * Behavioural proof: LearnApiControllerTest::testRespond*.
	 */
	public function testInvariantEPracticePayloadCarriesCorrectAnswer(): void
	{
		// Web rendering: the learner's own pick is named in the feedback
		// callout (AC-2.1) and the report submit returns its promise so a
		// failed submit keeps the dialog + typed text open (FM-06).
		$session = $this->src('js/pages/session.js');
		self::assertStringContainsString('state.lastAnswer = collected.answer;', $session);
		self::assertStringContainsString("t('Your answer') + ': ' + pickedText", $session);
		self::assertStringContainsString("return LRC.api('/questions/' + q.question_id + '/flag'", $session);
		// The called endpoint must exist as a route (the pre-2026-12-11
		// /report call 404'd — every learner report was silently lost).
		$routes = $this->src('appinfo/routes.php');
		self::assertStringContainsString("'name' => 'reviewApi#flag'", $routes);
		self::assertStringContainsString("/api/v1/questions/{questionId}/flag", $routes);
		self::assertStringNotContainsString("'/report'", $session);
		// Server storage shape: category token → VARCHAR(32) reason, free
		// text → TEXT comment (free text in `reason` 500'd on a real DB).
		$reviewApi = $this->src('lib/Controller/ReviewApiController.php');
		self::assertStringContainsString('$flag->setComment(mb_substr($rawReason, 0, 2000));', $reviewApi);
		self::assertStringContainsString("'comment' => \$f->getComment()", $reviewApi);

		$controller = $this->src('lib/Controller/LearnApiController.php');
		self::assertStringContainsString("\$out['correct_answer'] =", $controller);
		self::assertStringContainsString("\$out['partial'] =", $controller);

		$scoring = $this->src('lib/Service/ScoringService.php');
		self::assertStringContainsString("\$out['correct_answer']", $scoring);
		self::assertStringContainsString('function isPartial', $scoring);
	}

	/** (f) Every owned empty state has text content (title + sentence). */
	public function testInvariantFEmptyStatesHaveText(): void
	{
		$library = $this->src('js/pages/library.js');
		self::assertStringContainsString("empty.querySelector('.lrc-empty-state__title').textContent", $library);
		self::assertStringContainsString("t('No courses match your filters')", $library);

		$session = $this->src('js/pages/session.js');
		self::assertStringContainsString("t('No questions')", $session);
		self::assertStringContainsString('lrc-empty-state__text', $session);

		$certificates = $this->src('js/pages/certificates.js');
		self::assertStringContainsString('lrc-empty-state__title', $certificates);
		self::assertStringContainsString("t('No certificates yet')", $certificates);
	}
}
