<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Db\Qflag;
use OCA\LearnCheck\Db\QflagMapper;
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
		$out = array_map(fn ($r) => [
			'id' => $r->getId(),
			'response_id' => $r->getResponseId(),
			'verdict' => $r->getVerdict(),
		], $this->reviews->findPending($courseId));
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
		$flag->setReason(substr($this->strParam('reason'), 0, 2000));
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
		$out = array_map(fn ($f) => [
			'id' => $f->getId(),
			'question_id' => $f->getQuestionId(),
			'reason' => $f->getReason(),
			'status' => $f->getStatus(),
		], $this->qflags->findOpenByCourse($courseId));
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
