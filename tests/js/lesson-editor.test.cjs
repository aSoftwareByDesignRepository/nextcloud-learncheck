'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const editor = require('../../js/common/lesson-editor.js');

test('canonical markdown block round-trip preserves supported lesson constructs', () => {
	const markdown = '# Safety\n\nIntro **bold** and *em*.\n\n- one\n- two\n\n1. first\n2. second\n\n> remember\n\n```js\nif (a < b) run();\n```\n\n| Name | Score |\n| --- | --- |\n| Ada | 5 |\n\n![alt](nc:file/42)\n\n[video: demo](nc:file/43)\n';
	const roundTrip = editor.blocksToMarkdown(editor.parseMarkdown(markdown));
	for (const needle of ['# Safety', '**bold**', '- one', '1. first', '> remember', 'if (a < b) run();', '| Name | Score |', '![alt](nc:file/42)', '[video: demo](nc:file/43)']) {
		assert.match(roundTrip, new RegExp(needle.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
	}
});

test('unsupported raw HTML is preserved as a protected raw block', () => {
	const blocks = editor.parseMarkdown('Before\n\n<div class="legacy"><span>keep me</span></div>\n\nAfter\n');
	const raw = blocks.filter((block) => block.type === 'raw');
	assert.equal(raw.length, 1);
	assert.equal(raw[0].text, '<div class="legacy"><span>keep me</span></div>');
	assert.match(editor.blocksToMarkdown(blocks), /<div class="legacy"><span>keep me<\/span><\/div>/);
});

test('inline projection escapes HTML and keeps nc file embeds as data references', () => {
	const html = editor.inlineMarkdownToHtml('<script>alert(1)</script> ![a <b>](nc:file/42)');
	assert.match(html, /&lt;script&gt;/);
	assert.doesNotMatch(html, /<script>/);
	assert.match(html, /data-md-src="nc:file\/42"/);
	assert.match(html, /alt="a &lt;b&gt;"/);
});
