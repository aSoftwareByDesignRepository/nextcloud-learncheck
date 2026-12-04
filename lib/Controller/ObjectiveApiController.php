<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\ObjectiveService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Learnability FM-01 objective backbone API. */
class ObjectiveApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly ObjectiveService $objectives,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function listForCourse(int $courseId): JSONResponse
	{
		return $this->json(['objectives' => $this->objectives->listForUser($this->uid(), $courseId)]);
	}

	#[NoAdminRequired]
	public function create(int $courseId): JSONResponse
	{
		return $this->json(['objective' => $this->objectives->create($this->uid(), $courseId, $this->request->getParams())], 201);
	}

	#[NoAdminRequired]
	public function get(int $objectiveId): JSONResponse
	{
		return $this->json(['objective' => $this->objectives->getForUser($this->uid(), $objectiveId)]);
	}

	#[NoAdminRequired]
	public function update(int $objectiveId): JSONResponse
	{
		return $this->json(['objective' => $this->objectives->update($this->uid(), $objectiveId, $this->request->getParams())]);
	}

	#[NoAdminRequired]
	public function delete(int $objectiveId): JSONResponse
	{
		return $this->json($this->objectives->delete($this->uid(), $objectiveId, $this->request->getParams()));
	}

	#[NoAdminRequired]
	public function replaceLinks(int $objectiveId): JSONResponse
	{
		return $this->json(['links' => $this->objectives->replaceLinks($this->uid(), $objectiveId, $this->request->getParams())]);
	}

	#[NoAdminRequired]
	public function replacePrereqs(int $objectiveId): JSONResponse
	{
		return $this->json(['prereq_objective_ids' => $this->objectives->replacePrereqs($this->uid(), $objectiveId, $this->request->getParams())]);
	}
}
