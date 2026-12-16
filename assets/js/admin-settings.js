/**
 * Settings page: dims a setting while every toggle it depends on is off, and shows its note.
 * Markup: <div class="ldae-field" data-ldae-depends="toggle-id,toggle-id"> … <p class="ldae-field__note" hidden>.
 * The setting stays editable and is still saved; dimming only signals that it has no effect
 * on quizzes that follow the site defaults.
 */
(function () {
	'use strict';

	function update() {
		var wraps = document.querySelectorAll('.ldae-settings [data-ldae-depends]');
		Array.prototype.forEach.call(wraps, function (wrap) {
			var ids = (wrap.getAttribute('data-ldae-depends') || '').split(',');
			var active = ids.some(function (id) {
				var input = document.getElementById(id);
				return input && input.checked;
			});
			var row = wrap.closest('tr') || wrap;
			row.classList.toggle('ldae-is-inactive', !active);
			var note = wrap.querySelector('.ldae-field__note');
			if (note) {
				note.hidden = active;
			}
		});
	}

	document.addEventListener('change', function (event) {
		if (event.target && event.target.classList && event.target.classList.contains('ldae-toggle__input')) {
			update();
		}
	});

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', update);
	} else {
		update();
	}
})();

/**
 * Settings page (1.0.29): colour pickers of the quiz chain messages, and a live preview of each
 * message with its colours. Each picker starts on the built-in colour and its "Default" button
 * goes back to it; the server stores only colours that differ from the built-in ones.
 */
(function ($) {
	'use strict';

	if (!$ || !$.fn || !$.fn.wpColorPicker) {
		return; // Without the WordPress colour picker the fields stay plain text inputs (#rrggbb).
	}

	function valid(hex) {
		return /^#([0-9a-f]{3}){1,2}$/i.test(hex || '') ? hex : '';
	}

	function mix(hex, withHex, amount) {
		function rgb(h) {
			h = h.replace('#', '');
			if (h.length === 3) {
				h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2];
			}
			return [parseInt(h.substr(0, 2), 16), parseInt(h.substr(2, 2), 16), parseInt(h.substr(4, 2), 16)];
		}
		var a = rgb(hex), b = rgb(withHex), out = '#';
		for (var i = 0; i < 3; i++) {
			var v = Math.round(a[i] * (1 - amount) + b[i] * amount).toString(16);
			out += v.length < 2 ? '0' + v : v;
		}
		return out;
	}

	function preview(wrap) {
		var $wrap = $(wrap);
		var colors = {};
		['text', 'background', 'accent'].forEach(function (part) {
			var $input = $wrap.find('.ldae-color-field[data-ldae-part="' + part + '"]');
			colors[part] = valid($input.val()) || $wrap.attr('data-default-' + part);
		});
		var textarea = document.getElementById($wrap.attr('data-ldae-preview-for'));
		var text = textarea ? (textarea.value.trim() || textarea.getAttribute('placeholder') || '') : '';
		var $box = $wrap.find('.ldae-message-colors__preview');
		$box.css({
			color: colors.text,
			backgroundColor: colors.background,
			borderColor: mix(colors.accent, '#ffffff', 0.65),
			borderLeftColor: colors.accent
		});
		$box.find('.ldae-message-colors__preview-text').text(text);
		$box.find('.ldae-message-colors__preview-button').css('background-color', colors.accent);
		// Swatches in the collapsed "Colors" summary (1.0.39).
		['text', 'background', 'accent'].forEach(function (part) {
			$wrap.find('.ldae-message-colors__swatch[data-ldae-swatch="' + part + '"]').css('background-color', colors[part]);
		});
	}

	$(function () {
		$('.ldae-message-colors').each(function () {
			var wrap = this;
			$(wrap).find('.ldae-color-field').each(function () {
				$(this).wpColorPicker({
				defaultColor: valid($(this).attr('data-default-color')) || false, // "Default" button: the built-in colour.
				change: function (event, ui) {
					// Fires before the input's value is updated: preview on the next tick.
					setTimeout(function () { preview(wrap); }, 0);
				},
				clear: function () {
					setTimeout(function () { preview(wrap); }, 0);
				}
				});
			});
			$(wrap).find('.ldae-color-field').on('input change', function () {
				preview(wrap);
			});
			var textarea = document.getElementById($(wrap).attr('data-ldae-preview-for'));
			if (textarea) {
				$(textarea).on('input', function () {
					preview(wrap);
				});
			}
			preview(wrap);
		});
	});
})(window.jQuery);

/**
 * Settings page (1.0.39): guides, message groups and colour pickers are collapsed by default.
 * The sections open when the settings form is submitted are opened again on the page shown right
 * after saving, so editing can carry on; on any other visit everything starts collapsed.
 */
(function () {
	'use strict';

	var KEY = 'ldaeOpenDetails';

	function all() {
		return document.querySelectorAll('.ldae-settings details');
	}

	function storage() {
		try {
			return window.sessionStorage;
		} catch (e) {
			return null;
		}
	}

	function remember() {
		var store = storage();
		if (!store) {
			return;
		}
		var open = [];
		Array.prototype.forEach.call(all(), function (el, index) {
			if (el.open) {
				open.push(el.id || 'i' + index);
			}
		});
		try {
			store.setItem(KEY, JSON.stringify(open));
		} catch (e) {}
	}

	function restore() {
		var store = storage();
		if (!store) {
			return;
		}
		var saved = null;
		try {
			saved = JSON.parse(store.getItem(KEY) || 'null');
			store.removeItem(KEY);
		} catch (e) {
			saved = null;
		}
		if (!saved || !saved.length || !/[?&]settings-updated=/.test(window.location.search)) {
			return;
		}
		Array.prototype.forEach.call(all(), function (el, index) {
			if (saved.indexOf(el.id || 'i' + index) !== -1) {
				el.open = true;
			}
		});
	}

	function init() {
		restore();
		Array.prototype.forEach.call(document.querySelectorAll('.ldae-settings form'), function (form) {
			form.addEventListener('submit', remember);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
