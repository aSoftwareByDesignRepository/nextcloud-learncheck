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
		$flag = new Qflag();
		$flag->setQuestionId($questionId);
		$flag->setUserId($this->uid());
		// First-run usability FM-06 (additive, no schema change): an
		// allowlisted category rides as a reason prefix so the review
		// queue can triage without a new column. Unknown values drop.
		$category = $this->strParam('category');
		$reason = substr($this->strParam('reason'), 0, 2000);
		if (in_array($category, ['unclear', 'wrong', 'technical'], true)) {
			$reason = substr($category . ': ' . $reason, 0, 2000);
		}
		$flag->setReason($reason);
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
