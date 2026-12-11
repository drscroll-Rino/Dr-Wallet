/**
 * Dr Wallet - My Account helpers (plain script, no dependencies).
 * "Copy" next to a gift code: clipboard API, or select + execCommand where it is not available (plain http).
 */
(function () {
	'use strict';
	function copy(btn) {
		var text = btn.getAttribute('data-drw-copy') || '';
		var label = btn.getAttribute('data-drw-label') || btn.textContent;
		var done = function () {
			btn.setAttribute('data-drw-label', label);
			btn.textContent = btn.getAttribute('data-drw-copied') || label;
			btn.classList.add('is-copied');
			setTimeout(function () { btn.textContent = label; btn.classList.remove('is-copied'); }, 2000);
		};
		var fallback = function () {
			var input = btn.parentNode ? btn.parentNode.querySelector('input') : null;
			if (input) { input.focus(); input.select(); }
			try { if (document.execCommand('copy')) { done(); } } catch (e) { /* The code stays selected for Ctrl+C. */ }
		};
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(text).then(done, fallback);
		} else {
			fallback();
		}
	}
	document.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('[data-drw-copy]') : null;
		if (btn) { e.preventDefault(); copy(btn); }
	});
}());
