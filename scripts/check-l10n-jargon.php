<?php

declare(strict_types=1);

/**
 * Jargon gate (first-run usability FM-05, AC-5.3): learner-surface strings
 * must not contain system jargon that a first-time learner cannot decode.
 *
 * Scope is deliberately narrow: only msgids referenced from the learner
 * surface files below, judged by their German translation AND their English
 * msgid. Authoring surfaces keep precise terms (e.g. an audio/video
 * "Transkript" in the media authoring flow is correct there).
 *
 * Blocklist: Transkript / Skript / Transkription (de), transcript / script
 * (en, whole word — "JavaScript" does not match). Additions require glossary
 * review; exemptions belong in $EXEMPT with a reason, never inline.
 *
 * Usage: php scripts/check-l10n-jargon.php [app-root]
 */

$root = isset($argv[1]) ? (string)$argv[1] : dirname(__DIR__);
$root = rtrim($root, DIRECTORY_SEPARATOR);
$catalogPath = $root . '/l10n/de.json';
if (!is_file($catalogPath)) {
	fwrite(STDERR, "missing catalog: $catalogPath\n");
	exit(2);
}

$catalog = json_decode((string)file_get_contents($catalogPath), true, 512, JSON_THROW_ON_ERROR);
$translations = $catalog['translations'] ?? [];
if (!is_array($translations)) {
	fwrite(STDERR, "l10n/de.json has no translations object\n");
	exit(2);
}

/** Learner-facing surfaces guarded by FM-05 (keep in sync when adding pages). */
$learnerFiles = [
	'templates/certificates.php',
	'templates/reports.php',
	'templates/session.php',
	'templates/dashboard.php',
	'js/pages/certificates.js',
	'js/pages/reports.js',
	'js/pages/session.js',
	'js/pages/dashboard.js',
];

/** Msgids allowed to keep a blocklisted term, with the glossary reason. */
$exempt = [
	// 'msgid' => 'reason',
];

$blocklist = '/\b(?:transkript|skript|transkription|transcript|script)\b/iu';

$findings = [];
$checked = 0;
foreach ($learnerFiles as $rel) {
	$path = $root . '/' . $rel;
	if (!is_file($path)) {
		$findings[] = "missing learner surface file: $rel (update the gate's file list)";
		continue;
	}
	$text = (string)file_get_contents($path);
	if (!preg_match_all("/(?:->t|\\bt)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $text, $matches)) {
		continue;
	}
	foreach ($matches[1] as $rawKey) {
		$key = str_replace(["\\'", '\\\\'], ["'", '\\'], $rawKey);
		if (isset($exempt[$key])) {
			continue;
		}
		$checked++;
		$deValue = $translations[$key] ?? null;
		if (is_array($deValue)) {
			$deValue = implode(' ', $deValue);
		}
		if (preg_match($blocklist, $key)) {
			$findings[] = "$rel: msgid '$key' carries jargon (en)";
		}
		if (is_string($deValue) && $deValue !== '' && preg_match($blocklist, $deValue)) {
			$findings[] = "$rel: msgid '$key' => '$deValue' carries jargon (de)";
		}
	}
}

if ($findings !== []) {
	fwrite(STDERR, 'FAIL l10n-jargon: ' . count($findings) . " finding(s) across $checked learner-surface msgid use(s)\n");
	foreach ($findings as $finding) {
		fwrite(STDERR, "- $finding\n");
	}
	exit(1);
}

echo "OK l10n-jargon: no blocklisted jargon in $checked learner-surface msgid use(s) (" . count($learnerFiles) . " files)\n";
