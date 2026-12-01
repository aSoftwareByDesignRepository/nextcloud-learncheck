<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

/**
 * Free-text answer normalization (§10.2 freetext match rules + edge 13).
 *
 * Pipeline (all optional per match rules, defaults on):
 *  - strip zero-width characters (ZWSP/ZWNJ/ZWJ/BOM, soft hyphen)
 *  - homoglyph fold: common Cyrillic/Greek lookalikes → Latin
 *  - case fold (mb_strtolower)
 *  - diacritic strip via intl transliterator when available
 *  - whitespace collapse + trim
 * A match that still fails routes to the review queue — never a silent
 * auto-fail (NN-04).
 */
final class TextNormalizer
{
	/** Zero-width / invisible codepoints that must not affect matching. */
	private const ZERO_WIDTH = [
		"\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}", "\u{00AD}",
		"\u{2060}", "\u{180E}",
	];

	/** Cyrillic/Greek → Latin homoglyph fold (single chars). */
	private const HOMOGLYPHS = [
		'а' => 'a', 'е' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'х' => 'x',
		'у' => 'y', 'і' => 'i', 'ѕ' => 's', 'ј' => 'j', 'ԁ' => 'd', 'ɡ' => 'g',
		'Α' => 'A', 'Β' => 'B', 'Ε' => 'E', 'Ζ' => 'Z', 'Η' => 'H', 'Ι' => 'I',
		'Κ' => 'K', 'Μ' => 'M', 'Ν' => 'N', 'Ο' => 'O', 'Ρ' => 'P', 'Τ' => 'T',
		'Χ' => 'X', 'Υ' => 'Y', 'α' => 'a', 'ο' => 'o', 'ν' => 'v', 'ω' => 'w',
		'Ο' => 'O', 'і' => 'i', 'ӏ' => 'l', 'ʻ' => "'", 'ʼ' => "'", 'ʹ' => "'",
	];

	/**
	 * @param array{case?:bool,diacritics?:bool,whitespace?:bool,homoglyphs?:bool} $rules
	 */
	public static function normalize(string $input, array $rules = []): string
	{
		$rules += ['case' => true, 'diacritics' => true, 'whitespace' => true, 'homoglyphs' => true];

		$out = str_replace(self::ZERO_WIDTH, '', $input);

		if ($rules['homoglyphs']) {
			$out = strtr($out, self::HOMOGLYPHS);
		}
		if ($rules['case']) {
			$out = mb_strtolower($out, 'UTF-8');
		}
		if ($rules['diacritics']) {
			$out = self::stripDiacritics($out);
		}
		if ($rules['whitespace']) {
			$out = preg_replace('/\s+/u', ' ', $out) ?? $out;
			$out = trim($out);
		}
		return $out;
	}

	/**
	 * Levenshtein similarity in [0,1] on normalized strings — used for the
	 * similarity-threshold matching tier.
	 */
	public static function similarity(string $a, string $b): float
	{
		if ($a === $b) {
			return 1.0;
		}
		$la = mb_strlen($a);
		$lb = mb_strlen($b);
		$max = max($la, $lb);
		if ($max === 0) {
			return 1.0;
		}
		// mb-safe levenshtein via char arrays
		$dist = self::levenshtein(self::chars($a), self::chars($b));
		return 1.0 - ($dist / $max);
	}

	private static function stripDiacritics(string $s): string
	{
		if (class_exists(\Transliterator::class)) {
			$t = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC');
			if ($t !== null) {
				$res = $t->transliterate($s);
				if (is_string($res)) {
					return $res;
				}
			}
		}
		// Fallback without intl: decompose common Latin-1 accents manually.
		static $map = null;
		if ($map === null) {
			$map = [];
			foreach (['a' => 'àáâãäåāăą', 'e' => 'èéêëēĕėęě', 'i' => 'ìíîïĩīĭįı',
				'o' => 'òóôõöøōŏő', 'u' => 'ùúûüũūŭůűų', 'c' => 'çćĉċč',
				'n' => 'ñńņňŉ', 's' => 'śŝşš', 'y' => 'ýÿŷ', 'z' => 'źżž',
				'g' => 'ĝğġģ', 'd' => 'ďđ', 'h' => 'ĥħ', 'j' => 'ĵ',
				'k' => 'ķ', 'l' => 'ĺļľŀł', 'r' => 'ŕŗř', 't' => 'ţťŧ',
				'w' => 'ŵ', 'b' => 'ƀ', 'f' => 'ƒ', 'p' => 'þ'] as $base => $chars) {
				foreach (mb_str_split($chars) as $ch) {
					$map[$ch] = $base;
					$map[mb_strtoupper($ch)] = mb_strtoupper($base);
				}
			}
			$map['ß'] = 'ss';
			$map['æ'] = 'ae'; $map['Æ'] = 'AE';
			$map['œ'] = 'oe'; $map['Œ'] = 'OE';
			$map['ø'] = 'o'; $map['Ø'] = 'O';
			$map['ð'] = 'd'; $map['Ð'] = 'D';
		}
		return strtr($s, $map);
	}

	/** @return list<string> */
	private static function chars(string $s): array
	{
		return mb_str_split($s);
	}

	/**
	 * Classic Levenshtein on codepoint arrays.
	 * @param list<string> $a @param list<string> $b
	 */
	private static function levenshtein(array $a, array $b): int
	{
		$la = count($a); $lb = count($b);
		if ($la === 0) return $lb;
		if ($lb === 0) return $la;
		$prev = range(0, $lb);
		for ($i = 1; $i <= $la; $i++) {
			$cur = [$i];
			for ($j = 1; $j <= $lb; $j++) {
				$cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
				$cur[$j] = min($prev[$j] + 1, $cur[$j - 1] + 1, $prev[$j - 1] + $cost);
			}
			$prev = $cur;
		}
		return $prev[$lb];
	}
}
