<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\AiAssistService;
use OCA\LearnCheck\Exception\ValidationException;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * AI authoring assist (§12.5, NN-11/12/13): draft/improve/review-assist/
 * summary via NC TaskProcessing. Async job model — every POST creates a
 * queued lrc_aijob and returns its id; the UI polls jobs/{id}. A request
 * thread never blocks on the provider (§8 latency).
 *
 * Zero learner surface: this controller is the only AI path and every
 * method runs the full gate (role → master+ack → feature → license →
 * provider → caps). The companion API exposes no AI routes.
 */
class AiApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly AiAssistService $ai,
	) {
		parent::__construct($request, $userSession, $access);
	}

	/** Feature availability for the authoring UI (fail-closed rendering). */
	#[NoAdminRequired]
	public function status(): JSONResponse
	{
		$uid = $this->uid();
		return $this->json([
			'role' => $this->access->hasAiRole($uid),
			'provider_available' => $this->ai->providerAvailable($uid),
		]);
	}

	/** Draft question candidates from text / NC file / TCK KB article. */
	#[NoAdminRequired]
	public function draft(): JSONResponse
	{
		$uid = $this->uid();
		$this->ai->gate($uid, 'draft');
		$job = $this->ai->submit($uid, 'draft', $this->ai->buildInput('draft', $this->request->getParams()));
		return $this->json(['job_id' => (int)$job->getId(), 'status' => $job->getStatus()], 202);
	}

	/** Improve a stem/options draft — suggestions only, never persisted. */
	#[NoAdminRequired]
	public function improve(): JSONResponse
	{
		$uid = $this->uid();
		$this->ai->gate($uid, 'improve');
		$job = $this->ai->submit($uid, 'improve', $this->ai->buildInput('improve', $this->request->getParams()));
		return $this->json(['job_id' => (int)$job->getId(), 'status' => $job->getStatus()], 202);
	}

	/** Verdict suggestion for a free-text review item (no user id). */
	#[NoAdminRequired]
	public function reviewAssist(): JSONResponse
	{
		$uid = $this->uid();
		$this->ai->gate($uid, 'review_assist');
		$job = $this->ai->submit($uid, 'review_assist', $this->ai->buildInput('review_assist', $this->request->getParams()));
		return $this->json(['job_id' => (int)$job->getId(), 'status' => $job->getStatus()], 202);
	}

	/** Plain-language compliance summary (aggregate counts, n≥10 floor). */
	#[NoAdminRequired]
	public function summary(int $courseId): JSONResponse
	{
		$uid = $this->uid();
		$this->ai->gate($uid, 'summary');
		if ($courseId <= 0) {
			throw new ValidationException(['course_id' => 'required']);
		}
		$job = $this->ai->submit($uid, 'summary', $this->ai->buildInput('summary', ['course_id' => $courseId]));
		return $this->json(['job_id' => (int)$job->getId(), 'status' => $job->getStatus()], 202);
	}

	/** Poll a job — lazy-syncs provider state; owner-only (uniform-404). */
	#[NoAdminRequired]
	public function jobStatus(int $jobId): JSONResponse
	{
		return $this->json($this->ai->status($this->uid(), $jobId));
	}
}
