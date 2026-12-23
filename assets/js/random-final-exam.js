/**
 * Random final exam (1.0.43): LearnDash's "Previous Lesson" and "Next Lesson" buttons (above and
 * below the lesson) can't be used while the exam is being taken, so a student can't leave it by
 * mistake (for example by clicking "Next Lesson" instead of the quiz's own "Next").
 *
 * Off:  as soon as "Start Quiz" is clicked, or the questions are shown (a resumed quiz).
 * Back: when the results are shown, or when LearnDash did not start the quiz.
 *
 * While off, a button has no link address (so no click, middle click or Enter key can open it),
 * is announced as disabled and is greyed out by frontend.css. Everything is put back afterwards.
 * Loaded only on the two exam lessons. The quiz itself is never touched.
 */
(function ($) {
	'use strict';

	var cfg = window.LDAE_Exam_Nav;
	if (!cfg || !cfg.selectors || !window.MutationObserver) {
		return;
	}

	var LOCKED = 'ldae-nav-locked';
	var QUIZ = '.ldae-rfe .wpProQuiz_content';
	var NOT_STARTED = '.wpProQuiz_lock, .wpProQuiz_prerequisite, .wpProQuiz_startOnlyRegisteredUser';
	var START_WAIT = 5000; // LearnDash still shows its start screen after this long: it did not start.

	var locked = false;
	var stored = []; // What was changed on each button, to put it back.

	function path(url) {
		var a = document.createElement('a');
		a.href = url;
		return a.host + a.pathname.replace(/\/+$/, '');
	}

	var urls = $.map(cfg.urls || [], path);

	function isNavLink(link) {
		if ($(link).closest('.ldae-rfe, .ld-focus-sidebar, .ld-breadcrumbs, .ld-course-step-back').length) {
			return false; // The exam, the course outline and "Back to Course" are left alone.
		}
		if ($(link).is(cfg.selectors)) {
			return true;
		}
		// Any other LearnDash template: links to the previous and next lesson of the course.
		return !!link.getAttribute('href') && $(link).closest('.learndash-wrapper').length > 0 && urls.indexOf(path(link.href)) !== -1;
	}

	function lock() {
		if (locked) {
			return;
		}
		locked = true;
		$('a').filter(function () {
			return isNavLink(this);
		}).each(function () {
			var link = this;
			var before = {};
			['href', 'role', 'aria-disabled', 'title'].forEach(function (name) {
				before[name] = link.getAttribute(name);
			});
			stored.push({ link: link, before: before });
			link.removeAttribute('href');
			link.setAttribute('role', 'link');
			link.setAttribute('aria-disabled', 'true');
			if (cfg.title) {
				link.setAttribute('title', cfg.title);
			}
			$(link).addClass(LOCKED);
		});
	}

	function unlock() {
		if (!locked) {
			return;
		}
		locked = false;
		stored.forEach(function (item) {
			Object.keys(item.before).forEach(function (name) {
				if (item.before[name] === null) {
					item.link.removeAttribute(name);
				} else {
					item.link.setAttribute(name, item.before[name]);
				}
			});
			$(item.link).removeClass(LOCKED);
		});
		stored = [];
	}

	function shown($content, selector) {
		return $content.find(selector).filter(function () {
			return window.getComputedStyle(this).display !== 'none';
		}).length > 0;
	}

	function watch(content) {
		var $content = $(content);

		function update() {
			if (shown($content, '.wpProQuiz_results') || shown($content, NOT_STARTED)) {
				unlock();
			} else if (shown($content, '.wpProQuiz_quiz')) {
				lock();
			}
			// Anything else (loading, question overview, sending the answers) keeps the current state.
		}

		new MutationObserver(update).observe(content, { attributes: true, attributeFilter: ['style', 'class'], subtree: true });
		update();
	}

	// Capture phase: runs whatever LearnDash's own click handler does.
	document.addEventListener('click', function (event) {
		var target = event.target;
		if (!target || !target.closest) {
			return;
		}
		var start = target.closest('input[name="startQuiz"], button[name="startQuiz"]');
		if (start && $(start).closest(QUIZ).length) {
			var $content = $(start).closest(QUIZ);
			lock();
			setTimeout(function () {
				if (shown($content, '.wpProQuiz_text') && !shown($content, '.wpProQuiz_quiz')) {
					unlock(); // For example a required field before the quiz is empty.
				}
			}, START_WAIT);
			return;
		}
		// A button added to the page after the exam started.
		var link = locked ? target.closest('a') : null;
		if (link && ($(link).hasClass(LOCKED) || isNavLink(link))) {
			event.preventDefault();
			event.stopPropagation();
		}
	}, true);

	$(function () {
		$(QUIZ).each(function () {
			watch(this);
		});
	});
})(jQuery);
