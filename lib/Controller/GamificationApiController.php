<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\GamificationService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Gamification surface: per-course opt-in, boards (n≥10 floor), streaks.
 */
class GamificationApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly GamificationService $gamification,
		private readonly CourseService $courses,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function setOptIn(int $courseId): JSONResponse
	{
		$this->courses->requireVisible($this->uid(), $courseId);
		$enabled = $this->boolParam('enabled');
		$this->gamification->setOptIn($this->uid(), $courseId, $enabled, ($p = trim((string)$this->request->getParam('pseudonym', ''))) !== '' ? $p : null);
		return $this->json(['opted_in' => $enabled]);
	}

	#[NoAdminRequired]
	public function profile(): JSONResponse
	{
		return $this->json(['profile' => $this->gamification->profile($this->uid())]);
	}

	#[NoAdminRequired]
	public function board(int $courseId): JSONResponse
	{
		$course = $this->courses->requireVisible($this->uid(), $courseId);
		return $this->json([
			'board' => $this->gamification->board($this->uid(), $courseId, $course),
			'opted_in' => $this->gamification->isOptedIn($this->uid(), $courseId),
		]);
	}
}
