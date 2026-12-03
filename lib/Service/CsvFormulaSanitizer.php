<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

/**
 * Formula-injection neutralizer for every export (server + companion-built
 * CSVs alike — family lesson 20261009/1018/1021). A cell starting with
 * = + - @ or tab/CR is prefixed with a single quote so Excel/LO treat it
 * as text.
 */
final class CsvFormulaSanitizer
{
	public static function sanitize(mixed $value): string
	{
		$s = (string)$value;
		if ($s === '') {
			return $s;
		}
		$first = $s[0];
		if (in_array($first, ['=', '+', '-', '@', "\t", "\r", "\x0B"], true)) {
			return "'" . $s;
		}
		// Strip embedded CR/LF inside a cell? Keep them — CSV quoting handles
		// them; formula risk is only at cell start.
		return $s;
	}
}
