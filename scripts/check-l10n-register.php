#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * OC-2 register lint: learner surfaces use informal `du`, admin/authoring
 * surfaces use formal `Sie`, and shared chrome must stay register-neutral.
 *
 * The lint is source-surface aware: a msgid inherits the union of the surfaces
 * it is referenced from. Formal address is a failure on learner-only use,
 * informal address is a failure on admin-only use, and either direct register
 * is a failure when shared/mixed surfaces make one translation serve both.
 *
 * Usage: php scripts/check-l10n-register.php [app-root]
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

/** @return array<int,string> */
function scanSourceFiles(string $root): array {
	$files = [];
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
	foreach ($it as $file) {
		if (!$file instanceof SplFileInfo || !$file->isFile()) {
			continue;
		}
		$path = $file->getPathname();
		$rel = substr($path, strlen($root) + 1);
		if (!preg_match('/\.(?:php|js)$/', $rel)) {
			continue;
		}
		if (preg_match('#^(?:vendor|node_modules|tests|coverage|dist|build|l10n)/#', str_replace('\\', '/', $rel))) {
			continue;
		}
		$files[] = str_replace('\\', '/', $rel);
	}
	sort($files);
	return $files;
}

function decodeLiteral(string $raw): string {
	return strtr($raw, [
		"\\'" => "'",
		'\\"' => '"',
		'\\n' => "\n",
		'\\r' => "\r",
		'\\t' => "\t",
		'\\\\' => '\\',
	]);
}


/** @return list<string> */
function stringLiterals(string $text): array {
	$out = [];
	$len = strlen($text);
	$state = 'code';
	$quote = '';
	$buf = '';
	for ($i = 0; $i < $len; $i++) {
		$ch = $text[$i];
		$next = $i + 1 < $len ? $text[$i + 1] : '';
		if ($state === 'line-comment') {
			if ($ch === "\n" || $ch === "\r") {
				$state = 'code';
			}
			continue;
		}
		if ($state === 'block-comment') {
			if ($ch === '*' && $next === '/') {
				$state = 'code';
				$i++;
			}
			continue;
		}
		if ($state === 'string') {
			if ($ch === '\\') {
				if ($i + 1 < $len) {
					$buf .= $ch . $next;
					$i++;
				}
				continue;
			}
			if ($ch === $quote) {
				$out[] = decodeLiteral($buf);
				$state = 'code';
				$buf = '';
				continue;
			}
			$buf .= $ch;
			continue;
		}
		if ($ch === '/' && $next === '/') {
			$state = 'line-comment';
			$i++;
			continue;
		}
		if ($ch === '#') {
			$state = 'line-comment';
			continue;
		}
		if ($ch === '/' && $next === '*') {
			$state = 'block-comment';
			$i++;
			continue;
		}
		if ($ch === "'" || $ch === '"') {
			$state = 'string';
			$quote = $ch;
			$buf = '';
		}
	}
	return $out;
}

/** @return array<string,list<string>> literal => relative paths */
function literalIndex(string $root, array $files): array {
	$index = [];
	foreach ($files as $rel) {
		$text = (string)file_get_contents($root . '/' . $rel);
		foreach (stringLiterals($text) as $literal) {
			if ($literal === '' || strlen($literal) > 20000) {
				continue;
			}
			$index[$literal] ??= [];
			if (!in_array($rel, $index[$literal], true)) {
				$index[$literal][] = $rel;
			}
		}
	}
	return $index;
}

function surfaceFor(string $rel): string {
	$learnerExact = array_flip([
		'js/pages/certificates.js', 'js/pages/course.js', 'js/pages/dashboard.js', 'js/pages/flashcards.js',
		'js/pages/learn.js', 'js/pages/library.js', 'js/pages/preferences.js', 'js/pages/public-share.js', 'js/pages/session.js',
		'templates/certificates.php', 'templates/course.php', 'templates/dashboard.php', 'templates/flashcards.php',
		'templates/learn.php', 'templates/library.php', 'templates/preferences.php', 'templates/public-share.php', 'templates/session.php',
		'templates/parts/gdpr-export-card.php',
		'lib/Service/DemoSeedService.php',
	]);
	if (isset($learnerExact[$rel]) || str_starts_with($rel, 'lib/Dashboard/')) {
		return 'learner';
	}
	$learnerControllers = [
		'lib/Controller/CertificateApiController.php',
		'lib/Controller/CompanionApiController.php',
		'lib/Controller/GamificationApiController.php',
		'lib/Controller/LearnApiController.php',
		'lib/Controller/LearningApiController.php',
		'lib/Controller/PublicShareController.php',
	];
	if (in_array($rel, $learnerControllers, true)) {
		return 'learner';
	}

	if (str_starts_with($rel, 'js/pages/author')
		|| in_array($rel, ['js/pages/assignments.js', 'js/pages/reports.js', 'js/pages/review.js', 'js/pages/settings.js', 'js/transfer.js', 'js/transfer-bridge.js', 'js/common/lesson-editor.js', 'js/common/license-page.js'], true)
		|| str_starts_with($rel, 'templates/author')
		|| str_starts_with($rel, 'templates/settings')
		|| in_array($rel, ['templates/assignments.php', 'templates/reports.php', 'templates/review.php', 'templates/settings-access.php', 'templates/settings-ai.php', 'templates/settings-gamification.php', 'templates/settings-general.php', 'templates/settings-integrations.php', 'templates/settings-privacy.php', 'templates/settings-transfer.php', 'templates/denied.php', 'templates/verify.php', 'templates/license-page.php', 'templates/common/license-page.php', 'templates/parts/settings/transfer.php', 'templates/parts/support-us-section.php', 'templates/parts/feedback-nav-footer.php'], true)
	) {
		return 'admin';
	}
	$adminControllerNeedles = ['AiApiController', 'AssignmentApiController', 'BlueprintApiController', 'HeatmapApiController', 'IntegrationApiController', 'MediaApiController', 'MisconceptionApiController', 'ObjectiveApiController', 'ReportApiController', 'ReviewApiController', 'SettingsApiController', 'ShareApiController', 'StudyTeamApiController', 'TransferApiController'];
	foreach ($adminControllerNeedles as $needle) {
		if (str_ends_with($rel, 'Controller/' . $needle . '.php')) {
			return 'admin';
		}
	}
	$adminServiceNeedles = ['Ai', 'Assignment', 'Blueprint', 'Erasure', 'Heatmap', 'Kjugo', 'License', 'Media', 'Misconception', 'Objective', 'Report', 'Retention', 'Review', 'Settings', 'Share', 'StudyTeam', 'Transfer'];
	foreach ($adminServiceNeedles as $needle) {
		if (str_starts_with($rel, 'lib/Service/' . $needle)) {
			return 'admin';
		}
	}
	if (str_starts_with($rel, 'lib/Command/') || str_starts_with($rel, 'lib/ConfigTransfer/')) {
		return 'admin';
	}
	return 'shared';
}

/** @return list<string> */
function registerForms(string $text): array {
	$forms = [];
	if (preg_match('/\b(?:Sie|Ihnen|Ihre|Ihren|Ihrem|Ihrer|Ihr)\b/u', $text)) {
		$forms[] = 'formal';
	}
	if (preg_match('/\b(?:du|dich|dir|dein|deine|deinem|deinen|deiner|deines|Du|Dein|Deine|Deinem|Deinen|Deiner)\b/u', $text)) {
		$forms[] = 'informal';
	}
	if (preg_match('/(?:^|[.!?…]\s+|—\s*|–\s*)(?:antworte|beantworte|beende|beginne|bestätige|bewerte|bringe|finde|gib|korrigiere|komm|lade|lege|lies|mache|melde|nutze|öffne|prüfe|sage|schau|tippe|überlege|vergleiche|wähle|zeige)\b/iu', $text)) {
		$forms[] = 'informal';
	}
	return array_values(array_unique($forms));
}

/** @return array{0:string,1:string}|null */
function pluralParts(string $key): ?array {
	// Nextcloud plural catalog keys are stored as `_singular_::_plural_`.
	if (!str_starts_with($key, '_') || !str_contains($key, '_::_')) {
		return null;
	}
	$parts = explode('_::_', substr($key, 1, -1), 2);
	return count($parts) === 2 ? [$parts[0], $parts[1]] : null;
}

$files = scanSourceFiles($root);
$literalIndex = literalIndex($root, $files);
$used = 0;
$records = [];
$findings = [];

foreach ($translations as $key => $value) {
	$key = (string)$key;
	$paths = $literalIndex[$key] ?? [];
	if (!$paths && (($parts = pluralParts($key)) !== null)) {
		foreach ($parts as $part) {
			foreach ($literalIndex[$part] ?? [] as $path) {
				if (!in_array($path, $paths, true)) {
					$paths[] = $path;
				}
			}
		}
	}
	if (!$paths) {
		continue;
	}
	$used++;
	$surfaces = [];
	foreach ($paths as $path) {
		$surface = surfaceFor($path);
		if (!in_array($surface, $surfaces, true)) {
			$surfaces[] = $surface;
		}
	}
	sort($surfaces);
	$classification = count($surfaces) === 1 ? $surfaces[0] : 'mixed';
	$values = is_array($value) ? array_values($value) : [(string)$value];
	foreach ($values as $translated) {
		$translated = (string)$translated;
		$forms = registerForms($translated);
		$records[] = [
			'key' => $key,
			'translation' => $translated,
			'classification' => $classification,
			'forms' => implode('+', $forms),
			'paths' => $paths,
		];
		if (!$forms) {
			continue;
		}
		$formText = implode('+', $forms);
		$bad = false;
		$expect = '';
		if ($classification === 'learner' && in_array('formal', $forms, true)) {
			$bad = true;
			$expect = 'learner surfaces use du-form or neutral wording';
		} elseif ($classification === 'admin' && in_array('informal', $forms, true)) {
			$bad = true;
			$expect = 'admin/authoring surfaces use Sie-form or neutral wording';
		} elseif ($classification !== 'learner' && $classification !== 'admin') {
			$bad = true;
			$expect = 'shared/mixed chrome must be register-neutral; split the msgid or remove direct-address register';
		}
		if ($bad) {
			$findings[] = [
				'key' => $key,
				'translation' => $translated,
				'classification' => $classification,
				'forms' => $formText,
				'paths' => $paths,
				'expect' => $expect,
			];
		}
	}
}

if (getenv('LRC_REGISTER_JSON')) {
	echo json_encode(['used' => $used, 'records' => $records, 'findings' => $findings], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
	exit($findings ? 1 : 0);
}

if ($findings) {
	echo "FAIL l10n-register: " . count($findings) . " register finding(s) across $used used catalog key(s)\n";
	foreach ($findings as $finding) {
		echo '- [' . $finding['classification'] . '/' . $finding['forms'] . '] ' . $finding['key'] . ' => ' . str_replace("\n", '\\n', $finding['translation']) . "\n";
		echo '  paths: ' . implode(', ', $finding['paths']) . "\n";
		echo '  expected: ' . $finding['expect'] . "\n";
	}
	exit(1);
}

echo "OK l10n-register: $used used catalog key(s) satisfy OC-2 surface→form mapping\n";
exit(0);
