<?php

declare(strict_types=1);

namespace OCA\LearnCheck\Tests\Unit\Service;

use OCA\LearnCheck\Service\MarkdownRenderer;
use OCP\IURLGenerator;
use Test\TestCase;

/**
 * NN-10 paste-sanitization contract: escape-first, lossless-or-blocked.
 * The renderer must NEVER let raw markup reach the page — these tests pin
 * every escaping path, the link-scheme allowlist, and the image media gate.
 */
final class MarkdownRendererTest extends TestCase
{
	private MarkdownRenderer $r;

	protected function setUp(): void
	{
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRoute')->willReturnCallback(
			static fn (string $route, array $params): string => '/index.php/apps/learncheck/api/v1/media/file/' . (int)$params['fileId']
		);
		$this->r = new MarkdownRenderer($urls);
	}

	// ── escape-first: the core XSS contract ─────────────────────

	public function testRawHtmlIsEscapedNeverRendered(): void
	{
		$out = $this->r->render('<script>alert(1)</script>');
		$this->assertStringNotContainsString('<script>', $out);
		$this->assertStringContainsString('&lt;script&gt;', $out);
	}

	public function testInlineHtmlIsEscaped(): void
	{
		$out = $this->r->render('text <img src=x onerror=alert(1)> more');
		// the payload survives only as escaped text — no live <img> element
		$this->assertStringNotContainsString('<img src=x', $out);
		$this->assertStringContainsString('&lt;img', $out);
		$this->assertStringContainsString('&gt;', $out);
	}

	public function testQuotesAndAmpersandsEscaped(): void
	{
		$out = $this->r->render('"quoted" & \'single\' <b>');
		$this->assertStringNotContainsString('<b>', $out);
		$this->assertStringContainsString('&amp;', $out);
		$this->assertStringContainsString('&quot;', $out);
	}

	// ── block constructs ────────────────────────────────────────

	public function testParagraphs(): void
	{
		$out = $this->r->render("one\n\ntwo");
		$this->assertSame("<p>one</p>\n<p>two</p>", $out);
	}

	public function testHeadingsClampToH2H4(): void
	{
		$this->assertSame('<h2>Title</h2>', $this->r->render('# Title'));
		$this->assertSame('<h3>Sub</h3>', $this->r->render('## Sub'));
		$this->assertSame('<h4>Deep</h4>', $this->r->render('#### Deep'));
		// 5+ hashes is not a heading (regex caps at ####) — literal paragraph
		$this->assertSame('<p>##### VeryDeep</p>', $this->r->render('##### VeryDeep'));
	}

	public function testHeadingWithoutSpaceIsParagraph(): void
	{
		// '#nospace' is not a heading per the ^#{1,4}\s+ rule
		$out = $this->r->render('#nospace');
		$this->assertStringContainsString('#nospace', $out);
		$this->assertStringNotContainsString('<h', $out);
	}

	public function testUnorderedList(): void
	{
		$out = $this->r->render("- a\n- b\n* c");
		$this->assertSame("<ul>\n<li>a</li>\n<li>b</li>\n<li>c</li>\n</ul>", $out);
	}

	public function testOrderedList(): void
	{
		$out = $this->r->render("1. a\n2. b");
		$this->assertSame("<ol>\n<li>a</li>\n<li>b</li>\n</ol>", $out);
	}

	public function testListItemsInlineContentEscaped(): void
	{
		$out = $this->r->render('- <b>x</b>');
		$this->assertStringContainsString('&lt;b&gt;', $out);
		$this->assertStringNotContainsString('<b>x', $out);
	}

	public function testMixedListTypesProduceSeparateLists(): void
	{
		$out = $this->r->render("- u\n1. o");
		$this->assertStringContainsString('<ul>', $out);
		$this->assertStringContainsString('<ol>', $out);
		$this->assertStringContainsString('</ul>', $out);
		$this->assertStringContainsString('</ol>', $out);
	}

	public function testBlockquote(): void
	{
		$out = $this->r->render('> wise <i>words</i>');
		$this->assertStringContainsString('<blockquote>', $out);
		$this->assertStringContainsString('&lt;i&gt;', $out);
	}

	public function testHorizontalRule(): void
	{
		$this->assertSame('<hr>', $this->r->render('---'));
		$this->assertSame('<hr>', $this->r->render('***'));
		$this->assertSame('<hr>', $this->r->render('___'));
	}

	public function testFencedCodeBlockEscapesContent(): void
	{
		$out = $this->r->render("```\n<script>x</script>\n```");
		$this->assertStringContainsString('<pre><code>', $out);
		$this->assertStringContainsString('&lt;script&gt;', $out);
		$this->assertStringNotContainsString('<script>', $out);
	}

	public function testUnclosedFenceStillEmitsCodeBlock(): void
	{
		// EOF while in code → buffered content still rendered, escaped
		$out = $this->r->render("```\necho hi;");
		$this->assertStringContainsString('<pre><code>', $out);
		$this->assertStringContainsString('echo hi;', $out);
	}

	public function testEmptyCodeFenceRendersEmptyBlock(): void
	{
		// open+close with nothing buffered → a harmless empty <pre>, never a leak
		$this->assertSame('<pre><code></code></pre>', $this->r->render("```\n```"));
	}

	public function testCrlfNormalized(): void
	{
		$out = $this->r->render("a\r\n\r\nb");
		$this->assertSame("<p>a</p>\n<p>b</p>", $out);
	}

	// ── inline constructs ───────────────────────────────────────

	public function testBoldItalicInlineCode(): void
	{
		$out = $this->r->render('**bold** *it* `co<x>de`');
		$this->assertStringContainsString('<strong>bold</strong>', $out);
		$this->assertStringContainsString('<em>it</em>', $out);
		// code contents are already-escaped entities — never transformed
		$this->assertStringContainsString('<code>co&lt;x&gt;de</code>', $out);
	}

	public function testBoldBeforeItalicPrecedence(): void
	{
		// ** must win over * — a greedy single-star match must not split bold
		$out = $this->r->render('**x**');
		$this->assertStringContainsString('<strong>x</strong>', $out);
		$this->assertStringNotContainsString('<em>', $out);
	}

	public function testUnmatchedMarkersStayLiteral(): void
	{
		$out = $this->r->render('*not closed');
		$this->assertStringNotContainsString('<em>', $out);
		$this->assertStringContainsString('*not closed', $out);
	}

	// ── links: scheme allowlist ─────────────────────────────────

	public function testHttpHttpsLinksRender(): void
	{
		$out = $this->r->render('[site](https://example.org)');
		$this->assertStringContainsString('<a href="https://example.org"', $out);
		$this->assertStringContainsString('rel="noopener noreferrer"', $out);
		$this->assertStringContainsString('target="_blank"', $out);
	}

	public function testMailtoLinkAllowed(): void
	{
		$out = $this->r->render('[mail](mailto:a@b.c)');
		$this->assertStringContainsString('href="mailto:a@b.c"', $out);
	}

	public function testJavascriptLinkBlockedLosslessly(): void
	{
		$out = $this->r->render('[x](javascript:alert(1))');
		$this->assertStringNotContainsString('href="javascript:', $out);
		$this->assertStringNotContainsString('<a ', $out);
		// blocked links stay as literal (escaped) text — lossless, not stripped
		$this->assertStringContainsString('[x](javascript:alert(1))', $out);
	}

	public function testDataUriLinkBlocked(): void
	{
		$out = $this->r->render('[x](data:text/html;base64,AAAA)');
		$this->assertStringNotContainsString('href="data:', $out);
	}

	public function testCaseMixedSchemeStillBlocked(): void
	{
		$out = $this->r->render('[x](JaVaScRiPt:alert(1))');
		$this->assertStringNotContainsString('<a href', $out);
	}

	public function testEntityEncodedSchemeDecodedThenBlocked(): void
	{
		// &#58; decodes to ':' — the check must run on the DECODED url
		$out = $this->r->render('[x](javascript&#58;alert(1))');
		$this->assertStringNotContainsString('<a href', $out);
	}

	// ── images: media gate (NN-10) ──────────────────────────────

	public function testImageBlockedWhenMediaDisallowed(): void
	{
		$out = $this->r->render('![alt](https://x/y.png)', false);
		$this->assertStringNotContainsString('<img', $out);
		$this->assertStringContainsString('![alt](https://x/y.png)', $out);
	}

	public function testImageAllowedWhenMediaAllowed(): void
	{
		$out = $this->r->render('![alt](https://x/y.png)', true);
		$this->assertStringContainsString('<img src="https://x/y.png"', $out);
		$this->assertStringContainsString('alt="alt"', $out);
		$this->assertStringContainsString('loading="lazy"', $out);
	}

	public function testImageSchemeBlockedEvenWhenMediaAllowed(): void
	{
		$out = $this->r->render('![x](javascript:evil)', true);
		$this->assertStringNotContainsString('<img', $out);
	}

	public function testImageNotMatchedAsLink(): void
	{
		// the (?<!!) lookbehind must prevent ![..](..) double-processing
		$out = $this->r->render('![a](https://x/1.png)', true);
		$this->assertSame(1, substr_count($out, 'https://x/1.png'));
		$this->assertStringNotContainsString('<a href', $out);
	}

	// ── structure: order + state machine edges ──────────────────

	public function testParagraphAfterListFlushesList(): void
	{
		$out = $this->r->render("- a\n\ntext");
		$this->assertStringContainsString('</ul>', $out);
		$this->assertStringContainsString('<p>text</p>', $out);
	}

	public function testHeadingInsideListBlockFlushes(): void
	{
		$out = $this->r->render("- a\n## h");
		$this->assertStringContainsString('</ul>', $out);
		$this->assertStringContainsString('<h3>h</h3>', $out);
	}

	public function testCodeBlockTerminatesList(): void
	{
		$out = $this->r->render("- a\n```\nx\n```");
		$this->assertStringContainsString('</ul>', $out);
		$this->assertStringContainsString('<pre><code>', $out);
	}

	public function testMultiLineParagraphPreservesNewlines(): void
	{
		$out = $this->r->render("line one\nline two");
		$this->assertStringContainsString("line one\nline two", $out);
	}

	public function testEmptyInput(): void
	{
		$this->assertSame('', $this->r->render(''));
		$this->assertSame('', $this->r->render("\n\n\n"));
	}

	// ── mutant killers: anchors, state, order ────────────────────

	public function testMediaFlagDefaultsToBlocked(): void
	{
		// no second argument → image must be blocked (never permissive default)
		$out = $this->r->render('![a](https://x/1.png)');
		$this->assertStringNotContainsString('<img', $out);
	}

	public function testMidLineFenceDoesNotOpenCode(): void
	{
		$out = $this->r->render('text ``` notcode');
		$this->assertStringNotContainsString('<pre>', $out);
	}

	public function testContentAfterClosedFenceIsNotCode(): void
	{
		$out = $this->r->render("```\nx\n```\nafter");
		$this->assertStringContainsString('<p>after</p>', $out);
		// contiguous block, exact order: open, content, close
		$this->assertStringContainsString('<pre><code>x</code></pre>', $out);
	}

	public function testListMarkerInsideCodeStaysCode(): void
	{
		$out = $this->r->render("```\n- notalist\n```");
		$this->assertStringNotContainsString('<li>', $out);
		$this->assertStringContainsString('- notalist', $out);
	}

	public function testWhitespaceOnlyLineEmitsNothing(): void
	{
		$this->assertSame('', $this->r->render('   '));
		$this->assertSame("<p>a</p>\n<p>b</p>", $this->r->render("a\n   \nb"));
	}

	public function testIndentedListItemIsStillList(): void
	{
		// leading whitespace is trimmed before marker detection
		$out = $this->r->render('  - indented');
		$this->assertStringContainsString('<ul>', $out);
		$this->assertStringContainsString('<li>indented</li>', $out);
	}

	public function testIndentedHeadingIsStillHeading(): void
	{
		$out = $this->r->render('  # Titled');
		$this->assertStringContainsString('<h2>Titled</h2>', $out);
	}

	public function testTrailingTextAfterRuleMarkerIsParagraph(): void
	{
		// '--- x' must NOT become an <hr> — the marker anchors to line end
		$out = $this->r->render('--- x');
		$this->assertStringNotContainsString('<hr>', $out);
		$this->assertStringContainsString('--- x', $out);
	}

	public function testEmbeddedRuleMarkerIsParagraph(): void
	{
		$out = $this->r->render('x---');
		$this->assertStringNotContainsString('<hr>', $out);
		$out2 = $this->r->render('a***b');
		$this->assertStringNotContainsString('<hr>', $out2);
	}

	public function testMidLineOrderedListMarkerIsParagraph(): void
	{
		$out = $this->r->render('x1. not a list');
		$this->assertStringNotContainsString('<ol>', $out);
	}

	public function testMidLineHeadingMarkerIsParagraph(): void
	{
		$out = $this->r->render('x # notheading');
		$this->assertStringNotContainsString('<h2>', $out);
	}

	public function testContentAfterHeadingStillRenders(): void
	{
		$out = $this->r->render("## h\ntail");
		$this->assertStringContainsString('<h3>h</h3>', $out);
		$this->assertStringContainsString('<p>tail</p>', $out);
	}

	public function testContentAfterRuleStillRenders(): void
	{
		$out = $this->r->render("---\nafter");
		$this->assertStringContainsString('<hr>', $out);
		$this->assertStringContainsString('<p>after</p>', $out);
	}

	public function testContentAfterBlockquoteStillRenders(): void
	{
		$out = $this->r->render("> q\ntail");
		$this->assertStringContainsString('<blockquote>', $out);
		$this->assertStringContainsString('<p>tail</p>', $out);
	}

	public function testParagraphFlushesBeforeHeading(): void
	{
		$out = $this->r->render("intro\n## h");
		$this->assertLessThan(
			strpos($out, '<h3>'),
			strpos($out, '<p>intro</p>'),
			'pending paragraph must be emitted before the heading'
		);
	}

	public function testParagraphFlushesBeforeCodeBlock(): void
	{
		$out = $this->r->render("intro\n```\nx\n```");
		$this->assertLessThan(
			strpos($out, '<pre>'),
			strpos($out, '<p>intro</p>')
		);
	}

	public function testBlankLineClosesListBeforeParagraph(): void
	{
		$out = $this->r->render("- a\n\npara\n- b");
		// two SEPARATE lists — the blank line must close the first
		$this->assertSame(2, substr_count($out, '<ul>'));
		$this->assertSame(2, substr_count($out, '</ul>'));
		$this->assertLessThan(strpos($out, '<p>para</p>'), strpos($out, '</ul>'));
	}

	public function testOrderedUnorderedSwitchClosesPrevious(): void
	{
		$out = $this->r->render("- u\n1. o\n- u2");
		$this->assertSame(2, substr_count($out, '<ul>'));
		$this->assertSame(1, substr_count($out, '<ol>'));
	}

	public function testCodeSingleQuotesEscaped(): void
	{
		// ENT_QUOTES must be in effect (not just ENT_COMPAT): ' → &#039;
		$out = $this->r->render("```\nit's fine\n```");
		$this->assertStringContainsString('&#039;', $out);
	}

	public function testInlineCodeContentExactOrder(): void
	{
		$out = $this->r->render("```\nAB\n```");
		$this->assertSame('<pre><code>AB</code></pre>', $out);
	}

	public function testListItemMarkupExact(): void
	{
		$out = $this->r->render('- item');
		$this->assertSame("<ul>\n<li>item</li>\n</ul>", $out);
	}

	public function testHeadingMarkupExact(): void
	{
		$this->assertSame('<h2>T</h2>', $this->r->render('# T'));
		$this->assertSame('<h3>T</h3>', $this->r->render('## T'));
		$this->assertSame('<h4>T</h4>', $this->r->render('### T'));
	}

	public function testImageTagAttributeOrder(): void
	{
		$out = $this->r->render('![altt](https://x/1.png)', true);
		$this->assertSame('<p><img src="https://x/1.png" alt="altt" loading="lazy"></p>', $out);
	}

	public function testImageAltEscaped(): void
	{
		$out = $this->r->render('![a"b](https://x/1.png)', true);
		$this->assertStringNotContainsString('alt="a"b"', $out);
		$this->assertStringContainsString('alt="a&quot;b"', $out);
	}

	public function testUnorderedListAfterParagraphExact(): void
	{
		$out = $this->r->render("para\n- a");
		$this->assertSame("<p>para</p>\n<ul>\n<li>a</li>\n</ul>", $out);
	}

	public function testWholeDocumentXssPayload(): void
	{
		// combined payload: every escape surface at once
		$md = "# <script>\n"
			. "- <img onerror=x>\n"
			. "- [j](javascript:1)\n"
			. "> <svg onload=x>\n"
			. "```\n<iframe>\n```\n"
			. '![m](https://ok/1.png) "end"';
		$out = $this->r->render($md, true);
		$this->assertStringNotContainsString('<script>', $out);
		$this->assertStringNotContainsString('<iframe>', $out);
		$this->assertStringNotContainsString('<svg', $out);
		$this->assertStringNotContainsString('href="javascript:', $out);
		$this->assertStringNotContainsString('src="javascript:', $out);
		// produced markup is only the supported subset
		preg_match_all('/<(\/?)([a-z0-9]+)[ >]/', $out, $m);
		$allowed = ['p', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote', 'hr', 'pre', 'code', 'strong', 'em', 'a', 'img'];
		foreach ($m[2] as $tag) {
			$this->assertContains($tag, $allowed, "unexpected tag <{$tag}> in output");
		}
	}

	// ── mutant killers: anchors, indices, flags, edge states ─────

	public function testHeadingLevelsExact(): void
	{
		// # → h2 … #### → h4 offset arithmetic must be exact
		$this->assertSame('<h2>x</h2>', $this->r->render('# x'));
		$this->assertSame('<h3>x</h3>', $this->r->render('## x'));
		$this->assertSame('<h4>x</h4>', $this->r->render('### x'));
		$this->assertSame('<h4>x</h4>', $this->r->render('#### x'));
	}

	public function testMidLineFenceIsParagraphNotCode(): void
	{
		// ^ anchor: a fence mid-line must not switch into code mode
		$out = $this->r->render('text```more\nnext line');
		$this->assertStringNotContainsString('<pre>', $out);
		$this->assertStringContainsString('next line', $out); // not swallowed into a code buffer
	}

	public function testBlockquoteContentStripsMarker(): void
	{
		$this->assertSame('<blockquote>hello</blockquote>', $this->r->render('> hello'));
		$this->assertSame('<blockquote>hello</blockquote>', $this->r->render('>hello'));
	}

	public function testUnclosedFenceWithContentFlushesAtEof(): void
	{
		$this->assertSame('<pre><code>never closed</code></pre>', $this->r->render("```\nnever closed"));
	}

	public function testLoneUnclosedFenceEmitsNothing(): void
	{
		// $inCode && $codeBuf !== [] — an empty unclosed fence is not a block
		$this->assertSame('', $this->r->render('```'));
	}

	public function testCodeEscapesBothQuoteTypes(): void
	{
		// ENT_QUOTES | ENT_SUBSTITUTE — flag mutation drops ' escaping
		$out = $this->r->render("```\nit's \"fine\"\n```");
		$this->assertStringContainsString('&#039;', $out);
		$this->assertStringContainsString('&quot;', $out);
	}

	public function testLinkAttributesExact(): void
	{
		// rel + target are part of the safe-link contract; text is $m[1]
		$this->assertSame(
			'<p><a href="https://example.com/x" rel="noopener noreferrer" target="_blank">click</a></p>',
			$this->r->render('[click](https://example.com/x)')
		);
	}

	public function testPipeTableRendersAsAccessibleTable(): void
	{
		$out = $this->r->render("| Name | Score |\n| --- | --- |\n| Ada | **5** |");
		$this->assertStringContainsString('<table><thead><tr><th scope="col">Name</th><th scope="col">Score</th></tr></thead>', $out);
		$this->assertStringContainsString('<td>Ada</td><td><strong>5</strong></td>', $out);
	}

	public function testNextcloudImageUsesNumericFilePreviewAndEscapedAlt(): void
	{
		$out = $this->r->render('![a <b>](nc:file/42)');
		$this->assertStringContainsString('data-nc-file-id="42"', $out);
		$this->assertStringContainsString('alt="a &lt;b&gt;"', $out);
		$this->assertStringNotContainsString('<b>', $out);
	}

	public function testNextcloudVideoHasControlsAndFallbackLink(): void
	{
		$out = $this->r->render('[video: safety demo](nc:file/43)');
		$this->assertStringContainsString('<video controls preload="metadata"', $out);
		$this->assertStringContainsString('data-nc-file-id="43"', $out);
		$this->assertStringContainsString('>safety demo</a></video>', $out);
	}

	public function testMarkdownEscapesAreNotRenderedAsLiteralBackslashes(): void
	{
		$this->assertSame('<p>a*b</p>', $this->r->render('a\\*b'));
	}
}
