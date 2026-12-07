<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\BlueprintCacheMapper;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\Share;
use OCA\LearnCheck\Db\ShareMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Integration\CirclesBridge;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Course CRUD + visibility/sharing (§3.2): private | instance | shared.
 * All reads go through canViewCourse — uniform 404, no existence oracle.
 */
class CourseService
{
	public function __construct(
		private readonly CourseMapper $courses,
		private readonly ShareMapper $shares,
		private readonly BlueprintCacheMapper $blueprintCache,
		private readonly IGroupManager $groupManager,
		private readonly IUserManager $userManager,
		private readonly AccessControlService $access,
		private readonly CirclesBridge $circles,
	) {
	}

	public function create(string $uid, array $data): Course
	{
		$this->access->assertAuthor($uid);
		$title = trim((string)($data['title'] ?? ''));
		if ($title === '') {
			throw new ValidationException(['title' => 'title required']);
		}
		$course = new Course();
		$course->setTitle($title);
		$course->setDescription(isset($data['description']) ? (string)$data['description'] : null);
		$course->setOwnerUid($uid);
		$course->setVisibility($this->validVisibility($data['visibility'] ?? 'private'));
		$course->setPathMode(($data['path_mode'] ?? 'free') === 'sequential' ? 'sequential' : 'free');
		$course->setCertTrack(array_key_exists('cert_track', $data) ? (int)$this->boolValue($data['cert_track']) : 0);
		$course->setCertValidityMonths(isset($data['cert_validity_months']) ? (int)$data['cert_validity_months'] : null);
		$course->setAdaptivePractice(array_key_exists('adaptive_practice', $data) ? (int)$this->boolValue($data['adaptive_practice']) : 1);
		$course->setInterleave(array_key_exists('interleave', $data) ? (int)$this->boolValue($data['interleave']) : 0);
		$course->setGamificationOff(array_key_exists('gamification_off', $data) ? (int)$this->boolValue($data['gamification_off']) : 0);
		$course->setLeaderboardOn(array_key_exists('leaderboard_on', $data) ? (int)$this->boolValue($data['leaderboard_on']) : 0);
		$course->setTeamCircleId(array_key_exists('team_circle_id', $data) ? $this->validatedTeamCircleId($uid, $data['team_circle_id']) : null);
		$course->setPublished(array_key_exists('published', $data) ? (int)$this->boolValue($data['published']) : 0);
		$course->setSourceRef(isset($data['source_ref']) ? (string)$data['source_ref'] : null);
		$now = new \DateTime();
		$course->setCreatedAt($now);
		$course->setUpdatedAt($now);
		return $this->courses->insert($course);
	}

	public function update(string $uid, int $id, array $data): Course
	{
		$course = $this->requireEditable($uid, $id);
		if (array_key_exists('title', $data)) {
			$title = trim((string)$data['title']);
			if ($title === '') {
				throw new ValidationException(['title' => 'title required']);
			}
			$course->setTitle($title);
		}
		if (array_key_exists('description', $data)) {
			$course->setDescription($data['description'] === null ? null : (string)$data['description']);
		}
		if (array_key_exists('visibility', $data)) {
			$course->setVisibility($this->validVisibility($data['visibility']));
		}
		if (array_key_exists('path_mode', $data)) {
			$course->setPathMode($data['path_mode'] === 'sequential' ? 'sequential' : 'free');
		}
		foreach ([
			'cert_track' => 'setCertTrack',
			'published' => 'setPublished',
			'adaptive_practice' => 'setAdaptivePractice',
			'gamification_off' => 'setGamificationOff',
			'leaderboard_on' => 'setLeaderboardOn',
			'interleave' => 'setInterleave',
		] as $key => $setter) {
			if (array_key_exists($key, $data)) {
				$course->$setter((int)$this->boolValue($data[$key]));
			}
		}
		if (array_key_exists('team_circle_id', $data)) {
			$course->setTeamCircleId($this->validatedTeamCircleId($uid, $data['team_circle_id']));
		}
		if (array_key_exists('cert_validity_months', $data)) {
			$course->setCertValidityMonths($data['cert_validity_months'] === null ? null : (int)$data['cert_validity_months']);
		}
		$course->setUpdatedAt(new \DateTime());
		return $this->courses->update($course);
	}

	public function delete(string $uid, int $id): void
	{
		$course = $this->requireEditable($uid, $id);
		$this->courses->delete($course);
		$this->blueprintCache->deleteForCourse($id);
	}

	public function get(int $id): ?Course
	{
		return $this->courses->findById($id);
	}

	/** Uniform-404 fetch for viewers. */
	public function requireVisible(string $uid, int $id): Course
	{
		$course = $this->courses->findById($id);
		if ($course === null || !$this->canView($uid, $course)) {
			throw new NotFoundException();
		}
		return $course;
	}

	/** Uniform-404 fetch for editors (owner, shared-author, app admin). */
	public function requireEditable(string $uid, int $id): Course
	{
		$course = $this->courses->findById($id);
		if ($course === null || !$this->canEdit($uid, $course)) {
			throw new NotFoundException();
		}
		return $course;
	}

	public function canView(string $uid, Course $course): bool
	{
		if ($course->getOwnerUid() === $uid || $this->access->isAppAdmin($uid)) {
			return true;
		}
		if ($course->getVisibility() === 'instance' && $course->getPublished() === 1) {
			return true;
		}
		foreach ($this->shares->findByCourse((int)$course->getId()) as $share) {
			if ($share->getTargetType() === 'user' && $share->getTargetId() === $uid) {
				return true;
			}
			if ($share->getTargetType() === 'group' && $this->groupManager->isInGroup($uid, $share->getTargetId())) {
				return true;
			}
		}
		return false;
	}

	public function canEdit(string $uid, Course $course): bool
	{
		if ($course->getOwnerUid() === $uid || $this->access->isAppAdmin($uid)) {
			return true;
		}
		foreach ($this->shares->findByCourse((int)$course->getId()) as $share) {
			if ($share->getRole() !== 'author') {
				continue;
			}
			if ($share->getTargetType() === 'user' && $share->getTargetId() === $uid) {
				return true;
			}
			if ($share->getTargetType() === 'group' && $this->groupManager->isInGroup($uid, $share->getTargetId())) {
				return true;
			}
		}
		return false;
	}

	/** @return list<Course> courses the user may see (own + instance + shared) */
	public function listFor(string $uid, bool $authorScope = false): array
	{
		if ($authorScope) {
			if ($this->access->isAppAdmin($uid)) {
				return $this->courses->findAll();
			}
			$own = $this->courses->findByOwner($uid);
			$shared = [];
			foreach ($this->shares->findForUser($uid, $this->groupIdsOf($uid)) as $share) {
				if ($share->getRole() === 'author') {
					$course = $this->courses->findById((int)$share->getCourseId());
					if ($course !== null) {
						$shared[] = $course;
					}
				}
			}
			return $this->dedupe(array_merge($own, $shared));
		}
		$out = [];
		foreach ($this->courses->findAll() as $course) {
			if ($this->canView($uid, $course)) {
				$out[] = $course;
			}
		}
		return $out;
	}

	public function addShare(string $uid, int $courseId, string $targetType, string $targetId, string $role): Share
	{
		$this->requireEditable($uid, $courseId);
		if (!in_array($targetType, ['user', 'group'], true)) {
			throw new ValidationException(['target_type' => 'user|group']);
		}
		if (!in_array($role, ['view', 'author'], true)) {
			throw new ValidationException(['role' => 'view|author']);
		}
		if ($targetId === '' || strlen($targetId) > 191) {
			throw new ValidationException(['target_id' => 'target required (max 191 chars)']);
		}
		if ($targetType === 'user' && !$this->userManager->userExists($targetId)) {
			throw new ValidationException(['target_id' => 'unknown user']);
		}
		if ($targetType === 'group' && !$this->groupManager->groupExists($targetId)) {
			throw new ValidationException(['target_id' => 'unknown group']);
		}
		$share = new Share();
		$share->setCourseId($courseId);
		$share->setTargetType($targetType);
		$share->setTargetId($targetId);
		$share->setRole($role);
		$share->setCreatedAt(new \DateTime());
		return $this->shares->insert($share);
	}

	public function removeShare(string $uid, int $courseId, int $shareId): void
	{
		$this->requireEditable($uid, $courseId);
		$share = $this->shares->findById($shareId);
		if ($share === null || (int)$share->getCourseId() !== $courseId) {
			throw new NotFoundException();
		}
		$this->shares->delete($share);
	}

	/** @return list<Share> */
	public function listShares(int $courseId): array
	{
		return $this->shares->findByCourse($courseId);
	}

	private function validatedTeamCircleId(string $uid, mixed $value): ?string
	{
		if ($value === null) {
			return null;
		}
		$circleId = trim((string)$value);
		if ($circleId === '') {
			return null;
		}
		if (strlen($circleId) > 64) {
			throw new ValidationException(['team_circle_id' => 'maximum 64 characters']);
		}
		if (!$this->circles->available()) {
			throw new ValidationException(['team_circle_id' => 'study teams require the Circles app']);
		}
		if (!$this->circles->isActiveMember($uid, $circleId)) {
			throw new ValidationException(['team_circle_id' => 'choose a circle you belong to']);
		}
		return $circleId;
	}

	private function boolValue(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return $value !== 0;
		}
		if (is_string($value)) {
			$parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
			return $parsed === true;
		}
		return $value !== null;
	}

	/** Canonical content hash input for certificates (§10.6). */
	public function contentHashInput(Course $course, array $modules, array $questions): string
	{
		return json_encode([
			'course' => [
				'id' => $course->getId(),
				'title' => $course->getTitle(),
				'path_mode' => $course->getPathMode(),
				'cert_track' => $course->getCertTrack(),
			],
			'modules' => array_map(fn ($m) => [
				'id' => $m->getId(), 'kind' => $m->getKind(), 'title' => $m->getTitle(),
				'position' => $m->getPosition(), 'required' => $m->getRequired(),
				'min_dwell' => $m->getMinDwellSeconds(),
				'payload' => md5((string)$m->getPayloadJson()),
			], $modules),
			'questions' => array_map(fn ($q) => [
				'id' => $q->getId(), 'type' => $q->getType(),
				'stem' => md5($q->getStem()), 'payload' => md5($q->getPayload()),
			], $questions),
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	/** @return list<string> */
	private function groupIdsOf(string $uid): array
	{
		$user = $this->userManager->get($uid);
		return $user !== null ? array_values($this->groupManager->getUserGroupIds($user)) : [];
	}

	/** @param list<Course> $in @return list<Course> */
	private function dedupe(array $in): array
	{
		$seen = [];
		$out = [];
		foreach ($in as $c) {
			$id = (int)$c->getId();
			if (!isset($seen[$id])) {
				$seen[$id] = true;
				$out[] = $c;
			}
		}
		return $out;
	}

	private function validVisibility(mixed $v): string
	{
		$v = (string)$v;
		if (!in_array($v, ['private', 'instance', 'shared'], true)) {
			throw new ValidationException(['visibility' => 'private|instance|shared']);
		}
		return $v;
	}
}
