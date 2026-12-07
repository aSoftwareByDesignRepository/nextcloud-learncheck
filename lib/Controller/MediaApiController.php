<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Controller;

use OCA\LearnCheck\Db\Media;
use OCA\LearnCheck\Http\FileRangeResponse;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\MediaService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http;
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
	#[NoCSRFRequired] // read-only bytes for <img>/<video>; mutations stay CSRF-protected
	public function file(int $fileId): Response
	{
		$file = $this->media->fileForViewer($this->uid(), $fileId);
		$size = max(0, $file->getSize());
		$range = FileRangeResponse::parseRange($this->request->getHeader('Range'), $size);
		if ($range === false) {
			return new FileRangeResponse(null, $size, $file->getMimetype(), $file->getEtag(), null, Http::STATUS_REQUEST_RANGE_NOT_SATISFIABLE);
		}
		$stream = $file->fopen('rb');
		if (!is_resource($stream)) {
			return new JSONResponse(['error' => 'media unavailable'], Http::STATUS_NOT_FOUND);
		}
		return new FileRangeResponse($stream, $size, $file->getMimetype(), $file->getEtag(), $range, $range === null ? Http::STATUS_OK : Http::STATUS_PARTIAL_CONTENT);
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
