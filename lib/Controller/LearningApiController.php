<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\LearningService;
use OCA\LearnCheck\Service\PreferenceService;
use OCA\LearnCheck\Service\SessionPlanService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** v1.1 learner growth APIs and per-user preferences. */
class LearningApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly LearningService $learning,
		private readonly PreferenceService $preferences,
		private readonly SessionPlanService $sessionPlans,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function sessionPlan(int $courseId): JSONResponse
	{
		$plan = $this->sessionPlans->planForUser(
			$this->uid(),
			$courseId,
			$this->intParam('size', 10) ?? 10,
			$this->strParam('mode', 'normal'),
			$this->intParam('module_id'),
			$this->intParam('pool_id'),
			$this->intParam('objective_id'),
			$this->boolParam('include_prereqs', false),
		);
		return $this->json(['session_plan' => $plan]);
	}

	#[NoAdminRequired]
	public function summary(int $courseId): JSONResponse
	{
		$uid = $this->uid();
		return $this->json([
			'daily_challenge_available' => $this->learning->dailyChallengeAvailable($uid, $courseId),
			'weak_spots' => $this->learning->weakSpots($uid, $courseId, 5),
			'calibration' => $this->learning->calibration($uid, $courseId),
			'study_plan' => $this->learning->studyPlanOut($this->learning->planFor($uid, $courseId), $uid),
		]);
	}

	#[NoAdminRequired]
	public function weakSpots(int $courseId): JSONResponse
	{
		return $this->json(['weak_spots' => $this->learning->weakSpots($this->uid(), $courseId)]);
	}

	#[NoAdminRequired]
	public function calibration(int $courseId): JSONResponse
	{
		return $this->json(['calibration' => $this->learning->calibration($this->uid(), $courseId)]);
	}

	#[NoAdminRequired]
	public function getStudyPlan(int $courseId): JSONResponse
	{
		return $this->json(['study_plan' => $this->learning->studyPlanOut($this->learning->planFor($this->uid(), $courseId), $this->uid())]);
	}

	#[NoAdminRequired]
	public function saveStudyPlan(int $courseId): JSONResponse
	{
		$plan = $this->learning->saveStudyPlan(
			$this->uid(),
			$courseId,
			(string)$this->request->getParam('target_date', ''),
			(int)$this->request->getParam('daily_target', 0)
		);
		return $this->json(['study_plan' => $this->learning->studyPlanOut($plan, $this->uid())]);
	}

	#[NoAdminRequired]
	public function deleteStudyPlan(int $courseId): JSONResponse
	{
		$this->learning->deleteStudyPlan($this->uid(), $courseId);
		return $this->json(['deleted' => true]);
	}

	#[NoAdminRequired]
	public function dailyChallenge(int $courseId): JSONResponse
	{
		return $this->json(['daily_challenge' => $this->learning->dailyChallenge($this->uid(), $courseId)]);
	}

	#[NoAdminRequired]
	public function submitDailyChallenge(int $courseId): JSONResponse
	{
		$answers = $this->request->getParam('answers', []);
		if (!is_array($answers)) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['answers' => 'object keyed by question id']);
		}
		return $this->json(['daily_challenge' => $this->learning->submitDailyChallenge($this->uid(), $courseId, $answers)]);
	}

	#[NoAdminRequired]
	public function getPreferences(): JSONResponse
	{
		return $this->json(['preferences' => $this->preferences->all($this->uid())]);
	}

	#[NoAdminRequired]
	public function savePreferences(): JSONResponse
	{
		$values = $this->request->getParam('preferences', null);
		if (!is_array($values)) {
			// Also accept a flat body for simple web forms.
			$values = array_intersect_key($this->request->getParams(), \OCA\LearnCheck\Service\PreferenceService::DEFAULTS);
		}
		return $this->json(['preferences' => $this->preferences->update($this->uid(), $values)]);
	}
}
