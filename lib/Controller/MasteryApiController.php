<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\MasteryProjectionService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Learnability FM-03 learner objective-mastery API. */
class MasteryApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly MasteryProjectionService $mastery,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function forCourse(int $courseId): JSONResponse
	{
		return $this->json($this->mastery->learnerMastery($this->uid(), $courseId));
	}
}
