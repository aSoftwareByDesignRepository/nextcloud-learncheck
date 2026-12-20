<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\Pref;
use OCA\LearnCheck\Db\PrefMapper;
use OCA\LearnCheck\Exception\ValidationException;
use OCA\LearnCheck\Service\CourseService;
use OCA\LearnCheck\Service\ObligationService;
use OCA\LearnCheck\Service\PreferenceService;
use Test\TestCase;

/**
 * FM-07 (test-v2 slice): hidden_course_ids — digits/commas format,
 * invisible + obligated ids dropped silently (no existence oracle),
 * 500-id cap (AS-05).
 */
final class PreferenceHiddenCoursesTest extends TestCase
{
	private PrefMapper $prefs;
	private CourseService $courses;
	private ObligationService $obligations;
	private PreferenceService $service;

	protected function setUp(): void
	{
		$this->prefs = $this->createMock(PrefMapper::class);
		$this->courses = $this->createMock(CourseService::class);
		$this->obligations = $this->createMock(ObligationService::class);
		$this->service = new PreferenceService($this->prefs, $this->courses, $this->obligations);
	}

	private function course(int $id): Course
	{
		$c = new Course();
		$c->setId($id);
		$c->setOwnerUid('owner1');
		return $c;
	}

	private function visibleCourses(array $ids): void
	{
		$this->courses->method('listFor')
			->willReturn(array_map(fn (int $id) => $this->course($id), $ids));
	}

	private function captureInsert(): \ArrayObject
	{
		$stored = new \ArrayObject();
		$this->prefs->method('findForUserKey')->willReturn(null);
		$this->prefs->method('insert')->willReturnCallback(static function (Pref $p) use ($stored): Pref {
			$stored[(string)$p->getKey()] = $p->getValue();
			return $p;
		});
		$this->prefs->method('valuesForUser')->willReturn([]);
		return $stored;
	}

	public function testHiddenIdsPersistedAsCsv(): void
	{
		$this->visibleCourses([12, 34]);
		$this->obligations->method('obligatedCourseIds')->willReturn([]);
		$stored = $this->captureInsert();

		$this->service->update('learner1', ['hidden_course_ids' => '34, 12']);
		$this->assertSame('12,34', $stored['hidden_course_ids']);
	}

	public function testInvisibleIdsDroppedSilentlyNoOracle(): void
	{
		$this->visibleCourses([12]);
		$this->obligations->method('obligatedCourseIds')->willReturn([]);
		$stored = $this->captureInsert();

		// 999 exists or not — the response must not say.
		$this->service->update('learner1', ['hidden_course_ids' => '12,999']);
		$this->assertSame('12', $stored['hidden_course_ids']);
	}

	public function testObligatedIdsDroppedServerSide(): void
	{
		$this->visibleCourses([12, 34]);
		$this->obligations->method('obligatedCourseIds')->willReturn([34]);
		$stored = $this->captureInsert();

		// Compliance beats preference: a forged request cannot hide an
		// obligated course even though the learner can see it.
		$this->service->update('learner1', ['hidden_course_ids' => '12,34']);
		$this->assertSame('12', $stored['hidden_course_ids']);
	}

	public function testMalformedValueRejected(): void
	{
		$this->expectException(ValidationException::class);
		$this->service->update('learner1', ['hidden_course_ids' => 'abc;1']);
	}

	public function testCapAt500Ids(): void
	{
		$ids = range(1, 600);
		$this->visibleCourses($ids);
		$this->obligations->method('obligatedCourseIds')->willReturn([]);
		$stored = $this->captureInsert();

		$this->service->update('learner1', ['hidden_course_ids' => implode(',', $ids)]);
		$this->assertSame(500, substr_count((string)$stored['hidden_course_ids'], ',') + 1);
	}

	public function testEmptyClearsTheList(): void
	{
		$this->visibleCourses([12]);
		$this->obligations->method('obligatedCourseIds')->willReturn([]);
		$stored = $this->captureInsert();

		$this->service->update('learner1', ['hidden_course_ids' => '']);
		$this->assertSame('', $stored['hidden_course_ids']);
	}

	public function testHiddenCourseIdsParsesStoredCsv(): void
	{
		$this->prefs->method('valuesForUser')->willReturn(['hidden_course_ids' => '12,34']);
		$this->assertSame([12, 34], $this->service->hiddenCourseIds('learner1'));
	}
}
