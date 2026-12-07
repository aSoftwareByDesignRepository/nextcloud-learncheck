<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Media;
use OCA\LearnCheck\Db\MediaMapper;
use OCA\LearnCheck\Db\Module;
use OCA\LearnCheck\Db\ModuleMapper;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCP\Files\File;
use OCP\Files\IRootFolder;

/**
 * Media registry. Files remain in Nextcloud Files (no app proxy hop); the
 * registry proves the author had access at registration time and stores the
 * required accessibility metadata.
 */
final class MediaService
{
	public function __construct(
		private readonly MediaMapper $media,
		private readonly IRootFolder $rootFolder,
		private readonly SettingsService $settings,
		private readonly ModuleMapper $modules,
		private readonly CourseService $courses,
	) {
	}

	public function register(string $uid, array $data): Media
	{
		$fileId = (int)($data['file_id'] ?? 0);
		$alt = trim((string)($data['alt_text'] ?? ''));
		$transcript = trim((string)($data['transcript'] ?? ''));
		$errors = [];
		if ($fileId <= 0) {
			$errors['file_id'] = 'positive file id required';
		}
		if ($alt === '') {
			$errors['alt_text'] = 'alt text required';
		}
		if ($errors !== []) {
			throw new ValidationException($errors);
		}
		$node = $this->accessibleFile($uid, $fileId);
		$mime = strtolower($node->getMimetype());
		if (!preg_match('#^(image|audio|video)/#', $mime)) {
			throw new ValidationException(['file_id' => 'only image, audio, and video files are supported']);
		}
		$maxBytes = max(1, $this->settings->getInt(SettingsService::KEY_MEDIA_MAX_MB, 20)) * 1024 * 1024;
		if ($node->getSize() > $maxBytes) {
			throw new ValidationException(['file_id' => 'file exceeds media size cap']);
		}
		if ((str_starts_with($mime, 'audio/') || str_starts_with($mime, 'video/')) && $transcript === '') {
			throw new ValidationException(['transcript' => 'transcript required for audio/video media']);
		}
		$m = new Media();
		$m->setFileId($fileId);
		$m->setOwnerUid($uid);
		$m->setAltText($alt);
		$m->setTranscript($transcript !== '' ? $transcript : null);
		$m->setMime($mime);
		$m->setCreatedAt(new \DateTime());
		return $this->media->insert($m);
	}

	public function update(string $uid, int $id, array $data): Media
	{
		$m = $this->requireOwned($uid, $id);
		if (array_key_exists('alt_text', $data)) {
			$alt = trim((string)$data['alt_text']);
			if ($alt === '') {
				throw new ValidationException(['alt_text' => 'alt text required']);
			}
			$m->setAltText($alt);
		}
		if (array_key_exists('transcript', $data)) {
			$transcript = trim((string)($data['transcript'] ?? ''));
			if ((str_starts_with((string)$m->getMime(), 'audio/') || str_starts_with((string)$m->getMime(), 'video/')) && $transcript === '') {
				throw new ValidationException(['transcript' => 'transcript required for audio/video media']);
			}
			$m->setTranscript($transcript !== '' ? $transcript : null);
		}
		return $this->media->update($m);
	}

	public function requireOwned(string $uid, int $id): Media
	{
		$m = $this->media->findById($id);
		if ($m === null || $m->getOwnerUid() !== $uid) {
			throw new NotFoundException();
		}
		return $m;
	}

	/** @return list<Media> */
	public function listFor(string $uid): array
	{
		return $this->media->findByOwner($uid);
	}

	public function delete(string $uid, int $id): void
	{
		$this->media->delete($this->requireOwned($uid, $id));
	}

	/**
	 * Resolve the owner's file for a viewer who is either the registering
	 * author or can view a course whose lesson markdown references the media.
	 * The stream is intentionally served by the app because learners do not
	 * hold Files permissions on the author's private source file.
	 */
	public function fileForViewer(string $uid, int $fileId): File
	{
		$media = $this->media->findByFileId($fileId);
		if ($media === null) {
			throw new NotFoundException();
		}
		$allowed = $media->getOwnerUid() === $uid;
		if (!$allowed) {
			foreach ($this->modules->findByPayloadNeedle('nc:file/' . $fileId) as $module) {
				if (!$this->moduleReferencesFile($module, $fileId)) {
					continue;
				}
				$course = $this->courses->get((int)$module->getCourseId());
				if ($course !== null && $this->courses->canView($uid, $course)) {
					$allowed = true;
					break;
				}
			}
		}
		if (!$allowed) {
			throw new NotFoundException();
		}
		return $this->accessibleFile($media->getOwnerUid(), $fileId);
	}

	private function moduleReferencesFile(Module $module, int $fileId): bool
	{
		$payload = json_decode((string)$module->getPayloadJson(), true);
		$markdown = is_array($payload) ? (string)($payload['body_markdown'] ?? '') : '';
		return preg_match('/nc:file\/' . preg_quote((string)$fileId, '/') . '(?![0-9])/', $markdown) === 1;
	}

	private function accessibleFile(string $uid, int $fileId): File
	{
		$nodes = $this->rootFolder->getUserFolder($uid)->getById($fileId);
		$node = $nodes[0] ?? null;
		if (!$node instanceof File) {
			throw new NotFoundException();
		}
		return $node;
	}
}
