<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Service;

/**
 * Lesson markdown → sanitized HTML (§10.9e, NN-10).
 *
 * Escape-first renderer: every input byte is HTML-escaped BEFORE any
 * markdown transform, so raw markup can never reach the page — this is
 * the paste-sanitization contract. Supported subset: h2–h4, bold,
 * italic, inline code, fenced code blocks, unordered/ordered lists,
 * blockquotes, horizontal rules, links (http/https/mailto only), images
 * (only when external media is allowed, http/https only). Anything else
 * renders as escaped text — lossless-or-blocked, never raw HTML.
 */
class MarkdownRenderer
{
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

		foreach (explode("\n", $text) as $line) {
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
		return $s;
	}
}
