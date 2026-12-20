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
		private readonly ?\OCA\LearnCheck\Support\TfLabels $tfLabels = null,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 120, period: 3600)]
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
	#[AnonRateLimit(limit: 30, period: 3600)]
	public function questions(string $token): JSONResponse
	{
		$share = $this->shares->resolve($token);
		$clientUuid = trim((string)$this->request->getParam('client_uuid', ''));
		if ($clientUuid !== '') {
			$this->assertClientUuid($clientUuid);
			$this->ensureAttempt($share, $clientUuid);
		}
		$out = [];
		foreach ($this->questions->findByPool((int)$share->getPoolId()) as $q) {
			if ($q->getActive() !== 1) {
				continue;
			}
			$payload = json_decode($q->getPayload(), true) ?: [];
			// Same learner serializer as every other learner surface: strips
			// answer keys/feedback and shuffles ordering items with the seed.
			// The ad-hoc unset() this replaces leaked ordering answers and
			// option-level explanations.
			$seed = 'share:' . (int)$share->getId() . ':' . (int)$q->getId();
			$out[] = [
				'question_id' => $q->getId(),
				'type' => $q->getType(),
				'stem' => $q->getStem(),
				'payload' => $this->scoring->learnerPayload($q->getType(), $payload, $seed),
				'tf_labels' => $this->tfLabels?->forPayload($q->getType(), $payload),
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
	#[AnonRateLimit(limit: 180, period: 3600)]
	public function answer(string $token): JSONResponse
	{
		$honeypot = $this->request->getParam('lrc_website', null);
		if (is_string($honeypot) && trim($honeypot) !== '') {
			return new JSONResponse(['correct' => false, 'needs_review' => false]);
		}
		$share = $this->shares->resolve($token, true);
		$clientUuid = (string)$this->request->getParam('client_uuid', '');
		$this->assertClientUuid($clientUuid);
		$attempt = $this->anonAttempts->findByClientUuid((int)$share->getId(), $clientUuid);
		if ($attempt === null) {
			throw new DomainException('practice_start_required', 'Load the practice questions before submitting answers', 422);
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
		$startedAt = $attempt->getStartedAt();
		if ($startedAt !== null && time() < $startedAt->getTimestamp() + 1) {
			throw new DomainException('submission_too_fast', 'Take a moment to read the question before submitting', 429);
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

	private function assertClientUuid(string $clientUuid): void
	{
		if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientUuid)) {
			throw new DomainException('bad_client_uuid', 'client_uuid required', 422);
		}
	}

	private function ensureAttempt(\OCA\LearnCheck\Db\Pubshare $share, string $clientUuid): Anonattempt
	{
		$attempt = $this->anonAttempts->findByClientUuid((int)$share->getId(), $clientUuid);
		if ($attempt !== null) {
			return $attempt;
		}
		$attempt = new Anonattempt();
		$attempt->setPubshareId((int)$share->getId());
		$attempt->setClientUuid($clientUuid);
		$attempt->setState('in_progress');
		$attempt->setSeed((string)random_int(1, PHP_INT_MAX));
		$attempt->setStartedAt(new \DateTime());
		$attempt = $this->anonAttempts->insert($attempt);
		$this->shares->bumpStarts($share);
		return $attempt;
	}
}
