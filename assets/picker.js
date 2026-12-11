/**
 * Dr Wallet shared product picker (see includes/Admin/ProductPicker.php).
 * - "Applies to" shows only the pane of the chosen type.
 * - Picking a variable product opens a box with all its variations (no tick = the whole product); removing the product
 *   removes its box. Variations come from the dr_wallet_product_variations AJAX action; the text is set with
 *   textContent only.
 * - Repeated rows (groups, bundle products, sample cart) reveal the next hidden row on "Add".
 * Without JavaScript every pane stays as rendered and the server reads only the list of the chosen type.
 */
(function () {
	'use strict';

	var known = {};   // product id => variation list, or false when not variable.
	var pending = {}; // product id => [callbacks].

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text !== undefined) { e.textContent = text; }
		return e;
	}

	function closest(node, attr) {
		while (node && node !== document) {
			if (node.hasAttribute && node.hasAttribute(attr)) { return node; }
			node = node.parentNode;
		}
		return null;
	}

	function panes(picker) {
		var t = picker.querySelector('[data-drw-target]');
		if (!t) { return; }
		var opt = t.options[t.selectedIndex], pane = opt ? (opt.getAttribute('data-pane') || '') : '';
		[].forEach.call(picker.querySelectorAll('[data-drw-pane]'), function (row) {
			row.classList.toggle('drw-hidden', row.getAttribute('data-drw-pane') !== pane);
		});
	}

	function fetchVariations(picker, id, done) {
		if (Object.prototype.hasOwnProperty.call(known, id)) { done(known[id]); return; }
		if (pending[id]) { pending[id].push(done); return; }
		pending[id] = [done];
		var x = new XMLHttpRequest();
		x.open('GET', picker.getAttribute('data-ajax') + '?action=dr_wallet_product_variations&nonce=' + encodeURIComponent(picker.getAttribute('data-nonce')) + '&product_id=' + encodeURIComponent(id));
		x.onload = function () {
			var list = false;
			try {
				var r = JSON.parse(x.responseText);
				if (r && r.success && r.data && r.data.variable) { list = r.data.variations || []; }
			} catch (e) { list = false; }
			known[id] = list;
			var cbs = pending[id];
			delete pending[id];
			cbs.forEach(function (cb) { cb(list); });
		};
		x.onerror = function () {
			var cbs = pending[id];
			delete pending[id];
			cbs.forEach(function (cb) { cb(false); }); // Not cached: a later change tries again.
		};
		x.send();
	}

	function makeBox(picker, name, id, title, list) {
		var box = el('div', 'drw-varbox');
		box.setAttribute('data-drw-varbox', id);
		var head = el('p', 'drw-varbox-title');
		head.appendChild(el('strong', '', title));
		box.appendChild(head);
		box.appendChild(el('p', 'description', picker.getAttribute('data-hint') || ''));
		var wrap = el('div', 'drw-varbox-list');
		list.forEach(function (v) {
			var lab = el('label'), cb = el('input');
			cb.type = 'checkbox';
			cb.name = name + '[' + id + '][]';
			cb.value = String(parseInt(v.id, 10));
			lab.appendChild(cb);
			lab.appendChild(document.createTextNode(' ' + String(v.label)));
			if (v.sku) { lab.appendChild(document.createTextNode(' ')); lab.appendChild(el('span', 'drw-varbox-sku', (picker.getAttribute('data-sku') || '') + ' ' + String(v.sku))); }
			if (v.out_of_stock) { lab.appendChild(document.createTextNode(' ')); lab.appendChild(el('span', 'drw-varbox-oos', picker.getAttribute('data-oos') || '')); }
			wrap.appendChild(lab);
		});
		box.appendChild(wrap);
		return box;
	}

	function sync(pick) {
		var picker = closest(pick, 'data-drw-picker'), sel = pick.querySelector('select'), boxes = pick.querySelector('[data-drw-varboxes]');
		if (!picker || !sel || !boxes) { return; }
		var name = boxes.getAttribute('data-name'), chosen = {};
		[].forEach.call(sel.options, function (o) {
			if (o.selected && /^\d+$/.test(o.value)) { chosen[o.value] = o.text; }
		});
		[].forEach.call(boxes.querySelectorAll('[data-drw-varbox]'), function (b) {
			if (!chosen[b.getAttribute('data-drw-varbox')]) { b.parentNode.removeChild(b); }
		});
		Object.keys(chosen).forEach(function (id) {
			if (boxes.querySelector('[data-drw-varbox="' + id + '"]') || boxes.querySelector('[data-drw-loading="' + id + '"]')) { return; }
			var wait = el('p', 'description drw-varbox-loading', picker.getAttribute('data-loading') || '');
			wait.setAttribute('data-drw-loading', id);
			boxes.appendChild(wait);
			fetchVariations(picker, id, function (list) {
				if (wait.parentNode) { wait.parentNode.removeChild(wait); }
				var still = [].some.call(sel.options, function (o) { return o.selected && o.value === id; });
				if (!list || !list.length || !still || boxes.querySelector('[data-drw-varbox="' + id + '"]')) { return; }
				boxes.appendChild(makeBox(picker, name, id, chosen[id], list));
			});
		});
	}

	function repeatButtons(root) {
		[].forEach.call(root.querySelectorAll('[data-drw-repeat]'), function (rep) {
			var add = rep.querySelector('[data-drw-repeat-add]');
			if (!add) { return; }
			var hidden = [].filter.call(rep.children, function (c) { return c.hasAttribute('data-drw-repeat-item') && c.classList.contains('drw-hidden'); });
			add.classList.toggle('drw-hidden', hidden.length === 0);
		});
	}

	function onChange(e) {
		var t = e.target;
		if (!t || !t.matches) { return; }
		if (t.matches('[data-drw-target]')) {
			var picker = closest(t, 'data-drw-picker');
			if (picker) { panes(picker); }
		} else if (t.matches('[data-drw-prodpick] select')) {
			sync(closest(t, 'data-drw-prodpick'));
		}
	}

	// "Expires at" date box: shown only while the date choice is ticked.
	function expiry(wrap) {
		var date = wrap.querySelector('[data-drw-expiry-date]'), on = wrap.querySelector('input[type="radio"][value="date"]');
		if (date) { date.classList.toggle('drw-hidden', !(on && on.checked)); }
	}

	// "Copy" next to a new code: clipboard API, or select + execCommand on older browsers / plain http.
	function copy(btn) {
		var text = btn.getAttribute('data-drw-copy') || '', done = function () {
			var label = btn.getAttribute('data-drw-label') || btn.textContent;
			btn.setAttribute('data-drw-label', label);
			btn.textContent = btn.getAttribute('data-drw-copied') || label;
			btn.classList.add('is-copied');
			setTimeout(function () { btn.textContent = label; btn.classList.remove('is-copied'); }, 2000);
		}, fallback = function () {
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

	// A settings card shown only while its feature switch is ticked.
	function showIf() {
		[].forEach.call(document.querySelectorAll('[data-drw-show-if]'), function (card) {
			var box = document.querySelector('input[type="checkbox"][name="' + card.getAttribute('data-drw-show-if') + '"]');
			if (!box) { return; }
			var sync = function () { card.classList.toggle('drw-hidden', !box.checked); };
			sync();
			box.addEventListener('change', sync);
		});
	}

	function init() {
		showIf();
		document.addEventListener('click', function (e) {
			var btn = e.target && e.target.closest ? e.target.closest('[data-drw-copy]') : null;
			if (btn) { e.preventDefault(); copy(btn); }
		});
		[].forEach.call(document.querySelectorAll('[data-drw-expiry]'), function (wrap) {
			expiry(wrap);
			wrap.addEventListener('change', function () { expiry(wrap); });
		});
		[].forEach.call(document.querySelectorAll('[data-drw-picker]'), panes);
		repeatButtons(document);
		document.addEventListener('click', function (e) {
			var btn = e.target && e.target.closest ? e.target.closest('[data-drw-repeat-add]') : null;
			if (!btn) { return; }
			var rep = closest(btn, 'data-drw-repeat');
			var next = rep ? [].filter.call(rep.children, function (c) { return c.hasAttribute('data-drw-repeat-item') && c.classList.contains('drw-hidden'); })[0] : null;
			if (next) { next.classList.remove('drw-hidden'); }
			repeatButtons(rep ? rep.parentNode : document);
		});
		if (window.jQuery) {
			// select2 (WooCommerce enhanced selects) reports changes through jQuery only.
			window.jQuery(document).on('change', '[data-drw-target], [data-drw-prodpick] select', onChange);
		} else {
			document.addEventListener('change', onChange);
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
