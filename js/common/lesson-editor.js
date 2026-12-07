/*
 * LearnCheck dual-mode lesson editor (canonical markdown storage).
 * No CDN and no framework dependency: markdown is parsed into a small block
 * model, rich mode edits a sanitized projection, and every save serializes
 * back to markdown. Unsupported markdown/raw fragments are preserved in
 * locked blocks; deleting or corrupting one blocks the rich save with a
 * markdown correction path instead of silently dropping content.
 */
(function (root, factory) {
	var api = factory();
	if (typeof module === 'object' && module.exports) module.exports = api;
	root.LRCLessonEditor = api;
}(typeof window !== 'undefined' ? window : globalThis, function () {
	'use strict';

	function normalizeNewlines(text) {
		return String(text || '').replace(/\r\n?/g, '\n');
	}

	function isTableStart(lines, i) {
		return i + 1 < lines.length && lines[i].indexOf('|') !== -1 && /^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/.test(lines[i + 1]);
	}
	function isSpecialStart(lines, i) {
		var line = lines[i] || '';
		return /^#{1,6}\s/.test(line) || /^```/.test(line) || /^\s*([-*+]|\d+\.)\s+/.test(line) || /^\s*>\s?/.test(line) || /^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(line) || /^\s*</.test(line) || isTableStart(lines, i);
	}
	function splitTableRow(line) {
		var s = line.trim();
		if (s.charAt(0) === '|') s = s.slice(1);
		if (s.charAt(s.length - 1) === '|') s = s.slice(0, -1);
		return s.split('|').map(function (cell) { return cell.trim(); });
	}

	function parseMarkdown(markdown) {
		var lines = normalizeNewlines(markdown).split('\n');
		var blocks = [];
		var i = 0;
		function pushRaw(text) {
			if (text.trim() !== '') blocks.push({ type: 'raw', text: text.replace(/\n+$/g, '') });
		}
		while (i < lines.length) {
			if (/^\s*$/.test(lines[i])) { i++; continue; }
			var line = lines[i];
			var m;
			if ((m = line.match(/^(#{1,6})\s+(.*)$/))) {
				blocks.push({ type: 'heading', level: m[1].length, text: m[2].trim() });
				i++; continue;
			}
			if (/^```/.test(line)) {
				var fence = line.trim();
				var lang = fence.length > 3 ? fence.slice(3).trim() : '';
				var code = [];
				i++;
				while (i < lines.length && !/^```\s*$/.test(lines[i])) { code.push(lines[i]); i++; }
				if (i < lines.length) i++;
				blocks.push({ type: 'code', language: lang, text: code.join('\n') });
				continue;
			}
			if (isTableStart(lines, i)) {
				var rows = [];
				while (i < lines.length && lines[i].indexOf('|') !== -1 && lines[i].trim() !== '') {
					if (!/^\s*\|?\s*:?-{3,}:?/.test(lines[i])) rows.push(splitTableRow(lines[i]));
					i++;
				}
				blocks.push({ type: 'table', rows: rows });
				continue;
			}
			if ((m = line.match(/^\s*([-*+]|\d+\.)\s+/))) {
				var ordered = /\d/.test(m[1]);
				var items = [];
				while (i < lines.length && (m = lines[i].match(/^\s*([-*+]|\d+\.)\s+(.*)$/))) {
					items.push(m[2]); i++;
				}
				blocks.push({ type: 'list', ordered: ordered, items: items });
				continue;
			}
			if (/^\s*>\s?/.test(line)) {
				var quote = [];
				while (i < lines.length && /^\s*>\s?/.test(lines[i])) {
					quote.push(lines[i].replace(/^\s*>\s?/, '')); i++;
				}
				blocks.push({ type: 'quote', text: quote.join('\n') });
				continue;
			}
			if (/^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
				blocks.push({ type: 'hr' }); i++; continue;
			}
			if (/^\s*</.test(line)) {
				var raw = [];
				while (i < lines.length && lines[i].trim() !== '') { raw.push(lines[i]); i++; }
				pushRaw(raw.join('\n'));
				continue;
			}
			var para = [];
			while (i < lines.length && lines[i].trim() !== '' && !isSpecialStart(lines, i)) {
				para.push(lines[i]); i++;
			}
			if (para.length) blocks.push({ type: 'paragraph', text: para.join('\n') });
			else { pushRaw(line); i++; }
		}
		return blocks;
	}

	function blocksToMarkdown(blocks) {
		var out = [];
		(blocks || []).forEach(function (b) {
			if (b.type === 'paragraph') out.push(b.text);
			else if (b.type === 'heading') out.push(new Array(Math.max(1, Math.min(6, b.level || 1)) + 1).join('#') + ' ' + b.text);
			else if (b.type === 'list') out.push((b.items || []).map(function (item, ix) { return (b.ordered ? String(ix + 1) + '.' : '-') + ' ' + item; }).join('\n'));
			else if (b.type === 'quote') out.push(String(b.text || '').split('\n').map(function (line) { return '> ' + line; }).join('\n'));
			else if (b.type === 'code') out.push('```' + (b.language || '') + '\n' + b.text + '\n```');
			else if (b.type === 'table') {
				var rows = b.rows || [];
				if (rows.length) {
					var width = rows[0].length;
					out.push('| ' + rows[0].join(' | ') + ' |\n| ' + new Array(width + 1).join(' --- |').trim() + '\n' + rows.slice(1).map(function (row) { return '| ' + row.join(' | ') + ' |'; }).join('\n'));
				}
			} else if (b.type === 'hr') out.push('---');
			else if (b.type === 'raw') out.push(b.text);
		});
		return out.filter(function (part) { return part !== ''; }).join('\n\n') + (out.length ? '\n' : '');
	}

	function generateAppUrl(path) {
		return typeof window !== 'undefined' && window.OC && OC.generateUrl ? OC.generateUrl(path) : path;
	}

	function mediaFileUrl(id) {
		return generateAppUrl('/apps/learncheck/api/v1/media/file/' + encodeURIComponent(String(id)));
	}

	function escapeHtml(s) {
		return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
		});
	}
	function escapeMarkdownText(s) {
		return String(s == null ? '' : s).replace(/([\\`*_[\]()!|])/g, '\\$1');
	}
	function inlineMarkdownToHtml(raw) {
		var s = escapeHtml(raw);
		s = s.replace(/`([^`\n]+)`/g, '<code>$1</code>');
		s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
		s = s.replace(/(^|[^*])\*([^*\n]+)\*(?!\*)/g, '$1<em>$2</em>');
		s = s.replace(/!\[([^\]]*)\]\((nc:file\/(\d+))\)/g, function (_, alt, src, id) {
			return '<img data-md-src="' + src + '" data-nc-file-id="' + id + '" src="' + mediaFileUrl(id) + '" alt="' + alt + '">';
		});
		s = s.replace(/!\[([^\]]*)\]\((https?:\/\/[^\s)]+)\)/g, '<img data-md-src="$2" src="$2" alt="$1">');
		s = s.replace(/\[(video|audio)(?::\s*([^\]]+))?\]\((nc:file\/(\d+))\)/gi, function (_, kind, label, src, id) {
			var text = label || kind;
			return '<' + kind.toLowerCase() + ' controls="controls" data-md-src="' + src + '" data-md-label="' + escapeHtml(text) + '" src="' + mediaFileUrl(id) + '">' + escapeHtml(text) + '</' + kind.toLowerCase() + '>';
		});
		s = s.replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a data-md-src="$2" href="$2" target="_blank" rel="noopener noreferrer">$1</a>');
		s = s.replace(/\\([\\`*_[\]()!|])/g, '$1');
		return s;
	}
	function nodeInlineMarkdown(node) {
		var out = '';
		Array.prototype.forEach.call(node.childNodes || [], function (child) {
			if (child.nodeType === 3) { out += escapeMarkdownText(child.nodeValue); return; }
			if (child.nodeType !== 1) return;
			var tag = child.tagName.toLowerCase();
			if (tag === 'script' || tag === 'style' || tag === 'iframe' || tag === 'object' || tag === 'embed') return;
			var inner = nodeInlineMarkdown(child);
			if (tag === 'strong' || tag === 'b') out += '**' + inner + '**';
			else if (tag === 'em' || tag === 'i') out += '*' + inner + '*';
			else if (tag === 'code') out += '`' + String(child.textContent || '').replace(/`/g, '\\`') + '`';
			else if (tag === 'br') out += '\n';
			else if (tag === 'img') {
				var src = child.getAttribute('data-md-src') || child.getAttribute('src') || '';
				out += '!' + '[' + String(child.getAttribute('alt') || '').replace(/[\[\]]/g, '') + '](' + src + ')';
			} else if (tag === 'video' || tag === 'audio') {
				var msrc = child.getAttribute('data-md-src') || child.getAttribute('src') || '';
				var label = child.getAttribute('data-md-label') || tag;
				out += '[' + tag + (label && label !== tag ? ': ' + label : '') + '](' + msrc + ')';
			} else if (tag === 'a') {
				var href = child.getAttribute('data-md-src') || child.getAttribute('href') || '';
				out += '[' + (inner || href) + '](' + href + ')';
			} else out += inner;
		});
		return out;
	}

	function htmlToMarkdown(html) {
		if (typeof DOMParser === 'undefined') return String(html || '').replace(/<[^>]*>/g, '');
		var doc = new DOMParser().parseFromString(String(html || ''), 'text/html');
		var chunks = [];
		function blockText(n) { return nodeInlineMarkdown(n).replace(/\s+\n/g, '\n').trim(); }
		Array.prototype.forEach.call(doc.body.childNodes, function (n) {
			if (n.nodeType === 3) { if (n.nodeValue.trim()) chunks.push(escapeMarkdownText(n.nodeValue.trim())); return; }
			if (n.nodeType !== 1) return;
			var tag = n.tagName.toLowerCase();
			if (tag === 'script' || tag === 'style' || tag === 'iframe' || tag === 'object' || tag === 'embed') return;
			if (/^h[1-6]$/.test(tag)) chunks.push(new Array(parseInt(tag.slice(1), 10) + 1).join('#') + ' ' + blockText(n));
			else if (tag === 'ul' || tag === 'ol') {
				var items = [];
				Array.prototype.forEach.call(n.querySelectorAll(':scope > li'), function (li, ix) {
					items.push((tag === 'ol' ? String(ix + 1) + '.' : '-') + ' ' + blockText(li));
				});
				if (items.length) chunks.push(items.join('\n'));
			} else if (tag === 'blockquote') chunks.push(blockText(n).split('\n').map(function (x) { return '> ' + x; }).join('\n'));
			else if (tag === 'pre') chunks.push('```\n' + (n.textContent || '').replace(/\n+$/g, '') + '\n```');
			else if (tag === 'table') {
				var rows = [];
				Array.prototype.forEach.call(n.querySelectorAll('tr'), function (tr) {
					var row = [];
					Array.prototype.forEach.call(tr.children, function (td) { row.push(blockText(td).replace(/\|/g, '\\|')); });
					if (row.length) rows.push(row);
				});
				if (rows.length) chunks.push(blocksToMarkdown([{ type: 'table', rows: rows }]).trim());
			} else if (tag === 'hr') chunks.push('---');
			else {
				var txt = blockText(n);
				if (txt) chunks.push(txt);
			}
		});
		return chunks.join('\n\n');
	}

	function markdownFragmentToHtml(markdown) {
		var blocks = parseMarkdown(markdown);
		var html = [];
		blocks.forEach(function (b) {
			if (b.type === 'paragraph') html.push('<p>' + inlineMarkdownToHtml(b.text) + '</p>');
			else if (b.type === 'heading') html.push('<h' + Math.min(6, b.level + 1) + '>' + inlineMarkdownToHtml(b.text) + '</h' + Math.min(6, b.level + 1) + '>');
			else if (b.type === 'list') html.push('<' + (b.ordered ? 'ol' : 'ul') + '>' + b.items.map(function (item) { return '<li>' + inlineMarkdownToHtml(item) + '</li>'; }).join('') + '</' + (b.ordered ? 'ol' : 'ul') + '>');
			else if (b.type === 'quote') html.push('<blockquote>' + inlineMarkdownToHtml(b.text).replace(/\n/g, '<br>') + '</blockquote>');
			else if (b.type === 'code') html.push('<pre><code>' + escapeHtml(b.text) + '</code></pre>');
			else if (b.type === 'hr') html.push('<hr>');
			else if (b.type === 'table' && b.rows.length) {
				html.push('<table><tbody>' + b.rows.map(function (row) { return '<tr>' + row.map(function (cell) { return '<td>' + inlineMarkdownToHtml(cell) + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table>');
			} else if (b.type === 'raw') html.push('<pre>' + escapeHtml(b.text) + '</pre>');
		});
		return html.join('');
	}

	function create(options) {
		var documentRef = rootDocument();
		function rootDocument() { return options.document || (typeof document !== 'undefined' ? document : null); }
		if (!documentRef) throw new Error('document required');
		var t = options.t || function (s) { return s; };
		var host = options.host;
		var mode = options.mode === 'markdown' ? 'markdown' : 'rich';
		var originalMarkdown = normalizeNewlines(options.markdown || '');
		var originalRaw = parseMarkdown(originalMarkdown).filter(function (b) { return b.type === 'raw'; }).map(function (b) { return b.text; });
		var richInitialized = false;
		var root = documentRef.createElement('div');
		root.className = 'lrc-lesson-editor';
		root.setAttribute('data-editor-mode', mode);

		var switcher = documentRef.createElement('div');
		switcher.className = 'lrc-lesson-editor__switch';
		switcher.setAttribute('role', 'radiogroup');
		switcher.setAttribute('aria-label', t('Editor mode'));
		var richInput = documentRef.createElement('input');
		richInput.type = 'radio'; richInput.name = 'lrc-lesson-editor-mode-' + Math.random().toString(36).slice(2); richInput.value = 'rich'; richInput.id = richInput.name + '-rich';
		var mdInput = richInput.cloneNode(false);
		mdInput.value = 'markdown'; mdInput.id = richInput.name + '-markdown'; mdInput.name = richInput.name;
		richInput.checked = mode === 'rich'; mdInput.checked = mode === 'markdown';
		switcher.appendChild(richInput);
		switcher.appendChild(labelFor(richInput, t('Rich text')));
		switcher.appendChild(mdInput);
		switcher.appendChild(labelFor(mdInput, t('Markdown')));
		root.appendChild(switcher);
		function labelFor(input, text) {
			var label = documentRef.createElement('label');
			label.setAttribute('for', input.id); label.className = 'lrc-label--inline'; label.textContent = text;
			return label;
		}

		var toolbar = documentRef.createElement('div');
		toolbar.className = 'lrc-lesson-editor__toolbar';
		var commands = [
			['bold', t('Bold')], ['italic', t('Italic')], ['insertUnorderedList', t('List')], ['insertOrderedList', t('Numbered list')],
			['h2', t('Heading')], ['blockquote', t('Quote')], ['code', t('Code')], ['link', t('Link')], ['table', t('Table')], ['media', t('Media')]
		];
		commands.forEach(function (pair) {
			var b = documentRef.createElement('button');
			b.type = 'button'; b.className = 'lrc-btn lrc-btn--ghost lrc-btn--small'; b.textContent = pair[1]; b.setAttribute('data-editor-command', pair[0]);
			toolbar.appendChild(b);
		});
		root.appendChild(toolbar);
		var linkRow = documentRef.createElement('div');
		linkRow.className = 'lrc-lesson-editor__linkrow'; linkRow.hidden = true;
		var linkInput = documentRef.createElement('input');
		linkInput.type = 'url'; linkInput.className = 'lrc-input'; linkInput.id = richInput.name + '-link'; linkInput.placeholder = 'https://';
		var linkApply = documentRef.createElement('button');
		linkApply.type = 'button'; linkApply.className = 'lrc-btn lrc-btn--secondary lrc-btn--small'; linkApply.textContent = t('Apply link');
		linkRow.appendChild(labelFor(linkInput, t('Link URL'))); linkRow.appendChild(linkInput); linkRow.appendChild(linkApply);
		root.appendChild(linkRow);

		var mediaPanel = documentRef.createElement('div');
		mediaPanel.className = 'lrc-lesson-editor__media'; mediaPanel.hidden = true;
		var altInput = documentRef.createElement('input');
		altInput.type = 'text'; altInput.className = 'lrc-input'; altInput.id = richInput.name + '-alt'; altInput.maxLength = 500;
		var transcriptInput = documentRef.createElement('textarea');
		transcriptInput.className = 'lrc-input'; transcriptInput.rows = 2; transcriptInput.id = richInput.name + '-transcript';
		var pick = documentRef.createElement('button');
		pick.type = 'button'; pick.className = 'lrc-btn lrc-btn--secondary lrc-btn--small'; pick.textContent = t('Choose from Nextcloud Files');
		mediaPanel.appendChild(labelFor(altInput, t('Alt text / accessible label')));
		mediaPanel.appendChild(altInput);
		mediaPanel.appendChild(labelFor(transcriptInput, t('Transcript for audio or video')));
		mediaPanel.appendChild(transcriptInput);
		mediaPanel.appendChild(pick);
		root.appendChild(mediaPanel);

		var rich = documentRef.createElement('div');
		rich.className = 'lrc-lesson-editor__rich lrc-input';
		rich.contentEditable = 'true';
		rich.setAttribute('role', 'textbox');
		rich.setAttribute('aria-multiline', 'true');
		rich.setAttribute('aria-label', t('Lesson content'));
		var textarea = documentRef.createElement('textarea');
		textarea.className = 'lrc-input lrc-lesson-editor__markdown';
		textarea.rows = 14;
		textarea.maxLength = 1048576;
		textarea.setAttribute('aria-label', t('Lesson markdown'));
		textarea.value = originalMarkdown;
		var notice = documentRef.createElement('div');
		notice.className = 'lrc-field-hint'; notice.setAttribute('aria-live', 'polite');
		root.appendChild(rich); root.appendChild(textarea); root.appendChild(notice);
		host.appendChild(root);

		function renderRich(markdown) {
			rich.textContent = '';
			parseMarkdown(markdown).forEach(function (b) {
				var n;
				if (b.type === 'raw') {
					n = documentRef.createElement('div');
					n.className = 'lrc-lesson-editor__raw'; n.contentEditable = 'false'; n.setAttribute('data-lrc-raw', b.text);
					var pre = documentRef.createElement('pre'); pre.textContent = b.text; n.appendChild(pre);
				} else {
					var tmp = documentRef.createElement('div');
					tmp.innerHTML = markdownFragmentToHtml(blocksToMarkdown([b]));
					n = tmp.firstElementChild || documentRef.createElement('p');
				}
				rich.appendChild(n);
			});
			// contenteditable cannot place a caret after a protected/raw or table
			// terminal block. The trailing visual caret paragraph is ignored by
			// collectRich() while empty, so canonical markdown is unchanged.
			var caret = documentRef.createElement('p');
			caret.appendChild(documentRef.createElement('br'));
			rich.appendChild(caret);
		}
		function collectRich() {
			var blocks = [];
			var raws = [];
			Array.prototype.forEach.call(rich.childNodes, function (n) {
				if (n.nodeType !== 1) return;
				if (n.hasAttribute('data-lrc-raw')) {
					var rawText = n.getAttribute('data-lrc-raw') || '';
					blocks.push({ type: 'raw', text: rawText }); raws.push(rawText); return;
				}
				var tag = n.tagName.toLowerCase();
				if (/^h[1-6]$/.test(tag)) blocks.push({ type: 'heading', level: Math.max(1, parseInt(tag.slice(1), 10) - 1), text: nodeInlineMarkdown(n).trim() });
				else if (tag === 'ul' || tag === 'ol') {
					var items = [];
					Array.prototype.forEach.call(n.children, function (li) { if (li.tagName && li.tagName.toLowerCase() === 'li') items.push(nodeInlineMarkdown(li).trim()); });
					blocks.push({ type: 'list', ordered: tag === 'ol', items: items });
				} else if (tag === 'blockquote') blocks.push({ type: 'quote', text: nodeInlineMarkdown(n).trim() });
				else if (tag === 'pre') blocks.push({ type: 'code', language: '', text: n.textContent.replace(/\n+$/g, '') });
				else if (tag === 'table') {
					var rows = [];
					Array.prototype.forEach.call(n.querySelectorAll('tr'), function (tr) {
						var row = [];
						Array.prototype.forEach.call(tr.children, function (td) { row.push(nodeInlineMarkdown(td).trim()); });
						if (row.length) rows.push(row);
					});
					blocks.push({ type: 'table', rows: rows });
				} else if (tag === 'hr') blocks.push({ type: 'hr' });
				else {
					var txt = nodeInlineMarkdown(n).trim();
					if (txt) blocks.push({ type: 'paragraph', text: txt });
				}
			});
			var missing = originalRaw.filter(function (raw) { return raws.indexOf(raw) === -1; });
			if (missing.length) {
				return { error: 'raw_deleted', missing: missing };
			}
			return { markdown: blocksToMarkdown(blocks), rawCount: raws.length };
		}
		function syncMode() {
			var nextMode = mdInput.checked ? 'markdown' : 'rich';
			if (nextMode === 'markdown' && mode === 'rich' && richInitialized) {
				var result = collectRich();
				if (!result.error) textarea.value = result.markdown;
			}
			mode = nextMode;
			root.setAttribute('data-editor-mode', mode);
			rich.hidden = mode !== 'rich'; toolbar.hidden = mode !== 'rich'; linkRow.hidden = true; mediaPanel.hidden = true;
			textarea.hidden = mode !== 'markdown';
			if (mode === 'rich') {
				renderRich(textarea.value);
				richInitialized = true;
				if (originalRaw.length) notice.textContent = t('Some advanced markdown is protected in locked blocks. Use Markdown mode to edit it.');
			}
		}
		richInput.addEventListener('change', syncMode);
		mdInput.addEventListener('change', syncMode);

		function insertHtmlAtCursor(html) {
			rich.focus();
			if (documentRef.queryCommandSupported && documentRef.queryCommandSupported('insertHTML')) {
				documentRef.execCommand('insertHTML', false, html);
			} else {
				var tmp = documentRef.createElement('div'); tmp.innerHTML = html;
				var sel = documentRef.defaultView && documentRef.defaultView.getSelection ? documentRef.defaultView.getSelection() : null;
				if (sel && sel.rangeCount) {
					var range = sel.getRangeAt(0); range.deleteContents();
					var frag = documentRef.createDocumentFragment();
					Array.prototype.slice.call(tmp.childNodes).forEach(function (n) { frag.appendChild(n); });
					range.insertNode(frag);
				} else Array.prototype.slice.call(tmp.childNodes).forEach(function (n) { rich.appendChild(n); });
			}
		}
		toolbar.addEventListener('click', function (ev) {
			var btn = ev.target.closest ? ev.target.closest('[data-editor-command]') : null;
			if (!btn) return;
			ev.preventDefault();
			var cmd = btn.getAttribute('data-editor-command');
			if (cmd === 'link') { linkRow.hidden = !linkRow.hidden; linkInput.focus(); return; }
			if (cmd === 'media') { mediaPanel.hidden = !mediaPanel.hidden; altInput.focus(); return; }
			if (cmd === 'table') {
				insertHtmlAtCursor('<table><tbody><tr><td>' + escapeHtml(t('Header')) + '</td><td></td></tr><tr><td></td><td></td></tr></tbody></table><p><br></p>');
				return;
			}
			if (cmd === 'code') { insertHtmlAtCursor('<pre><code>' + escapeHtml(t('Code')) + '</code></pre><p><br></p>'); return; }
			rich.focus();
			if (cmd === 'h2' || cmd === 'blockquote') documentRef.execCommand('formatBlock', false, cmd);
			else documentRef.execCommand(cmd, false, null);
		});
		linkApply.addEventListener('click', function () {
			var url = linkInput.value.trim();
			if (!/^https:\/\//i.test(url) && !/^http:\/\//i.test(url)) {
				notice.textContent = t('Use an http or https link.');
				linkInput.focus(); return;
			}
			insertHtmlAtCursor('<a href="' + escapeHtml(url) + '" data-md-src="' + escapeHtml(url) + '">' + escapeHtml(url) + '</a>');
			linkRow.hidden = true; linkInput.value = '';
		});
		pick.addEventListener('click', function () {
			if (!options.pickMedia) { notice.textContent = t('The Nextcloud file picker is unavailable. Use Markdown mode or reload the page.'); return; }
			pick.disabled = true;
			options.pickMedia({ alt: altInput.value.trim(), transcript: transcriptInput.value.trim() }).then(function (media) {
				var src = 'nc:file/' + media.file_id;
				var alt = (media.alt_text || altInput.value.trim() || t('Media')).replace(/[\[\]]/g, '');
				if (/^video\//.test(media.mime || '')) insertHtmlAtCursor('<video controls="controls" data-md-src="' + src + '" data-md-label="' + escapeHtml(alt) + '" src="' + mediaFileUrl(media.file_id) + '">' + escapeHtml(alt) + '</video>');
				else if (/^audio\//.test(media.mime || '')) insertHtmlAtCursor('<audio controls="controls" data-md-src="' + src + '" data-md-label="' + escapeHtml(alt) + '" src="' + mediaFileUrl(media.file_id) + '">' + escapeHtml(alt) + '</audio>');
				else insertHtmlAtCursor('<img data-md-src="' + src + '" data-nc-file-id="' + media.file_id + '" src="' + mediaFileUrl(media.file_id) + '" alt="' + escapeHtml(alt) + '">');
				mediaPanel.hidden = true;
			}).catch(function (e) {
				if (e && e.message !== 'cancelled') notice.textContent = e && e.message ? e.message : t('Media could not be added.');
			}).finally(function () { pick.disabled = false; });
		});
		rich.addEventListener('paste', function (ev) {
			if (!ev.clipboardData) return;
			ev.preventDefault();
			var html = ev.clipboardData.getData('text/html');
			var text = ev.clipboardData.getData('text/plain');
			var markdown = html ? htmlToMarkdown(html) : normalizeNewlines(text);
			insertHtmlAtCursor(markdownFragmentToHtml(markdown));
			notice.textContent = t('Pasted content was sanitized to supported lesson formatting.');
		});

		syncMode();
		if (mode === 'rich') renderRich(originalMarkdown); else { rich.hidden = true; toolbar.hidden = true; textarea.hidden = false; }
		return {
			node: root,
			getMode: function () { return mode; },
			getMarkdown: function () {
				if (mode === 'markdown') return { markdown: textarea.value };
				return collectRich();
			},
			setMode: function (next) {
				if (next === 'markdown') { mdInput.checked = true; richInput.checked = false; }
				else { richInput.checked = true; mdInput.checked = false; }
				syncMode();
			},
			focus: function () { (mode === 'markdown' ? textarea : rich).focus(); }
		};
	}

	return {
		parseMarkdown: parseMarkdown,
		blocksToMarkdown: blocksToMarkdown,
		htmlToMarkdown: htmlToMarkdown,
		inlineMarkdownToHtml: inlineMarkdownToHtml,
		create: create
	};
}));
