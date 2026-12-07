<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

use OCP\IURLGenerator;

/**
 * Lesson markdown → sanitized HTML (§10.9e, NN-10).
 *
 * Escape-first renderer: every input byte is HTML-escaped BEFORE any
 * markdown transform, so raw markup can never reach the page — this is
 * the paste-sanitization contract. Supported subset: h2–h4, bold,
 * italic, inline code, fenced code blocks, unordered/ordered lists,
 * blockquotes, horizontal rules, pipe tables, Nextcloud Files media, links (http/https/mailto only), images
 * (only when external media is allowed, http/https only). Anything else
 * renders as escaped text — lossless-or-blocked, never raw HTML.
 */
class MarkdownRenderer
{
	public function __construct(
		private readonly IURLGenerator $urlGenerator,
	) {
	}

	private const ALLOWED_LINK_SCHEMES = '#^https?://|^mailto:#i';

	public function render(string $markdown, bool $allowExternalMedia = false): string
	{
		$text = str_replace("\r\n", "\n", $markdown);
		$out = [];
		$inCode = false;
		$codeBuf = [];
		$inList = null; // 'ul'|'ol'|null
		$para = [];

		$flushPara = function () use (&$para, &$out, $allowExternalMedia) {
			if ($para !== []) {
				$out[] = '<p>' . $this->inline(implode("\n", $para), $allowExternalMedia) . '</p>';
				$para = [];
			}
		};
		$flushList = function () use (&$inList, &$out) {
			if ($inList !== null) {
				$out[] = "</{$inList}>";
				$inList = null;
			}
		};

		$lines = explode("\n", $text);
		for ($i = 0, $lineCount = count($lines); $i < $lineCount; $i++) {
			$line = $lines[$i];
			if (preg_match('/^```/', $line)) {
				if ($inCode) {
					$out[] = '<pre><code>' . htmlspecialchars(implode("\n", $codeBuf), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code></pre>';
					$codeBuf = [];
					$inCode = false;
				} else {
					$flushPara();
					$flushList();
					$inCode = true;
				}
				continue;
			}
			if ($inCode) {
				$codeBuf[] = $line;
				continue;
			}
			$trim = trim($line);
			if ($trim === '') {
				$flushPara();
				$flushList();
				continue;
			}
			if ($this->isTableLine($trim) && $i + 1 < $lineCount && $this->isTableSeparator($lines[$i + 1])) {
				$flushPara();
				$flushList();
				$rows = [];
				while ($i < $lineCount && $this->isTableLine(trim($lines[$i]))) {
					if (!$this->isTableSeparator($lines[$i])) {
						$rows[] = $this->splitTableRow($lines[$i]);
					}
					$i++;
				}
				$i--; // the for-loop increment owns the next unconsumed line
				$out[] = $this->renderTable($rows, $allowExternalMedia);
				continue;
			}
			if (preg_match('/^#{1,4}\s+(.+)$/', $trim, $m)) {
				$flushPara();
				$flushList();
				$level = min(4, max(2, strlen($m[0]) - strlen(ltrim($m[0], '#')) + 1)); // # → h2
				$out[] = "<h{$level}>" . $this->inline($m[1], $allowExternalMedia) . '</h' . $level . '>';
				continue;
			}
			if (preg_match('/^(---+|\*\*\*+|___+)\s*$/', $trim)) {
				$flushPara();
				$flushList();
				$out[] = '<hr>';
				continue;
			}
			if (preg_match('/^>\s?(.*)$/', $trim, $m)) {
				$flushPara();
				$flushList();
				$out[] = '<blockquote>' . $this->inline($m[1], $allowExternalMedia) . '</blockquote>';
				continue;
			}
			if (preg_match('/^[-*+]\s+(.+)$/', $trim, $m)) {
				$flushPara();
				if ($inList !== 'ul') {
					$flushList();
					$out[] = '<ul>';
					$inList = 'ul';
				}
				$out[] = '<li>' . $this->inline($m[1], $allowExternalMedia) . '</li>';
				continue;
			}
			if (preg_match('/^\d+[.)]\s+(.+)$/', $trim, $m)) {
				$flushPara();
				if ($inList !== 'ol') {
					$flushList();
					$out[] = '<ol>';
					$inList = 'ol';
				}
				$out[] = '<li>' . $this->inline($m[1], $allowExternalMedia) . '</li>';
				continue;
			}
			$para[] = $line;
		}
		if ($inCode && $codeBuf !== []) {
			$out[] = '<pre><code>' . htmlspecialchars(implode("\n", $codeBuf), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</code></pre>';
		}
		$flushPara();
		$flushList();
		return implode("\n", $out);
	}

	private function isTableLine(string $line): bool
	{
		return str_contains($line, '|') && trim($line) !== '';
	}

	private function isTableSeparator(string $line): bool
	{
		return preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/', $line) === 1;
	}

	/** @return list<string> */
	private function splitTableRow(string $line): array
	{
		$line = trim($line);
		if (str_starts_with($line, '|')) {
			$line = substr($line, 1);
		}
		if (str_ends_with($line, '|')) {
			$line = substr($line, 0, -1);
		}
		return array_map(static fn (string $cell): string => trim($cell), explode('|', $line));
	}

	/** @param list<list<string>> $rows */
	private function renderTable(array $rows, bool $allowExternalMedia): string
	{
		if ($rows === []) {
			return '';
		}
		$out = ['<table><thead><tr>'];
		foreach (array_shift($rows) as $cell) {
			$out[] = '<th scope="col">' . $this->inline($cell, $allowExternalMedia) . '</th>';
		}
		$out[] = '</tr></thead><tbody>';
		foreach ($rows as $row) {
			$out[] = '<tr>';
			foreach ($row as $cell) {
				$out[] = '<td>' . $this->inline($cell, $allowExternalMedia) . '</td>';
			}
			$out[] = '</tr>';
		}
		$out[] = '</tbody></table>';
		return implode('', $out);
	}

	/**
	 * Inline transforms on ALREADY-escaped text. Everything below works
	 * on htmlspecialchars output — the produced markup is the only HTML.
	 */
	private function inline(string $raw, bool $allowExternalMedia): string
	{
		$s = htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		// inline code first so its contents are never re-transformed
		$s = preg_replace('/`([^`\n]+)`/', '<code>$1</code>', $s);
		// bold / italic (escaped entities survive; ** before *)
		$s = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $s);
		$s = preg_replace('/(?<!\*)\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', $s);
		// Nextcloud Files media embeds (§10.9e). The numeric file id is data,
		// never author-supplied HTML; all attributes are constructed escaped.
		$s = preg_replace_callback(
			'/!\[([^\]]*)\]\((nc:file\/(\d+))\)/',
			function ($m) {
				$fileId = (int)$m[3];
				$src = $this->urlGenerator->linkToRoute('learncheck.mediaApi.file', ['fileId' => $fileId]);
				return '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8')
					. '" alt="' . $m[1] . '" loading="lazy" data-nc-file-id="' . $fileId . '">';
			},
			$s
		);
		$s = preg_replace_callback(
			'/\[(video|audio)(?::\s*([^\]]+))?\]\((nc:file\/(\d+))\)/i',
			function ($m) {
				$kind = strtolower($m[1]);
				$label = trim((string)($m[2] ?? '')) ?: $kind . ' media';
				$fileId = (int)$m[4];
				$href = $this->urlGenerator->linkToRoute('learncheck.mediaApi.file', ['fileId' => $fileId]);
				$inner = '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" data-nc-file-id="' . $fileId . '">' . $label . '</a>';
				return '<' . $kind . ' controls preload="metadata" src="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8')
					. '" data-nc-file-id="' . $fileId . '">' . $inner . '</' . $kind . '>';
			},
			$s
		);
		// images — only when external media allowed (NN-10)
		$s = preg_replace_callback(
			'/!\[([^\]]*)\]\(([^)\s]+)\)/',
			function ($m) use ($allowExternalMedia) {
				$url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
				if (!$allowExternalMedia || !preg_match(self::ALLOWED_LINK_SCHEMES, $url)) {
					return $m[0]; // left as escaped text — blocked, not stripped
				}
				return '<img src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
					. '" alt="' . $m[1] . '" loading="lazy">';
			},
			$s
		);
		// links — scheme allowlist, safe-by-construction attributes
		$s = preg_replace_callback(
			'/(?<!!)\[([^\]]+)\]\(([^)\s]+)\)/',
			function ($m) {
				$url = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
				if (!preg_match(self::ALLOWED_LINK_SCHEMES, $url)) {
					return $m[0]; // blocked link renders as literal text
				}
				return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
					. '" rel="noopener noreferrer" target="_blank">' . $m[1] . '</a>';
			},
			$s
		);
		$s = preg_replace('/\\\\([\\\\`*_[\]()!|])/', '$1', $s);
		return $s;
	}
}
