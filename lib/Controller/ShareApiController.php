<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\ShareLinkService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Public share link management (author-side).
 */
class ShareApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly ShareLinkService $shares,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function create(int $poolId): JSONResponse
	{
		$r = $this->shares->create($this->uid(), $poolId, $this->strParam('label') ?: null, $this->strParam('expires_at') ?: null);
		return $this->json([
			'share_id' => $r['share']->getId(),
			'token' => $r['url_token'], // shown once — only the hash is stored
		], 201);
	}

	#[NoAdminRequired]
	public function list(int $poolId): JSONResponse
	{
		$out = array_map(fn ($s) => $this->shareWire($s), $this->shares->listForPool($this->uid(), $poolId));
		return $this->json(['shares' => $out]);
	}

	#[NoAdminRequired]
	public function adminList(): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		$out = array_map(fn ($s) => $this->shareWire($s), $this->shares->listAll());
		return $this->json(['shares' => $out]);
	}

	#[NoAdminRequired]
	public function adminRevokeAll(): JSONResponse
	{
		$this->access->assertAppAdmin($this->uid());
		if (!$this->boolParam('confirm', false)) {
			throw new \OCA\LearnCheck\Exception\ValidationException(['confirm' => 'explicit confirmation required']);
		}
		$revoked = $this->shares->revokeAll($this->intParam('pool_id'), $this->intParam('course_id'));
		return $this->json(['ok' => true, 'revoked' => $revoked]);
	}

	#[NoAdminRequired]
	public function revoke(int $shareId): JSONResponse
	{
		$this->shares->revoke($this->uid(), $shareId);
		return $this->json(['ok' => true]);
	}

	private function shareWire(\OCA\LearnCheck\Db\Pubshare $s): array
	{
		return [
			'id' => $s->getId(),
			'pool_id' => $s->getPoolId(),
			'course_id' => $s->getCourseId(),
			'label' => $s->getLabel(),
			'active' => $s->getActive() === 1,
			'created_at' => $s->getCreatedAt()->format('c'),
			'expires_at' => $s->getExpiresAt()?->format('c'),
			'starts' => $s->getStartsCount(),
			'submits' => $s->getSubmitsCount(),
		];
	}
}
