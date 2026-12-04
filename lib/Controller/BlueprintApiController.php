<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\BlueprintService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Learnability FM-02 author blueprint validation API. */
class BlueprintApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly BlueprintService $blueprints,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function forCourse(int $courseId): JSONResponse
	{
		return $this->json(['blueprint' => $this->blueprints->blueprintForEditor($this->uid(), $courseId)]);
	}
}
