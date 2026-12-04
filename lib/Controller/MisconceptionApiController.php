<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\MisconceptionService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Learnability FM-07 misconception taxonomy API. */
class MisconceptionApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly MisconceptionService $misconceptions,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function listForCourse(int $courseId): JSONResponse
	{
		return $this->json(['misconceptions' => $this->misconceptions->listForUser($this->uid(), $courseId)]);
	}

	#[NoAdminRequired]
	public function create(int $courseId): JSONResponse
	{
		return $this->json(['misconception' => $this->misconceptions->create($this->uid(), $courseId, $this->request->getParams())], 201);
	}

	#[NoAdminRequired]
	public function update(int $misconceptionId): JSONResponse
	{
		return $this->json(['misconception' => $this->misconceptions->update($this->uid(), $misconceptionId, $this->request->getParams())]);
	}
}
