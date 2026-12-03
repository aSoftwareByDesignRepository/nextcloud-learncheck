(function () {
	'use strict';
	if (!window.LRC) return;
	var t = LRC.t, el = LRC.el;

	var wallet = document.getElementById('lrc-cert-wallet');
	if (!wallet) return;

	/* ---------- export actions (transcript CSV + GDPR JSON) ---------- */

	function wireDownload(btnId, path, filename) {
		var btn = document.getElementById(btnId);
		if (!btn) return;
		btn.addEventListener('click', function () {
			btn.disabled = true;
			LRC.download(path).then(function (blob) {
				LRC.saveBlob(blob, filename);
				LRC.toast(t('Download started'));
			}).catch(function (e) {
				LRC.handleError(e);
			}).then(function () {
				btn.disabled = false;
			});
		});
	}
	wireDownload('lrc-cert-transcript-csv', '/me/transcript.csv', 'learncheck-transcript.csv');
	wireDownload('lrc-cert-gdpr-export', '/me/export', 'learncheck-gdpr-export.json');

	/* ---------- copy helper ---------- */

	function copyText(text, done) {
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, function () { legacyCopy(text, done); });
			return;
		}
		legacyCopy(text, done);
	}

	function legacyCopy(text, done) {
		var ta = el('textarea', { style: 'position:fixed;inset-inline-start:-9999px;top:0' }, [text]);
		document.body.appendChild(ta);
		ta.select();
		try { document.execCommand('copy'); done(); } catch (e) { /* clipboard unavailable */ }
		ta.remove();
	}

	/* ---------- states ---------- */

	function renderState(kind, title, text, retry) {
		wallet.textContent = '';
		var box = el('div', { class: 'lrc-empty-state' + (kind === 'error' ? ' lrc-empty-state--error' : ''), role: kind === 'error' ? 'alert' : 'status' }, [
			el('p', { class: 'lrc-empty-state__title', text: title }),
			el('p', { class: 'lrc-empty-state__text', text: text })
		]);
		if (retry) {
			var btn = el('button', { type: 'button', class: 'lrc-btn lrc-btn--secondary', text: t('Retry') });
			btn.addEventListener('click', load);
			box.appendChild(btn);
		}
		wallet.appendChild(box);
	}

	/* ---------- wallet ---------- */

	function certCard(c) {
		var title = c.course_title || t('Course certificate');
		var children = [el('h2', { class: 'lrc-section-title', text: title })];

		var meta = el('p', { class: 'lrc-muted' }, [
			c.cert_id + ' · ' + t('Issued') + ': ' + LRC.fmtDate(c.issued_at)
		]);
		children.push(meta);

		var badges = el('p', { class: 'lrc-btn-row' });
		if (c.valid_until) {
			badges.appendChild(c.expired
				? LRC.badge('danger', t('Expired') + ' ' + LRC.fmtDate(c.valid_until))
				: LRC.badge('info', t('Valid until') + ' ' + LRC.fmtDate(c.valid_until)));
		} else {
			badges.appendChild(LRC.badge('success', t('No expiry')));
		}
		if (c.signature_valid === true) {
			badges.appendChild(LRC.badge('success', t('Signature valid')));
		} else if (c.signature_valid === false) {
			badges.appendChild(LRC.badge('warn', t('Signature invalid')));
		}
		children.push(badges);

		var actions = el('div', { class: 'lrc-btn-row' });
		if (c.pdf_url) {
			actions.appendChild(el('a', {
				class: 'lrc-btn lrc-btn--primary', href: c.pdf_url
			}, [t('Download PDF')]));
		}
		if (c.verify_url) {
			var copyBtn = el('button', { type: 'button', class: 'lrc-btn lrc-btn--secondary', text: t('Copy verification link') });
			copyBtn.addEventListener('click', function () {
				copyText(c.verify_url, function () {
					copyBtn.textContent = t('Copied');
					window.setTimeout(function () { copyBtn.textContent = t('Copy verification link'); }, 2000);
				});
			});
			actions.appendChild(copyBtn);
			actions.appendChild(el('a', {
				class: 'lrc-btn lrc-btn--secondary', href: c.verify_url,
				target: '_blank', rel: 'noopener noreferrer'
			}, [
				t('Open verification page'),
				el('span', { class: 'lrc-sr-only lrc-new-tab', text: t('(opens in a new tab)') })
			]));
		}
		children.push(actions);
		return el('div', { class: 'lrc-card' }, children);
	}

	function renderWallet(certs) {
		wallet.textContent = '';
		if (!certs.length) {
			renderState(
				'empty',
				t('No certificates yet'),
				t('Complete a course with a certificate track and your signed certificates will appear here.'),
				false
			);
			return;
		}
		var grid = el('div', { class: 'lrc-card-grid' });
		certs.forEach(function (c) { grid.appendChild(certCard(c)); });
		wallet.appendChild(grid);
	}

	function load() {
		wallet.textContent = '';
		wallet.appendChild(el('div', { class: 'lrc-card' }, [
			el('p', { class: 'lrc-loading', role: 'status', text: t('Loading…') })
		]));
		LRC.api('/me/certificates').then(function (r) {
			renderWallet(r.certificates || []);
		}).catch(function (e) {
			renderState('error', t('Certificates could not be loaded'), (e && e.message) || t('Unexpected error'), true);
		});
	}

	load();
})();
