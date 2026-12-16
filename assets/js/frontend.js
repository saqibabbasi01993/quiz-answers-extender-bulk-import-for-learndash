/**
 * Explanations under each answer option of LearnDash single-choice questions.
 *
 * 1. End of quiz (features.endOfQuiz): when a student clicks "View Questions"
 *    (input[name="reShowQuestion"]) on the results screen, fetch the explanations for the
 *    whole quiz and print each one beneath its answer.
 * 2. After each question (features.perQuestion): when a student clicks "Check"
 *    (input[name="check"]) and LearnDash has marked the answers, fetch that question's
 *    explanations and print them the same way.
 *
 * Mapping: every answer item (.wpProQuiz_questionListItem) carries data-pos = the answer's
 * index in LearnDash's answer_data (stable even when answers are displayed in random order).
 *
 * LearnDash reuses the same question elements for the results review, so explanations shown
 * after "Check" are still there in the review. Each answer is rendered once (no duplicates),
 * and when the end-of-quiz feature is off they are removed when the results screen appears.
 *
 * Settings are per quiz (cfg.quizzes, keyed by quiz post ID): site defaults plus the quiz's own
 * choices. A quiz the page could not identify uses the site defaults (cfg.features); when some
 * quiz turns feedback on itself (cfg.overrides), such quizzes are asked about and the server
 * answers "disabled" where it is off. The server also returns the quiz's "scope".
 */
(function ($) {
	'use strict';

	var cfg = window.LDAE_Front;
	if (!cfg) {
		return;
	}

	// Older cached pages have no "features": keep the original end-of-quiz behavior.
	var features = cfg.features || {};
	var endOfQuiz = features.endOfQuiz !== false;
	var perQuestion = !!features.perQuestion;
	// "all" (default, earlier behavior) or "selected" (only the student's chosen answer).
	var selectedOnly = features.scope === 'selected';
	var quizzes = cfg.quizzes || {};
	var mayOverride = !!cfg.overrides;
	var disabled = {}; // "postId:proId:end|check" => true once the server answered "disabled".

	var cache = {};
	var questionCache = {};

	/* LearnDash marks answers after grading with these classes. */
	var MARKED = '.wpProQuiz_answerCorrect, .wpProQuiz_answerIncorrect, .wpProQuiz_answerCorrectIncomplete';

	function parseJsonAttr(node, attr) {
		var raw = node ? node.getAttribute(attr) : null;
		if (!raw) {
			return null;
		}
		try {
			return JSON.parse(raw);
		} catch (e) {
			return null;
		}
	}

	function quizIds($content) {
		var meta = parseJsonAttr($content[0], 'data-quiz-meta') || {};
		var postId = parseInt(meta.quiz_post_id, 10) || 0;
		var proId = parseInt(meta.quiz_pro_id, 10) || 0;
		if (!proId) {
			var m = String($content.attr('id') || '').match(/^wpProQuiz_(\d+)/);
			proId = m ? parseInt(m[1], 10) : 0;
		}
		return { postId: postId, proId: proId };
	}

	/**
	 * Effective settings of a quiz: its own when the page knows it, else the site defaults.
	 */
	function settingsFor(ids) {
		var own = ids.postId ? quizzes[ids.postId] : null;
		if (!own && ids.proId) {
			$.each(quizzes, function (_, q) {
				if (q && parseInt(q.proId, 10) === ids.proId) {
					own = q;
					return false;
				}
			});
		}
		if (own) {
			return {
				endOfQuiz: !!own.endOfQuiz,
				perQuestion: !!own.perQuestion,
				scope: own.scope || 'all'
			};
		}
		return {
			endOfQuiz: endOfQuiz || mayOverride,
			perQuestion: perQuestion || mayOverride,
			scope: features.scope || 'all'
		};
	}

	function quizKey(ids) {
		return ids.postId + ':' + ids.proId;
	}

	/**
	 * Answer type of a question item ('' when LearnDash does not expose it).
	 */
	function itemType(item, $list) {
		var meta = parseJsonAttr(item, 'data-question-meta') || {};
		return meta.type || item.getAttribute('data-type') || $list.attr('data-type') || '';
	}

	/**
	 * ProQuiz question ID of a question item.
	 */
	function itemQuestionId(item, $list) {
		var meta = parseJsonAttr(item, 'data-question-meta') || {};
		return parseInt(meta.question_pro_id, 10) || parseInt($list.attr('data-question_id'), 10) || 0;
	}

	/**
	 * POST with a few retries while LearnDash may still be saving the attempt / grading.
	 */
	function request(data, retryCode, cacheStore, key) {
		if (cacheStore[key]) {
			return cacheStore[key];
		}
		var deferred = $.Deferred();
		var attempts = 0;

		function attempt() {
			attempts++;
			$.ajax({
				url: cfg.ajaxUrl,
				method: 'POST',
				dataType: 'json',
				data: data
			}).done(function (res) {
				if (res && res.success) {
					deferred.resolve(res.data);
				} else {
					failed(res && res.data);
				}
			}).fail(function (xhr) {
				failed(xhr.responseJSON && xhr.responseJSON.data);
			});
		}

		function failed(payload) {
			if (payload && payload.code === retryCode && attempts < 4) {
				setTimeout(attempt, 1000 * attempts);
				return;
			}
			delete cacheStore[key];
			deferred.reject(payload);
		}

		attempt();
		cacheStore[key] = deferred.promise();
		return cacheStore[key];
	}

	function load(ids) {
		return request({
			action: 'ldae_get_quiz_explanations',
			nonce: cfg.nonce,
			quiz_post_id: ids.postId,
			quiz_pro_id: ids.proId
		}, 'not_completed', cache, ids.postId + ':' + ids.proId);
	}

	function loadQuestion(ids, questionId) {
		return request({
			action: 'ldae_get_question_explanations',
			nonce: cfg.nonce,
			quiz_post_id: ids.postId,
			quiz_pro_id: ids.proId,
			question_pro_id: questionId
		}, 'not_checked', questionCache, ids.postId + ':' + ids.proId + ':' + questionId);
	}

	/**
	 * Whether the student chose this answer. Checked input first; LearnDash's "is-selected"
	 * label and its marking of the chosen answer (correct or incorrect) as fallbacks.
	 */
	function isSelected(li) {
		var input = li.querySelector('input[type="radio"], input[type="checkbox"]');
		if (input && input.checked) {
			return true;
		}
		if (li.querySelector('label.is-selected')) {
			return true;
		}
		// Exact classes: wpProQuiz_answerCorrectIncomplete marks the right answer NOT chosen.
		return li.classList.contains('wpProQuiz_answerIncorrect') || li.classList.contains('wpProQuiz_answerCorrect');
	}

	/**
	 * Whether this answer should get an explanation under the "Explanations to show" setting.
	 *
	 * @param {Element} li
	 * @param {string}  [scope] The quiz's "all" / "selected"; site default when omitted.
	 */
	function showFor(li, scope) {
		var only = scope ? scope === 'selected' : selectedOnly;
		return !only || isSelected(li);
	}

	/**
	 * Print explanations under the answers of one question item.
	 *
	 * @param {Element} item         .wpProQuiz_listItem
	 * @param {Object}  explanations answer index => sanitised HTML
	 * @param {boolean} live         Rendered after "Check" (adds a modifier class).
	 * @param {string}  [scope]      The quiz's "Explanations to show".
	 */
	function renderItem(item, explanations, live, scope) {
		var $list = $(item).find('.wpProQuiz_questionList').first();
		$list.children('.wpProQuiz_questionListItem').each(function (domIndex) {
			var li = this;
			if (li.querySelector('.ldae-explanation') || !showFor(li, scope)) {
				return; // Already rendered, or not shown under the current setting.
			}
			var pos = li.getAttribute('data-pos');
			var key = (pos !== null && pos !== '') ? String(pos) : String(domIndex);
			var html = explanations[key];
			if (!html) {
				return;
			}
			// The visible answer card is the <label>; render inside it.
			var card = li.querySelector('label') || li;
			var box = buildExplanation(html, answerState(li, card));
			if (live) {
				box.classList.add('ldae-explanation--live');
			}
			card.appendChild(box);
			card.classList.add('ldae-has-explanation');
			li.classList.add('ldae-has-explanation');
		});
	}

	function render($content, data, scope) {
		var byPost = {};
		var byPro = {};
		$.each((data && data.questions) || [], function (_, q) {
			if (q.question_post_id) {
				byPost[q.question_post_id] = q.explanations;
			}
			if (q.question_pro_id) {
				byPro[q.question_pro_id] = q.explanations;
			}
		});

		$content.find('.wpProQuiz_listItem').each(function () {
			var item = this;
			var $list = $(item).find('.wpProQuiz_questionList').first();
			var meta = parseJsonAttr(item, 'data-question-meta') || {};
			var type = itemType(item, $list);

			if (type && type !== 'single') {
				return;
			}

			var explanations = (meta.question_post_id && byPost[meta.question_post_id]) ||
				byPro[meta.question_pro_id] ||
				byPro[$list.attr('data-question_id')];
			if (!explanations) {
				return;
			}
			renderItem(item, explanations, false, scope);
		});
	}

	/**
	 * Single-choice questions in the review list (the only type explanations support).
	 */
	function reviewLists($content) {
		var lists = [];
		$content.find('.wpProQuiz_listItem').each(function () {
			var $list = $(this).find('.wpProQuiz_questionList').first();
			var type = itemType(this, $list);
			if (!type || type === 'single') {
				lists.push($list);
			}
		});
		return lists;
	}

	/**
	 * Add a "Loading..." row inside one answer card.
	 */
	function addLoading(li, text, scope) {
		var card = li.querySelector('label') || li;
		if (li.querySelector('.ldae-explanation') || card.querySelector('.ldae-loading') || !showFor(li, scope)) {
			return;
		}
		var box = document.createElement('div');
		box.className = 'ldae-loading';
		box.setAttribute('role', 'status');
		box.setAttribute('aria-live', 'polite');

		var spinner = document.createElement('span');
		spinner.className = 'ldae-loading__spinner';
		spinner.setAttribute('aria-hidden', 'true');

		var label = document.createElement('span');
		label.className = 'ldae-loading__text';
		label.textContent = text;

		box.appendChild(spinner);
		box.appendChild(label);
		card.appendChild(box);
		card.classList.add('ldae-is-loading');
	}

	function loadingText() {
		return (cfg.i18n && cfg.i18n.loading) || 'Loading...';
	}

	/**
	 * Show a "Loading..." row inside every answer card while explanations are fetched.
	 */
	function showLoading($content, scope) {
		var text = loadingText();
		$.each(reviewLists($content), function (_, $list) {
			$list.children('.wpProQuiz_questionListItem').each(function () {
				addLoading(this, text, scope);
			});
		});
	}

	function hideLoading($content) {
		$content.find('.ldae-loading').remove();
		$content.find('.ldae-is-loading').removeClass('ldae-is-loading');
	}

	/**
	 * Remove every explanation (and loading row) from a quiz.
	 */
	function clearExplanations($content) {
		hideLoading($content);
		$content.find('.ldae-explanation').remove();
		$content.find('.ldae-has-explanation').removeClass('ldae-has-explanation');
	}

	/**
	 * correct   = the right answer (LearnDash marks it wpProQuiz_answerCorrect when the student
	 *             picked it, wpProQuiz_answerCorrectIncomplete when they did not),
	 * incorrect = the student's wrong choice,
	 * neutral   = any other option.
	 */
	function answerState(li, card) {
		var $nodes = $(li).add(card);
		if ($nodes.hasClass('wpProQuiz_answerCorrect') || $nodes.hasClass('wpProQuiz_answerCorrectIncomplete')) {
			return 'correct';
		}
		if ($nodes.hasClass('wpProQuiz_answerIncorrect')) {
			return 'incorrect';
		}
		return 'neutral';
	}

	function buildExplanation(html, state) {
		var labels = (cfg.i18n && cfg.i18n.states) || {};
		var box = document.createElement('div');
		box.className = 'ldae-explanation ldae-explanation--' + state;
		box.setAttribute('role', 'note');

		var body = document.createElement('div');
		body.className = 'ldae-explanation__body';

		var heading = document.createElement('span');
		heading.className = 'ldae-explanation__label';
		heading.textContent = labels[state] || (cfg.i18n && cfg.i18n.label) || 'Explanation';

		var text = document.createElement('div');
		text.className = 'ldae-explanation__text';
		text.innerHTML = html; // Sanitised server-side with wp_kses (limited inline HTML).

		body.appendChild(heading);
		body.appendChild(text);
		box.appendChild(body);
		return box;
	}

	/* ---------- 1. End of quiz: "View Questions" ---------- */

	$(document).on('click', 'input[name="reShowQuestion"], .wpProQuiz_button[name="reShowQuestion"]', function () {
		var $content = $(this).closest('.wpProQuiz_content');
		if (!$content.length) {
			return;
		}
		var ids = quizIds($content);
		var settings = settingsFor(ids);
		if (!settings.endOfQuiz || disabled[quizKey(ids) + ':end']) {
			clearExplanations($content); // Remove explanations left from "Check".
			return;
		}
		if (!ids.postId && !ids.proId) {
			return;
		}
		var request = load(ids);
		var pending = request.state() === 'pending';

		// Let LearnDash finish building/marking the review list first.
		setTimeout(function () {
			if (pending && request.state() === 'pending') {
				showLoading($content, settings.scope);
			}
			request.done(function (data) {
				setTimeout(function () {
					hideLoading($content);
					render($content, data, (data && data.scope) || settings.scope);
				}, pending ? 0 : 50);
			}).fail(function (payload) {
				hideLoading($content);
				endOfQuizRefused(ids, $content, payload);
			});
		}, 50);
	});

	/**
	 * Prefetch: start loading explanations as soon as the results screen appears,
	 * so they are usually ready by the time "View Questions" is clicked.
	 */
	function prefetch(resultsEl) {
		var $content = $(resultsEl).closest('.wpProQuiz_content');
		if (!$content.length || resultsEl.style.display === 'none') {
			return;
		}
		var ids = quizIds($content);
		if (!settingsFor(ids).endOfQuiz || disabled[quizKey(ids) + ':end']) {
			clearExplanations($content); // Results screen: end-of-quiz feedback is off.
			return;
		}
		if (ids.postId || ids.proId) {
			load(ids).fail(function (payload) {
				endOfQuizRefused(ids, $content, payload);
			});
		}
	}

	/**
	 * The server says end-of-quiz feedback is off for this quiz: remember it, and remove
	 * explanations left from "Check" so the review shows LearnDash's default.
	 */
	function endOfQuizRefused(ids, $content, payload) {
		if (payload && payload.code === 'disabled') {
			disabled[quizKey(ids) + ':end'] = true;
			clearExplanations($content);
		}
	}

	if (window.MutationObserver) {
		$(function () {
			$('.wpProQuiz_content .wpProQuiz_results').each(function () {
				var el = this;
				new MutationObserver(function () {
					prefetch(el);
				}).observe(el, { attributes: true, attributeFilter: ['style', 'class'] });
			});
		});
	}

	/* ---------- 2. After each question: "Check" ---------- */

	/**
	 * Call back once LearnDash has graded the question (answers marked), or give up after ~15s
	 * (e.g. the student clicked Check without choosing an answer).
	 */
	function whenGraded(item, callback) {
		var $list = $(item).find('.wpProQuiz_questionList').first();
		var $response = $(item).find('.wpProQuiz_response').first();
		var tries = 0;
		var responseSeen = false;

		(function poll() {
			if ($list.find(MARKED).length) {
				callback();
				return;
			}
			// Some templates show the response box without marking answers: wait one more tick.
			if ($response.length && $response.is(':visible')) {
				if (responseSeen) {
					callback();
					return;
				}
				responseSeen = true;
			}
			if (++tries > 100) {
				return;
			}
			setTimeout(poll, 150);
		})();
	}

	$(document).on('click', '.wpProQuiz_content input[name="check"], .wpProQuiz_content .wpProQuiz_button[name="check"]', function () {
		var $content = $(this).closest('.wpProQuiz_content');
		var item = $(this).closest('.wpProQuiz_listItem')[0];
		if (!$content.length || !item) {
			return;
		}
		var quiz = quizIds($content);
		var settings = settingsFor(quiz);
		if (!settings.perQuestion || disabled[quizKey(quiz) + ':check']) {
			return; // Off for this quiz: LearnDash's own Check result only.
		}
		var $list = $(item).find('.wpProQuiz_questionList').first();
		var type = itemType(item, $list);
		if (type && type !== 'single') {
			return;
		}
		var questionId = itemQuestionId(item, $list);
		var ids = quiz;
		if (!questionId || (!ids.postId && !ids.proId)) {
			return;
		}

		whenGraded(item, function () {
			if (item.querySelector('.ldae-explanation')) {
				return; // Already shown.
			}
			var req = loadQuestion(ids, questionId);
			if (req.state() === 'pending') {
				var text = loadingText();
				$list.children('.wpProQuiz_questionListItem').each(function () {
					addLoading(this, text, settings.scope);
				});
			}
			req.done(function (data) {
				hideLoading($(item));
				var explanations = data && data.explanations;
				if (explanations && !$.isEmptyObject(explanations)) {
					renderItem(item, explanations, true, (data && data.scope) || settings.scope);
				}
			}).fail(function (payload) {
				hideLoading($(item));
				if (payload && payload.code === 'disabled') {
					disabled[quizKey(ids) + ':check'] = true;
				}
			});
		});
	});

	// Remove explanations when the quiz is restarted.
	$(document).on('click', 'input[name="restartQuiz"]', function () {
		var $content = $(this).closest('.wpProQuiz_content');
		clearExplanations($content);
		var ids = quizIds($content);
		var prefix = ids.postId + ':' + ids.proId;
		delete cache[prefix];
		$.each(Object.keys(questionCache), function (_, key) {
			if (key.indexOf(prefix + ':') === 0) {
				delete questionCache[key];
			}
		});
	});
})(jQuery);
