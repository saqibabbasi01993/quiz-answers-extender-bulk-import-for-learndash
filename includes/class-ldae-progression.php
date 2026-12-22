<?php
/**
 * Conditional quiz progression: quiz chains in lessons.
 *
 * A lesson with "Treat this lesson's quizzes as a chain" on uses all quizzes placed directly in
 * it, in course builder order (at least two):
 *
 *  - Pass the current quiz  -> every other quiz in the chain is completed for the student ("completed
 *                              because the chain was passed"), the lesson is completed and the
 *                              results screen moves on to the next step after a short countdown.
 *  - Fail a quiz (not last) -> the student moves on to the next quiz. Nothing is written to their
 *                              LearnDash progress: the failed attempt stays a failed attempt.
 *  - Fail the last quiz     -> back to the lesson; a new cycle starts with the first quiz.
 *                              Repeats until they pass a quiz.
 *
 * Strict, forward-only cycles: during a cycle only the student's current quiz can be opened.
 * Earlier and later quizzes redirect to it (or to the lesson after a failed last quiz); pages are
 * sent with no-cache headers so browser history cannot show a stale quiz. Under Linear
 * progression the student's current quiz is opened without marking the failed quiz complete:
 * for that one quiz request (page view or LearnDash's quiz AJAX) the documented
 * `learndash_course_progression_enabled` filter reports Linear progression as off for the
 * course, so LearnDash shows and grades the quiz instead of "Please go back and complete the
 * previous quiz". `learndash_previous_step_completed` is answered as well. The plugin's own lock
 * (template_redirect) still runs first, so no other quiz opens. An attempt on a locked quiz (e.g. from a tab
 * opened earlier) is recorded by LearnDash as usual but does not move the chain. After the chain
 * is passed, or when the lesson is already complete outside a cycle, the quizzes are LearnDash only.
 *
 * How LearnDash is used:
 *  - Results come from `learndash_quiz_submitted` (LearnDash's own pass flag, which uses each
 *    quiz's passing score). Nothing is recalculated.
 *  - Only when the chain is passed are the other quizzes completed, with
 *    learndash_process_user_course_progress_update(), the same function an administrator uses to
 *    mark a quiz complete in a user's profile (LearnDash completes a lesson only when all its quizzes
 *    are complete). Real attempts, scores and statistics are never edited or deleted.
 *  - The lesson is completed once every quiz and topic in it is complete: first with LearnDash's
 *    normal learndash_process_mark_complete() (when learndash_can_complete_step() agrees); if only
 *    a lesson-level rule such as a forced timer or video progression still blocks it, with
 *    learndash_process_user_course_progress_update() (an administrator's "mark complete").
 *    Lessons with an assignment are never forced: they wait for the assignment as usual.
 *  - "Next step" comes from LearnDash: learndash_course_get_step_completion_data() (4.21.3+), then
 *    learndash_course_get_step_completion_url() (4.11+), then the course's linear step order.
 *  - Work runs at the end of the request (shutdown), after LearnDash has saved the attempt.
 *
 * Only logged-in students are handled (LearnDash keeps no progress for guests).
 *
 * @package LDAE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Conditional progression.
 */
final class LDAE_Progression {

	/** Lesson post meta: 1 when the lesson's quizzes form a chain. */
	const CHAIN_META = '_ldae_quiz_chain';

	/** 1.0.8 quiz post meta (Quiz 1 -> Quiz 2). Read once to switch those lessons to chains. */
	const PAIR_META = '_ldae_pair_target';

	/** Option: data version of this feature (migration marker). */
	const VERSION_OPTION = 'ldae_progression_version';

	/** User meta: state per chain, keyed "{course_id}_{lesson_id}". */
	const STATE_META = '_ldae_progression';

	/** User meta: audit log of what the plugin did for the student (newest last). */
	const LOG_META = '_ldae_progression_log';

	/** Audit log entries kept per student. */
	const LOG_MAX = 100;

	/** Processed attempt keys kept per chain (duplicate protection). */
	const PROCESSED_MAX = 30;

	/** Outcomes older than this are not reported to the results screen (seconds). */
	const STATUS_WINDOW = 600;

	/** Seconds before the results screen moves on to the next lesson. */
	const COUNTDOWN = 10;

	/** Lesson box nonce. */
	const BOX_NONCE = 'ldae_quiz_chain_nonce';

	/** Lesson box field. */
	const FIELD = 'ldae_quiz_chain';

	/** AJAX nonce action. */
	const NONCE = 'ldae_progression';

	/**
	 * Chain messages built in this request (1.0.29): array( message text => array( type, key ) ),
	 * so the notice or results answer showing a message can apply that message's colours.
	 *
	 * @var array<string,array>
	 */
	private static $built_messages = array();

	/**
	 * Attempts waiting for shutdown processing.
	 *
	 * @var array
	 */
	private static $queue = array();

	/**
	 * True while this class completes steps (ignores the events that causes).
	 *
	 * @var bool
	 */
	private static $internal = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_migrate' ) );
		add_action( 'learndash_quiz_submitted', array( __CLASS__, 'on_quiz_submitted' ), 20, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'continue_router' ), 5 );
		add_action( 'template_redirect', array( __CLASS__, 'gate' ) );
		add_filter( 'learndash_quiz_continue_link', array( __CLASS__, 'continue_link' ), 10, 2 );
		add_filter( 'learndash_previous_step_completed', array( __CLASS__, 'allow_current_quiz' ), 10, 3 );
		add_filter( 'learndash_course_progression_enabled', array( __CLASS__, 'progression_for_current_quiz' ), 10, 2 );
		add_filter( 'the_content', array( __CLASS__, 'notices' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_ldae_progression_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'add_meta_boxes_sfwd-lessons', array( __CLASS__, 'add_lesson_box' ) );
		add_action( 'save_post_sfwd-lessons', array( __CLASS__, 'save_lesson_box' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_enqueue' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'render_user_activity' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_user_activity' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_resets' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_resets' ) );
	}

	/**
	 * Whether the feature is on (site setting).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return LDAE_Settings::is_enabled( LDAE_Settings::PROGRESSION );
	}

	/**
	 * Whether this class (or LDAE_Topic_Progression through it) is completing steps right now.
	 * Submission handlers ignore the events that causes.
	 *
	 * @return bool
	 */
	public static function is_internal() {
		return self::$internal;
	}

	/**
	 * Request cache of bypass_user(): user ID => bool.
	 *
	 * @var array
	 */
	private static $bypass = array();

	/**
	 * Whether a user bypasses every quiz chain (lesson, topic and cross-lesson): administrators
	 * (`manage_options`, which includes multisite super admins) and LearnDash admin users. For them
	 * no chain locks, redirects, notices or results-screen steps apply, and their own quiz attempts
	 * are not processed by any chain, so LearnDash works for them exactly as without this plugin.
	 * The `ldae_progression_bypass_user` filter can change who bypasses.
	 *
	 * @param int $user_id User (0 = current user).
	 * @return bool
	 */
	public static function bypass_user( $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		if ( ! isset( self::$bypass[ $user_id ] ) ) {
			$bypass = user_can( $user_id, 'manage_options' ) || ( function_exists( 'learndash_is_admin_user' ) && learndash_is_admin_user( $user_id ) );

			self::$bypass[ $user_id ] = (bool) apply_filters( 'ldae_progression_bypass_user', $bypass, $user_id );
		}
		return self::$bypass[ $user_id ];
	}

	/**
	 * One-time switch from 1.0.8 pairs: every lesson that contains a pair becomes a chain.
	 * The pair meta is left in place (ignored) so a rollback to 1.0.8 still works.
	 */
	public static function maybe_migrate() {
		if ( '1.0.9' === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		$quizzes = get_posts(
			array(
				'post_type'      => 'sfwd-quiz',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'meta_key'       => self::PAIR_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);
		foreach ( (array) $quizzes as $quiz_id ) {
			$course = self::primary_course( $quiz_id );
			$lesson = self::lesson_of( $quiz_id, $course );
			if ( $lesson ) {
				update_post_meta( $lesson, self::CHAIN_META, 1 );
			}
		}
		update_option( self::VERSION_OPTION, '1.0.9' );
	}

	// Chains.

	/**
	 * Lesson a quiz is placed in directly (0 if none).
	 *
	 * @param int $quiz_id   Quiz post ID.
	 * @param int $course_id Course ID.
	 * @return int
	 */
	public static function lesson_of( $quiz_id, $course_id ) {
		$lesson = 0;
		if ( $course_id && function_exists( 'learndash_course_get_single_parent_step' ) ) {
			$lesson = absint( learndash_course_get_single_parent_step( (int) $course_id, (int) $quiz_id, 'sfwd-lessons' ) );
		}
		if ( ! $lesson && function_exists( 'learndash_get_setting' ) ) {
			$lesson = absint( learndash_get_setting( (int) $quiz_id, 'lesson' ) );
		}
		return ( $lesson && 'sfwd-lessons' === get_post_type( $lesson ) ) ? $lesson : 0;
	}

	/**
	 * Child steps of a lesson in a course, in course builder order.
	 *
	 * @param int    $course_id Course ID.
	 * @param int    $lesson_id Lesson ID.
	 * @param string $type      'sfwd-quiz' or 'sfwd-topic'.
	 * @return int[]
	 */
	public static function lesson_children( $course_id, $lesson_id, $type ) {
		$ids = array();
		if ( $course_id && function_exists( 'learndash_course_get_children_of_step' ) ) {
			$ids = (array) learndash_course_get_children_of_step( (int) $course_id, (int) $lesson_id, $type );
		}
		return array_values( array_filter( array_map( 'absint', $ids ) ) );
	}

	/**
	 * Whether a lesson has the chain switched on.
	 *
	 * @param int $lesson_id Lesson ID.
	 * @return bool
	 */
	public static function chain_enabled( $lesson_id ) {
		return $lesson_id && (bool) get_post_meta( (int) $lesson_id, self::CHAIN_META, true );
	}

	/**
	 * The chain of a lesson in a course: its quizzes in builder order (empty when the chain is off
	 * or the lesson has fewer than two quizzes).
	 *
	 * @param int $course_id Course ID.
	 * @param int $lesson_id Lesson ID.
	 * @return int[]
	 */
	public static function chain( $course_id, $lesson_id ) {
		if ( ! self::chain_enabled( $lesson_id ) ) {
			return array();
		}
		$quizzes = self::lesson_children( $course_id, $lesson_id, 'sfwd-quiz' );
		return count( $quizzes ) >= 2 ? $quizzes : array();
	}

	/**
	 * Chain context of a quiz: course, lesson, chain and the quiz's position.
	 *
	 * @param int $quiz_id   Quiz.
	 * @param int $course_id Course.
	 * @return array|null array( 'course', 'lesson', 'chain', 'index' ) or null.
	 */
	public static function context( $quiz_id, $course_id ) {
		$lesson = self::lesson_of( $quiz_id, $course_id );
		$chain  = $lesson ? self::chain( $course_id, $lesson ) : array();
		$index  = array_search( (int) $quiz_id, $chain, true );
		if ( false === $index ) {
			return null;
		}
		return array(
			'course' => (int) $course_id,
			'lesson' => (int) $lesson,
			'chain'  => $chain,
			'index'  => (int) $index,
		);
	}

	// Results.

	/**
	 * A quiz was submitted: queue the chain logic for the end of the request, after LearnDash
	 * has saved the attempt.
	 *
	 * @param array        $quiz_data LearnDash quiz data.
	 * @param WP_User|null $user      Student.
	 */
	public static function on_quiz_submitted( $quiz_data, $user = null ) {
		if ( self::$internal || ! is_array( $quiz_data ) || ! self::enabled() ) {
			return;
		}
		$user_id = ( $user instanceof WP_User ) ? (int) $user->ID : get_current_user_id();
		if ( self::bypass_user( $user_id ) ) {
			return; // An administrator's own attempts never move a chain.
		}
		$quiz_id = self::id_of( isset( $quiz_data['quiz'] ) ? $quiz_data['quiz'] : 0 );
		if ( ! $user_id || ! $quiz_id ) {
			return;
		}
		$course_id = self::id_of( isset( $quiz_data['course'] ) ? $quiz_data['course'] : 0 );
		if ( ! $course_id ) {
			$course_id = self::primary_course( $quiz_id );
		}
		if ( ! $course_id || ! self::context( $quiz_id, $course_id ) ) {
			return; // Not in a chain: LearnDash only.
		}

		$ref = ! empty( $quiz_data['statistic_ref_id'] ) ? absint( $quiz_data['statistic_ref_id'] ) : 0;
		$at  = ! empty( $quiz_data['time'] ) ? absint( $quiz_data['time'] ) : ( ! empty( $quiz_data['completed'] ) ? absint( $quiz_data['completed'] ) : time() );

		self::log( $user_id, $course_id, $quiz_id, ! empty( $quiz_data['pass'] ) ? 'submitted_passed' : 'submitted_failed', isset( $quiz_data['percentage'] ) && is_numeric( $quiz_data['percentage'] ) ? (float) $quiz_data['percentage'] : null );

		self::$queue[] = array(
			'user'       => $user_id,
			'course'     => $course_id,
			'quiz'       => $quiz_id,
			'pass'       => ! empty( $quiz_data['pass'] ),
			'graded'     => ! empty( $quiz_data['has_graded'] ),
			'percentage' => isset( $quiz_data['percentage'] ) && is_numeric( $quiz_data['percentage'] ) ? (float) $quiz_data['percentage'] : null,
			'attempt'    => $quiz_id . ':' . ( $ref ? 'r' . $ref : 't' . $at ),
		);
		if ( 1 === count( self::$queue ) ) {
			add_action( 'shutdown', array( __CLASS__, 'process_queue' ) );
		}
	}

	/**
	 * Process queued attempts (shutdown).
	 */
	public static function process_queue() {
		$queue       = self::$queue;
		self::$queue = array();
		foreach ( $queue as $item ) {
			self::process( $item );
		}
	}

	/**
	 * Apply the chain rules to one attempt. Safe to call twice for the same attempt.
	 *
	 * @param array $item Queued attempt.
	 * @return string Outcome: 'lesson_done', 'passed', 'next', 'retry', 'locked', 'none',
	 *                'duplicate', 'invalid' or 'pending'.
	 */
	public static function process( array $item ) {
		$user   = (int) $item['user'];
		$course = (int) $item['course'];
		$quiz   = (int) $item['quiz'];
		$ctx    = self::context( $quiz, $course );
		if ( ! $ctx ) {
			self::log( $user, $course, $quiz, 'not_in_chain', $item['percentage'] );
			return 'invalid';
		}
		$chain  = $ctx['chain'];
		$index  = $ctx['index'];
		$lesson = $ctx['lesson'];
		$last   = count( $chain ) - 1;

		$states = self::get_states( $user );
		$key    = self::state_key( $course, $lesson );
		$state  = isset( $states[ $key ] ) && is_array( $states[ $key ] ) ? $states[ $key ] : array();
		$done   = isset( $state['processed'] ) ? (array) $state['processed'] : array();
		if ( in_array( $item['attempt'], $done, true ) ) {
			return 'duplicate';
		}
		if ( self::chain_was_reset( $user, $ctx, $state ) ) {
			// Progress was reset (e.g. by an administrator or for a retest): start a fresh round.
			self::log( $user, $course, $lesson, 'chain_reset_detected', null );
			$state = array( 'processed' => $done );
		}

		$next    = 0;
		$current = self::current_index( $user, $ctx, $state );
		if ( self::is_exhausted( $state ) ) {
			// All rounds used: the chain stays locked until an administrator resets it.
			self::log( $user, $course, $quiz, 'attempt_after_lock', $item['percentage'] );
			$outcome = 'exhausted';
		} elseif ( null === $current ) {
			// Chain passed (or lesson already complete outside a cycle): LearnDash only.
			self::log( $user, $course, $quiz, $item['pass'] ? 'retake_passed_after_chain' : 'retake_failed_after_chain', $item['percentage'] );
			$outcome = 'none';
		} elseif ( $index !== $current ) {
			// A locked quiz (e.g. from a tab opened earlier): LearnDash keeps the attempt; the chain ignores it.
			self::log( $user, $course, $quiz, 'locked_attempt_ignored', $item['percentage'] );
			$next    = $chain[ $current ];
			$outcome = 'locked';
		} elseif ( ! $item['pass'] && $item['graded'] ) {
			// Essay answers awaiting grading: the result is not final, so nothing is changed.
			self::log( $user, $course, $quiz, 'pending_grading', $item['percentage'] );
			$outcome = 'pending';
		} elseif ( $item['pass'] ) {
			$skipped = array();
			foreach ( $chain as $other ) {
				if ( $other === $quiz ) {
					continue;
				}
				$result = self::complete_quiz( $user, $course, $other );
				if ( 'completed' === $result ) {
					$skipped[] = $other;
				}
				self::log( $user, $course, $other, 'quiz_' . $result . '_after_pass', null );
			}
			$lesson_result = self::maybe_complete_lesson( $user, $course, $lesson );
			self::log( $user, $course, $lesson, 'lesson_' . $lesson_result, $item['percentage'] );
			$state['passed']      = true;
			$state['passed_quiz'] = $quiz;
			$state['lesson_done'] = in_array( $lesson_result, array( 'completed', 'completed_forced', 'already_complete' ), true );
			$state['skipped']     = $skipped;
			$state['pos']         = 0;
			$state['restart']     = false;
			$outcome              = in_array( $lesson_result, array( 'completed', 'completed_forced', 'already_complete' ), true ) ? 'lesson_done' : 'passed';
		} elseif ( self::is_retake( $state ) ) {
			// The single retake an administrator allowed was failed: lock the chain again, no next quiz.
			self::log( $user, $course, $quiz, 'retake_failed_locked', $item['percentage'] );
			self::retake_failed( $state );
			$outcome = 'exhausted';
		} elseif ( $index < $last ) {
			// No completion entry: the next quiz opens through the access filter.
			self::log( $user, $course, $quiz, 'quiz_failed_next', $item['percentage'] );
			$state['pos']     = $index + 1;
			$state['restart'] = false;
			$next             = $chain[ $index + 1 ];
			$outcome          = 'next';
		} elseif ( self::count_failed_round( $state, 'lesson', $course, $lesson ) ) {
			self::log( $user, $course, $quiz, 'chain_exhausted', $item['percentage'] );
			$state['pos']     = 0;
			$state['restart'] = false;
			$outcome          = 'exhausted';
		} else {
			self::log( $user, $course, $quiz, 'last_quiz_failed_restart', $item['percentage'] );
			$state['pos']     = 0;
			$state['restart'] = true;
			$outcome          = 'retry';
		}

		$done[]             = $item['attempt'];
		$state['processed'] = array_slice( $done, -self::PROCESSED_MAX );
		$state['last']      = array(
			'quiz'    => $quiz,
			'outcome' => $outcome,
			'next'    => $next,
			'time'    => time(),
		);
		$states[ $key ]     = $state;
		update_user_meta( $user, self::STATE_META, $states );
		return $outcome;
	}

	/**
	 * Complete a quiz for a student through LearnDash's own progress API (the same function as
	 * an administrator's "mark complete"), unless it is already complete.
	 *
	 * @param int $user_id   Student.
	 * @param int $course_id Course.
	 * @param int $quiz_id   Quiz.
	 * @return string 'completed', 'already_complete' or 'not_completed'.
	 */
	public static function complete_quiz( $user_id, $course_id, $quiz_id ) {
		if ( self::quiz_complete( $user_id, $quiz_id, $course_id ) ) {
			return 'already_complete';
		}
		if ( ! function_exists( 'learndash_process_user_course_progress_update' ) ) {
			return 'not_completed';
		}
		$progress       = array( 'quiz' => array( (int) $course_id => array( (int) $quiz_id => 1 ) ) );
		self::$internal = true;
		learndash_process_user_course_progress_update( (int) $user_id, $progress );
		if ( ! self::quiz_complete( $user_id, $quiz_id, $course_id ) ) {
			// LearnDash 4.12.1+: bypass step requirements; the chain itself was validated above.
			learndash_process_user_course_progress_update( (int) $user_id, $progress, true );
		}
		self::$internal = false;
		return self::quiz_complete( $user_id, $quiz_id, $course_id ) ? 'completed' : 'not_completed';
	}

	/**
	 * Lesson meta key of a chain type's own round limit.
	 *
	 * @param string $type 'lesson', 'topic' or 'cross'.
	 * @return string
	 */
	public static function max_cycles_meta_key( $type ) {
		$keys = array(
			'lesson' => '_ldae_quiz_chain_max_cycles',
			'topic'  => '_ldae_topic_chain_max_cycles',
			'cross'  => '_ldae_cross_chain_max_cycles',
		);
		return isset( $keys[ $type ] ) ? $keys[ $type ] : '';
	}

	/**
	 * Site setting for a chain type's round limit (0 = unlimited).
	 *
	 * @param string $type 'lesson', 'topic' or 'cross'.
	 * @return int
	 */
	public static function site_max_cycles( $type ) {
		$keys = array(
			'lesson' => LDAE_Settings::LESSON_MAX_CYCLES,
			'topic'  => LDAE_Settings::TOPIC_MAX_CYCLES,
			'cross'  => LDAE_Settings::CROSS_MAX_CYCLES,
		);
		return isset( $keys[ $type ] ) ? absint( LDAE_Settings::get( $keys[ $type ] ) ) : 0;
	}

	/**
	 * A lesson's own round limit for a chain type, or null when it uses the site setting.
	 *
	 * @param string $type      'lesson', 'topic' or 'cross'.
	 * @param int    $lesson_id Lesson.
	 * @return int|null
	 */
	public static function lesson_max_cycles( $type, $lesson_id ) {
		$key = self::max_cycles_meta_key( $type );
		if ( ! $key || ! $lesson_id ) {
			return null;
		}
		$raw = get_post_meta( (int) $lesson_id, $key, true );
		return ( '' === $raw || null === $raw || false === $raw || ! is_numeric( $raw ) ) ? null : absint( $raw );
	}

	/**
	 * The round limit that applies to a chain and where it comes from. A lesson's own value wins
	 * over the site setting; for a cross-lesson chain, the first lesson of the chain (course
	 * order) that has its own value.
	 *
	 * @param string $type      'lesson', 'topic' or 'cross'.
	 * @param int    $course_id Course.
	 * @param int    $lesson_id Lesson (any lesson of a cross-lesson chain).
	 * @return array array( 'max' => int, 'source' => lesson ID, or 0 for the site setting ).
	 */
	public static function max_cycles_source( $type, $course_id, $lesson_id ) {
		$lessons = array( (int) $lesson_id );
		if ( 'cross' === $type && class_exists( 'LDAE_Cross_Progression' ) ) {
			$chain = LDAE_Cross_Progression::chain( $course_id, $lesson_id );
			if ( $chain ) {
				$lessons = $chain['lessons'];
			}
		}
		foreach ( $lessons as $lesson ) {
			$own = self::lesson_max_cycles( $type, $lesson );
			if ( null !== $own ) {
				return array(
					'max'    => $own,
					'source' => (int) $lesson,
				);
			}
		}
		return array(
			'max'    => self::site_max_cycles( $type ),
			'source' => 0,
		);
	}

	/**
	 * Maximum rounds of a chain (0 = unlimited). Shared by all chain types: the lesson's own value
	 * from its chain box, else the site setting; then the `ldae_chain_max_cycles` filter.
	 *
	 * @param string $type      'lesson', 'topic' or 'cross'.
	 * @param int    $course_id Course.
	 * @param int    $lesson_id Lesson (the first lesson for cross-lesson chains).
	 * @return int
	 */
	public static function max_cycles( $type, $course_id, $lesson_id ) {
		$found = self::max_cycles_source( $type, $course_id, $lesson_id );
		return absint( apply_filters( 'ldae_chain_max_cycles', $found['max'], $type, (int) $course_id, (int) $lesson_id ) );
	}

	/**
	 * "Maximum rounds" field in a lesson's chain box (Quiz chain, Topic quiz chain, Cross-lesson
	 * quiz chain). Empty = the site setting.
	 *
	 * @param string $type      'lesson', 'topic' or 'cross'.
	 * @param int    $course_id Course.
	 * @param int    $lesson_id Lesson.
	 */
	public static function render_max_cycles_field( $type, $course_id, $lesson_id ) {
		$own  = self::lesson_max_cycles( $type, $lesson_id );
		$site = self::site_max_cycles( $type );
		$id   = 'ldae-max-cycles-' . $type;
		echo '<div class="ldae-chain-box__rounds">';
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'Maximum rounds', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</label>';
		printf(
			'<input type="number" class="small-text" id="%1$s" name="%2$s" value="%3$s" min="0" max="100" step="1" placeholder="%4$s" aria-describedby="%1$s-description" />',
			esc_attr( $id ),
			esc_attr( 'ldae_max_cycles_' . $type ),
			null === $own ? '' : (int) $own,
			esc_attr( (string) $site )
		);
		$site_text = $site > 0
			/* translators: %d: number of rounds */
			? sprintf( _n( '%d round', '%d rounds', $site, 'quiz-answers-extender-bulk-import-for-learndash' ), $site )
			: __( 'unlimited', 'quiz-answers-extender-bulk-import-for-learndash' );
		echo '<p class="description" id="' . esc_attr( $id ) . '-description">' . esc_html(
			sprintf(
				/* translators: %s: site setting, e.g. "3 rounds" or "unlimited" */
				__( 'Leave empty to use the site setting (currently %s). 0 = unlimited. A round ends when the student fails the last quiz; after the final round the chain locks until you reset it in the student\'s profile.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				$site_text
			)
		) . '</p>';
		if ( 'cross' === $type && $course_id ) {
			$found = self::max_cycles_source( $type, $course_id, $lesson_id );
			if ( $found['source'] && $found['source'] !== (int) $lesson_id ) {
				echo '<p class="ldae-field__note">' . esc_html(
					sprintf(
						/* translators: 1: rounds, 2: lesson title */
						__( 'This chain uses %1$s, set on "%2$s" (the first lesson of the chain with its own value).', 'quiz-answers-extender-bulk-import-for-learndash' ),
						$found['max'] > 0
							/* translators: %d: number of rounds */
							? sprintf( _n( '%d round', '%d rounds', $found['max'], 'quiz-answers-extender-bulk-import-for-learndash' ), $found['max'] )
							: __( 'unlimited rounds', 'quiz-answers-extender-bulk-import-for-learndash' ),
						get_the_title( $found['source'] )
					)
				) . '</p>';
			} elseif ( ! $found['source'] ) {
				echo '<p class="description">' . esc_html__( 'Applies to the whole cross-lesson chain; the first lesson of the chain with its own value decides.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
			}
		}
		echo '</div>';
	}

	/**
	 * Save the "Maximum rounds" field of a chain box. Call only after the box's nonce and the
	 * user's permission were checked.
	 *
	 * @param string $type    'lesson', 'topic' or 'cross'.
	 * @param int    $post_id Lesson.
	 */
	public static function save_max_cycles_field( $type, $post_id ) {
		$field = 'ldae_max_cycles_' . $type;
		$key   = self::max_cycles_meta_key( $type );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the caller verified the box nonce.
		if ( ! $key || ! isset( $_POST[ $field ] ) ) {
			return; // Field not on the screen: keep as it is.
		}
		$raw = trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $raw || ! is_numeric( $raw ) ) {
			delete_post_meta( (int) $post_id, $key ); // Back to the site setting.
			return;
		}
		update_post_meta( (int) $post_id, $key, (string) min( 100, max( 0, (int) floor( (float) $raw ) ) ) );
	}

	/**
	 * Count a failed round (the student failed the last quiz of the chain). Locks the chain when
	 * that was the final allowed round. Shared by all chain types.
	 *
	 * @param array  $state     Chain state (updated).
	 * @param string $type      'lesson', 'topic' or 'cross'.
	 * @param int    $course_id Course.
	 * @param int    $lesson_id Lesson (the first lesson for cross-lesson chains).
	 * @return bool Whether the chain is now locked.
	 */
	public static function count_failed_round( array &$state, $type, $course_id, $lesson_id ) {
		$state['cycles'] = ( isset( $state['cycles'] ) ? (int) $state['cycles'] : 0 ) + 1;
		$max             = self::max_cycles( $type, $course_id, $lesson_id );
		if ( $max > 0 && $state['cycles'] >= $max ) {
			$state['exhausted']  = true;
			$state['max_cycles'] = $max;
			return true;
		}
		return false;
	}

	/**
	 * Whether a chain is locked because the student used all their rounds without passing. Only an
	 * administrator's reset (profile, Quiz chain activity) unlocks it.
	 *
	 * @param mixed $state Chain state.
	 * @return bool
	 */
	public static function is_exhausted( $state ) {
		return is_array( $state ) && ! empty( $state['exhausted'] ) && empty( $state['passed'] );
	}

	/**
	 * Text about the rounds a student has left (empty without a limit).
	 *
	 * @param array  $state     Chain state.
	 * @param string $type      'lesson', 'topic' or 'cross'.
	 * @param int    $course_id Course.
	 * @param int    $lesson_id Lesson (the first lesson for cross-lesson chains).
	 * @return string
	 */
	public static function rounds_left_text( array $state, $type, $course_id, $lesson_id ) {
		$max = self::max_cycles( $type, $course_id, $lesson_id );
		if ( $max < 1 ) {
			return '';
		}
		$left = max( 0, $max - ( isset( $state['cycles'] ) ? (int) $state['cycles'] : 0 ) );
		/* translators: %d: number of rounds */
		return ' ' . sprintf( _n( 'You have %d round left.', 'You have %d rounds left.', $left, 'quiz-answers-extender-bulk-import-for-learndash' ), $left );
	}

	/**
	 * Message for a locked chain (all rounds used).
	 *
	 * @param array $state Chain state.
	 * @return string
	 */
	public static function exhausted_message( array $state ) {
		$max = isset( $state['max_cycles'] ) ? (int) $state['max_cycles'] : ( isset( $state['cycles'] ) ? (int) $state['cycles'] : 0 );

		// The administrator's own message (Settings > Conditional quiz progression), if any.
		// Plain text; every caller escapes it (esc_html() in notice_html(), textContent in progression.js).
		$custom = LDAE_Settings::get( LDAE_Settings::LOCKED_MESSAGE );
		$custom = is_scalar( $custom ) ? trim( (string) $custom ) : '';
		if ( '' !== $custom ) {
			return str_replace( '{rounds}', number_format_i18n( max( 1, $max ) ), $custom );
		}

		/* translators: %d: number of rounds */
		return sprintf( _n( 'You have used your %d round for this quiz sequence without passing, so its quizzes are locked. Please contact your instructor to unlock it.', 'You have used all %d rounds for this quiz sequence without passing, so its quizzes are locked. Please contact your instructor to unlock it.', max( 1, $max ), 'quiz-answers-extender-bulk-import-for-learndash' ), max( 1, $max ) );
	}

	/**
	 * A results-screen pass / fail message: the administrator's own message for this chain type
	 * (Settings > Conditional quiz progression > "... quiz chain messages"), or the built-in one.
	 * Shared by all chain types.
	 *
	 * Placeholders in the custom message: {quiz}, {next}, {lesson}, {topic}, {passed}, {rounds_left}. The rounds-left
	 * sentence is added to the built-in message as before, and to a custom message that does not
	 * place {rounds_left} itself. Plain text; escaped where shown (textContent in progression.js).
	 *
	 * @param string $type    'lesson', 'topic' or 'cross'.
	 * @param string $which   Results screen: 'pass', 'pass_partial', 'fail_next', 'fail_last'. Page
	 *                        notices (1.0.28): 'notice_next', 'notice_retry', 'notice_order',
	 *                        'notice_blocked', 'notice_skipped'.
	 * @param string $default Built-in message (translated, already filled in).
	 * @param array  $vars    Placeholder values: 'quiz', 'next', 'lesson', 'topic', 'passed' (titles).
	 * @param string $rounds  Rounds-left text from rounds_left_text() ('' when not used).
	 * @return string
	 */
	public static function chain_message( $type, $which, $default, array $vars = array(), $rounds = '' ) {
		$keys   = array(
			'lesson' => LDAE_Settings::LESSON_MESSAGES,
			'topic'  => LDAE_Settings::TOPIC_MESSAGES,
			'cross'  => LDAE_Settings::CROSS_MESSAGES,
			'exam'   => LDAE_Settings::EXAM_MESSAGES, // Exam versions (1.0.32).
			'carry'  => LDAE_Settings::CARRY_MESSAGES, // Carry-forward quizzes (1.0.36).
			'rfe'    => LDAE_Settings::RFE_MESSAGES, // Random final exam (1.0.41).
		);
		$stored = isset( $keys[ $type ] ) ? LDAE_Settings::get( $keys[ $type ] ) : array();
		$custom = ( is_array( $stored ) && isset( $stored[ $which ] ) && is_scalar( $stored[ $which ] ) ) ? trim( (string) $stored[ $which ] ) : '';
		$rounds = (string) $rounds;

		if ( '' === $custom ) {
			$message = (string) $default . $rounds; // Exactly the message of earlier versions.
		} else {
			$message = strtr(
				$custom,
				array(
					'{quiz}'        => isset( $vars['quiz'] ) ? (string) $vars['quiz'] : '',
					'{next}'        => isset( $vars['next'] ) ? (string) $vars['next'] : '',
					'{lesson}'      => isset( $vars['lesson'] ) ? (string) $vars['lesson'] : '',
					'{topic}'       => isset( $vars['topic'] ) ? (string) $vars['topic'] : '',
					'{passed}'      => isset( $vars['passed'] ) ? (string) $vars['passed'] : '',
					'{rounds_left}' => trim( $rounds ),
				) + self::extra_placeholders( $vars )
			);
			if ( '' !== trim( $rounds ) && false === strpos( $custom, '{rounds_left}' ) ) {
				$message .= $rounds;
			}
		}
		$message = (string) apply_filters( 'ldae_chain_message', $message, $type, $which, $vars, '' !== $custom );
		self::$built_messages[ $message ] = array( (string) $type, (string) $which ); // For message_style_vars() (1.0.29).
		return $message;
	}

	/**
	 * Placeholders beyond the chain ones (1.0.32, used by exam versions): every other key of
	 * $vars becomes {key}.
	 *
	 * @param array $vars Placeholder values.
	 * @return array<string,string>
	 */
	private static function extra_placeholders( array $vars ) {
		$out = array();
		foreach ( $vars as $name => $value ) {
			if ( is_string( $name ) && is_scalar( $value ) && ! in_array( $name, array( 'quiz', 'next', 'lesson', 'topic', 'passed', 'rounds_left' ), true ) ) {
				$out[ '{' . $name . '}' ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * Remember which setting a message text belongs to, so its colours are applied when it is
	 * shown (1.0.32; for messages changed by a filter after chain_message()).
	 *
	 * @param string $message Message text.
	 * @param string $type    Message type ('lesson', 'topic', 'cross' or 'exam').
	 * @param string $which   Message key.
	 */
	public static function remember_message( $message, $type, $which ) {
		self::$built_messages[ (string) $message ] = array( (string) $type, (string) $which );
	}

	/**
	 * CSS custom properties of a chain message's own colours (1.0.29), for the notice showing it.
	 * Empty when the message has no custom colours (or was not built by chain_message()), so the
	 * notice keeps its built-in colours exactly as before.
	 *
	 * @param string $message Message text, as returned by chain_message().
	 * @param string $kind    Notice style (next|retry|lesson|skip|locked|info): picks the icon.
	 * @return array<string,string> CSS property => value.
	 */
	public static function message_style_vars( $message, $kind ) {
		$message = (string) $message;
		if ( '' === $message || ! isset( self::$built_messages[ $message ] ) ) {
			return array();
		}
		list( $type, $which ) = self::$built_messages[ $message ];
		$colors               = LDAE_Settings::message_colors( $type, $which );
		$vars                 = array();
		if ( ! empty( $colors['text'] ) ) {
			$vars['--ldae-notice-text'] = $colors['text'];
		}
		if ( ! empty( $colors['background'] ) ) {
			$vars['--ldae-notice-bg'] = $colors['background'];
		}
		if ( ! empty( $colors['accent'] ) ) {
			$accent                             = $colors['accent'];
			$vars['--ldae-notice-accent']       = $accent;
			$vars['--ldae-notice-border']       = self::mix_color( $accent, '#ffffff', 0.65 );
			$vars['--ldae-notice-button']       = $accent;
			$vars['--ldae-notice-button-hover'] = self::mix_color( $accent, '#000000', 0.2 );
			$icon                               = self::notice_icon( $kind, $accent );
			if ( '' !== $icon ) {
				$vars['--ldae-notice-icon'] = $icon;
			}
		}
		return (array) apply_filters( 'ldae_chain_message_style_vars', $vars, $message, $kind, $type, $which );
	}

	/**
	 * Inline style attribute value from message_style_vars() ('' when there is nothing to set).
	 *
	 * @param string $message Message text.
	 * @param string $kind    Notice style.
	 * @return string
	 */
	public static function message_style( $message, $kind ) {
		$css = '';
		foreach ( self::message_style_vars( $message, $kind ) as $property => $value ) {
			$css .= $property . ':' . $value . ';';
		}
		return $css;
	}

	/**
	 * A results-screen answer with the colours of its message added as "colors" (1.0.29);
	 * progression.js sets them on the notice. Answers without custom colours are unchanged.
	 *
	 * @param mixed $data Status answer.
	 * @return mixed
	 */
	public static function with_message_colors( $data ) {
		if ( is_array( $data ) && ! empty( $data['message'] ) && ! empty( $data['action'] ) ) {
			$vars = self::message_style_vars( (string) $data['message'], (string) $data['action'] );
			if ( $vars ) {
				$data['colors'] = $vars;
			}
		}
		return $data;
	}

	/**
	 * Mix two '#rrggbb' / '#rgb' colours.
	 *
	 * @param string $color  Base colour.
	 * @param string $with   Colour mixed in.
	 * @param float  $amount Share of $with (0..1).
	 * @return string '#rrggbb'.
	 */
	private static function mix_color( $color, $with, $amount ) {
		$a = self::rgb( $color );
		$b = self::rgb( $with );
		$out = '#';
		for ( $i = 0; $i < 3; $i++ ) {
			$out .= sprintf( '%02x', (int) round( $a[ $i ] * ( 1 - $amount ) + $b[ $i ] * $amount ) );
		}
		return $out;
	}

	/**
	 * RGB values of a hex colour.
	 *
	 * @param string $hex '#rrggbb' or '#rgb'.
	 * @return int[]
	 */
	private static function rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return array( 0, 0, 0 );
		}
		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	/**
	 * The notice style's icon (same shapes as assets/css/frontend.css) in a given colour.
	 *
	 * @param string $kind  Notice style.
	 * @param string $color Hex colour.
	 * @return string CSS url() value, '' for styles without an icon.
	 */
	private static function notice_icon( $kind, $color ) {
		$fill = '%23' . ltrim( (string) $color, '#' );
		switch ( $kind ) {
			case 'next':
			case 'retry':
				$svg = "%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Ccircle cx='12' cy='12' r='11' fill='{$fill}'/%3E%3Cpath d='M8 8l8 8M16 8l-8 8' stroke='%23fff' stroke-width='2.4' stroke-linecap='round'/%3E%3C/svg%3E";
				break;
			case 'lesson':
			case 'skip':
				$svg = "%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Ccircle cx='12' cy='12' r='11' fill='{$fill}'/%3E%3Cpath d='M7 12.5l3.2 3.2L17 9' fill='none' stroke='%23fff' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E";
				break;
			case 'locked':
				$svg = "%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Ccircle cx='12' cy='12' r='11' fill='{$fill}'/%3E%3Cpath d='M12 6.5v7' stroke='%23fff' stroke-width='2.4' stroke-linecap='round'/%3E%3Ccircle cx='12' cy='17.3' r='1.5' fill='%23fff'/%3E%3C/svg%3E";
				break;
			case 'info':
				$svg = "%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Ccircle cx='12' cy='12' r='11' fill='{$fill}'/%3E%3Ccircle cx='12' cy='7.2' r='1.5' fill='%23fff'/%3E%3Cpath d='M12 10.8v6.5' stroke='%23fff' stroke-width='2.4' stroke-linecap='round'/%3E%3C/svg%3E";
				break;
			default:
				return '';
		}
		return 'url("data:image/svg+xml,' . $svg . '")';
	}

	/**
	 * Notice on a quiz that was completed for the student by passing another quiz of the chain
	 * (built-in message, or the chain type's "notice_skipped" message). Shared by all chain types.
	 *
	 * @param string $type      'lesson', 'topic' or 'cross'.
	 * @param array  $state     Chain state.
	 * @param int    $quiz_id   The quiz being viewed.
	 * @param int    $lesson_id Its lesson.
	 * @return string
	 */
	public static function skipped_message( $type, array $state, $quiz_id, $lesson_id ) {
		$passed = get_the_title( isset( $state['passed_quiz'] ) ? (int) $state['passed_quiz'] : 0 );
		return self::chain_message(
			$type,
			'notice_skipped',
			sprintf(
				/* translators: %s: title of the quiz the student passed */
				__( 'You have already completed this quiz by passing "%s". You don\'t need to take it.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				$passed
			),
			array(
				'passed' => $passed,
				'quiz'   => get_the_title( (int) $quiz_id ),
				'lesson' => get_the_title( (int) $lesson_id ),
			)
		);
	}

	/**
	 * Results-screen data for a locked chain (no button; LearnDash's Restart is hidden).
	 *
	 * @param array $state Chain state.
	 * @return array
	 */
	public static function exhausted_status( array $state ) {
		return array(
			'action'  => 'locked',
			'message' => self::exhausted_message( $state ),
			'label'   => '',
			'url'     => '',
		);
	}

	/**
	 * Rounds a student still has after passing a chain, for retakes (-1 = unlimited, no limit set).
	 * The passing round counts as used, as do the rounds failed before it and every retake since:
	 * used = failed rounds + 1 + retakes after passing. A raised limit gives rounds back.
	 *
	 * @param array  $state     Chain state (passed).
	 * @param string $type      'lesson', 'topic' or 'cross'.
	 * @param int    $course_id Course.
	 * @param int    $lesson_id Lesson (the first lesson for cross-lesson chains).
	 * @return int
	 */
	public static function passed_rounds_left( array $state, $type, $course_id, $lesson_id ) {
		$max = self::max_cycles( $type, $course_id, $lesson_id );
		if ( $max < 1 ) {
			return -1;
		}
		$used = ( isset( $state['cycles'] ) ? (int) $state['cycles'] : 0 ) + 1 + ( isset( $state['retakes'] ) ? (int) $state['retakes'] : 0 );
		return max( 0, $max - $used );
	}

	/**
	 * Whether a passed chain's quizzes are locked against retakes because no rounds are left.
	 *
	 * @param mixed  $state     Chain state.
	 * @param string $type      'lesson', 'topic' or 'cross'.
	 * @param int    $course_id Course.
	 * @param int    $lesson_id Lesson (the first lesson for cross-lesson chains).
	 * @return bool
	 */
	public static function passed_retakes_locked( $state, $type, $course_id, $lesson_id ) {
		return is_array( $state ) && ! empty( $state['passed'] ) && 0 === self::passed_rounds_left( $state, $type, $course_id, $lesson_id );
	}

	/**
	 * Whether a locked chain is open for ONE retake of one quiz, granted by an administrator in the
	 * student's profile ("Allow one retake"). During it only that quiz opens (its position is the
	 * student's current position); passing it passes the chain as usual, failing it locks the chain
	 * again without moving on. Shared by all chain types.
	 *
	 * @param mixed $state Chain state.
	 * @return bool
	 */
	public static function is_retake( $state ) {
		return is_array( $state ) && isset( $state['retake'] ) && empty( $state['passed'] ) && empty( $state['exhausted'] );
	}

	/**
	 * The single retake was failed: lock the chain again, on the same quiz, with the same round
	 * count. Shared by all chain types.
	 *
	 * @param array $state Chain state (updated).
	 */
	public static function retake_failed( array &$state ) {
		$state['exhausted'] = true;
		$state['restart']   = false;
		if ( empty( $state['max_cycles'] ) ) {
			$state['max_cycles'] = max( 1, isset( $state['cycles'] ) ? (int) $state['cycles'] : 0 );
		}
		unset( $state['retake'] );
	}

	/**
	 * Mark lessons and topics complete for a student with LearnDash's administrator progress update
	 * (learndash_process_user_course_progress_update(), forced), WITHOUT touching anything else.
	 *
	 * That LearnDash function is made for the profile screen, which sends a student's COMPLETE course
	 * record. Sending only some steps can make LearnDash save that partial record (or merge it into
	 * the progress it loaded at the start of the request), so steps completed elsewhere in the course
	 * (by LearnDash, another quiz chain, or earlier in this request) could become incomplete again.
	 * So the update always sends the student's full stored course record (`_sfwd-course_progress`,
	 * read fresh) with the requested steps added. Every quiz chain type uses this one helper.
	 *
	 * @param int   $user_id   Student.
	 * @param int   $course_id Course.
	 * @param int[] $lessons   Lessons to mark complete.
	 * @param array $topics    Lesson ID => topic IDs to mark complete.
	 * @return bool Whether LearnDash was called.
	 */
	public static function update_course_steps( $user_id, $course_id, array $lessons, array $topics ) {
		if ( ! function_exists( 'learndash_process_user_course_progress_update' ) || ( ! $lessons && ! $topics ) ) {
			return false;
		}
		$user_id   = (int) $user_id;
		$course_id = (int) $course_id;
		$all       = get_user_meta( $user_id, '_sfwd-course_progress', true );
		$record    = ( is_array( $all ) && isset( $all[ $course_id ] ) && is_array( $all[ $course_id ] ) ) ? $all[ $course_id ] : array();
		if ( ! isset( $record['lessons'] ) || ! is_array( $record['lessons'] ) ) {
			$record['lessons'] = array();
		}
		if ( ! isset( $record['topics'] ) || ! is_array( $record['topics'] ) ) {
			$record['topics'] = array();
		}
		foreach ( $lessons as $lesson ) {
			$record['lessons'][ (int) $lesson ] = 1;
		}
		foreach ( $topics as $lesson => $lesson_topics ) {
			if ( ! isset( $record['topics'][ (int) $lesson ] ) || ! is_array( $record['topics'][ (int) $lesson ] ) ) {
				$record['topics'][ (int) $lesson ] = array();
			}
			foreach ( (array) $lesson_topics as $topic ) {
				$record['topics'][ (int) $lesson ][ (int) $topic ] = 1;
			}
		}
		$was            = self::$internal;
		self::$internal = true;
		learndash_process_user_course_progress_update( $user_id, array( 'course' => array( $course_id => $record ) ), true );
		self::$internal = $was;
		return true;
	}

	/**
	 * Mark (or unmark) that steps are being completed by the plugin, so submission handlers ignore
	 * the events that causes. Used by LDAE_Topic_Progression around its progress updates.
	 *
	 * @param bool $on On.
	 */
	public static function set_internal( $on ) {
		self::$internal = (bool) $on;
	}

	/**
	 * Complete the lesson once all its quizzes and topics are complete.
	 *
	 * 1. LearnDash's normal completion (its own rules: timer, video, assignments).
	 * 2. If only a lesson-level rule such as a forced timer or video progression still blocks it,
	 *    LearnDash's administrator progress update marks it complete. Never for lessons with an
	 *    assignment, and only while `ldae_progression_force_lesson_completion` allows it.
	 *
	 * @param int $user_id   Student.
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return string 'completed', 'completed_forced', 'already_complete', 'needs_assignment',
	 *                'not_ready' or 'unavailable'.
	 */
	public static function maybe_complete_lesson( $user_id, $course_id, $lesson_id ) {
		if ( ! function_exists( 'learndash_is_lesson_complete' ) ) {
			return 'unavailable';
		}
		if ( learndash_is_lesson_complete( (int) $user_id, (int) $lesson_id, (int) $course_id ) ) {
			return 'already_complete';
		}
		foreach ( self::lesson_children( $course_id, $lesson_id, 'sfwd-quiz' ) as $quiz_id ) {
			if ( ! self::quiz_complete( $user_id, $quiz_id, $course_id ) ) {
				return 'not_ready';
			}
		}
		foreach ( self::lesson_children( $course_id, $lesson_id, 'sfwd-topic' ) as $topic_id ) {
			if ( ! function_exists( 'learndash_is_topic_complete' ) || ! learndash_is_topic_complete( (int) $user_id, (int) $topic_id, (int) $course_id ) ) {
				return 'not_ready';
			}
		}

		// 1. LearnDash's normal lesson completion.
		if ( function_exists( 'learndash_process_mark_complete' ) && ( ! function_exists( 'learndash_can_complete_step' ) || learndash_can_complete_step( (int) $user_id, (int) $lesson_id, (int) $course_id ) ) ) {
			self::$internal = true;
			learndash_process_mark_complete( (int) $user_id, (int) $lesson_id, false, (int) $course_id );
			self::$internal = false;
			if ( learndash_is_lesson_complete( (int) $user_id, (int) $lesson_id, (int) $course_id ) ) {
				return 'completed';
			}
		}

		// 2. Every quiz and topic is done; only a lesson-level rule still blocks it.
		if ( self::lesson_has_assignments( $lesson_id ) ) {
			return 'needs_assignment';
		}
		if ( ! apply_filters( 'ldae_progression_force_lesson_completion', true, $lesson_id, $course_id, $user_id ) || ! function_exists( 'learndash_process_user_course_progress_update' ) ) {
			return 'not_ready';
		}
		self::update_course_steps( $user_id, $course_id, array( $lesson_id ), array() ); // Full record: nothing else is touched.
		$stored = get_user_meta( (int) $user_id, '_sfwd-course_progress', true );
		$done   = learndash_is_lesson_complete( (int) $user_id, (int) $lesson_id, (int) $course_id ) || ! empty( $stored[ (int) $course_id ]['lessons'][ (int) $lesson_id ] );
		return $done ? 'completed_forced' : 'not_ready';
	}

	/**
	 * Whether a lesson requires an assignment upload.
	 *
	 * @param int $lesson_id Lesson.
	 * @return bool
	 */
	public static function lesson_has_assignments( $lesson_id ) {
		if ( function_exists( 'learndash_lesson_hasassignments' ) ) {
			$post = get_post( (int) $lesson_id );
			return $post ? (bool) learndash_lesson_hasassignments( $post ) : false;
		}
		return function_exists( 'learndash_get_setting' ) && 'on' === learndash_get_setting( (int) $lesson_id, 'lesson_assignment_upload' );
	}

	/**
	 * Whether a quiz is complete for a student (LearnDash's own check).
	 *
	 * @param int $user_id   Student.
	 * @param int $quiz_id   Quiz.
	 * @param int $course_id Course.
	 * @return bool
	 */
	public static function quiz_complete( $user_id, $quiz_id, $course_id ) {
		return function_exists( 'learndash_is_quiz_complete' ) && (bool) learndash_is_quiz_complete( (int) $user_id, (int) $quiz_id, (int) $course_id );
	}

	// Order gate and notices.

	/**
	 * Where a student may not open a chain quiz right now, the URL to send them to instead.
	 *
	 * @param int   $user_id Student.
	 * @param array $ctx     Chain context of the quiz.
	 * @return string Empty when the quiz may be opened.
	 */
	public static function gate_url( $user_id, array $ctx ) {
		if ( self::is_exhausted( self::state( $user_id, $ctx['course'], $ctx['lesson'] ) ) ) {
			return add_query_arg( 'ldae_exhausted', 1, self::step_url( $ctx['lesson'], $ctx['course'] ) ); // Every chain quiz is locked.
		}
		$current = self::current_index( $user_id, $ctx );
		if ( null === $current || $ctx['index'] === $current ) {
			return ''; // Chain open, or this is the student's current quiz.
		}
		$state = self::state( $user_id, $ctx['course'], $ctx['lesson'] );
		$pos   = $current;
		if ( ! empty( $state['restart'] ) ) {
			return add_query_arg( 'ldae_retry', $ctx['lesson'], self::step_url( $ctx['lesson'], $ctx['course'] ) );
		}
		return add_query_arg( 'ldae_order', 1, self::step_url( $ctx['chain'][ $pos ], $ctx['course'] ) );
	}

	/**
	 * LearnDash `learndash_quiz_continue_link` filter. LearnDash builds its "Continue" button when
	 * the quiz page loads (before the result is known) and points it at the lesson. On chain
	 * quizzes the link goes through continue_router() instead, which sends a student who passed the
	 * chain to the next lesson, and anyone else to the lesson as before.
	 *
	 * @param string $html Continue link HTML.
	 * @param string $url  Continue link URL.
	 * @return string
	 */
	public static function continue_link( $html, $url = '' ) {
		if ( self::bypass_user() ) {
			return $html; // Administrators bypass every quiz chain.
		}
		$url = (string) $url;
		if ( '' === $url || ! self::enabled() || ! is_user_logged_in() || ! is_singular( 'sfwd-quiz' ) ) {
			return $html;
		}
		$quiz_id = get_queried_object_id();
		$ctx     = self::context( $quiz_id, self::primary_course( $quiz_id ) );
		if ( ! $ctx ) {
			return $html;
		}
		$router = esc_url( add_query_arg( 'ldae_continue', $ctx['lesson'], self::step_url( $ctx['lesson'], $ctx['course'] ) ) );
		foreach ( array_unique( array( esc_url( $url ), esc_attr( $url ), $url ) ) as $needle ) {
			if ( '' !== $needle && false !== strpos( (string) $html, $needle ) ) {
				return str_replace( $needle, $router, (string) $html );
			}
		}
		return $html;
	}

	/**
	 * "Continue" after a chain quiz: lesson URL with ?ldae_continue={lesson}. A student who passed
	 * the chain (lesson complete) goes to the next lesson; otherwise the lesson page shows as usual.
	 */
	public static function continue_router() {
		if ( self::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		if ( ! isset( $_GET['ldae_continue'] ) || ! self::enabled() || ! is_user_logged_in() ) {
			return;
		}
		$lesson = absint( wp_unslash( $_GET['ldae_continue'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $lesson || 'sfwd-lessons' !== get_post_type( $lesson ) ) {
			return;
		}
		$user   = get_current_user_id();
		$course = self::primary_course( $lesson );
		$state  = self::state( $user, $course, $lesson );
		if ( ! empty( $state['passed'] ) && function_exists( 'learndash_is_lesson_complete' ) && learndash_is_lesson_complete( $user, $lesson, $course ) ) {
			wp_safe_redirect( self::next_url( $user, $course, $lesson ) );
			exit;
		}
	}

	/**
	 * The student's current quiz in a chain (index), or null when the chain is open: passed, or the
	 * lesson is already complete and no cycle is running.
	 *
	 * @param int        $user_id Student.
	 * @param array      $ctx     Chain context.
	 * @param array|null $state   State (read when null).
	 * @return int|null
	 */
	public static function current_index( $user_id, array $ctx, $state = null ) {
		$state = is_array( $state ) ? $state : self::state( $user_id, $ctx['course'], $ctx['lesson'] );
		if ( ! empty( $state['passed'] ) ) {
			return self::chain_was_reset( $user_id, $ctx, $state ) ? 0 : null; // A reset starts a fresh cycle.
		}
		$in_cycle = isset( $state['pos'] ) || ! empty( $state['restart'] );
		if ( ! $in_cycle && function_exists( 'learndash_is_lesson_complete' ) && learndash_is_lesson_complete( (int) $user_id, (int) $ctx['lesson'], (int) $ctx['course'] ) ) {
			return null; // Lesson finished before the chain was switched on.
		}
		if ( ! empty( $state['restart'] ) ) {
			return 0;
		}
		$pos = isset( $state['pos'] ) ? (int) $state['pos'] : 0;
		return min( max( 0, $pos ), count( $ctx['chain'] ) - 1 );
	}

	/**
	 * Whether a passed chain was reset since (progress reset by an administrator, a retest, ...).
	 * A passed chain leaves every chain quiz complete (and the lesson, when the chain completed
	 * it); if any of that is gone, the chain counts as not passed and a fresh cycle starts.
	 * Checking all quizzes (not only the one that was passed) matters: right after a new attempt
	 * is saved, the quiz just retaken is complete again even after a reset.
	 *
	 * @param int   $user_id Student.
	 * @param array $ctx     Chain context.
	 * @param array $state   Chain state.
	 * @return bool
	 */
	private static function chain_was_reset( $user_id, array $ctx, array $state ) {
		if ( empty( $state['passed'] ) ) {
			return false;
		}
		foreach ( $ctx['chain'] as $quiz_id ) {
			if ( ! self::quiz_complete( $user_id, $quiz_id, $ctx['course'] ) ) {
				return true;
			}
		}
		return ! empty( $state['lesson_done'] ) && function_exists( 'learndash_is_lesson_complete' ) && ! learndash_is_lesson_complete( (int) $user_id, (int) $ctx['lesson'], (int) $ctx['course'] );
	}

	/**
	 * LearnDash `learndash_previous_step_completed` filter: under Linear progression, open the
	 * student's current chain quiz although the quiz before it was failed (not completed).
	 * Only the step directly before the current quiz is reported as completed; nothing is saved.
	 *
	 * @param bool $completed    Whether LearnDash considers the previous step completed.
	 * @param int  $prev_step_id Previous step ID.
	 * @param int  $user_id      User ID.
	 * @return bool
	 */
	public static function allow_current_quiz( $completed, $prev_step_id = 0, $user_id = 0 ) {
		if ( $completed || ! self::enabled() ) {
			return $completed;
		}
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$prev    = absint( $prev_step_id );
		if ( ! $user_id || ! $prev || 'sfwd-quiz' !== get_post_type( $prev ) ) {
			return $completed;
		}
		$ctx = self::context( $prev, self::primary_course( $prev ) );
		if ( ! $ctx ) {
			return $completed;
		}
		$state = self::state( $user_id, $ctx['course'], $ctx['lesson'] );
		if ( self::is_exhausted( $state ) ) {
			return $completed;
		}
		$current = self::current_index( $user_id, $ctx, $state );
		return ( null !== $current && $ctx['index'] + 1 === $current ) ? true : $completed;
	}

	/**
	 * Request cache for progression_for_current_quiz(): course ID => bool (Linear off).
	 *
	 * @var array
	 */
	private static $progression_off = array();

	/**
	 * Re-entry guard for progression_for_current_quiz().
	 *
	 * @var bool
	 */
	private static $checking_progression = false;

	/**
	 * LearnDash `learndash_course_progression_enabled` filter: report Linear progression as off for
	 * the one request in which a student opens or submits their current chain quiz (not the first
	 * quiz, whose earlier steps stay under Linear). LearnDash then shows and grades that quiz
	 * although the quiz before it was failed. Every other page keeps Linear progression; the
	 * plugin's own lock has already sent the student away from any other chain quiz.
	 *
	 * @param bool $enabled   Whether course progression is enabled.
	 * @param int  $course_id Course ID.
	 * @return bool
	 */
	public static function progression_for_current_quiz( $enabled, $course_id = 0 ) {
		$course_id = absint( $course_id );
		if ( ! $enabled || ! $course_id || self::$checking_progression || ! self::enabled() ) {
			return $enabled;
		}
		if ( ! isset( self::$progression_off[ $course_id ] ) ) {
			self::$checking_progression        = true;
			self::$progression_off[ $course_id ] = self::request_is_current_quiz( $course_id );
			self::$checking_progression        = false;
		}
		return self::$progression_off[ $course_id ] ? false : $enabled;
	}

	/**
	 * Whether this request is the logged-in student viewing or submitting their current chain
	 * quiz (index 1 or later) in an active cycle of this course.
	 *
	 * @param int $course_id Course ID.
	 * @return bool
	 */
	private static function request_is_current_quiz( $course_id ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		$quiz_id = self::request_quiz_id();
		if ( ! $quiz_id ) {
			return false;
		}
		$ctx = self::context( $quiz_id, $course_id );
		if ( ! $ctx || $ctx['index'] < 1 ) {
			return false;
		}
		$state = self::state( $user_id, $ctx['course'], $ctx['lesson'] );
		return ! self::is_exhausted( $state ) && self::current_index( $user_id, $ctx, $state ) === $ctx['index'];
	}

	/**
	 * Quiz this request is about: the quiz page being viewed, or the quiz of any LearnDash /
	 * ProQuiz AJAX request - checking answers, saving progress and the final "quiz completed"
	 * save that records the attempt and fires `learndash_quiz_submitted`.
	 *
	 * @return int
	 */
	public static function request_quiz_id() {
		if ( wp_doing_ajax() ) {
			// phpcs:disable WordPress.Security.NonceVerification -- LearnDash verifies its own requests; only IDs are read.
			$action = isset( $_POST['action'] ) && is_scalar( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
			if ( '' === $action && isset( $_REQUEST['action'] ) && is_scalar( $_REQUEST['action'] ) ) {
				$action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );
			}
			$quiz_actions = (array) apply_filters( 'ldae_progression_quiz_ajax_prefixes', array( 'ld_adv_quiz', 'wp_pro_quiz', 'learndash' ) );
			$is_quiz_ajax = false;
			foreach ( $quiz_actions as $prefix ) {
				if ( '' !== $prefix && 0 === strpos( $action, (string) $prefix ) ) {
					$is_quiz_ajax = true;
					break;
				}
			}
			if ( ! $is_quiz_ajax ) {
				return 0;
			}
			// Quiz IDs sit at the top level or inside data[] depending on the request.
			$sources = array( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only absint() values are used.
			if ( ! empty( $_POST['data'] ) && is_array( $_POST['data'] ) ) {
				$sources[] = wp_unslash( $_POST['data'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
			// phpcs:enable
			foreach ( $sources as $source ) {
				foreach ( array( 'quiz', 'quiz_id', 'quiz_post_id' ) as $field ) {
					$quiz = isset( $source[ $field ] ) && is_scalar( $source[ $field ] ) ? absint( $source[ $field ] ) : 0;
					if ( $quiz && 'sfwd-quiz' === get_post_type( $quiz ) ) {
						return $quiz;
					}
				}
				foreach ( array( 'quizId', 'quiz_pro_id' ) as $field ) {
					$pro = isset( $source[ $field ] ) && is_scalar( $source[ $field ] ) ? absint( $source[ $field ] ) : 0;
					$quiz = $pro ? LDAE_Helpers::get_quiz_post_id_by_pro_id( $pro ) : 0;
					if ( $quiz && 'sfwd-quiz' === get_post_type( $quiz ) ) {
						return $quiz;
					}
				}
			}
			return 0;
		}
		if ( ! did_action( 'wp' ) || ! is_singular( 'sfwd-quiz' ) ) {
			return 0;
		}
		return (int) get_queried_object_id();
	}

	/**
	 * A chain quiz that is not the student's current one: send them to the right place.
	 * Chain quiz pages are never cached during a cycle, so browser history cannot show them.
	 */
	public static function gate() {
		if ( self::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular( 'sfwd-quiz' ) ) {
			return;
		}
		$quiz_id = get_queried_object_id();
		$ctx     = self::context( $quiz_id, self::primary_course( $quiz_id ) );
		if ( ! $ctx ) {
			return;
		}
		if ( null !== self::current_index( get_current_user_id(), $ctx ) ) {
			nocache_headers();
		}
		$url = self::gate_url( get_current_user_id(), $ctx );
		if ( $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * Notices: the lesson after a failed round, a quiz the student was sent to, and quizzes
	 * completed for them by passing another quiz of the chain.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function notices( $content ) {
		if ( self::bypass_user() ) {
			return $content; // Administrators bypass every quiz chain.
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post_id = get_the_ID();
		$user_id = get_current_user_id();
		$type    = get_post_type( $post_id );
		$course  = self::primary_course( $post_id );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( 'sfwd-lessons' === $type && isset( $_GET['ldae_exhausted'] ) && self::chain( $course, $post_id ) ) {
			$state = self::state( $user_id, $course, $post_id );
			if ( self::is_exhausted( $state ) ) {
				return self::notice_html( self::exhausted_message( $state ), '', '', 'locked' ) . $content;
			}
		}
		if ( 'sfwd-lessons' === $type && isset( $_GET['ldae_retry'] ) ) {
			$chain = self::chain( $course, $post_id );
			$state = self::state( $user_id, $course, $post_id );
			if ( $chain && ! empty( $state['restart'] ) && empty( $state['passed'] ) ) {
				$message = self::chain_message(
					'lesson',
					'notice_retry',
					sprintf(
						/* translators: 1: last quiz title, 2: first quiz title */
						__( 'You didn\'t pass "%1$s". Review this lesson, then start again with "%2$s".', 'quiz-answers-extender-bulk-import-for-learndash' ),
						get_the_title( end( $chain ) ),
						get_the_title( $chain[0] )
					),
					array(
						'quiz'   => get_the_title( end( $chain ) ),
						'next'   => get_the_title( $chain[0] ),
						'lesson' => get_the_title( $post_id ),
					)
				);
				/* translators: %s: first quiz title */
				$button = sprintf( __( 'Start "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $chain[0] ) );
				return self::notice_html( $message, $button, self::step_url( $chain[0], $course ), 'retry' ) . $content;
			}
		}

		if ( 'sfwd-quiz' === $type ) {
			$ctx = self::context( $post_id, $course );
			if ( $ctx ) {
				$state = self::state( $user_id, $course, $ctx['lesson'] );
				if ( isset( $_GET['ldae_order'] ) && self::current_index( $user_id, $ctx, $state ) === $ctx['index'] ) {
					$message = self::chain_message(
						'lesson',
						'notice_order',
						__( 'This is your current quiz in this lesson. The other quizzes are locked until you finish it.', 'quiz-answers-extender-bulk-import-for-learndash' ),
						array(
							'quiz'   => get_the_title( $post_id ),
							'lesson' => get_the_title( $ctx['lesson'] ),
						)
					);
					return self::notice_html( $message, '', '', 'info' ) . $content;
				}
				$skipped = isset( $state['skipped'] ) ? array_map( 'intval', (array) $state['skipped'] ) : array();
				if ( ! empty( $state['passed'] ) && in_array( (int) $post_id, $skipped, true ) && self::quiz_complete( $user_id, $post_id, $course ) ) {
					$message = self::skipped_message( 'lesson', $state, $post_id, $ctx['lesson'] );
					return self::notice_html( $message, __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ), self::next_url( $user_id, $course, $ctx['lesson'] ), 'skip' ) . $content;
				}
			}
		}
		// phpcs:enable
		return $content;
	}

	/**
	 * Notice markup.
	 *
	 * @param string $message Message.
	 * @param string $button  Button label.
	 * @param string $url     Button URL.
	 * @param string $kind    Modifier.
	 * @return string
	 */
	public static function notice_html( $message, $button, $url, $kind ) {
		$style = self::message_style( $message, $kind ); // Custom colours of the message (1.0.29); '' = built-in colours.
		return '<div class="ldae-progress-notice ldae-progress-notice--' . esc_attr( $kind ) . '"' . ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' ) . ' role="status"><p>' . esc_html( $message ) . '</p>'
			. ( $url ? '<p><a class="ldae-progress-notice__button" href="' . esc_url( $url ) . '">' . esc_html( $button ) . '</a></p>' : '' )
			. '</div>';
	}

	// Results screen.

	/**
	 * Load the results-screen script on quiz pages that are part of a chain.
	 */
	public static function enqueue() {
		if ( self::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular( 'sfwd-quiz' ) ) {
			return;
		}
		$quiz_id = get_queried_object_id();
		$course  = self::primary_course( $quiz_id );
		if ( ! self::context( $quiz_id, $course ) ) {
			return;
		}
		wp_enqueue_style( 'ldae-frontend', LDAE_URL . 'assets/css/frontend.css', array(), ldae_asset_version( 'assets/css/frontend.css' ) );
		wp_enqueue_script( 'ldae-progression', LDAE_URL . 'assets/js/progression.js', array( 'jquery' ), ldae_asset_version( 'assets/js/progression.js' ), true );
		wp_localize_script(
			'ldae-progression',
			'LDAE_Progress',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::NONCE ),
				'quizId'   => (int) $quiz_id,
				'courseId' => (int) $course,
				'i18n'     => array(
					/* translators: %d: seconds */
					'countdown' => __( 'Moving on to the next lesson in %d seconds...', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'stopped'   => __( 'Automatic move stopped. Continue when you are ready.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
			)
		);
	}

	/**
	 * AJAX: what to show on the results screen of a chain quiz after the latest attempt.
	 */
	public static function ajax_status() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'bad_nonce' ), 403 );
		}
		if ( self::bypass_user() ) {
			wp_send_json_success( array( 'action' => 'none' ) ); // Administrators bypass every quiz chain.
		}
		$user_id = get_current_user_id();
		$quiz_id = isset( $_POST['quiz_post_id'] ) ? absint( wp_unslash( $_POST['quiz_post_id'] ) ) : 0;
		$course  = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;
		if ( ! $course && $quiz_id ) {
			$course = self::primary_course( $quiz_id );
		}
		$none = array( 'action' => 'none' );
		$ctx  = ( $user_id && $quiz_id && $course && self::enabled() ) ? self::context( $quiz_id, $course ) : null;
		if ( ! $ctx ) {
			wp_send_json_success( $none );
		}
		$state = self::state( $user_id, $course, $ctx['lesson'] );
		$last  = isset( $state['last'] ) ? (array) $state['last'] : array();
		if ( empty( $last['quiz'] ) || (int) $last['quiz'] !== $quiz_id || empty( $last['time'] ) || time() - (int) $last['time'] > self::STATUS_WINDOW ) {
			wp_send_json_success( $none );
		}
		$chain = $ctx['chain'];
		$vars  = array(
			'quiz'   => get_the_title( $quiz_id ),
			'lesson' => get_the_title( $ctx['lesson'] ),
		);

		switch ( isset( $last['outcome'] ) ? $last['outcome'] : '' ) {
			case 'lesson_done':
				$data = array(
					'action'    => 'lesson',
					'message'   => self::chain_message( 'lesson', 'pass', __( 'You passed! This lesson is complete.', 'quiz-answers-extender-bulk-import-for-learndash' ), $vars ),
					'label'     => __( 'Continue to the next lesson', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'       => self::next_url( $user_id, $course, $ctx['lesson'] ),
					'countdown' => (int) apply_filters( 'ldae_progression_countdown', self::COUNTDOWN, $quiz_id, $course ),
				);
				break;
			case 'passed':
				$data = array(
					'action'  => 'skip',
					'message' => self::chain_message( 'lesson', 'pass_partial', __( 'You passed, and the other quizzes in this lesson have been completed for you. Finish the rest of the lesson to continue.', 'quiz-answers-extender-bulk-import-for-learndash' ), $vars ),
					'label'   => __( 'Back to the lesson', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'     => self::step_url( $ctx['lesson'], $course ),
				);
				break;
			case 'next':
				$next = ! empty( $last['next'] ) ? (int) $last['next'] : 0;
				$data = array(
					'action'  => 'next',
					'message' => self::chain_message(
						'lesson',
						'fail_next',
						/* translators: %s: next quiz title */
						sprintf( __( 'You didn\'t pass this quiz. Continue to "%s". You can\'t return to this quiz in this round.', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
						$vars + array( 'next' => get_the_title( $next ) )
					),
					/* translators: %s: next quiz title */
					'label'   => sprintf( __( 'Continue to "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					'url'     => $next ? self::step_url( $next, $course ) : '',
				);
				break;
			case 'locked':
				$next = ! empty( $last['next'] ) ? (int) $last['next'] : 0;
				$data = array(
					'action'  => 'locked',
					/* translators: %s: current quiz title */
					'message' => sprintf( __( 'This quiz is locked in the current round, so this attempt doesn\'t change your progress. Continue with "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					/* translators: %s: current quiz title */
					'label'   => sprintf( __( 'Go to "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					'url'     => $next ? self::step_url( $next, $course ) : '',
				);
				break;
			case 'exhausted':
				$data = self::exhausted_status( $state );
				break;
			case 'retry':
				$data = array(
					'action'  => 'retry',
					'message' => self::chain_message(
						'lesson',
						'fail_last',
						/* translators: %s: first quiz title */
						sprintf( __( 'You didn\'t pass this quiz. Review the lesson, then start again with "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $chain[0] ) ),
						$vars + array( 'next' => get_the_title( $chain[0] ) ),
						self::rounds_left_text( $state, 'lesson', $course, $ctx['lesson'] )
					),
					'label'   => __( 'Back to the lesson', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'     => add_query_arg( 'ldae_retry', $ctx['lesson'], self::step_url( $ctx['lesson'], $course ) ),
				);
				break;
			default:
				$data = $none;
		}
		wp_send_json_success( self::with_message_colors( $data ) );
	}

	// Structure diagrams (settings page and lesson chain boxes).

	/**
	 * A diagram of the course structure a chain type works with, and what failing and passing
	 * do, so administrators can pick the chain type that matches their course. Display only.
	 *
	 * @param string $type 'lesson', 'topic', 'cross' or 'exam' (exam versions, 1.0.35).
	 * @return string HTML (every text is escaped here).
	 */
	public static function structure_html( $type ) {
		if ( 'exam' === $type ) {
			return self::exam_structure_html();
		}
		if ( 'carry' === $type ) {
			return self::carry_structure_html();
		}
		$quiz   = static function ( $n ) {
			/* translators: %d: quiz number in the example */
			return array( 'kind' => 'quiz', 'label' => sprintf( __( 'Quiz %d', 'quiz-answers-extender-bulk-import-for-learndash' ), $n ) );
		};
		$topic  = static function ( $n, array $children ) {
			/* translators: %d: topic number in the example */
			return array( 'kind' => 'topic', 'label' => sprintf( __( 'Topic %d', 'quiz-answers-extender-bulk-import-for-learndash' ), $n ), 'children' => $children );
		};
		$lesson = static function ( $label, array $children ) {
			return array( 'kind' => 'lesson', 'label' => $label, 'children' => $children );
		};
		$note   = '';

		switch ( $type ) {
			case 'lesson':
				$intro = __( 'Use this when the quizzes are placed directly in the lesson:', 'quiz-answers-extender-bulk-import-for-learndash' );
				$tree  = array( $lesson( __( 'Lesson', 'quiz-answers-extender-bulk-import-for-learndash' ), array( $quiz( 1 ), $quiz( 2 ) ) ) );
				$rules = array(
					array( 'fail', __( 'Quiz 1 → the student continues to Quiz 2.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
					array( 'fail', __( 'The last quiz → back to the lesson; a new round starts with Quiz 1.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
					array( 'pass', __( 'Any quiz → the other quizzes and the lesson are completed; on to the next lesson.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
				);
				break;
			case 'topic':
				$intro = __( 'Use this when each topic of the lesson has its own quiz:', 'quiz-answers-extender-bulk-import-for-learndash' );
				$tree  = array( $lesson( __( 'Lesson', 'quiz-answers-extender-bulk-import-for-learndash' ), array( $topic( 1, array( $quiz( 1 ) ) ), $topic( 2, array( $quiz( 2 ) ) ) ) ) );
				$rules = array(
					array( 'fail', __( 'Quiz 1 → the student continues to Topic 2.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
					array( 'fail', __( 'The last topic\'s quiz → back to Topic 1 for a new round.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
					array( 'pass', __( 'Any quiz → every topic, its quizzes and the lesson are completed; on to the next lesson.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
				);
				break;
			case 'cross':
				$intro = __( 'Use this when consecutive lessons each have a quiz:', 'quiz-answers-extender-bulk-import-for-learndash' );
				$tree  = array(
					/* translators: %d: lesson number in the example */
					$lesson( sprintf( __( 'Lesson %d', 'quiz-answers-extender-bulk-import-for-learndash' ), 1 ), array( $topic( 1, array( $quiz( 1 ) ) ) ) ),
					/* translators: %d: lesson number in the example */
					$lesson( sprintf( __( 'Lesson %d', 'quiz-answers-extender-bulk-import-for-learndash' ), 2 ), array( $topic( 2, array( $quiz( 2 ) ) ) ) ),
				);
				$rules = array(
					array( 'fail', __( 'Quiz 1 → the student continues to Lesson 2.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
					array( 'fail', __( 'The last lesson\'s quiz → back to Lesson 1 for a new round.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
					array( 'pass', __( 'Any quiz → every lesson, topic and quiz of the chain is completed; on to the lesson after the chain.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
				);
				$note  = __( 'A lesson with no quiz in its topics can use a quiz placed directly in the lesson instead. Lessons after the chain stay locked until the student passes.', 'quiz-answers-extender-bulk-import-for-learndash' );
				break;
			default:
				return '';
		}

		$labels = array(
			'fail' => __( 'Fail', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'pass' => __( 'Pass', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);
		$html   = '<details class="ldae-structure ldae-structure--' . esc_attr( $type ) . '" open>';
		$html  .= '<summary class="ldae-structure__summary">' . esc_html__( 'How this chain works', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</summary>';
		$html  .= '<div class="ldae-structure__body">';
		$html  .= '<div class="ldae-structure__example"><p class="ldae-structure__intro">' . esc_html( $intro ) . '</p>';
		$html  .= self::structure_nodes( $tree ) . '</div>';
		$html  .= '<ul class="ldae-structure__rules">';
		foreach ( $rules as $rule ) {
			$html .= '<li class="ldae-structure__rule ldae-structure__rule--' . esc_attr( $rule[0] ) . '"><span class="ldae-structure__badge">' . esc_html( $labels[ $rule[0] ] ) . '</span> <span>' . esc_html( $rule[1] ) . '</span></li>';
		}
		$html .= '</ul></div>';
		if ( '' !== $note ) {
			$html .= '<p class="ldae-structure__note">' . esc_html( $note ) . '</p>';
		}
		return $html . '</details>';
	}

	/**
	 * "How exam versions work" (1.0.35): the course structures exam versions support, what each
	 * attempt does, and the structures that are not supported. Display only.
	 *
	 * @return string HTML (every text is escaped here).
	 */
	private static function exam_structure_html() {
		$quiz   = static function ( $n ) {
			/* translators: %d: exam version number in the example */
			return array( 'kind' => 'quiz', 'label' => sprintf( __( 'Final Exam %d', 'quiz-answers-extender-bulk-import-for-learndash' ), $n ) );
		};
		$lesson = static function ( $label, array $children ) {
			return array( 'kind' => 'lesson', 'label' => $label, 'children' => $children );
		};
		$topic  = static function ( $label, array $children = array() ) {
			return array( 'kind' => 'topic', 'label' => $label, 'children' => $children );
		};
		/* translators: %d: version number in the example */
		$proctor = __( 'Proctor Form Final Exam %d', 'quiz-answers-extender-bulk-import-for-learndash' );

		$layouts = array(
			array(
				__( '1. All versions in one lesson (placed directly in it, or one per topic):', 'quiz-answers-extender-bulk-import-for-learndash' ),
				array( $lesson( __( 'Final Exam lesson', 'quiz-answers-extender-bulk-import-for-learndash' ), array( $quiz( 1 ), $quiz( 2 ), $quiz( 3 ) ) ) ),
			),
			array(
				__( '2. Each version in its own lesson, with or without topics:', 'quiz-answers-extender-bulk-import-for-learndash' ),
				array(
					$lesson( sprintf( $proctor, 1 ), array( $quiz( 1 ) ) ),
					$lesson( sprintf( $proctor, 2 ), array( $topic( __( 'Instructions', 'quiz-answers-extender-bulk-import-for-learndash' ), array( $quiz( 2 ) ) ) ) ),
				),
			),
			array(
				__( '3. Versions placed directly in the course (no lesson):', 'quiz-answers-extender-bulk-import-for-learndash' ),
				array( $quiz( 1 ), $quiz( 2 ) ),
			),
		);
		$rules   = array(
			array( 'start', __( 'The first time the student opens any version (or its own lesson), one version is chosen at random. The other versions send them to theirs.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			array( 'fail', __( 'Attempts left → the next attempt is a different version they have not had yet, chosen at random, after the waiting period if one is set.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			array( 'lock', __( 'The last allowed attempt → the exam locks; every version sends the student to the course page until an administrator resets it in their profile.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			array( 'pass', __( 'Any version → the other versions (and their own lessons and topics) are completed; on to the step after the exam. The exam can\'t be taken again.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
		);
		$labels  = array(
			'start' => __( 'Start', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'fail'  => __( 'Fail', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'lock'  => __( 'Last fail', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'pass'  => __( 'Pass', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);
		$notes   = array(
			__( 'In every layout, give each version the same "Exam group" name in its "Exam versions" box. An exam needs at least two versions in the same course. Under Linear progression the student\'s version opens once the step before the exam is complete, without the other versions.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			__( 'A lesson belongs to a version only when that version is its only quiz (layout 2). A lesson that also holds other quizzes, or several versions, stays open to every student: only the version quizzes are controlled.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			__( 'Not supported: versions in different courses (each course has its own exam), a quiz that is part of a lesson, topic or cross-lesson quiz chain (chains take priority, so it is not used as a version). Avoid essay questions: attempts waiting for grading are not counted.', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);

		$html  = '<details class="ldae-structure ldae-structure--exam" open>';
		$html .= '<summary class="ldae-structure__summary">' . esc_html__( 'How exam versions work', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</summary>';
		$html .= '<div class="ldae-structure__body">';
		$html .= '<div class="ldae-structure__example"><p class="ldae-structure__heading">' . esc_html__( 'Supported course structures', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		foreach ( $layouts as $layout ) {
			$html .= '<p class="ldae-structure__intro">' . esc_html( $layout[0] ) . '</p>' . self::structure_nodes( $layout[1] );
		}
		$html .= '</div><div><p class="ldae-structure__heading">' . esc_html__( 'What each attempt does', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p><ul class="ldae-structure__rules">';
		foreach ( $rules as $rule ) {
			$html .= '<li class="ldae-structure__rule ldae-structure__rule--' . esc_attr( $rule[0] ) . '"><span class="ldae-structure__badge">' . esc_html( $labels[ $rule[0] ] ) . '</span> <span>' . esc_html( $rule[1] ) . '</span></li>';
		}
		$html .= '</ul></div></div>';
		foreach ( $notes as $note ) {
			$html .= '<p class="ldae-structure__note">' . esc_html( $note ) . '</p>';
		}
		return $html . '</details>';
	}

	/**
	 * "How carry-forward works" (1.0.36): a worked example of the rounds. Display only.
	 *
	 * @return string HTML (every text is escaped here).
	 */
	private static function carry_structure_html() {
		$node  = static function ( $kind, $label, array $children = array() ) {
			return array( 'kind' => $kind, 'label' => $label, 'children' => $children );
		};
		$tree  = array(
			$node(
				'quiz',
				__( 'Chapter quiz: 20 questions, subset 10', 'quiz-answers-extender-bulk-import-for-learndash' ),
				array(
					$node( 'topic', __( 'Round 1: 10 questions, 6 correct (6 of 10)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
					$node( 'topic', __( 'Round 2: 4 new questions, 1 correct (7 of 10)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
					$node( 'topic', __( 'Round 3: 3 new questions, 3 correct (10 of 10)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
				)
			),
		);
		$rules = array(
			array( 'start', __( 'Round 1 → the "Display subset of questions" number of questions, at random from the quiz\'s questions.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			array( 'fail', __( 'Not all correct → the correct answers are carried forward; the next round has only as many questions as are still needed, chosen from questions the student has not had yet.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			array( 'lock', __( 'Every question seen → questions answered incorrectly before come back, the ones given longest ago first. Questions answered correctly never come back.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			array( 'pass', __( 'All questions of a round correct → the required number is reached; LearnDash passes the quiz (passing score 100%) and the course goes on as usual.', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
		);
		$labels = array(
			'start' => __( 'Start', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'fail'  => __( 'Fail', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'lock'  => __( 'Bank used', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'pass'  => __( 'Pass', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);
		$notes  = array(
			__( 'Set up each quiz: questions in the quiz are the bank (at least three times the subset number is suggested); Custom Question Ordering > Random Order > "Display subset of questions" on; passing score 100%; "Statistics" on; then tick "Carry correct answers forward" in the quiz\'s box.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			__( 'Correct answers are kept until the student passes. Each round is a normal LearnDash attempt with its own score; the student\'s profile shows the running total and has a Reset. Essay questions are never put in the bank.', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);
		$html  = '<details class="ldae-structure ldae-structure--exam" open>';
		$html .= '<summary class="ldae-structure__summary">' . esc_html__( 'How carry-forward works', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</summary>';
		$html .= '<div class="ldae-structure__body"><div class="ldae-structure__example"><p class="ldae-structure__heading">' . esc_html__( 'Example', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		$html .= self::structure_nodes( $tree ) . '</div>';
		$html .= '<div><p class="ldae-structure__heading">' . esc_html__( 'What each round does', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p><ul class="ldae-structure__rules">';
		foreach ( $rules as $rule ) {
			$html .= '<li class="ldae-structure__rule ldae-structure__rule--' . esc_attr( $rule[0] ) . '"><span class="ldae-structure__badge">' . esc_html( $labels[ $rule[0] ] ) . '</span> <span>' . esc_html( $rule[1] ) . '</span></li>';
		}
		$html .= '</ul></div></div>';
		foreach ( $notes as $note ) {
			$html .= '<p class="ldae-structure__note">' . esc_html( $note ) . '</p>';
		}
		return $html . '</details>';
	}

	/**
	 * Nested list of example course steps for structure_html().
	 *
	 * @param array $nodes List of array( 'kind' => lesson|topic|quiz, 'label' => string, 'children' => array ).
	 * @return string
	 */
	private static function structure_nodes( array $nodes ) {
		$icons = array(
			'lesson' => 'dashicons-welcome-learn-more',
			'topic'  => 'dashicons-media-text',
			'quiz'   => 'dashicons-editor-help',
		);
		$html  = '<ul class="ldae-structure__tree">';
		foreach ( $nodes as $node ) {
			$kind  = isset( $icons[ $node['kind'] ] ) ? $node['kind'] : 'quiz';
			$html .= '<li><span class="ldae-structure__node ldae-structure__node--' . esc_attr( $kind ) . '"><span class="dashicons ' . esc_attr( $icons[ $kind ] ) . '" aria-hidden="true"></span>' . esc_html( $node['label'] ) . '</span>';
			if ( ! empty( $node['children'] ) ) {
				$html .= self::structure_nodes( $node['children'] );
			}
			$html .= '</li>';
		}
		return $html . '</ul>';
	}

	// Lesson box.

	/**
	 * "Quiz chain" box on the lesson edit screen.
	 */
	public static function add_lesson_box() {
		add_meta_box(
			'ldae-quiz-chain',
			__( 'Quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
			array( __CLASS__, 'render_lesson_box' ),
			'sfwd-lessons',
			'side',
			'default'
		);
	}

	/**
	 * Styles for the lesson box.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function admin_enqueue( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && 'sfwd-lessons' === $screen->post_type ) {
			wp_enqueue_style( 'ldae-admin', LDAE_URL . 'assets/css/admin.css', array(), ldae_asset_version( 'assets/css/admin.css' ) );
		}
	}

	/**
	 * Render the lesson box.
	 *
	 * @param WP_Post $post Lesson.
	 */
	public static function render_lesson_box( $post ) {
		wp_nonce_field( self::BOX_NONCE, self::BOX_NONCE );
		$lesson  = (int) $post->ID;
		$on      = self::chain_enabled( $lesson );
		$course  = self::primary_course( $lesson );
		$quizzes = self::lesson_children( $course, $lesson, 'sfwd-quiz' );

		echo '<div class="ldae-chain-box">';
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '" value="0" />';
		echo '<label class="ldae-toggle">';
		echo '<input type="checkbox" class="ldae-toggle__input" id="ldae-quiz-chain" name="' . esc_attr( self::FIELD ) . '" value="1" role="switch"' . ( $on ? ' checked="checked"' : '' ) . ' aria-describedby="ldae-quiz-chain-description" />';
		echo '<span class="ldae-toggle__track" aria-hidden="true"><span class="ldae-toggle__thumb"></span></span>';
		echo '<span class="ldae-chain-box__label">' . esc_html__( 'Treat this lesson\'s quizzes as a chain', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
		echo '</label>';
		echo '<p class="description" id="ldae-quiz-chain-description">' . esc_html__( 'Students move forward one quiz at a time and can\'t go back during a round. Passing the current quiz completes the others and the lesson and moves them on. Failing it opens the next quiz; failing the last one sends them back to the lesson to start a new round. Don\'t limit retakes on these quizzes, don\'t set quiz prerequisites, and avoid essay questions.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		echo self::structure_html( 'lesson' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside structure_html().

		if ( $quizzes ) {
			echo '<p class="ldae-chain-box__heading">' . esc_html__( 'Chain order (from the course builder):', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p><ol class="ldae-chain-box__list">';
			foreach ( $quizzes as $quiz_id ) {
				echo '<li>' . esc_html( get_the_title( $quiz_id ) ) . '</li>';
			}
			echo '</ol>';
		}
		self::render_max_cycles_field( 'lesson', $course, $lesson );
		if ( count( $quizzes ) < 2 ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'A chain needs at least two quizzes placed directly in this lesson.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		if ( ! self::enabled() ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'Conditional quiz progression is turned off in the plugin settings, so this chain has no effect yet.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Save the lesson box.
	 *
	 * @param int     $post_id Lesson ID.
	 * @param WP_Post $post    Lesson.
	 */
	public static function save_lesson_box( $post_id, $post ) {
		if ( ! ( $post instanceof WP_Post ) || 'sfwd-lessons' !== $post->post_type ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( ! isset( $_POST[ self::BOX_NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::BOX_NONCE ] ) ), self::BOX_NONCE ) ) {
			return; // Not saved from this box: keep as it is.
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! empty( $_POST[ self::FIELD ] ) ) {
			update_post_meta( $post_id, self::CHAIN_META, 1 );
		} else {
			delete_post_meta( $post_id, self::CHAIN_META );
		}
		self::save_max_cycles_field( 'lesson', $post_id );
	}

	/**
	 * Read-only chain information in the quiz "Answer explanations" box.
	 *
	 * @param WP_Post $post Quiz.
	 */
	public static function render_quiz_info( $post ) {
		$course = self::primary_course( $post->ID );
		$lesson = self::lesson_of( $post->ID, $course );
		if ( ! $lesson ) {
			return;
		}
		$quizzes = self::lesson_children( $course, $lesson, 'sfwd-quiz' );
		echo '<div class="ldae-quiz-settings__field ldae-quiz-settings__pair">';
		echo '<span class="ldae-quiz-settings__heading">' . esc_html__( 'Conditional progression', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
		$position = array_search( (int) $post->ID, $quizzes, true );
		if ( self::chain_enabled( $lesson ) && count( $quizzes ) >= 2 && false !== $position ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: position, 2: number of quizzes, 3: lesson title */
					__( 'Quiz %1$d of %2$d in the quiz chain of "%3$s".', 'quiz-answers-extender-bulk-import-for-learndash' ),
					$position + 1,
					count( $quizzes ),
					get_the_title( $lesson )
				)
			) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Not in a quiz chain.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		echo '<p class="description"><a href="' . esc_url( (string) get_edit_post_link( $lesson ) ) . '">' . esc_html__( 'Edit the lesson\'s quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * "Quiz chain activity" on a user's profile (administrators): current chain state per lesson
	 * and the latest entries of the audit log, to see what happened on each attempt.
	 *
	 * @param WP_User $user User being viewed.
	 */
	public static function render_user_activity( $user ) {
		if ( ! ( $user instanceof WP_User ) || ! current_user_can( LDAE_Settings::capability() ) ) {
			return;
		}
		$states = self::get_states( $user->ID );
		$log    = get_user_meta( $user->ID, self::LOG_META, true );
		$log    = is_array( $log ) ? array_reverse( array_slice( $log, -30 ) ) : array();
		if ( ! $states && ! $log ) {
			return;
		}
		$labels = array(
			'submitted_passed'                 => __( 'Attempt received: passed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'submitted_failed'                 => __( 'Attempt received: failed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'quiz_failed_next'                 => __( 'Failed: next quiz opened', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'last_quiz_failed_restart'         => __( 'Last quiz failed: back to the lesson, new round', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'quiz_completed_after_pass'        => __( 'Completed by the chain (another quiz was passed)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'quiz_already_complete_after_pass' => __( 'Already complete', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'quiz_not_completed_after_pass'    => __( 'Could NOT be completed by LearnDash', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'lesson_completed'                 => __( 'Lesson completed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'lesson_completed_forced'          => __( 'Lesson completed (admin-style: a lesson timer/video rule blocked the normal completion)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'lesson_already_complete'          => __( 'Lesson was already complete', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'lesson_not_ready'                 => __( 'Lesson NOT completed: other steps unfinished', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'lesson_needs_assignment'          => __( 'Lesson NOT completed: waiting for the assignment', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'locked_attempt_ignored'           => __( 'Ignored: quiz was locked in this round', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'retake_passed_after_chain'        => __( 'Retake after the chain was passed (LearnDash only)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'retake_failed_after_chain'        => __( 'Retake after the chain was passed (LearnDash only)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'pending_grading'                  => __( 'Ignored: essay answers awaiting grading', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'not_in_chain'                     => __( 'Ignored: quiz is not in a chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'chain_reset_detected'             => __( 'Progress was reset: new round started', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'topic_failed_next'                => __( 'Topic chain: failed, moved to the next topic', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'topic_last_failed_restart'        => __( 'Topic chain: last topic quiz failed, back to the first topic', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'topic_completed_after_pass'       => __( 'Topic completed by the topic chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'chain_exhausted'                  => __( 'Last quiz failed in the final allowed round: chain locked', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'attempt_after_lock'               => __( 'Ignored: chain is locked (all rounds used)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'chain_reset_by_admin'             => __( 'Chain reset by an administrator', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'attempt_after_pass_lock'          => __( 'Ignored: chain passed and no rounds left (retakes closed)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'retakes_used_locked'              => __( 'Retake used the last round: retakes closed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'chain_retake_by_admin'            => __( 'An administrator allowed one retake of this quiz (the chain locks again if it is failed)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'retake_failed_locked'             => __( 'Retake failed: chain locked again', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'chain_reset_by_admin_at'          => __( 'Chain reset by an administrator: the student continues from this quiz', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'cross_failed_next'                => __( 'Cross-lesson chain: failed, moved to the next lesson', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'cross_last_failed_restart'        => __( 'Cross-lesson chain: last lesson\'s quiz failed, back to the first lesson', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'topic_completed_later'            => __( 'Topic completed on the student\'s next request (topic or cross-lesson chain)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'lesson_completed_later'           => __( 'Lesson completed on the student\'s next request (topic or cross-lesson chain)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'topic_already_complete_after_pass' => __( 'Topic was already complete', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'topic_not_ready_after_pass'       => __( 'Topic could NOT be completed by LearnDash', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'topic_needs_assignment_after_pass' => __( 'Topic NOT completed: waiting for the assignment', 'quiz-answers-extender-bulk-import-for-learndash' ),
			// Exam versions (1.0.30).
			'exam_version_assigned'            => __( 'Exam version chosen at random for the student', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_failed_next'                 => __( 'Exam failed: a different version was chosen for the next attempt', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_locked'                      => __( 'Exam failed on the last allowed attempt: exam locked', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_passed'                      => __( 'Exam passed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_version_completed_after_pass' => __( 'Exam version completed because another version was passed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_version_already_complete_after_pass' => __( 'Exam version was already complete', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_version_not_completed_after_pass' => __( 'Exam version could NOT be completed by LearnDash', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_attempt_ignored'             => __( 'Ignored: not the student\'s exam version', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_attempt_after_lock'          => __( 'Ignored: exam is locked (all attempts used)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_retake_after_pass'           => __( 'Ignored: attempt after the exam was passed (retakes closed)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_reset_by_admin'              => __( 'Exam reset by an administrator', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_attempt_too_early'           => __( 'Ignored: submitted during the waiting period after a failed attempt', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_slot1_assigned'               => __( 'Random final exam: Final Exam 1 quiz chosen at random', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_slot2_assigned'               => __( 'Random final exam: Final Exam 2 quiz chosen at random', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_slot1_pass'                   => __( 'Random final exam: Final Exam 1 passed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_slot1_fail'                   => __( 'Random final exam: Final Exam 1 failed, Final Exam 2 opened', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_slot2_pass'                   => __( 'Random final exam: Final Exam 2 passed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_slot2_fail'                   => __( 'Random final exam: Final Exam 2 failed (can retake)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_slot2_locked'                 => __( 'Random final exam: Final Exam 2 failed on the last allowed attempt: exam locked', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_attempt_pending'              => __( 'Random final exam: attempt waiting for essay grading (not counted yet)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_attempt_ignored'              => __( 'Ignored: not the student\'s open random final exam', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_lesson_completed'             => __( 'Random final exam: exam lesson completed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_lesson_not_completed'         => __( 'Random final exam: exam lesson could NOT be completed by LearnDash', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'rfe_reset_by_admin'               => __( 'Random final exam reset by an administrator', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_round_started'              => __( 'Carry-forward quiz: new round of unseen questions chosen', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_round_reused'               => __( 'Carry-forward quiz: new round chosen; every question seen, so questions answered incorrectly before came back', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_round_trimmed'              => __( 'Carry-forward quiz: saved round had more questions than still needed, so it was trimmed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_round_failed'               => __( 'Carry-forward quiz: round not passed; correct answers carried forward', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_passed'                     => __( 'Carry-forward quiz: all required correct answers reached (passed)', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_attempt_stale'              => __( 'Ignored: carry-forward attempt on an earlier set of questions', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_attempt_after_pass'         => __( 'Ignored: carry-forward quiz already passed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_no_results'                 => __( 'Carry-forward quiz: no per-question results found (turn on quiz Statistics); nothing carried forward', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_quiz_completed'             => __( 'Carry-forward quiz marked complete by the plugin after the pass', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_quiz_not_completed'         => __( 'Carry-forward quiz could NOT be marked complete by LearnDash', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_already_complete'           => __( 'Carry-forward quiz already complete in LearnDash: counted as passed', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'carry_reset_by_admin'             => __( 'Carry-forward quiz reset by an administrator', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_wait_ended_by_admin'         => __( 'Waiting period before the next exam attempt ended by an administrator', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_lesson_completed_after_pass' => __( 'Lesson of another exam version completed because the exam was passed', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);
		echo '<h2>' . esc_html__( 'Quiz chain activity', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'What the Quiz Answers Extender quiz chains did for this student (newest first). Shown to administrators only.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';

		if ( $states ) {
			wp_nonce_field( 'ldae_reset_chains_' . $user->ID, 'ldae_reset_chains_nonce' );
			echo '<table class="widefat striped" style="max-width:900px;margin-bottom:16px"><thead><tr><th>' . esc_html__( 'Lesson', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Chain status', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Reset', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th></tr></thead><tbody>';
			foreach ( $states as $key => $state ) {
				if ( ! is_array( $state ) || ! preg_match( '/^(\d+)_([LTX])(\d+)$/', (string) $key, $m ) ) {
					continue;
				}
				$course = (int) $m[1];
				$lesson = (int) $m[3];
				$topics = 'T' === $m[2]; // Topic quiz chain (LDAE_Topic_Progression).
				$cross  = 'X' === $m[2]; // Cross-lesson quiz chain (LDAE_Cross_Progression); $lesson is its first lesson.
				if ( $cross ) {
					$chain = LDAE_Cross_Progression::chain_lessons( $course, $lesson );
				} else {
					$chain = $topics ? LDAE_Topic_Progression::chain_topics( $course, $lesson ) : self::chain( $course, $lesson );
				}
				$type_key = $cross ? 'cross' : ( $topics ? 'topic' : 'lesson' );
				if ( self::is_exhausted( $state ) ) {
					/* translators: %d: number of rounds */
					$status = sprintf( __( 'LOCKED: all %d rounds used without passing. Choose an option under "Reset" and update the profile to unlock.', 'quiz-answers-extender-bulk-import-for-learndash' ), isset( $state['max_cycles'] ) ? (int) $state['max_cycles'] : (int) ( isset( $state['cycles'] ) ? $state['cycles'] : 0 ) );
				} elseif ( self::is_retake( $state ) ) {
					$retake_pos = (int) $state['retake'];
					$retake_all = self::reset_choices( (string) $key );
					/* translators: %s: quiz (or step) the student may retake */
					$status = sprintf( __( 'One retake allowed: "%s" only. Passing it passes the chain; failing it locks the chain again.', 'quiz-answers-extender-bulk-import-for-learndash' ), isset( $retake_all[ $retake_pos ] ) ? $retake_all[ $retake_pos ]['label'] : '#' . $retake_pos );
				} elseif ( ! empty( $state['passed'] ) ) {
					$status = __( 'Passed (chain finished)', 'quiz-answers-extender-bulk-import-for-learndash' );
					$left   = $cross ? self::passed_rounds_left( $state, 'cross', $course, $lesson ) : -1;
					if ( 0 === $left ) {
						$status .= ' ' . __( '- retakes closed: no rounds left. Resetting this chain reopens its quizzes for retakes without a limit.', 'quiz-answers-extender-bulk-import-for-learndash' );
					} elseif ( $left > 0 ) {
						/* translators: %d: retakes left */
						$status .= ' ' . sprintf( _n( '- %d retake left', '- %d retakes left', $left, 'quiz-answers-extender-bulk-import-for-learndash' ), $left );
					}
				} elseif ( ! empty( $state['restart'] ) ) {
					$status = __( 'New round: must start with the first quiz', 'quiz-answers-extender-bulk-import-for-learndash' );
				} else {
					$pos    = isset( $state['pos'] ) ? (int) $state['pos'] : 0;
					$status = $cross
						/* translators: %s: lesson title */
						? sprintf( __( 'In a round: current lesson "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), isset( $chain[ $pos ] ) ? get_the_title( $chain[ $pos ] ) : '#' . $pos )
						: ( $topics
						/* translators: %s: topic title */
						? sprintf( __( 'In a round: current topic "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), isset( $chain[ $pos ] ) ? get_the_title( $chain[ $pos ] ) : '#' . $pos )
						/* translators: %s: quiz title */
						: sprintf( __( 'In a round: current quiz "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), isset( $chain[ $pos ] ) ? get_the_title( $chain[ $pos ] ) : '#' . $pos ) );
				}
				$max_rounds = self::max_cycles( $type_key, $course, $lesson );
				if ( empty( $state['passed'] ) && ! self::is_exhausted( $state ) && ( $max_rounds > 0 || ! empty( $state['cycles'] ) ) ) {
					$status .= ' ' . ( $max_rounds > 0
						/* translators: 1: rounds failed, 2: rounds allowed */
						? sprintf( __( '(rounds failed: %1$d of %2$d)', 'quiz-answers-extender-bulk-import-for-learndash' ), isset( $state['cycles'] ) ? (int) $state['cycles'] : 0, $max_rounds )
						/* translators: %d: rounds failed */
						: sprintf( __( '(rounds failed: %d)', 'quiz-answers-extender-bulk-import-for-learndash' ), (int) $state['cycles'] ) );
				}
				if ( $cross ) {
					/* translators: %s: first lesson title */
					$title = sprintf( __( 'Cross-lesson chain starting with "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $lesson ) );
				} else {
					$title = get_the_title( $lesson ) . ( $topics ? ' ' . __( '(topic quiz chain)', 'quiz-answers-extender-bulk-import-for-learndash' ) : '' );
				}
				echo '<tr><td>' . esc_html( $title ) . '</td><td>' . esc_html( $status ) . '</td>';
				$choices = self::reset_choices( (string) $key );
				$select  = 'ldae-reset-' . sanitize_html_class( (string) $key );
				echo '<td><label class="screen-reader-text" for="' . esc_attr( $select ) . '">' . esc_html__( 'Reset this chain', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</label>';
				echo '<select id="' . esc_attr( $select ) . '" name="ldae_reset_chains[' . esc_attr( (string) $key ) . ']">';
				echo '<option value="">' . esc_html__( 'Don\'t reset', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</option>';
				$can_retake = $choices && self::is_exhausted( $state );
				if ( $can_retake ) {
					echo '<optgroup label="' . esc_attr__( 'Allow one retake (locks again if failed)', 'quiz-answers-extender-bulk-import-for-learndash' ) . '">';
					foreach ( $choices as $pos => $choice ) {
						/* translators: %s: quiz (or step) of the chain */
						echo '<option value="r' . (int) $pos . '">' . esc_html( sprintf( __( 'Retake only: %s', 'quiz-answers-extender-bulk-import-for-learndash' ), $choice['label'] ) ) . '</option>';
					}
					echo '</optgroup><optgroup label="' . esc_attr__( 'Reset the chain (new rounds)', 'quiz-answers-extender-bulk-import-for-learndash' ) . '">';
				}
				if ( $choices ) {
					foreach ( $choices as $pos => $choice ) {
						$label = 0 === $pos
							/* translators: %s: first quiz (or step) of the chain */
							? sprintf( __( 'Reset: start at %s (first)', 'quiz-answers-extender-bulk-import-for-learndash' ), $choice['label'] )
							/* translators: %s: quiz (or step) of the chain */
							: sprintf( __( 'Reset: start at %s', 'quiz-answers-extender-bulk-import-for-learndash' ), $choice['label'] );
						echo '<option value="' . (int) $pos . '">' . esc_html( $label ) . '</option>';
					}
				} else {
					echo '<option value="0">' . esc_html__( 'Reset: start from the beginning', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</option>';
				}
				if ( $can_retake ) {
					echo '</optgroup>';
				}
				echo '</select></td></tr>';
			}
			echo '</tbody></table>';
			echo '<p class="description">' . esc_html__( 'For a locked chain, "Retake only" opens just the quiz you choose, once: the other quizzes of the chain stay locked, passing it passes the chain, and failing it locks the chain again without moving on to the next quiz. "Reset" forgets the chain\'s rounds and lock: the first quiz starts the chain over with new rounds; a later quiz becomes the student\'s current quiz and the chain continues from there. Then update the profile. LearnDash progress is not changed.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}

		if ( $log ) {
			echo '<table class="widefat striped" style="max-width:900px"><thead><tr><th>' . esc_html__( 'Time', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Quiz / lesson', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'What happened', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Score', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th></tr></thead><tbody>';
			foreach ( $log as $entry ) {
				$event = isset( $entry['event'] ) ? (string) $entry['event'] : '';
				echo '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), isset( $entry['time'] ) ? (int) $entry['time'] : 0 ) ) . '</td>';
				echo '<td>' . esc_html( get_the_title( isset( $entry['step'] ) ? (int) $entry['step'] : 0 ) ) . '</td>';
				echo '<td>' . esc_html( isset( $labels[ $event ] ) ? $labels[ $event ] : $event ) . '</td>';
				echo '<td>' . esc_html( isset( $entry['percentage'] ) && null !== $entry['percentage'] ? round( (float) $entry['percentage'], 1 ) . '%' : '' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	/**
	 * The quizzes an administrator can let a student continue from when resetting a chain, in
	 * chain order (empty when the chain no longer exists, e.g. switched off).
	 *
	 * @param string $key State key: "{course}_L{lesson}", "{course}_T{lesson}" or "{course}_X{first lesson}".
	 * @return array[] Position => array( 'label' => string, 'quiz' => int ).
	 */
	public static function reset_choices( $key ) {
		if ( ! preg_match( '/^(\d+)_([LTX])(\d+)$/', (string) $key, $m ) ) {
			return array();
		}
		$course  = (int) $m[1];
		$lesson  = (int) $m[3];
		$choices = array();
		if ( 'L' === $m[2] ) {
			foreach ( self::chain( $course, $lesson ) as $quiz ) {
				$choices[] = array(
					'label' => get_the_title( $quiz ),
					'quiz'  => (int) $quiz,
				);
			}
		} elseif ( 'T' === $m[2] && class_exists( 'LDAE_Topic_Progression' ) ) {
			if ( LDAE_Topic_Progression::chain_topics( $course, $lesson ) ) {
				foreach ( LDAE_Topic_Progression::steps( $course, $lesson ) as $step ) {
					$choices[] = array(
						'label' => get_the_title( $step['topic'] ) . ' → ' . get_the_title( $step['quiz'] ),
						'quiz'  => (int) $step['quiz'],
					);
				}
			}
		} elseif ( 'X' === $m[2] && class_exists( 'LDAE_Cross_Progression' ) ) {
			$chain = LDAE_Cross_Progression::chain( $course, $lesson );
			if ( $chain && (int) $chain['lessons'][0] === $lesson ) {
				foreach ( $chain['lessons'] as $i => $chain_lesson ) {
					$choices[] = array(
						'label' => get_the_title( $chain_lesson ) . ' → ' . get_the_title( $chain['quizzes'][ $i ] ),
						'quiz'  => (int) $chain['quizzes'][ $i ],
					);
				}
			}
		}
		return $choices;
	}

	/**
	 * Profile save: reset the chains chosen in the Quiz chain activity table. Continuing from the
	 * first quiz forgets the chain (as before); a later quiz becomes the student's current quiz in
	 * a fresh state (no rounds used, no lock). Duplicate-attempt protection is kept.
	 *
	 * @param int $user_id Student whose profile is saved.
	 */
	public static function save_user_resets( $user_id ) {
		$user_id = (int) $user_id;
		if ( empty( $_POST['ldae_reset_chains'] ) || ! isset( $_POST['ldae_reset_chains_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ldae_reset_chains_nonce'] ) ), 'ldae_reset_chains_' . $user_id ) ) {
			return;
		}
		if ( ! current_user_can( LDAE_Settings::capability() ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		$requests = array(); // State key => position.
		$retakes  = array(); // State key => position of the one quiz to retake.
		foreach ( (array) wp_unslash( $_POST['ldae_reset_chains'] ) as $field => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each part is sanitised below.
			$value = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			if ( is_int( $field ) ) {
				$requests[ $value ] = 0; // Older form (checkboxes): start over.
			} elseif ( preg_match( '/^r(\d+)$/', $value, $retake ) ) {
				$retakes[ sanitize_text_field( (string) $field ) ] = (int) $retake[1];
			} elseif ( '' !== $value && is_numeric( $value ) ) {
				$requests[ sanitize_text_field( (string) $field ) ] = (int) $value;
			}
		}
		$states  = self::get_states( $user_id );
		$changed = false;
		foreach ( $retakes as $key => $pos ) {
			// One retake of one quiz of a LOCKED chain: only that quiz opens; failing it locks the chain again.
			if ( ! isset( $states[ $key ] ) || ! self::is_exhausted( $states[ $key ] ) || ! preg_match( '/^(\d+)_([LTX])(\d+)$/', (string) $key, $m ) ) {
				continue;
			}
			$choices = self::reset_choices( $key );
			if ( ! isset( $choices[ $pos ] ) ) {
				continue;
			}
			$old            = $states[ $key ];
			$states[ $key ] = array(
				'pos'        => $pos,
				'restart'    => false,
				'retake'     => $pos,
				'cycles'     => isset( $old['cycles'] ) ? (int) $old['cycles'] : 0,
				'max_cycles' => isset( $old['max_cycles'] ) ? (int) $old['max_cycles'] : 0,
				'processed'  => isset( $old['processed'] ) ? (array) $old['processed'] : array(),
			);
			self::log( $user_id, (int) $m[1], $choices[ $pos ]['quiz'], 'chain_retake_by_admin', null );
			$changed = true;
		}
		foreach ( $requests as $key => $pos ) {
			if ( ! isset( $states[ $key ] ) || ! preg_match( '/^(\d+)_([LTX])(\d+)$/', (string) $key, $m ) ) {
				continue;
			}
			$choices = self::reset_choices( $key );
			if ( $pos > 0 && isset( $choices[ $pos ] ) ) {
				$old            = is_array( $states[ $key ] ) ? $states[ $key ] : array();
				$states[ $key ] = array(
					'pos'       => $pos,
					'restart'   => false,
					'admin_set' => $pos,
					'processed' => isset( $old['processed'] ) ? (array) $old['processed'] : array(),
				);
				self::log( $user_id, (int) $m[1], $choices[ $pos ]['quiz'], 'chain_reset_by_admin_at', null );
				$changed = true;
			} elseif ( 0 === $pos ) {
				unset( $states[ $key ] );
				self::log( $user_id, (int) $m[1], (int) $m[3], 'chain_reset_by_admin', null );
				$changed = true;
			}
		}
		if ( $changed ) {
			update_user_meta( $user_id, self::STATE_META, $states );
		}
	}

	// Helpers.

	/**
	 * State of one chain for a student.
	 *
	 * @param int $user_id   Student.
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return array
	 */
	public static function state( $user_id, $course_id, $lesson_id ) {
		$states = self::get_states( $user_id );
		$key    = self::state_key( $course_id, $lesson_id );
		return isset( $states[ $key ] ) && is_array( $states[ $key ] ) ? $states[ $key ] : array();
	}

	/**
	 * All chain states of a student.
	 *
	 * @param int $user_id Student.
	 * @return array
	 */
	public static function get_states( $user_id ) {
		$states = get_user_meta( (int) $user_id, self::STATE_META, true );
		return is_array( $states ) ? $states : array();
	}

	/**
	 * State key.
	 *
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return string
	 */
	private static function state_key( $course_id, $lesson_id ) {
		return absint( $course_id ) . '_L' . absint( $lesson_id );
	}

	/**
	 * Add an audit log entry for a student.
	 *
	 * @param int        $user_id    Student.
	 * @param int        $course_id  Course.
	 * @param int        $step_id    Quiz or lesson.
	 * @param string     $event      Event name.
	 * @param float|null $percentage Score of the attempt, if any.
	 */
	public static function log( $user_id, $course_id, $step_id, $event, $percentage ) {
		$log   = get_user_meta( (int) $user_id, self::LOG_META, true );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array(
			'time'       => time(),
			'course'     => (int) $course_id,
			'step'       => (int) $step_id,
			'event'      => (string) $event,
			'percentage' => $percentage,
		);
		update_user_meta( (int) $user_id, self::LOG_META, array_slice( $log, -self::LOG_MAX ) );
	}

	/**
	 * Course of a step (the current course on course pages, else its primary course).
	 *
	 * @param int $step_id Step.
	 * @return int
	 */
	public static function primary_course( $step_id ) {
		return function_exists( 'learndash_get_course_id' ) ? absint( learndash_get_course_id( $step_id ) ) : 0;
	}

	/**
	 * URL of a step in a course (nested URLs aware).
	 *
	 * @param int $step_id   Step.
	 * @param int $course_id Course.
	 * @return string
	 */
	public static function step_url( $step_id, $course_id ) {
		$url = '';
		if ( $course_id && function_exists( 'learndash_get_step_permalink' ) ) {
			$url = (string) learndash_get_step_permalink( (int) $step_id, (int) $course_id );
		}
		return $url ? $url : (string) get_permalink( (int) $step_id );
	}

	/**
	 * Where to go after a completed lesson: the next lesson of the course. After the last lesson,
	 * LearnDash's own next step (e.g. a final quiz or the course completion page). The lesson
	 * itself while it is not complete.
	 *
	 * @param int $user_id   Student.
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return string
	 */
	public static function next_url( $user_id, $course_id, $lesson_id ) {
		$complete = function_exists( 'learndash_is_lesson_complete' ) && learndash_is_lesson_complete( (int) $user_id, (int) $lesson_id, (int) $course_id );
		if ( ! $complete ) {
			return self::step_url( $lesson_id, $course_id );
		}

		// The next lesson in the course.
		if ( function_exists( 'learndash_course_get_steps_by_type' ) ) {
			$lessons = array_values( array_filter( array_map( 'absint', (array) learndash_course_get_steps_by_type( (int) $course_id, 'sfwd-lessons' ) ) ) );
			$index   = array_search( (int) $lesson_id, $lessons, true );
			if ( false !== $index && isset( $lessons[ $index + 1 ] ) ) {
				return self::step_url( $lessons[ $index + 1 ], $course_id );
			}
		}

		// LearnDash 4.21.3+: the same data LearnDash uses to redirect after a step is completed.
		if ( function_exists( 'learndash_course_get_step_completion_data' ) ) {
			$data = learndash_course_get_step_completion_data( (int) $lesson_id, (int) $course_id, (int) $user_id );
			if ( is_array( $data ) && ! empty( $data['next_step_url'] ) ) {
				return (string) $data['next_step_url'];
			}
		}
		// LearnDash 4.11+.
		if ( function_exists( 'learndash_course_get_step_completion_url' ) ) {
			$url = (string) learndash_course_get_step_completion_url( (int) $lesson_id, (int) $course_id, (int) $user_id );
			if ( '' !== $url ) {
				return $url;
			}
		}
		// Course order: the first step after this lesson and everything inside it.
		if ( function_exists( 'learndash_course_get_linear_step_ids' ) ) {
			$steps  = array_values( array_map( 'absint', (array) learndash_course_get_linear_step_ids( (int) $course_id, (int) $user_id ) ) );
			$inside = function_exists( 'learndash_course_get_children_of_step' ) ? array_map( 'absint', (array) learndash_course_get_children_of_step( (int) $course_id, (int) $lesson_id, '', 'ids', true ) ) : array();
			$index  = array_search( (int) $lesson_id, $steps, true );
			if ( false !== $index ) {
				for ( $i = $index + 1, $n = count( $steps ); $i < $n; $i++ ) {
					if ( ! in_array( $steps[ $i ], $inside, true ) ) {
						return self::step_url( $steps[ $i ], $course_id );
					}
				}
				return (string) get_permalink( (int) $course_id );
			}
		}
		if ( function_exists( 'learndash_course_get_steps_by_type' ) ) {
			$lessons = array_values( array_map( 'absint', (array) learndash_course_get_steps_by_type( (int) $course_id, 'sfwd-lessons' ) ) );
			$index   = array_search( (int) $lesson_id, $lessons, true );
			if ( false !== $index ) {
				return isset( $lessons[ $index + 1 ] ) ? self::step_url( $lessons[ $index + 1 ], $course_id ) : (string) get_permalink( (int) $course_id );
			}
		}
		return self::step_url( $lesson_id, $course_id );
	}

	/**
	 * Post ID from an ID or WP_Post.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	public static function id_of( $value ) {
		return ( $value instanceof WP_Post ) ? (int) $value->ID : absint( $value );
	}
}
