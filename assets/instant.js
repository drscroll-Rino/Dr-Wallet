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

	function mark(el, ok, text) {
		var row = $(el).closest('.drw-row, li, label').first();
		var tag = row.find('> .drw-saved').first();
		if (!tag.length) { tag = $('<span class="drw-saved" role="status" aria-live="polite"></span>').appendTo(row); }
		tag.text(text).toggleClass('drw-saved-err', !ok).stop(true, true).show();
		if (ok) { setTimeout(function () { tag.fadeOut(400); }, 1500); }
	}

	$(document).on('change', '[data-drw-instant] :input', function () {
		var el = this, box = $(el).closest('[data-drw-instant]')[0];
		var ch = changeFor(el, box);
		if (!ch) { return; }
		mark(el, true, cfg.saving || '…');
		$.post(cfg.url, { action: 'dr_wallet_set', _ajax_nonce: cfg.nonce, changes: JSON.stringify(ch) })
			.done(function (r) {
				if (r && r.success) {
					mark(el, true, '✓ ' + (r.data && r.data.message ? r.data.message : ''));
					if ($(el).is('[data-drw-reload]')) { window.location.reload(); }
				} else {
					mark(el, false, r && r.data && r.data.message ? r.data.message : (cfg.failed || 'Not saved'));
				}
			})
			.fail(function () { mark(el, false, cfg.failed || 'Not saved'); });
	});
})(jQuery);
