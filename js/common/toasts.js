(function () {
	'use strict';

	var DURATIONS = { success: 4000, warn: 5000, error: 7000 };

	function live(id, text) {
		var el = document.getElementById(id);
		if (el) {
			el.textContent = text;
		}
	}

	function ensureContainer() {
		var c = document.getElementById('lrc-toasts');
		if (!c) {
			c = document.createElement('div');
			c.id = 'lrc-toasts';
			c.className = 'lrc-toasts';
			document.body.appendChild(c);
		}
		return c;
	}

	/**
	 * Dedup on kind+text with timer reset: an identical toast already showing
	 * gets its dismiss timer reset instead of stacking a duplicate (rapid
	 * retries, repeated API failures).
	 */
	function show(kind, regionId, message) {
		live(regionId, message);
		var container = ensureContainer();
		var dedupKey = kind + '|' + String(message);
		var existing = typeof container.querySelectorAll === 'function'
			? container.querySelectorAll('.lrc-toast[data-lrc-toast-key]')
			: Array.prototype.slice.call(container.childNodes || []);
		for (var i = 0; i < existing.length; i++) {
			var prev = existing[i];
			var prevKey = typeof prev.getAttribute === 'function'
				? prev.getAttribute('data-lrc-toast-key')
				: prev._lrcToastKey;
			if (prevKey === dedupKey || prev._lrcToastKey === dedupKey) {
				if (prev._lrcDismissTimer) {
					window.clearTimeout(prev._lrcDismissTimer);
				}
				prev._lrcDismissTimer = window.setTimeout(function () {
					if (prev.parentNode) {
						prev.parentNode.removeChild(prev);
					}
				}, DURATIONS[kind]);
				return;
			}
		}
		var toast = document.createElement('div');
		toast.className = 'lrc-toast lrc-toast--' + kind;
		toast.setAttribute('role', kind === 'error' ? 'alert' : 'status');
		toast.setAttribute('data-lrc-toast-key', dedupKey);
		toast._lrcToastKey = dedupKey;
		var text = document.createElement('span');
		text.className = 'lrc-toast__text';
		text.textContent = String(message);
		var close = document.createElement('button');
		close.type = 'button';
		close.className = 'lrc-toast__close';
		close.setAttribute('aria-label', t('learncheck', 'Dismiss'));
		close.textContent = '✕';
		close.addEventListener('click', function () {
			if (toast._lrcDismissTimer) {
				window.clearTimeout(toast._lrcDismissTimer);
			}
			toast.remove();
		});
		toast.appendChild(text);
		if (kind === 'error') {
			// Family contract (_shared/app-feedback): error toasts offer a
			// "Report this problem" mailto next to the message.
			try {
				var feedback = window.SbdAppFeedback;
				if (feedback && typeof feedback.buildMailto === 'function') {
					var link = document.createElement('a');
					link.className = 'lrc-toast__feedback';
					link.href = feedback.buildMailto('problem', {});
					link.textContent = t('learncheck', 'Report this problem');
					toast.appendChild(link);
				}
			} catch (e) { /* never break the toast */ }
		}
		toast.appendChild(close);
		container.appendChild(toast);
		toast._lrcDismissTimer = window.setTimeout(function () {
			if (toast.parentNode) {
				toast.parentNode.removeChild(toast);
			}
		}, DURATIONS[kind]);
	}

	window.LRCToasts = {
		success: function (message) {
			show('success', 'lrc-live-region', message);
		},
		warn: function (message) {
			show('warn', 'lrc-live-region', message);
		},
		error: function (message) {
			show('error', 'lrc-alert-region', message);
		},
		// Back-compat aliases (contractcheck-era call sites).
		showSuccess: function (message) {
			show('success', 'lrc-live-region', message);
		},
		showError: function (message) {
			show('error', 'lrc-alert-region', message);
		}
	};
})();
