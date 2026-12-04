<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\HeatmapService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** FM-10 instructor objective heatmap and deterministic reteach actions. */
class HeatmapApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly HeatmapService $heatmaps,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function forAssignment(int $assignmentId): JSONResponse
	{
		return $this->json($this->heatmaps->assignmentHeatmap($this->uid(), $assignmentId));
	}

	#[NoAdminRequired]
	public function forCourse(int $courseId): JSONResponse
	{
		return $this->json($this->heatmaps->courseHeatmap($this->uid(), $courseId));
	}

	/**
	 * SPEC §11.3/§11.10 canonical heatmap route. The assignment-scoped variant
	 * is selected with the optional assignment_id query parameter and is pinned
	 * to the path course so ids cannot be mixed across courses.
	 */
	#[NoAdminRequired]
	public function objectiveHeatmap(int $courseId): JSONResponse
	{
		$assignmentId = $this->intParam('assignment_id');
		if ($assignmentId !== null) {
			$heatmap = $this->heatmaps->assignmentHeatmap($this->uid(), $assignmentId);
			if ((int)($heatmap['course_id'] ?? 0) !== $courseId) {
				throw new \OCA\LearnCheck\Exception\NotFoundException();
			}
			return $this->json(['heatmap' => $heatmap]);
		}
		return $this->json(['heatmap' => $this->heatmaps->courseHeatmap($this->uid(), $courseId)]);
	}

	#[NoAdminRequired]
	public function reteach(int $assignmentId): JSONResponse
	{
		$objectiveId = $this->intParam('objective_id') ?? 0;
		if ($objectiveId < 1) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['objective_id' => 'positive integer expected']);
		}
		return $this->json($this->heatmaps->reteach($this->uid(), $assignmentId, $objectiveId, $this->intParam('size', 10) ?? 10), 201);
	}
}
