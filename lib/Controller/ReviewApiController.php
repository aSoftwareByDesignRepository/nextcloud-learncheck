<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Db\Qflag;
use OCA\LearnCheck\Db\QflagMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Db\ResponseMapper;
use OCA\LearnCheck\Db\ReviewMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AttemptService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\QuestionService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Review queue (free-text fallback, NN-04) + learner question flags.
 */
class ReviewApiController extends ApiController
{
	/** Minimal flag throttle (spec A-04): 10 new flags per user per hour. */
	private const FLAG_RATE_LIMIT = 10;
	private const FLAG_RATE_WINDOW_SECONDS = 3600;

	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly AttemptService $attempts,
		private readonly ReviewMapper $reviews,
		private readonly QflagMapper $qflags,
		private readonly QuestionMapper $questionMapper,
		private readonly ResponseMapper $responses,
		private readonly QuestionService $questions,
		private readonly CourseService $courses,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function pending(int $courseId): JSONResponse
	{
		$this->access->assertAuthor($this->uid());
		$this->courses->requireEditable($this->uid(), $courseId);
		$out = array_map(function ($r) {
			$response = $this->responses->findById((int)$r->getResponseId());
			$question = $response !== null ? $this->questionMapper->findById((int)$response->getQuestionId()) : null;
			$answer = $response !== null ? json_decode($response->getPayload(), true) : null;
			return [
				'id' => $r->getId(),
				'response_id' => $r->getResponseId(),
				'verdict' => $r->getVerdict(),
				'question_id' => $question?->getId(),
				'question_stem' => $question?->getStem(),
				'question_type' => $question?->getType(),
				'learner_uid' => $response?->getUserId(),
				'answer_text' => is_array($answer) ? (string)($answer['text'] ?? $answer['value'] ?? '') : (string)($answer ?? ''),
				'responded_at' => $response?->getRespondedAt()?->format(\DateTime::ATOM),
			];
		}, $this->reviews->findPending($courseId));
		return $this->json(['reviews' => $out]);
	}

	#[NoAdminRequired]
	public function resolve(int $reviewId): JSONResponse
	{
		$this->access->assertAuthor($this->uid());
		$correct = $this->boolParam('correct');
		$r = $this->attempts->resolveReview($this->uid(), $reviewId, $correct);
		return $this->json(['verdict' => $r->getVerdict()]);
	}

	/**
	 * Learner flags a question as broken (report queue — edge 15).
	 * One open flag per user+question; re-flag is idempotent.
	 */
	#[NoAdminRequired]
	public function flag(int $questionId): JSONResponse
	{
		$q = $this->questions->requireQuestion($this->uid(), $questionId);
		$existing = $this->qflags->findForUserQuestion($this->uid(), $questionId);
		if ($existing !== null) {
			return $this->json(['ok' => true, 'flag_id' => $existing->getId()]);
		}
		$since = (new \DateTime())->modify('-' . self::FLAG_RATE_WINDOW_SECONDS . ' seconds');
		if ($this->qflags->countRecentByUser($this->uid(), $since) >= self::FLAG_RATE_LIMIT) {
			throw new \OCA\LearnCheck\Exception\RateLimitedException('rate_limited', 'Too many reports — please wait a moment and try again.');
		}
		// FM-06: the free text is required — an empty/whitespace-only
		// report must never enter the review queue (server-side, not only
		// the web dialog's client-side check). Checked after the
		// idempotent re-flag return above, so re-flagging stays harmless.
		$rawReason = trim($this->strParam('reason'));
		if ($rawReason === '') {
			throw new \OCA\LearnCheck\Exception\ValidationException(['reason' => 'Please describe the problem in a short sentence.']);
		}
		$flag = new Qflag();
		$flag->setQuestionId($questionId);
		$flag->setUserId($this->uid());
		// First-run usability FM-06 (additive, no schema change): the
		// allowlisted category is the short `reason` token (VARCHAR 32 —
		// the column was sized for a token, not free text; stuffing the
		// 2000-char text in there 500'd every report insert) and the
		// learner's free text goes to the existing TEXT `comment` column
		// the schema always carried for it. Unknown categories drop to
		// the neutral 'report' token.
		$category = $this->strParam('category');
		$flag->setReason(
			in_array($category, ['unclear', 'wrong', 'technical'], true) ? $category : 'report'
		);
		$flag->setComment(mb_substr($rawReason, 0, 2000));
		$flag->setStatus('open');
		$flag->setCreatedAt(new \DateTime());
		$flag = $this->qflags->insert($flag);
		return $this->json(['ok' => true, 'flag_id' => $flag->getId()], 201);
	}

	#[NoAdminRequired]
	public function flags(int $courseId): JSONResponse
	{
		$this->access->assertAuthor($this->uid());
		$this->courses->requireEditable($this->uid(), $courseId);
		$out = array_map(function ($f) {
			$question = $this->questionMapper->findById((int)$f->getQuestionId());
			return [
				'id' => $f->getId(),
				'question_id' => $f->getQuestionId(),
				'question_stem' => $question?->getStem(),
				'question_type' => $question?->getType(),
				'reporter_uid' => $f->getUserId(),
				'reason' => $f->getReason(),
				'comment' => $f->getComment(),
				'status' => $f->getStatus(),
				'created_at' => $f->getCreatedAt()?->format(\DateTime::ATOM),
			];
		}, $this->qflags->findOpenByCourse($courseId));
		return $this->json(['flags' => $out]);
	}

	#[NoAdminRequired]
	public function resolveFlag(int $flagId): JSONResponse
	{
		$this->access->assertAuthor($this->uid());
		$flag = $this->qflags->findById($flagId);
		if ($flag === null) {
			throw new \OCA\LearnCheck\Exception\NotFoundException();
		}
		$this->questions->requireQuestion($this->uid(), (int)$flag->getQuestionId(), true);
		$flag->setStatus('resolved');
		$flag->setResolvedAt(new \DateTime());
		$this->qflags->update($flag);
		return $this->json(['ok' => true]);
	}
}
