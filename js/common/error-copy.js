/**
 * §9.2 error-copy contract: server error_code → client sentence + recovery
 * action. Sentences are localized through the app catalog; EN is the source
 * string. Shared chrome stays register-neutral (no du/Sie) per OC-2.
 *
 * Scope: the attempt-lifecycle codes introduced by the Test-V2 slice. Codes
 * without an entry return null and the caller falls back to the server
 * message (pre-existing behavior for the older codes).
 */
window.LRCErrorCopy = (function () {
	function t(s) {
		return window.OC && window.OC.L10N ? window.OC.L10N.translate('learncheck', s) : s;
	}
	var MAP = {
		restart_limit: [
			'This module was restarted three times in the last 24 hours.',
			'The current attempt can be continued, or restarting tried again later.'
		],
		restart_not_allowed: [
			'An exam cannot be restarted.',
			'The exam continues; the timer is still running.'
		],
		attempt_closed: [
			'This attempt is already closed.',
			'The course shows where learning continues.'
		],
		preview_readonly: [
			'This is a preview and nothing is saved.',
			'Open the module normally to make progress.'
		]
	};
	return {
		describe: function (code) {
			var copy = MAP[code];
			if (!copy) return null;
			return { sentence: t(copy[0]), recovery: t(copy[1]) };
		}
	};
})();
