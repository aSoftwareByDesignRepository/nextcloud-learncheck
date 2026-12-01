<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Db\Media;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\MediaService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

class MediaApiController extends ApiController
{
	public function __construct(
		IRequest $request,
		IUserSession $userSession,
		AccessControlService $access,
		private readonly MediaService $media,
	) {
		parent::__construct($request, $userSession, $access);
	}

	#[NoAdminRequired]
	public function index(): JSONResponse
	{
		return $this->json(['media' => array_map(fn (Media $m) => $this->out($m), $this->media->listFor($this->uid()))]);
	}

	#[NoAdminRequired]
	public function create(): JSONResponse
	{
		return $this->json(['media' => $this->out($this->media->register($this->uid(), $this->request->getParams()))], 201);
	}

	#[NoAdminRequired]
	public function update(int $mediaId): JSONResponse
	{
		return $this->json(['media' => $this->out($this->media->update($this->uid(), $mediaId, $this->request->getParams()))]);
	}

	#[NoAdminRequired]
	public function delete(int $mediaId): JSONResponse
	{
		$this->media->delete($this->uid(), $mediaId);
		return $this->json(['ok' => true]);
	}

	private function out(Media $m): array
	{
		return [
			'id' => (int)$m->getId(),
			'file_id' => (int)$m->getFileId(),
			'alt_text' => $m->getAltText(),
			'transcript' => $m->getTranscript(),
			'mime' => $m->getMime(),
			'created_at' => $m->getCreatedAt()?->format(\DateTime::ATOM),
		];
	}
}
