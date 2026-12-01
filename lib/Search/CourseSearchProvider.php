<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Search;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/**
 * Unified search (§12.6 family surface): courses the searcher may open —
 * own courses in any state plus published instance-wide courses. Users
 * without app access get an empty, complete result rather than an error;
 * any mapper failure degrades the same way so search never 500s the
 * instance-wide endpoint.
 */
class CourseSearchProvider implements IProvider
{
	private const MAX_RESULTS = 10;

	public function __construct(
		private readonly AccessControlService $acl,
		private readonly CourseMapper $courses,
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
			$matches = $this->courses->searchVisibleFor($user->getUID(), $term, self::MAX_RESULTS);
		} catch (\Throwable) {
			return SearchResult::complete($this->getName(), []);
		}

		$icon = $this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')
		);
		$entries = [];
		foreach ($matches as $course) {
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
