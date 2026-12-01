<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Dashboard;

use OCA\LearnCheck\AppInfo\Application;
use OCA\LearnCheck\Db\AssignmentMapper;
use OCA\LearnCheck\Db\CourseMapper;
use OCA\LearnCheck\Db\Obligation;
use OCA\LearnCheck\Db\ObligationMapper;
use OCA\LearnCheck\Service\AccessControlService;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IReloadableWidget;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Util;

/**
 * US-083 AC-1 — "Your due trainings" on the instance Dashboard: count of
 * open/overdue obligations plus the nearest due dates. ACL-scoped: a user
 * without app access gets the no-access empty state, never a leak.
 * Every sibling/mapper failure degrades to the empty state — a half-
 * upgraded LearnCheck must not break the instance Dashboard for everyone.
 */
class DueTrainingsWidget implements IAPIWidgetV2, IIconWidget, IReloadableWidget
{
	private const RELOAD_SECONDS = 300;
	private const MAX_ITEMS = 25;

	public function __construct(
		private readonly AccessControlService $acl,
		private readonly ObligationMapper $obligations,
		private readonly AssignmentMapper $assignments,
		private readonly CourseMapper $courses,
		private readonly IURLGenerator $urlGenerator,
		private readonly IL10N $l10n,
	) {
	}

	public function getId(): string
	{
		return Application::APP_ID . '-due-trainings';
	}

	public function getTitle(): string
	{
		return $this->l10n->t('Your due trainings');
	}

	public function getOrder(): int
	{
		return 20;
	}

	public function getIconClass(): string
	{
		return 'icon-learncheck';
	}

	public function getIconUrl(): string
	{
		return $this->urlGenerator->getAbsoluteURL(
			$this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')
		);
	}

	public function getUrl(): ?string
	{
		return $this->urlGenerator->linkToRouteAbsolute('learncheck.page.dashboard');
	}

	public function getReloadInterval(): int
	{
		return self::RELOAD_SECONDS;
	}

	public function load(): void
	{
		Util::addStyle(Application::APP_ID, 'common/tokens');
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems
	{
		try {
			if ($userId === '' || !$this->acl->canUseApp($userId)) {
				return new WidgetItems([], $this->l10n->t('No access to LearnCheck'), '');
			}
			$open = $this->obligations->findOpenForUser($userId);
		} catch (\Throwable) {
			return new WidgetItems([], $this->l10n->t('No trainings due'), '');
		}

		if ($open === []) {
			return new WidgetItems([], $this->l10n->t('No trainings due — you are all caught up'), '');
		}

		// Overdue first, then nearest due date, undated last.
		usort($open, static function (Obligation $a, Obligation $b): int {
			$aOver = $a->getStatus() === 'overdue' ? 0 : 1;
			$bOver = $b->getStatus() === 'overdue' ? 0 : 1;
			if ($aOver !== $bOver) {
				return $aOver <=> $bOver;
			}
			$ad = $a->getWindowDue()?->getTimestamp() ?? PHP_INT_MAX;
			$bd = $b->getWindowDue()?->getTimestamp() ?? PHP_INT_MAX;
			return $ad <=> $bd;
		});

		$limit = max(1, min(self::MAX_ITEMS, $limit));
		$icon = $this->getIconUrl();
		$items = [];
		foreach (array_slice($open, 0, $limit) as $obligation) {
			$items[] = $this->makeRow($obligation, $icon);
		}

		$overdueCount = count(array_filter(
			$open,
			static fn (Obligation $o): bool => $o->getStatus() === 'overdue'
		));
		$atAGlance = $overdueCount > 0
			? $this->l10n->t('%1$s open, %2$s overdue', [count($open), $overdueCount])
			: $this->l10n->t('%s open', [count($open)]);

		return new WidgetItems($items, '', $atAGlance);
	}

	private function makeRow(Obligation $obligation, string $icon): WidgetItem
	{
		$courseId = 0;
		$courseTitle = null;
		try {
			$assignment = $this->assignments->findById((int)$obligation->getAssignmentId());
			if ($assignment !== null) {
				$courseId = (int)$assignment->getCourseId();
				$courseTitle = $this->courses->findById($courseId)?->getTitle()
					?? $assignment->getTitle();
			}
		} catch (\Throwable) {
			// fall through to the generic title — a broken row must not
			// empty the whole widget
		}

		$title = trim((string)$courseTitle) !== '' ? (string)$courseTitle : $this->l10n->t('Training');
		$due = $obligation->getWindowDue();
		if ($obligation->getStatus() === 'overdue') {
			$subtitle = $due !== null
				? $this->l10n->t('overdue since %s', [$due->format('Y-m-d')])
				: $this->l10n->t('overdue');
		} else {
			$subtitle = $due !== null
				? $this->l10n->t('due %s', [$due->format('Y-m-d')])
				: $this->l10n->t('open');
		}

		$url = $courseId > 0
			? $this->urlGenerator->linkToRouteAbsolute('learncheck.page.course', ['courseId' => $courseId])
			: $this->urlGenerator->linkToRouteAbsolute('learncheck.page.dashboard');

		return new WidgetItem($title, $subtitle, $url, $icon, 'obligation-' . (int)$obligation->getId());
	}
}
