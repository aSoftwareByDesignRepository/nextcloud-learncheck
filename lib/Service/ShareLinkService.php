<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Pubshare;
use OCA\LearnCheck\Db\PubshareMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;

/**
 * Public share links (§10.10, NN-16/17/18): token minted once, only the
 * sha256 hash is stored. Anonymous attempts live in the isolated
 * anonattempt/anonresp tables — never in the learner attempt table.
 */
class ShareLinkService
{
	public function __construct(
		private readonly PubshareMapper $shares,
		private readonly TokenService $tokens,
		private readonly QuestionService $questions,
		private readonly SettingsService $settings,
		private readonly ModuleService $modules,
	) {
	}

	/** @return array{share:Pubshare, url_token:string} — token shown once */
	public function create(string $uid, int $poolId, ?string $label = null, ?string $expiresYmd = null): array
	{
		if (!$this->settings->arePublicSharesEnabled()) {
			throw new DomainException('public_shares_disabled', 'Public shares are disabled on this instance', 403);
		}
		$pool = $this->questions->requirePool($uid, $poolId, true);
		if (in_array($poolId, $this->modules->examPoolIds((int)$pool->getCourseId()), true)) {
			// Exam pools are an answer-key surface; public links are practice
			// only (PRODUCT-SPEC §10.10). Uniform refusal, no pool detail.
			throw new NotFoundException();
		}
		$token = $this->tokens->mint();
		$share = new Pubshare();
		$share->setPoolId($poolId);
		$share->setCourseId((int)$pool->getCourseId());
		$share->setTokenHash($this->tokens->hash($token));
		$share->setLabel($label !== null && trim($label) !== '' ? trim($label) : null);
		$share->setCreatorUid($uid);
		$share->setActive(1);
		$share->setStartsCount(0);
		$share->setSubmitsCount(0);
		if ($expiresYmd !== null && $expiresYmd !== '') {
			$dt = \DateTime::createFromFormat('Y-m-d', $expiresYmd);
			if ($dt !== false) {
				$share->setExpiresAt($dt);
			}
		}
		$share->setCreatedAt(new \DateTime());
		$share = $this->shares->insert($share);
		return ['share' => $share, 'url_token' => $token];
	}

	public function resolve(string $token, bool $submitGrace = false): Pubshare
	{
		if (!$this->settings->arePublicSharesEnabled()) {
			// Edge 59: someone mid-session gets a short submit grace after the
			// instance switch is flipped; discovery/question fetches close now.
			$disabledAt = $this->settings->publicSharesDisabledAt();
			$inGrace = $submitGrace && $disabledAt > 0 && time() - $disabledAt <= 900;
			if (!$inGrace) {
				throw new NotFoundException();
			}
		}
		$share = $this->shares->findByTokenHash($this->tokens->hash($token));
		if ($share === null || $share->getActive() !== 1) {
			throw new NotFoundException(); // uniform 404 on bad or revoked
		}
		if ($share->getExpiresAt() !== null && $share->getExpiresAt() < new \DateTime()) {
			throw new NotFoundException();
		}
		return $share;
	}

	public function revoke(string $uid, int $shareId): void
	{
		$share = $this->shares->findById($shareId);
		if ($share === null) {
			throw new NotFoundException();
		}
		$this->questions->requirePool($uid, (int)$share->getPoolId(), true);
		$share->setActive(0);
		$this->shares->update($share);
	}

	public function bumpStarts(Pubshare $share): void
	{
		$this->shares->incrementStarts((int)$share->getId());
		$share->setStartsCount($share->getStartsCount() + 1);
	}

	public function bumpSubmits(Pubshare $share): void
	{
		$this->shares->incrementSubmits((int)$share->getId());
		$share->setSubmitsCount($share->getSubmitsCount() + 1);
	}

	/** @return list<Pubshare> */
	public function listForPool(string $uid, int $poolId): array
	{
		$this->questions->requirePool($uid, $poolId, true);
		return $this->shares->findByPool($poolId);
	}

	/** @return list<Pubshare> */
	public function listAll(): array
	{
		return $this->shares->findAll();
	}

	public function revokeAll(?int $poolId = null, ?int $courseId = null): int
	{
		return $this->shares->revokeAll($poolId, $courseId);
	}
}
