<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Search;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Db\Course;
use OCA\LearnCheck\Service\AccessControlService;
use OCA\LearnCheck\Service\CourseService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/**
 * Unified search (§12.6 family surface): exactly the courses the searcher
 * may open — own courses, published instance-wide courses, and user/group
 * shares under CourseService's visibility authority. Users without app
 * access get an empty, complete result rather than an error; any read
 * failure degrades the same way so search never 500s the instance-wide
 * endpoint.
 */
class CourseSearchProvider implements IProvider
{
	private const MAX_RESULTS = 10;

	public function __construct(
		private readonly AccessControlService $acl,
		private readonly CourseService $courses,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l10n,
	) {
	}

	public function getId(): string
	{
		return Application::APP_ID . '_courses';
	}

	public function getName(): string
	{
		return $this->l10n->t('LearnCheck courses');
	}

	public function getOrder(string $route, array $routeParameters): ?int
	{
		// Inside LearnCheck, courses are the primary object → float to top.
		return str_starts_with($route, 'learncheck.') ? 0 : 25;
	}

	public function search(IUser $user, ISearchQuery $query): SearchResult
	{
		$term = trim($query->getTerm());
		if ($term === '' || !$this->acl->canUseApp($user->getUID())) {
			return SearchResult::complete($this->getName(), []);
		}

		try {
			// CourseService::listFor() is the visibility authority (owner,
			// published instance courses, user/group shares, admin). Filtering
			// after that authority is deliberately a little less efficient than
			// a bespoke SQL query; correctness here means no shared-course
			// omission and no private-course existence oracle in global search.
			$visible = $this->courses->listFor($user->getUID());
		} catch (\Throwable) {
			return SearchResult::complete($this->getName(), []);
		}

		$matches = array_values(array_filter(
			$visible,
			static fn (Course $course): bool => mb_stripos((string)$course->getTitle(), $term) !== false
		));
		usort($matches, static fn (Course $a, Course $b): int => strcasecmp((string)$a->getTitle(), (string)$b->getTitle()));

		$icon = $this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')
		);
		$entries = [];
		foreach (array_slice($matches, 0, self::MAX_RESULTS) as $course) {
			$entries[] = new SearchResultEntry(
				$icon,
				(string)$course->getTitle(),
				$this->l10n->t('Course'),
				$this->urlGenerator->linkToRouteAbsolute('learncheck.page.course', ['courseId' => (int)$course->getId()]),
				'',
				true
			);
		}

		return SearchResult::complete($this->getName(), $entries);
	}
}
