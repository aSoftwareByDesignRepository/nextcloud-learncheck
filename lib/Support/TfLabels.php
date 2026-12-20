<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Support;

use OCP\L10N\IFactory;

/**
 * FM-04 (test-v2 slice): true/false option labels rendered in the question's
 * authored content language — a German stem never ships English True/False
 * (and vice versa). The payload `lang` roster is validated here before any
 * value reaches IL10NFactory (NN-02).
 */
final class TfLabels
{
	public const LANGS = ['de', 'en'];

	public function __construct(
		private readonly IFactory $l10nFactory,
	) {
	}

	/**
	 * Normalize a locale tag to the supported content-language roster.
	 * Returns null for anything outside {de,en} — callers then emit no
	 * labels and clients keep viewer-locale fallback (status quo).
	 */
	public static function normalizeLang(mixed $lang): ?string
	{
		if (!is_string($lang)) {
			return null;
		}
		$short = strtok(str_replace('_', '-', trim($lang)), '-');
		if ($short === false) {
			return null;
		}
		$short = strtolower($short);
		return in_array($short, self::LANGS, true) ? $short : null;
	}

	/** Content-language labels for one truefalse payload, or null. */
	public function forPayload(string $type, array $payload): ?array
	{
		if ($type !== 'truefalse') {
			return null;
		}
		$lang = self::normalizeLang($payload['lang'] ?? null);
		if ($lang === null) {
			return null;
		}
		$l10n = $this->l10nFactory->get('learncheck', $lang);
		return ['true' => $l10n->t('True'), 'false' => $l10n->t('False')];
	}
}
