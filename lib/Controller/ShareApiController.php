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
		$out = array_map(fn ($s) => [
			'id' => $s->getId(),
			'label' => $s->getLabel(),
			'active' => $s->getActive() === 1,
			'created_at' => $s->getCreatedAt()->format('c'),
			'expires_at' => $s->getExpiresAt()?->format('c'),
			'starts' => $s->getStartsCount(),
			'submits' => $s->getSubmitsCount(),
		], $this->shares->listForPool($this->uid(), $poolId));
		return $this->json(['shares' => $out]);
	}

	#[NoAdminRequired]
	public function revoke(int $shareId): JSONResponse
	{
		$this->shares->revoke($this->uid(), $shareId);
		return $this->json(['ok' => true]);
	}
}
