#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Used-keys ⊆ catalog lint: every literal translation key used by the app
 * source must exist in l10n/en.json (the source catalog).
 *
 * Motivated by the 2026-12-20 test-v2 incident: six `t()` strings shipped
 * without catalog entries, so German learners silently got English. The
 * register lint cannot see a key that is absent from the catalog, and the
 * JS regeneration only mirrors catalogs into bundles — neither scans source.
 *
 * Covers:
 *  - `t('…')` / `->t('…')` (web JS, templates, PHP services)
 *  - `n('…', '…')` plural pairs, matched against the catalog's
 *    `_singular_::_plural_` composite key
 * Dynamic keys (`t('prefix.' + x)`) are skipped by design: only fully
 * literal keys are checkable, and a prefix is not a key.
 *
 * Usage: php scripts/check-l10n-used-keys.php [app-root]
 */

$root = isset($argv[1]) ? (string)$argv[1] : dirname(__DIR__);
$root = rtrim($root, DIRECTORY_SEPARATOR);
$catalogPath = $root . '/l10n/en.json';
if (!is_file($catalogPath)) {
	fwrite(STDERR, "missing catalog: $catalogPath\n");
	exit(2);
}
$catalog = json_decode((string)file_get_contents($catalogPath), true, 512, JSON_THROW_ON_ERROR)['translations'] ?? [];
if (!is_array($catalog)) {
	fwrite(STDERR, "l10n/en.json has no translations object\n");
	exit(2);
}

/** @return array<int,string> relative source files */
function sourceFiles(string $root): array {
	$files = [];
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $file) {
		if (!$file instanceof SplFileInfo || !$file->isFile()) {
			continue;
		}
		$rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
		if (!preg_match('/\.(?:php|js)$/', $rel)) {
			continue;
		}
		if (preg_match('#^(?:vendor|node_modules|tests|coverage|dist|build|l10n)/#', $rel)) {
			continue;
		}
		$files[] = $rel;
	}
	sort($files);
	return $files;
}

/**
 * Remove comments while preserving strings and line structure, so a
 * commented-out call site is not counted and line offsets stay usable.
 */
function stripJsComments(string $text): string {
	$out = '';
	$len = strlen($text);
	$state = 'code';
	$quote = '';
	for ($i = 0; $i < $len; $i++) {
		$ch = $text[$i];
		$next = $i + 1 < $len ? $text[$i + 1] : '';
		if ($state === 'line') {
			if ($ch === "\n") {
				$state = 'code';
				$out .= $ch;
			}
			continue;
		}
		if ($state === 'block') {
			if ($ch === '*' && $next === '/') {
				$state = 'code';
				$i++;
			} elseif ($ch === "\n") {
				$out .= $ch;
			}
			continue;
		}
		if ($state === 'string') {
			$out .= $ch;
			if ($ch === '\\' && $i + 1 < $len) {
				$out .= $next;
				$i++;
				continue;
			}
			if ($ch === $quote) {
				$state = 'code';
			}
			continue;
		}
		if ($ch === '/' && $next === '/') {
			$state = 'line';
			$i++;
			continue;
		}
		if ($ch === '/' && $next === '*') {
			$state = 'block';
			$i++;
			continue;
		}
		if ($ch === "'" || $ch === '"' || $ch === '`') {
			$state = 'string';
			$quote = $ch;
		}
		$out .= $ch;
	}
	return $out;
}

function stripPhpComments(string $text): string {
	$clean = '';
	foreach (token_get_all($text) as $token) {
		if (is_array($token)) {
			if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
				// keep newlines so reported offsets stay meaningful
				$clean .= str_repeat("\n", substr_count($token[1], "\n"));
				continue;
			}
			$clean .= $token[1];
		} else {
			$clean .= $token;
		}
	}
	return $clean;
}

function decodeLiteral(string $raw): string {
	return strtr($raw, ["\\'" => "'", '\\"' => '"', '\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\\\' => '\\']);
}

/** @return array<string,list<string>> missing key => files */
function missingKeys(string $root, array $files, array $catalog): array {
	$miss = [];
	foreach ($files as $rel) {
		$text = (string)file_get_contents($root . '/' . $rel);
		$code = str_ends_with($rel, '.php') ? stripPhpComments($text) : stripJsComments($text);
		// Single-argument translate call: t('key') / ->t('key'), not concatenated.
		if (preg_match_all('/(?<![A-Za-z0-9_$])t\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*(?=[),])/', $code, $m)) {
			foreach ($m[1] as $raw) {
				$key = decodeLiteral($raw);
				if (!array_key_exists($key, $catalog)) {
					$miss[$key][] = $rel;
				}
			}
		}
		// Plural call: n('singular', 'plural', …) → composite catalog key.
		if (preg_match_all('/(?<![A-Za-z0-9_$])n\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*,\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*(?=[,)])/', $code, $m)) {
			foreach ($m[1] as $i => $rawSingular) {
				$key = '_' . decodeLiteral($rawSingular) . '_::_' . decodeLiteral($m[2][$i]) . '_';
				if (!array_key_exists($key, $catalog)) {
					$miss[$key][] = $rel;
				}
			}
		}
	}
	ksort($miss);
	return $miss;
}

$miss = missingKeys($root, sourceFiles($root), $catalog);
if ($miss === []) {
	echo 'OK l10n-used-keys: every literal translation key resolves in l10n/en.json' . "\n";
	exit(0);
}
fwrite(STDERR, 'FAIL l10n-used-keys: ' . count($miss) . " used key(s) missing from l10n/en.json\n");
foreach ($miss as $key => $files) {
	fwrite(STDERR, '  ' . $key . '  <- ' . implode(', ', array_unique($files)) . "\n");
}
exit(1);
