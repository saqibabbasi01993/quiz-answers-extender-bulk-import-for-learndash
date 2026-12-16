/**
 * Conditional progression (quiz chains): after a chain quiz's results appear, ask the server what
 * happened to this attempt and show the next step at the top of the results.
 *
 *  lesson - Passed and the lesson is complete: moves to the next lesson after a countdown. The
 *           countdown stops when the student clicks "View Questions" (or Restart), so they can
 *           read the review; the button still takes them on.
 *  skip   - Passed, but the lesson has other unfinished steps: back to the lesson.
 *  next   - Failed (not the last quiz): continue to the next quiz in the chain.
 *  locked - An attempt on a quiz that is locked in the current round: go to the current quiz.
 *  retry  - Failed the last quiz: back to the lesson to start a new round.
 *
 * For next, locked and retry (and any answer with "no_restart", e.g. a passed cross-lesson chain
 * with no rounds left), LearnDash's "Restart Quiz" button is hidden: students can't retake
 * a quiz during a round (the server also redirects locked quiz pages). Pages restored from the
 * browser's back/forward cache are reloaded, so the server can apply the lock.
 *
 * Shared by lesson quiz chains and topic quiz chains: cfg.statusAction names the server's status
 * request (lesson chains when absent). Any answer with a URL and a "countdown" moves on
 * automatically ("countdown_text" overrides the message); lesson chains send a countdown only
 * for "lesson", as before, and topic chains send none unless a filter asks for it. A
 * "continue_url" (topic chains) also redirects LearnDash's own "Continue" button.
 *
 * LearnDash's own results, score and answer review are left as they are.
 */
(function ($) {
	'use strict';

	var cfg = window.LDAE_Progress;
	if (!cfg || !cfg.quizId) {
		return;
	}

	function isThisQuiz($content) {
		var raw = $content.attr('data-quiz-meta');
		if (!raw) {
			return true; // Single quiz page: the quiz is this page's quiz.
		}
		try {
			var meta = JSON.parse(raw);
			return !meta.quiz_post_id || parseInt(meta.quiz_post_id, 10) === parseInt(cfg.quizId, 10);
		} catch (e) {
			return true;
		}
	}

	var timer = null;

	function stopCountdown($results) {
		if (timer) {
			clearInterval(timer);
			timer = null;
			var status = $results.find('.ldae-progress-notice__countdown')[0];
			if (status) {
				status.textContent = (cfg.i18n && cfg.i18n.stopped) || '';
			}
		}
	}

	function startCountdown($results, seconds, url, text) {
		var status = $results.find('.ldae-progress-notice__countdown')[0];
		var template = text || (cfg.i18n && cfg.i18n.countdown) || '%d';
		var left = seconds;
		function tick() {
			if (status) {
				status.textContent = template.replace('%d', left);
			}
			if (left <= 0) {
				clearInterval(timer);
				timer = null;
				window.location.assign(url);
				return;
			}
			left--;
		}
		tick();
		timer = setInterval(tick, 1000);
	}

	function render($results, data) {
		stopCountdown($results);
		$results.find('.ldae-progress-notice').remove();
		var box = document.createElement('div');
		box.className = 'ldae-progress-notice ldae-progress-notice--' + data.action;
		box.setAttribute('role', 'status');
		if (data.colors && typeof data.colors === 'object') {
			// Custom colours of this message (Settings > Conditional quiz progression), as CSS custom properties.
			Object.keys(data.colors).forEach(function (prop) {
				if (prop.indexOf('--ldae-notice-') === 0) {
					box.style.setProperty(prop, String(data.colors[prop]));
				}
			});
		}

		var p = document.createElement('p');
		p.textContent = data.message || '';
		box.appendChild(p);

		var countdown = parseInt(data.countdown, 10) || 0;
		if (data.url && countdown > 0) {
			var status = document.createElement('p');
			status.className = 'ldae-progress-notice__countdown';
			status.setAttribute('aria-live', 'polite');
			box.appendChild(status);
		}

		if (data.url) {
			var wrap = document.createElement('p');
			var a = document.createElement('a');
			a.className = 'ldae-progress-notice__button';
			a.href = data.url;
			a.textContent = data.label || data.url;
			wrap.appendChild(a);
			box.appendChild(wrap);
		}
		$results.prepend(box);

		if (data.action === 'retry' || data.action === 'next' || data.action === 'locked' || data.no_restart) {
			$results.closest('.wpProQuiz_content').find('input[name="restartQuiz"]').hide();
		}
		if (data.action === 'lesson' && data.url) {
			// LearnDash's own "Continue" button: straight to the next lesson.
			$results.closest('.wpProQuiz_content').find('a[href*="ldae_continue="], a[href*="ldae_tcontinue="]').attr('href', data.url);
		}
		if (data.continue_url) {
			// Topic chains: LearnDash's own "Continue" button (wherever the template puts it) goes
			// where the notice button goes, not to LearnDash's next step.
			$results.closest('.wpProQuiz_content').find('#quiz_continue_link, .quiz_continue_link, a[href*="ldae_tcontinue="]').each(function () {
				var $link = this.tagName === 'A' ? $(this) : $(this).find('a');
				$link.attr('href', data.continue_url);
			});
		}
		if (data.url && countdown > 0) {
			startCountdown($results, countdown, data.url, data.countdown_text);
		}
	}

	function check($results, tries) {
		$.post(cfg.ajaxUrl, {
			action: cfg.statusAction || 'ldae_progression_status',
			nonce: cfg.nonce,
			quiz_post_id: cfg.quizId,
			course_id: cfg.courseId
		}).done(function (res) {
			var data = res && res.success ? res.data : null;
			if (data && data.action && data.action !== 'none') {
				render($results, data);
			} else if (tries < 3) {
				setTimeout(function () {
					check($results, tries + 1);
				}, 1000 * (tries + 1));
			}
		});
	}

	function watch(results) {
		var shown = false;
		var $results = $(results);
		new MutationObserver(function () {
			var visible = results.style.display !== 'none'; // LearnDash shows/hides results via inline style.
			if (visible && !shown) {
				shown = true;
				check($results, 0);
			} else if (!visible) {
				shown = false;
			}
		}).observe(results, { attributes: true, attributeFilter: ['style', 'class'] });
	}

	// Back/forward cache: reload so the server decides whether this quiz is open.
	window.addEventListener('pageshow', function (event) {
		if (event.persisted) {
			window.location.reload();
		}
	});

	$(function () {
		if (!window.MutationObserver) {
			return;
		}
		$('.wpProQuiz_content').each(function () {
			var $content = $(this);
			if (!isThisQuiz($content)) {
				return;
			}
			$content.find('.wpProQuiz_results').each(function () {
				watch(this);
			});
		});
	});

	// "View Questions": stop the countdown so the student can read the review.
	$(document).on('click', 'input[name="reShowQuestion"]', function () {
		stopCountdown($(this).closest('.wpProQuiz_content').find('.wpProQuiz_results'));
	});

	$(document).on('click', 'input[name="restartQuiz"]', function () {
		var $content = $(this).closest('.wpProQuiz_content');
		stopCountdown($content.find('.wpProQuiz_results'));
		$content.find('.ldae-progress-notice').remove();
	});
})(jQuery);
