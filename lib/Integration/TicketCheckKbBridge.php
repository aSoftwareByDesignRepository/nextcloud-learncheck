<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Integration;

/**
 * Consumer-side probe for TicketCheck knowledge-base articles.
 *
 * §12.6 permits only sibling `lib/Public` facades. TicketCheck currently
 * does not ship a KB read facade, so `kb_source` is false on real instances
 * and the AI surface must stay hidden/refuse rather than reading sibling
 * tables. The small `publishedArticle()` adapter is intentionally inactive
 * until a versioned facade implementing the documented consumer contract
 * appears; it is not a runtime dependency.
 */
class TicketCheckKbBridge
{
	public const APP_ID = 'ticketcheck';
	public const FACADE_CLASS = 'OCA\\TicketCheck\\Public\\KbReadFacade';
	public const MIN_FACADE_VERSION = 1;

	/** @var list<string> */
	private const REQUIRED_METHODS = ['getPublishedArticle'];

	public function __construct(
		private readonly FacadeProbe $probe,
		private readonly SiblingFacadeLocator $locator,
	) {
	}

	/** @return array{app:bool,kb_source:bool,reason:?string} */
	public function status(): array
	{
		$probe = $this->probe->probe(
			self::APP_ID,
			self::FACADE_CLASS,
			self::MIN_FACADE_VERSION,
			self::REQUIRED_METHODS,
		);
		$facadeResolvable = $probe['usable'] && $this->locator->get(self::FACADE_CLASS) !== null;
		$reason = $probe['reason'];
		if ($probe['usable'] && !$facadeResolvable) {
			$reason = 'facade_unresolvable';
		}
		return [
			'app' => $probe['app'],
			'kb_source' => $probe['usable'] && $facadeResolvable,
			'reason' => $reason,
		];
	}

	/**
	 * Expected producer contract once TicketCheck ships it:
	 * getPublishedArticle(int $id): array{id:int,title:string,content:string}|null
	 *
	 * @return array{id:int,title:string,content:string}|null
	 */
	public function publishedArticle(int $articleId): ?array
	{
		if ($articleId <= 0 || !$this->status()['kb_source']) {
			return null;
		}
		try {
			$facade = $this->locator->get(self::FACADE_CLASS);
			if ($facade === null) {
				return null;
			}
			$row = $facade->getPublishedArticle($articleId);
			if (!is_array($row)) {
				return null;
			}
			$title = trim((string)($row['title'] ?? ''));
			$content = trim((string)($row['content'] ?? ''));
			if ($title === '' && $content === '') {
				return null;
			}
			return [
				'id' => (int)($row['id'] ?? $articleId),
				'title' => $title,
				'content' => $content,
			];
		} catch (\Throwable) {
			return null;
		}
	}
}
