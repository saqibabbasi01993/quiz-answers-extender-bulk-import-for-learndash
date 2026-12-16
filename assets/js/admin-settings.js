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
