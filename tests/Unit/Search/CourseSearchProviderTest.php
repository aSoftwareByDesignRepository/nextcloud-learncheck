<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Search;

use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Search\CourseSearchProvider;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\ISearchQuery;
use Test\TestCase;

final class CourseSearchProviderTest extends TestCase
{
	private AccessControlService $acl;
	private CourseService $courses;
	private CourseSearchProvider $provider;

	protected function setUp(): void
	{
		$this->acl = $this->createMock(AccessControlService::class);
		$this->courses = $this->createMock(CourseService::class);
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturnArgument(0);
		$urls->method('imagePath')->willReturn('/img/app-dark.svg');
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params = []) => 'https://nc.test/course/' . (string)($params['courseId'] ?? '')
		);
		$this->provider = new CourseSearchProvider($this->acl, $this->courses, $urls, $l10n);
	}

	private function course(int $id, string $title): Course
	{
		$c = new Course();
		$c->setId($id);
		$c->setTitle($title);
		return $c;
	}

	private function search(string $term): array
	{
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$query = $this->createMock(ISearchQuery::class);
		$query->method('getTerm')->willReturn($term);
		return $this->provider->search($user, $query)->jsonSerialize()['entries'];
	}

	public function testNoAccessReturnsCompleteEmptyResultWithoutRead(): void
	{
		$this->acl->method('canUseApp')->with('alice')->willReturn(false);
		$this->courses->expects($this->never())->method('listFor');
		$this->assertSame([], $this->search('fire'));
	}

	public function testUsesCourseServiceVisibilityAuthorityAndFiltersTerm(): void
	{
		$this->acl->method('canUseApp')->willReturn(true);
		$this->courses->expects($this->once())->method('listFor')->with('alice')->willReturn([
			$this->course(2, 'Fire safety'),
			$this->course(3, 'Shared onboarding fire drill'),
			$this->course(4, 'Privacy basics'),
		]);

		$entries = $this->search('fire');
		$this->assertCount(2, $entries);
		$this->assertSame('Fire safety', $entries[0]->jsonSerialize()['title']);
		$this->assertSame('https://nc.test/course/2', $entries[0]->jsonSerialize()['resourceUrl']);
		$this->assertSame('Shared onboarding fire drill', $entries[1]->jsonSerialize()['title']);
	}

	public function testReadFailureDegradesToEmptyResult(): void
	{
		$this->acl->method('canUseApp')->willReturn(true);
		$this->courses->method('listFor')->willThrowException(new \RuntimeException('schema half-upgraded'));
		$this->assertSame([], $this->search('fire'));
	}
}
