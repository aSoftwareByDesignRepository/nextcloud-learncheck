<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Integration\CirclesBridge;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\StudyTeamService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** E6 study-team read API. The card endpoint is deliberately aggregate-only. */
final class StudyTeamApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly CirclesBridge $circles,
		private readonly StudyTeamService $studyTeams,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function circles(): JSONResponse
	{
		return $this->json([
			'available' => $this->circles->available(),
			'circles' => $this->circles->circlesForUser($this->uid()),
		]);
	}

	#[NoAdminRequired]
	public function card(int $courseId): JSONResponse
	{
		return $this->json(['study_team' => $this->studyTeams->cardFor($this->uid(), $courseId)]);
	}
}
