/* Dr Wallet: instant save. Every field inside [data-drw-instant] is saved as soon as it changes (no Save button). */
(function ($) {
	'use strict';
	var cfg = window.drwInstant || {};
	if (!cfg.url) { return; }

	function changeFor(el, box) {
		var name = el.name, m, out = {};
		if (!name) { return null; }
		if ((m = /^([a-z_]+)\[\]$/.exec(name))) { // A list: every ticked / chosen value of that name.
			var list = [];
			$(box).find('[name="' + name + '"]').each(function () {
				if (this.type === 'checkbox' || this.type === 'radio') { if (this.checked) { list.push(this.value); } }
				else { list = list.concat($(this).val() || []); }
			});
			out[m[1]] = list;
			return out;
		}
		var val = el.type === 'checkbox' ? (el.checked ? '1' : '0') : $(el).val();
		if ((m = /^([a-z_]+)\[([^\]]+)\]$/.exec(name))) { // A map: features[key], rates[USD]...
			out[m[1]] = {};
			out[m[1]][m[2]] = val;
			return out;
		}
		if (el.type === 'radio' && !el.checked) { return null; }
		out[name] = val;
		return out;
	}

	// The value a control had when it was last saved, to put it back when the server refuses a change.
	function remember(el) {
		if (el.type === 'checkbox') { $(el).data('drwWas', el.checked); }
		else if (el.type === 'radio') { if (el.checked) { $(el.form || document).find('[name="' + el.name + '"]').data('drwWas', el.value); } }
		else if (!$(el).is('select[multiple]')) { $(el).data('drwWas', $(el).val()); }
	}
	function revert(el) {
		var was = $(el).data('drwWas');
		if (was === undefined) { return; }
		if (el.type === 'checkbox') { el.checked = !!was; }
		else if (el.type === 'radio') { $('[name="' + el.name + '"]').each(function () { this.checked = this.value === was; }).filter(':checked').trigger('drw:reverted'); }
		else { $(el).val(was); }
	}

	function mark(el, ok, text) {
		var row = $(el).closest('li, .drw-row'); // Never inside the switch's label (a click there would toggle it).
		if (!row.length) { row = $(el).parent(); }
		var tag = row.children('.drw-saved').first();
		if (!tag.length) { tag = $('<span class="drw-saved" role="status" aria-live="polite"></span>').appendTo(row); }
		tag.text(text).toggleClass('drw-saved-err', !ok).stop(true, true).show();
		if (ok) { setTimeout(function () { tag.fadeOut(400); }, 1500); }
	}

	// One save at a time, in order: two quick clicks never overwrite each other.
	var queue = $.Deferred().resolve().promise();
	function save(el, ch) {
		mark(el, true, cfg.saving || '…');
		queue = queue.then(function () {
			return $.post(cfg.url, { action: 'dr_wallet_set', _ajax_nonce: cfg.nonce, changes: JSON.stringify(ch) })
				.done(function (r) {
					if (r && r.success) {
						remember(el);
						mark(el, true, '✓ ' + (r.data && r.data.message ? r.data.message : ''));
						if ($(el).is('[data-drw-reload]')) { window.location.reload(); }
					} else {
						revert(el);
						mark(el, false, r && r.data && r.data.message ? r.data.message : (cfg.failed || 'Not saved'));
					}
				})
				.fail(function () { revert(el); mark(el, false, cfg.failed || 'Not saved'); })
				.then(null, function () { return $.Deferred().resolve(); }); // Keep the queue going after a failure.
		});
	}

	$(function () { $('[data-drw-instant] :input').each(function () { remember(this); }); });

	var dirty = null; // A text field typed in and not yet saved (saved on leaving the field, or the page).
	$(document).on('input', '[data-drw-instant] input[type=text], [data-drw-instant] input[type=number], [data-drw-instant] textarea', function () { dirty = this; });
	$(document).on('change', '[data-drw-instant] :input', function () {
		if (dirty === this) { dirty = null; }
		var ch = changeFor(this, $(this).closest('[data-drw-instant]')[0]);
		if (ch) { save(this, ch); }
	});
	$(window).on('beforeunload', function () {
		if (!dirty || !navigator.sendBeacon) { return; }
		var ch = changeFor(dirty, $(dirty).closest('[data-drw-instant]')[0]);
		if (!ch) { return; }
		var data = new FormData();
		data.append('action', 'dr_wallet_set');
		data.append('_ajax_nonce', cfg.nonce);
		data.append('changes', JSON.stringify(ch));
		navigator.sendBeacon(cfg.url, data);
	});
})(jQuery);
