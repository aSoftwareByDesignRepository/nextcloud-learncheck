<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCA\LearnCheck\Db\Misconception;
use OCA\LearnCheck\Db\MisconceptionMapper;
use OCA\LearnCheck\Db\ObjectiveMapper;
use OCA\LearnCheck\Exception\DomainException;
use OCA\LearnCheck\Exception\NotFoundException;
use OCA\LearnCheck\Exception\ValidationException;

/** Learnability FM-07: course-local misconception taxonomy and CAS mutations. */
class MisconceptionService
{
	public function __construct(
		private readonly MisconceptionMapper $misconceptions,
		private readonly ObjectiveMapper $objectives,
		private readonly CourseService $courses,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listForUser(string $uid, int $courseId): array
	{
		$course = $this->courses->requireVisible($uid, $courseId);
		$activeOnly = !$this->courses->canEdit($uid, $course);
		return array_map(fn (Misconception $m): array => $this->out($m), $this->misconceptions->findByCourse($courseId, $activeOnly));
	}

	public function create(string $uid, int $courseId, array $data): array
	{
		$this->courses->requireEditable($uid, $courseId);
		$code = $this->validCode($data['code'] ?? null);
		$title = $this->validTitle($data['title'] ?? null);
		$this->assertCodeAvailable($courseId, $code);
		$row = new Misconception();
		$row->setCourseId($courseId);
		$row->setCode($code);
		$row->setTitle($title);
		$row->setDescription(array_key_exists('description', $data) && $data['description'] !== null ? trim((string)$data['description']) : null);
		$row->setObjectiveId($this->validObjective($courseId, $data['objective_id'] ?? null));
		$row->setRevision(1);
		$row->setActive(1);
		try {
			$row = $this->misconceptions->insert($row);
		} catch (\Throwable $e) {
			if ($this->isUniqueViolation($e)) {
				throw new ValidationException(['code' => 'A misconception with this code already exists in this course.'], 'misconception_code_duplicate');
			}
			throw $e;
		}
		return $this->out($row);
	}

	public function update(string $uid, int $misconceptionId, array $data): array
	{
		$row = $this->requireEditable($uid, $misconceptionId);
		$expected = $this->expectedRevision($data);
		$mutable = ['code', 'title', 'description', 'objective_id', 'active'];
		if (!array_intersect($mutable, array_keys($data))) {
			throw new ValidationException(['expected_revision' => 'at least one mutable field required']);
		}
		$fields = [];
		if (array_key_exists('code', $data)) {
			$fields['code'] = $this->validCode($data['code']);
			$this->assertCodeAvailable((int)$row->getCourseId(), $fields['code'], $misconceptionId);
		}
		if (array_key_exists('title', $data)) {
			$fields['title'] = $this->validTitle($data['title']);
		}
		if (array_key_exists('description', $data)) {
			$fields['description'] = $data['description'] === null ? null : trim((string)$data['description']);
		}
		if (array_key_exists('objective_id', $data)) {
			$fields['objective_id'] = $this->validObjective((int)$row->getCourseId(), $data['objective_id']);
		}
		if (array_key_exists('active', $data)) {
			$fields['active'] = $this->boolish($data['active']) ? 1 : 0;
		}
		if (!$this->misconceptions->applyCas($misconceptionId, $expected, $fields)) {
			throw new DomainException('conflict_stale_misconception', 'The misconception changed meanwhile. Reload and retry.', 409);
		}
		$fresh = $this->misconceptions->findById($misconceptionId);
		if ($fresh === null) {
			throw new NotFoundException();
		}
		return $this->out($fresh);
	}

	public function requireEditable(string $uid, int $misconceptionId): Misconception
	{
		$row = $this->misconceptions->findById($misconceptionId);
		if ($row === null) {
			throw new NotFoundException();
		}
		$this->courses->requireEditable($uid, (int)$row->getCourseId());
		return $row;
	}

	public function findActiveForCourse(int $courseId, string $code): ?Misconception
	{
		return $this->misconceptions->findByCode($courseId, trim($code), true);
	}

	/** @return array<string,mixed> */
	public function out(Misconception $row): array
	{
		return [
			'id' => (int)$row->getId(),
			'course_id' => (int)$row->getCourseId(),
			'code' => (string)$row->getCode(),
			'title' => (string)$row->getTitle(),
			'description' => $row->getDescription(),
			'objective_id' => $row->getObjectiveId(),
			'revision' => (int)$row->getRevision(),
			'active' => (int)$row->getActive() === 1,
			'created_at' => $row->getCreatedAt()?->format(\DATE_ATOM),
			'updated_at' => $row->getUpdatedAt()?->format(\DATE_ATOM),
		];
	}

	private function validCode(mixed $value): string
	{
		if (!is_scalar($value)) {
			throw new ValidationException(['code' => 'code required']);
		}
		$code = trim((string)$value);
		if ($code === '' || mb_strlen($code) > 64) {
			throw new ValidationException(['code' => 'code length must be 1–64 characters']);
		}
		return $code;
	}

	private function validTitle(mixed $value): string
	{
		if (!is_scalar($value)) {
			throw new ValidationException(['title' => 'title required']);
		}
		$title = trim((string)$value);
		if ($title === '' || mb_strlen($title) > 191) {
			throw new ValidationException(['title' => 'title length must be 1–191 characters']);
		}
		return $title;
	}

	private function validObjective(int $courseId, mixed $value): ?int
	{
		if ($value === null || $value === '') {
			return null;
		}
		$id = $this->positiveInt($value, 'objective_id');
		$objective = $this->objectives->findById($id);
		if ($objective === null || (int)$objective->getCourseId() !== $courseId) {
			throw new ValidationException(['objective_id' => 'objective in this course expected']);
		}
		return $id;
	}

	private function assertCodeAvailable(int $courseId, string $code, ?int $excludeId = null): void
	{
		$existing = $this->misconceptions->findByCode($courseId, $code);
		if ($existing !== null && (int)$existing->getId() !== $excludeId) {
			throw new ValidationException(['code' => 'A misconception with this code already exists in this course.'], 'misconception_code_duplicate');
		}
	}

	private function expectedRevision(array $data): int
	{
		if (!array_key_exists('expected_revision', $data)) {
			throw new ValidationException(['expected_revision' => 'expected_revision required']);
		}
		return $this->nonNegativeInt($data['expected_revision'], 'expected_revision');
	}

	private function nonNegativeInt(mixed $value, string $field): int
	{
		if (is_int($value)) {
			$out = $value;
		} elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
			$out = (int)$value;
		} else {
			throw new ValidationException([$field => 'non-negative integer required']);
		}
		if ($out < 0) {
			throw new ValidationException([$field => 'non-negative integer required']);
		}
		return $out;
	}

	private function positiveInt(mixed $value, string $field): int
	{
		if (is_int($value)) {
			$out = $value;
		} elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
			$out = (int)$value;
		} else {
			throw new ValidationException([$field => 'positive integer required']);
		}
		if ($out < 1) {
			throw new ValidationException([$field => 'positive integer required']);
		}
		return $out;
	}

	private function boolish(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return $value !== 0;
		}
		if (is_string($value)) {
			return !in_array(strtolower(trim($value)), ['', '0', 'false', 'no', 'off'], true);
		}
		return (bool)$value;
	}

	private function isUniqueViolation(\Throwable $e): bool
	{
		if ($e instanceof \OCP\DB\Exception && $e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return true;
		}
		$previous = $e->getPrevious();
		return $previous instanceof \Throwable && $this->isUniqueViolation($previous);
	}
}
