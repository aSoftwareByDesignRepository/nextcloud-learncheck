<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Dashboard;

use OCA\LearnCheck\Dashboard\DueTrainingsWidget;
use OCA\LearnCheck\Db\Assignment;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Db\ObligationMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCP\IL10N;
use OCP\IURLGenerator;
use Test\TestCase;

final class DueTrainingsWidgetTest extends TestCase
{
	private AccessControlService $acl;
	private ObligationMapper $obligations;
	private AssignmentMapper $assignments;
	private CourseMapper $courses;
	private DueTrainingsWidget $widget;

	protected function setUp(): void
	{
		$this->acl = $this->createMock(AccessControlService::class);
		$this->obligations = $this->createMock(ObligationMapper::class);
		$this->assignments = $this->createMock(AssignmentMapper::class);
		$this->courses = $this->createMock(CourseMapper::class);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnCallback(
			static function (string $text, ...$rest): string {
				$params = [];
				foreach ($rest as $r) {
					if (is_array($r)) {
						$params = $r;
					}
				}
				return $params !== [] ? vsprintf(str_replace('%n', '%s', $text), $params) : $text;
			}
		);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturn('https://nc.test/apps/learncheck/x');
		$url->method('getAbsoluteURL')->willReturnArgument(0);
		$url->method('imagePath')->willReturn('/img/app-dark.svg');

		$this->widget = new DueTrainingsWidget(
			$this->acl,
			$this->obligations,
			$this->assignments,
			$this->courses,
			$url,
			$l10n,
		);
	}

	private function obligation(int $id, int $assignmentId, string $status, ?string $due): Obligation
	{
		$o = new Obligation();
		$o->setId($id);
		$o->setAssignmentId($assignmentId);
		$o->setUserId('alice');
		$o->setStatus($status);
		$o->setWindowDue($due !== null ? new \DateTime($due) : null);
		return $o;
	}

	public function testNoAccessYieldsEmptyItems(): void
	{
		$this->acl->method('canUseApp')->willReturn(false);
		$this->obligations->expects($this->never())->method('findOpenForUser');
		$items = $this->widget->getItemsV2('alice');
		$this->assertSame([], $items->getItems());
	}

	public function testMapperErrorDegradesToEmptyState(): void
	{
		$this->acl->method('canUseApp')->willReturn(true);
		$this->obligations->method('findOpenForUser')
			->willThrowException(new \RuntimeException('schema half-upgraded'));
		$items = $this->widget->getItemsV2('alice');
		$this->assertSame([], $items->getItems());
	}

	public function testOverdueSortsBeforeOpen(): void
	{
		$this->acl->method('canUseApp')->willReturn(true);
		$this->obligations->method('findOpenForUser')->willReturn([
			$this->obligation(1, 10, 'open', '2026-01-01'),   // nearer due, but open
			$this->obligation(2, 20, 'overdue', '2026-06-01'), // overdue wins despite later date
		]);
		$this->assignments->method('findById')->willReturnCallback(function (int $id) {
			$a = new Assignment();
			$a->setId($id);
			$a->setCourseId($id === 10 ? 100 : 200);
			return $a;
		});
		$this->courses->method('findById')->willReturnCallback(function (int $id) {
			$c = new Course();
			$c->setId($id);
			$c->setTitle('Course ' . $id);
			return $c;
		});

		$items = $this->widget->getItemsV2('alice', null, 7)->getItems();
		$this->assertCount(2, $items);
		$this->assertSame('Course 200', $items[0]->getTitle());
		$this->assertSame('Course 100', $items[1]->getTitle());
		$this->assertStringContainsString('obligation-2', $items[0]->getSinceId());
	}

	public function testBrokenRowDoesNotEmptyWidget(): void
	{
		$this->acl->method('canUseApp')->willReturn(true);
		$this->obligations->method('findOpenForUser')->willReturn([
			$this->obligation(1, 10, 'open', null),
		]);
		$this->assignments->method('findById')
			->willThrowException(new \RuntimeException('assignment table gone'));
		$items = $this->widget->getItemsV2('alice')->getItems();
		$this->assertCount(1, $items);
	}
}
