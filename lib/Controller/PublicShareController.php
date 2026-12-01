<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Db\Anonattempt;
use OCA\LearnCheck\Db\AnonattemptMapper;
use OCA\LearnCheck\Db\Anonresp;
use OCA\LearnCheck\Db\AnonrespMapper;
use OCA\LearnCheck\Db\QuestionMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Service\ScoringService;
use OCA\LearnCheck\Service\ShareLinkService;
use OCA\LearnCheck\Support\AssetRegistrar;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;

/**
 * Guest practice surface (NN-16/17/18): token-hashed share link, anonymous
 * attempts in isolated tables, no account data ever joined. Rate-limited;
 * anon responses never touch the learner attempt pipeline.
 */
class PublicShareController extends Controller
{
	public function __construct(
		IRequest $request,
		private readonly ShareLinkService $shares,
		private readonly QuestionMapper $questions,
		private readonly AnonattemptMapper $anonAttempts,
		private readonly AnonrespMapper $anonResps,
		private readonly ScoringService $scoring,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 60)]
	public function page(string $token): TemplateResponse
	{
		$share = $this->shares->resolve($token); // uniform 404
		AssetRegistrar::registerPublic('public-share');
		return new TemplateResponse(Application::APP_ID, 'public-share', [
			'token' => $token,
			'label' => $share->getLabel(),
		], 'guest');
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 60, period: 60)]
	public function questions(string $token): JSONResponse
	{
		$share = $this->shares->resolve($token);
		$out = [];
		foreach ($this->questions->findByPool((int)$share->getPoolId()) as $q) {
			if ($q->getActive() !== 1) {
				continue;
			}
			$payload = json_decode($q->getPayload(), true) ?: [];
			if (isset($payload['options']) && is_array($payload['options'])) {
				foreach ($payload['options'] as &$opt) {
					unset($opt['correct']);
				}
				unset($opt);
			}
			unset($payload['correct'], $payload['accepted'], $payload['value']);
			$out[] = [
				'question_id' => $q->getId(),
				'type' => $q->getType(),
				'stem' => $q->getStem(),
				'payload' => $payload,
			];
		}
		return new JSONResponse(['questions' => $out]);
	}

	/**
	 * Guest answer → isolated anonattempt/anonresp. client_uuid dedupes
	 * retries. Score is returned but never written to learner tables.
	 */
	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function answer(string $token): JSONResponse
	{
		$share = $this->shares->resolve($token, true);
		$clientUuid = (string)$this->request->getParam('client_uuid', '');
		if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientUuid)) {
			throw new DomainException('bad_client_uuid', 'client_uuid required', 422);
		}
		$attempt = $this->anonAttempts->findByClientUuid((int)$share->getId(), $clientUuid);
		if ($attempt === null) {
			$attempt = new Anonattempt();
			$attempt->setPubshareId((int)$share->getId());
			$attempt->setClientUuid($clientUuid);
			$attempt->setState('in_progress');
			$attempt->setSeed((string)random_int(1, PHP_INT_MAX));
			$attempt->setStartedAt(new \DateTime());
			$attempt = $this->anonAttempts->insert($attempt);
			$this->shares->bumpStarts($share);
		}
		$questionId = (int)$this->request->getParam('question_id', 0);
		foreach ($this->anonResps->findByAttempt((int)$attempt->getId()) as $existing) {
			if ((int)$existing->getQuestionId() === $questionId) {
				return new JSONResponse(['ok' => true, 'deduplicated' => true]);
			}
		}
		$q = $this->questions->findById($questionId);
		if ($q === null || (int)$q->getPoolId() !== (int)$share->getPoolId()) {
			throw new DomainException('bad_question', 'question not in this share', 422);
		}
		$payload = json_decode($q->getPayload(), true) ?: [];
		$result = $this->scoring->score($q->getType(), $payload, $this->request->getParam('answer'));
		$resp = new Anonresp();
		$resp->setAnonattemptId((int)$attempt->getId());
		$resp->setQuestionId($questionId);
		$resp->setCorrect($result['correct'] === null ? null : (int)$result['correct']);
		$resp->setRespondedAt(new \DateTime());
		$this->anonResps->insert($resp);
		$this->shares->bumpSubmits($share);
		return new JSONResponse([
			'correct' => $result['correct'],
			'needs_review' => $result['needs_review'],
		]);
	}
}
