<?php
/**
 * Cross-lesson conditional quiz progression: topic quizzes chained across lessons.
 *
 * A chain is a run of consecutive lessons (course builder order) that each have "Include this
 * lesson in a cross-lesson quiz chain" switched on and contain a quiz; at least two lessons. Each
 * lesson's chain quiz is the first quiz found in its topics (builder order) or, when its topics
 * have none, the first quiz placed directly in the lesson. Lessons using a lesson quiz chain (LDAE_Progression) or a topic quiz chain
 * (LDAE_Topic_Progression) are never part of a cross-lesson chain and end the run, so every quiz
 * is handled by one chain type at most.
 *
 *  - Pass the current lesson's quiz -> every quiz, topic and lesson of the chain is completed and
 *                                      the results screen (and LearnDash's "Continue" button)
 *                                      leads to the lesson after the chain.
 *  - Fail it (not the last lesson)  -> the results screen leads to the next lesson of the chain.
 *                                      Nothing is written to the student's LearnDash progress.
 *  - Fail the last lesson's quiz    -> back to the first lesson of the chain: a new round. Repeats
 *                                      until the student passes one of the quizzes.
 *
 * Students move on with a button (no countdown; `ldae_cross_progression_countdown` can set one).
 * Until a student passes a chain, every lesson after it (with its topics and quizzes, and quizzes
 * placed directly in the course) redirects to their current chain lesson, whatever the course's
 * progression setting (`ldae_cross_progression_lock_following` can turn that off).
 * During a round only the current lesson's chain quiz can be opened; the other chain quizzes
 * redirect to the current lesson. Under Linear progression the current lesson, its topics and its
 * quizzes (from the second lesson of the chain on) are opened for the request in which the student
 * opens or submits them, through LearnDash's `learndash_course_progression_enabled` filter.
 *
 * Reuses LDAE_Progression (state storage, round logic, quiz completion, log, URLs) and
 * LDAE_Topic_Progression (completing topics and lessons in one LearnDash update, verified against
 * the stored progress, and finished on the student's next request if needed). Own site setting
 * (LDAE_Settings::CROSS_PROGRESSION), own lesson meta (CHAIN_META), own state keys
 * ("{course}_X{first lesson}" in LDAE_Progression::STATE_META).
 *
 * Only logged-in students are handled (LearnDash keeps no progress for guests).
 *
 * @package LDAE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cross-lesson quiz chains.
 */
final class LDAE_Cross_Progression {

	/** Lesson post meta: 1 when the lesson takes part in a cross-lesson chain. */
	const CHAIN_META = '_ldae_cross_chain';

	/** Lesson box nonce. */
	const BOX_NONCE = 'ldae_cross_chain_nonce';

	/** Lesson box field. */
	const FIELD = 'ldae_cross_chain';

	/** AJAX nonce action. */
	const NONCE = 'ldae_cross_progression';

	/** AJAX action of the results-screen status request. */
	const STATUS_ACTION = 'ldae_cross_progression_status';

	/**
	 * Attempts waiting for shutdown processing.
	 *
	 * @var array
	 */
	private static $queue = array();

	/**
	 * Request cache for progression_for_current_step(): course ID => bool (Linear off).
	 *
	 * @var array
	 */
	private static $progression_off = array();

	/**
	 * Re-entry guard for progression_for_current_step().
	 *
	 * @var bool
	 */
	private static $checking_progression = false;

	/**
	 * Request cache for chains_in_course(): course ID => chains.
	 *
	 * @var array
	 */
	private static $chains = array();

	/**
	 * Register hooks. Every handler returns immediately while the setting is off.
	 */
	public static function init() {
		add_action( 'learndash_quiz_submitted', array( __CLASS__, 'on_quiz_submitted' ), 20, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'finalize_on_view' ), 4 );
		add_action( 'template_redirect', array( __CLASS__, 'continue_router' ), 5 );
		add_action( 'template_redirect', array( __CLASS__, 'lock_following' ), 6 );
		add_action( 'template_redirect', array( __CLASS__, 'gate' ) );
		add_filter( 'learndash_quiz_continue_link', array( __CLASS__, 'continue_link' ), 10, 2 );
		add_filter( 'learndash_previous_step_completed', array( __CLASS__, 'allow_current_step' ), 10, 3 );
		add_filter( 'learndash_course_progression_enabled', array( __CLASS__, 'progression_for_current_step' ), 10, 2 );
		add_filter( 'the_content', array( __CLASS__, 'notices' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::STATUS_ACTION, array( __CLASS__, 'ajax_status' ) );
		add_action( 'add_meta_boxes_sfwd-lessons', array( __CLASS__, 'add_lesson_box' ) );
		add_action( 'save_post_sfwd-lessons', array( __CLASS__, 'save_lesson_box' ), 10, 2 );
	}

	/**
	 * Whether the feature is on (site setting).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return LDAE_Settings::is_enabled( LDAE_Settings::CROSS_PROGRESSION );
	}

	// Chains.

	/**
	 * Whether a lesson has the cross-lesson switch on.
	 *
	 * @param int $lesson_id Lesson ID.
	 * @return bool
	 */
	public static function flagged( $lesson_id ) {
		return $lesson_id && (bool) get_post_meta( (int) $lesson_id, self::CHAIN_META, true );
	}

	/**
	 * Which other chain type owns a lesson (those take priority), or ''.
	 *
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return string 'lesson' (lesson quiz chain), 'topic' (topic quiz chain) or ''.
	 */
	public static function owned_by_other_chain( $course_id, $lesson_id ) {
		if ( LDAE_Progression::enabled() && LDAE_Progression::chain( $course_id, $lesson_id ) ) {
			return 'lesson';
		}
		if ( LDAE_Topic_Progression::enabled() && LDAE_Topic_Progression::chain_topics( $course_id, $lesson_id ) ) {
			return 'topic';
		}
		return '';
	}

	/**
	 * The chain step of a lesson: the first quiz in its topics (with that topic) or, when its topics
	 * contain none, the first quiz placed directly in the lesson (topic 0).
	 *
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return array|null array( 'topic' => int, 'quiz' => int ), or null when the lesson has no quiz.
	 */
	public static function lesson_step( $course_id, $lesson_id ) {
		$steps = LDAE_Topic_Progression::steps( $course_id, $lesson_id );
		if ( $steps ) {
			return $steps[0];
		}
		$quizzes = LDAE_Progression::lesson_children( $course_id, $lesson_id, 'sfwd-quiz' );
		return $quizzes ? array(
			'topic' => 0,
			'quiz'  => (int) $quizzes[0],
		) : null;
	}

	/**
	 * Every cross-lesson chain of a course, in course order (cached for the request).
	 *
	 * @param int $course_id Course.
	 * @return array[] Each array( 'lessons' => int[], 'topics' => int[], 'quizzes' => int[],
	 *                 'start' => int, 'end' => int ) with start/end = positions in the course's lessons.
	 */
	public static function chains_in_course( $course_id ) {
		$course_id = absint( $course_id );
		if ( isset( self::$chains[ $course_id ] ) ) {
			return self::$chains[ $course_id ];
		}
		$chains = array();
		$all    = self::course_lessons( $course_id );
		$run    = array();
		foreach ( $all as $pos => $lesson ) {
			$step = self::flagged( $lesson ) ? self::lesson_step( $course_id, $lesson ) : null;
			if ( $step && '' === self::owned_by_other_chain( $course_id, $lesson ) ) {
				$run[ $pos ] = array( (int) $lesson, $step );
			} else {
				$chains = self::close_run( $chains, $run );
				$run    = array();
			}
		}
		$chains                     = self::close_run( $chains, $run );
		self::$chains[ $course_id ] = $chains;
		return $chains;
	}

	/**
	 * Add a run of eligible lessons to the chains when it is long enough.
	 *
	 * @param array $chains Chains so far.
	 * @param array $run    Position => array( lesson, step ).
	 * @return array
	 */
	private static function close_run( array $chains, array $run ) {
		if ( count( $run ) < 2 ) {
			return $chains;
		}
		$chain = array(
			'lessons' => array(),
			'topics'  => array(),
			'quizzes' => array(),
			'start'   => (int) min( array_keys( $run ) ),
			'end'     => (int) max( array_keys( $run ) ),
		);
		foreach ( $run as $entry ) {
			$chain['lessons'][] = $entry[0];
			$chain['topics'][]  = (int) $entry[1]['topic'];
			$chain['quizzes'][] = (int) $entry[1]['quiz'];
		}
		$chains[] = $chain;
		return $chains;
	}

	/**
	 * Lessons of a course in course order.
	 *
	 * @param int $course_id Course.
	 * @return int[]
	 */
	private static function course_lessons( $course_id ) {
		if ( ! $course_id || ! function_exists( 'learndash_course_get_steps_by_type' ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'absint', (array) learndash_course_get_steps_by_type( (int) $course_id, 'sfwd-lessons' ) ) ) );
	}

	/**
	 * Forget the chains cached for this request (after a lesson's switch changed).
	 */
	public static function flush_cache() {
		self::$chains = array();
	}

	/**
	 * The cross-lesson chain a lesson belongs to, or null (switch off, not eligible, or a run of
	 * fewer than two lessons).
	 *
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return array|null array( 'lessons' => int[], 'topics' => int[], 'quizzes' => int[], ... ), in order.
	 */
	public static function chain( $course_id, $lesson_id ) {
		foreach ( self::chains_in_course( $course_id ) as $chain ) {
			if ( in_array( (int) $lesson_id, $chain['lessons'], true ) ) {
				return $chain;
			}
		}
		return null;
	}

	/**
	 * Context of a whole chain (no particular step), for checks about the chain itself.
	 *
	 * @param int   $course_id Course.
	 * @param array $chain     A chain from chains_in_course().
	 * @return array
	 */
	private static function chain_context( $course_id, array $chain ) {
		return array(
			'course'      => (int) $course_id,
			'lesson'      => (int) end( $chain['lessons'] ),
			'chain'       => $chain['quizzes'],
			'index'       => -1,
			'lessons'     => $chain['lessons'],
			'topics'      => $chain['topics'],
			'first'       => (int) $chain['lessons'][0],
			'step_lesson' => 0,
			'is_quiz'     => false,
		);
	}

	/**
	 * Lessons of the chain whose first lesson is given (for the profile activity), or empty.
	 *
	 * @param int $course_id Course.
	 * @param int $first     First lesson of the chain.
	 * @return int[]
	 */
	public static function chain_lessons( $course_id, $first ) {
		$chain = self::chain( $course_id, $first );
		return ( $chain && (int) $chain['lessons'][0] === (int) $first ) ? $chain['lessons'] : array();
	}

	/**
	 * Lesson a step (lesson, topic or quiz) belongs to.
	 *
	 * @param int $step_id   Step.
	 * @param int $course_id Course.
	 * @return int
	 */
	private static function lesson_of_step( $step_id, $course_id ) {
		$type = get_post_type( $step_id );
		if ( 'sfwd-lessons' === $type ) {
			return (int) $step_id;
		}
		if ( 'sfwd-quiz' === $type ) {
			$topic = LDAE_Topic_Progression::topic_of( $step_id, $course_id );
			return $topic ? LDAE_Progression::lesson_of( $topic, $course_id ) : LDAE_Progression::lesson_of( $step_id, $course_id );
		}
		if ( 'sfwd-topic' === $type ) {
			return LDAE_Progression::lesson_of( $step_id, $course_id );
		}
		return 0;
	}

	/**
	 * Chain context of a step (a chain lesson, any of its topics or quizzes).
	 *
	 * Same keys as LDAE_Progression::context() so LDAE_Progression::current_index() works on it:
	 * 'course', 'lesson' (the LAST lesson of the chain), 'chain' (the chain quizzes), 'index' (the
	 * position of the step's lesson). Plus 'lessons', 'topics', 'first', 'step_lesson' and
	 * 'is_quiz' (the step is the chain quiz of its lesson).
	 *
	 * @param int $step_id   Step.
	 * @param int $course_id Course.
	 * @return array|null
	 */
	public static function context( $step_id, $course_id ) {
		$step_id = absint( $step_id );
		if ( ! $course_id || ! $step_id ) {
			return null;
		}
		$lesson = self::lesson_of_step( $step_id, $course_id );
		$chain  = $lesson ? self::chain( $course_id, $lesson ) : null;
		if ( ! $chain ) {
			return null;
		}
		$index = array_search( (int) $lesson, $chain['lessons'], true );
		return array(
			'course'      => (int) $course_id,
			'lesson'      => (int) end( $chain['lessons'] ),
			'chain'       => $chain['quizzes'],
			'index'       => (int) $index,
			'lessons'     => $chain['lessons'],
			'topics'      => $chain['topics'],
			'first'       => (int) $chain['lessons'][0],
			'step_lesson' => (int) $lesson,
			'is_quiz'     => 'sfwd-quiz' === get_post_type( $step_id ) && $chain['quizzes'][ $index ] === $step_id,
		);
	}

	// State.

	/**
	 * State key of a chain.
	 *
	 * @param int $course_id Course.
	 * @param int $first     First lesson of the chain.
	 * @return string
	 */
	public static function state_key( $course_id, $first ) {
		return absint( $course_id ) . '_X' . absint( $first );
	}

	/**
	 * State of a chain for a student.
	 *
	 * @param int   $user_id Student.
	 * @param array $ctx     Chain context.
	 * @return array
	 */
	public static function state( $user_id, array $ctx ) {
		$states = LDAE_Progression::get_states( $user_id );
		$key    = self::state_key( $ctx['course'], $ctx['first'] );
		return isset( $states[ $key ] ) && is_array( $states[ $key ] ) ? $states[ $key ] : array();
	}

	/**
	 * The student's current lesson in the chain (index), or null when the chain is open (passed,
	 * or its last lesson was completed before the chain started).
	 *
	 * @param int        $user_id Student.
	 * @param array      $ctx     Chain context.
	 * @param array|null $state   State (read when null).
	 * @return int|null
	 */
	public static function current_index( $user_id, array $ctx, $state = null ) {
		$state = is_array( $state ) ? $state : self::state( $user_id, $ctx );
		return LDAE_Progression::current_index( $user_id, $ctx, $state );
	}

	// Results.

	/**
	 * A quiz was submitted: queue the chain logic for the end of the request.
	 *
	 * @param array        $quiz_data LearnDash quiz data.
	 * @param WP_User|null $user      Student.
	 */
	public static function on_quiz_submitted( $quiz_data, $user = null ) {
		if ( LDAE_Progression::is_internal() || ! is_array( $quiz_data ) || ! self::enabled() ) {
			return;
		}
		$user_id = ( $user instanceof WP_User ) ? (int) $user->ID : get_current_user_id();
		if ( LDAE_Progression::bypass_user( $user_id ) ) {
			return; // An administrator's own attempts never move a chain.
		}
		$quiz_id = LDAE_Progression::id_of( isset( $quiz_data['quiz'] ) ? $quiz_data['quiz'] : 0 );
		if ( ! $user_id || ! $quiz_id ) {
			return;
		}
		$course_id = LDAE_Progression::id_of( isset( $quiz_data['course'] ) ? $quiz_data['course'] : 0 );
		if ( ! $course_id ) {
			$course_id = LDAE_Progression::primary_course( $quiz_id );
		}
		$ctx = $course_id ? self::context( $quiz_id, $course_id ) : null;
		if ( ! $ctx || ! $ctx['is_quiz'] ) {
			return; // Not a cross-lesson chain quiz.
		}

		$ref        = ! empty( $quiz_data['statistic_ref_id'] ) ? absint( $quiz_data['statistic_ref_id'] ) : 0;
		$at         = ! empty( $quiz_data['time'] ) ? absint( $quiz_data['time'] ) : ( ! empty( $quiz_data['completed'] ) ? absint( $quiz_data['completed'] ) : time() );
		$percentage = isset( $quiz_data['percentage'] ) && is_numeric( $quiz_data['percentage'] ) ? (float) $quiz_data['percentage'] : null;

		LDAE_Progression::log( $user_id, $course_id, $quiz_id, ! empty( $quiz_data['pass'] ) ? 'submitted_passed' : 'submitted_failed', $percentage );

		self::$queue[] = array(
			'user'       => $user_id,
			'course'     => $course_id,
			'quiz'       => $quiz_id,
			'pass'       => ! empty( $quiz_data['pass'] ),
			'graded'     => ! empty( $quiz_data['has_graded'] ),
			'percentage' => $percentage,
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
		if ( ! $ctx || ! $ctx['is_quiz'] ) {
			LDAE_Progression::log( $user, $course, $quiz, 'not_in_chain', $item['percentage'] );
			return 'invalid';
		}
		$lessons = $ctx['lessons'];
		$index   = $ctx['index'];
		$last    = count( $lessons ) - 1;

		$states = LDAE_Progression::get_states( $user );
		$key    = self::state_key( $course, $ctx['first'] );
		$state  = isset( $states[ $key ] ) && is_array( $states[ $key ] ) ? $states[ $key ] : array();
		$done   = isset( $state['processed'] ) ? (array) $state['processed'] : array();
		if ( in_array( $item['attempt'], $done, true ) ) {
			return 'duplicate';
		}
		if ( ! empty( $state['passed'] ) && null !== self::current_index( $user, $ctx, $state ) ) {
			LDAE_Progression::log( $user, $course, $ctx['first'], 'chain_reset_detected', null );
			$state = array( 'processed' => $done );
		}

		$next    = 0;
		$current = self::current_index( $user, $ctx, $state );
		if ( LDAE_Progression::is_exhausted( $state ) ) {
			// All rounds used: locked until an administrator resets the chain.
			LDAE_Progression::log( $user, $course, $quiz, 'attempt_after_lock', $item['percentage'] );
			$outcome = 'exhausted';
		} elseif ( null === $current && LDAE_Progression::passed_retakes_locked( $state, 'cross', $course, $ctx['first'] ) ) {
			// Passed, and no rounds left: the quizzes are locked (attempt from a tab opened earlier). Nothing changes.
			LDAE_Progression::log( $user, $course, $quiz, 'attempt_after_pass_lock', $item['percentage'] );
			$outcome = 'passed_locked';
		} elseif ( null === $current ) {
			LDAE_Progression::log( $user, $course, $quiz, $item['pass'] ? 'retake_passed_after_chain' : 'retake_failed_after_chain', $item['percentage'] );
			$outcome = 'none';
			if ( ! empty( $state['passed'] ) && LDAE_Progression::max_cycles( 'cross', $course, $ctx['first'] ) > 0 ) {
				// A retake after passing uses one of the student's rounds.
				$state['retakes'] = ( isset( $state['retakes'] ) ? (int) $state['retakes'] : 0 ) + 1;
				if ( LDAE_Progression::passed_retakes_locked( $state, 'cross', $course, $ctx['first'] ) ) {
					LDAE_Progression::log( $user, $course, $quiz, 'retakes_used_locked', null );
					$outcome = 'passed_locked';
				} else {
					$outcome = 'passed_retake';
				}
			}
		} elseif ( $index !== $current ) {
			LDAE_Progression::log( $user, $course, $quiz, 'locked_attempt_ignored', $item['percentage'] );
			$next    = $lessons[ $current ];
			$outcome = 'locked';
		} elseif ( ! $item['pass'] && $item['graded'] ) {
			LDAE_Progression::log( $user, $course, $quiz, 'pending_grading', $item['percentage'] );
			$outcome = 'pending';
		} elseif ( $item['pass'] ) {
			$skipped = self::complete_chain( $user, $course, $lessons, $quiz );
			$all     = LDAE_Topic_Progression::all_lessons_done( $user, $course, $lessons );
			$state['passed']      = true;
			$state['passed_quiz'] = $quiz;
			$state['lesson_done'] = $all;
			$state['skipped']     = $skipped;
			$state['pos']         = 0;
			$state['restart']     = false;
			$outcome              = $all ? 'lesson_done' : 'passed';
		} elseif ( LDAE_Progression::is_retake( $state ) ) {
			// The single retake an administrator allowed was failed: lock the chain again, no next quiz.
			LDAE_Progression::log( $user, $course, $quiz, 'retake_failed_locked', $item['percentage'] );
			LDAE_Progression::retake_failed( $state );
			$outcome = 'exhausted';
		} elseif ( $index < $last ) {
			LDAE_Progression::log( $user, $course, $quiz, 'cross_failed_next', $item['percentage'] );
			$state['pos']     = $index + 1;
			$state['restart'] = false;
			$next             = $lessons[ $index + 1 ];
			$outcome          = 'next';
		} elseif ( LDAE_Progression::count_failed_round( $state, 'cross', $course, $ctx['first'] ) ) {
			LDAE_Progression::log( $user, $course, $quiz, 'chain_exhausted', $item['percentage'] );
			$state['pos']     = 0;
			$state['restart'] = false;
			$outcome          = 'exhausted';
		} else {
			LDAE_Progression::log( $user, $course, $quiz, 'cross_last_failed_restart', $item['percentage'] );
			$state['pos']     = 0;
			$state['restart'] = true;
			$next             = $lessons[0];
			$outcome          = 'retry';
		}

		$done[]             = $item['attempt'];
		$state['processed'] = array_slice( $done, -LDAE_Progression::PROCESSED_MAX );
		$state['last']      = array(
			'quiz'    => $quiz,
			'outcome' => $outcome,
			'next'    => $next,
			'time'    => time(),
		);
		$states[ $key ]     = $state;
		update_user_meta( $user, LDAE_Progression::STATE_META, $states );
		return $outcome;
	}

	/**
	 * The chain was passed: complete every quiz in the chain lessons (in their topics and placed
	 * directly in them; except the one just passed), then every topic and every lesson of the
	 * chain in one LearnDash update. Nothing outside the chain lessons is touched.
	 *
	 * @param int   $user    Student.
	 * @param int   $course  Course.
	 * @param int[] $lessons Chain lessons.
	 * @param int   $passed  Quiz that was passed.
	 * @return int[] Quizzes completed by the chain.
	 */
	private static function complete_chain( $user, $course, array $lessons, $passed ) {
		$skipped = array();
		foreach ( $lessons as $lesson ) {
			$quizzes = LDAE_Progression::lesson_children( $course, $lesson, 'sfwd-quiz' );
			foreach ( LDAE_Progression::lesson_children( $course, $lesson, 'sfwd-topic' ) as $topic ) {
				$quizzes = array_merge( $quizzes, LDAE_Progression::lesson_children( $course, $topic, 'sfwd-quiz' ) );
			}
			foreach ( $quizzes as $other ) {
				if ( (int) $other === (int) $passed ) {
					continue;
				}
				$result = LDAE_Progression::complete_quiz( $user, $course, $other );
				if ( 'completed' === $result ) {
					$skipped[] = (int) $other;
				}
				LDAE_Progression::log( $user, $course, $other, 'quiz_' . $result . '_after_pass', null );
			}
		}
		$result = LDAE_Topic_Progression::complete_lessons( $user, $course, $lessons, true );
		foreach ( $result['lessons'] as $lesson => $lesson_result ) {
			LDAE_Progression::log( $user, $course, $lesson, 'lesson_' . $lesson_result, null );
		}
		return $skipped;
	}

	/**
	 * Safety net for a passed chain (see LDAE_Topic_Progression::finalize()): on the student's
	 * later requests, complete whatever topic or lesson of the chain is still missing; stop once a
	 * later request finds everything complete.
	 *
	 * @param int   $user Student.
	 * @param array $ctx  Chain context.
	 * @return array The chain state.
	 */
	public static function finalize( $user, array $ctx ) {
		$states = LDAE_Progression::get_states( $user );
		$key    = self::state_key( $ctx['course'], $ctx['first'] );
		$state  = isset( $states[ $key ] ) && is_array( $states[ $key ] ) ? $states[ $key ] : array();
		if ( empty( $state['passed'] ) || ! empty( $state['verified'] ) || ! self::enabled() ) {
			return $state;
		}
		if ( null !== self::current_index( $user, $ctx, $state ) ) {
			return $state; // Progress was reset: a new round decides.
		}
		$course  = $ctx['course'];
		$lessons = $ctx['lessons'];
		if ( ! LDAE_Topic_Progression::all_lessons_done( $user, $course, $lessons ) ) {
			$result = LDAE_Topic_Progression::complete_lessons( $user, $course, $lessons, false );
			foreach ( $result['topics'] as $topic => $topic_result ) {
				if ( 'completed' === $topic_result ) {
					LDAE_Progression::log( $user, $course, $topic, 'topic_completed_later', null );
				}
			}
			foreach ( $result['lessons'] as $lesson => $lesson_result ) {
				if ( 'completed' === $lesson_result ) {
					LDAE_Progression::log( $user, $course, $lesson, 'lesson_completed_later', null );
				}
			}
		}
		$changed = false;
		$all     = LDAE_Topic_Progression::all_lessons_done( $user, $course, $lessons );
		if ( $all && empty( $state['lesson_done'] ) ) {
			$state['lesson_done'] = true;
			if ( isset( $state['last']['outcome'] ) && 'passed' === $state['last']['outcome'] ) {
				$state['last']['outcome'] = 'lesson_done';
			}
			$changed = true;
		}
		if ( $all ) {
			$state['verified'] = true;
			$changed           = true;
		}
		if ( $changed ) {
			$states[ $key ] = $state;
			update_user_meta( (int) $user, LDAE_Progression::STATE_META, $states );
		}
		return $state;
	}

	/**
	 * Run finalize() when the student opens a lesson, topic or quiz of a cross-lesson chain.
	 */
	public static function finalize_on_view() {
		if ( LDAE_Progression::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular( array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) ) ) {
			return;
		}
		$step = (int) get_queried_object_id();
		$ctx  = self::context( $step, LDAE_Progression::primary_course( $step ) );
		if ( $ctx ) {
			self::finalize( get_current_user_id(), $ctx );
		}
	}

	/**
	 * Where a student who passed the chain goes: the lesson after the chain once every chain lesson
	 * is complete, otherwise the first chain lesson that is still unfinished.
	 *
	 * @param int   $user Student.
	 * @param array $ctx  Chain context.
	 * @return string
	 */
	private static function after_chain_url( $user, array $ctx ) {
		foreach ( $ctx['lessons'] as $lesson ) {
			if ( ! LDAE_Topic_Progression::lesson_done( $user, $ctx['course'], $lesson ) ) {
				return LDAE_Progression::step_url( $lesson, $ctx['course'] );
			}
		}
		return LDAE_Topic_Progression::next_lesson_url( $user, $ctx['course'], $ctx['lesson'] );
	}

	/**
	 * Message for a passed chain whose quizzes are closed because no rounds are left.
	 *
	 * @return string
	 */
	private static function passed_locked_message() {
		// The administrator's own message (Settings > Conditional quiz progression), if any.
		// Plain text; escaped where shown (esc_html() in notice_html(), textContent in progression.js).
		$custom = LDAE_Settings::get( LDAE_Settings::RETAKES_CLOSED_MESSAGE );
		$custom = is_scalar( $custom ) ? trim( (string) $custom ) : '';
		if ( '' !== $custom ) {
			return $custom;
		}
		return __( 'You have already passed this lesson sequence and have no rounds left, so its quizzes can\'t be retaken.', 'quiz-answers-extender-bulk-import-for-learndash' );
	}

	// Access.

	/**
	 * Until a student passes a chain, lessons after it (with their topics and quizzes) and quizzes
	 * placed directly in the course redirect to the student's current chain lesson, whatever the
	 * course's progression setting. LearnDash administrators are not redirected.
	 */
	public static function lock_following() {
		if ( LDAE_Progression::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular( array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) ) ) {
			return;
		}
		$user = get_current_user_id();
		$step   = (int) get_queried_object_id();
		$course = LDAE_Progression::primary_course( $step );
		$chains = $course ? self::chains_in_course( $course ) : array();
		if ( ! $chains || ! apply_filters( 'ldae_cross_progression_lock_following', true, $step, $course, $user ) ) {
			return;
		}
		$lesson = self::lesson_of_step( $step, $course );
		$all    = self::course_lessons( $course );
		if ( $lesson ) {
			$pos = array_search( (int) $lesson, $all, true );
			if ( false === $pos ) {
				return;
			}
		} elseif ( 'sfwd-quiz' === get_post_type( $step ) ) {
			$pos = count( $all ); // A quiz placed directly in the course: after every lesson.
		} else {
			return;
		}
		foreach ( $chains as $chain ) {
			if ( $chain['end'] >= $pos ) {
				break; // This chain (and any later one) is not before the step.
			}
			$ctx   = self::chain_context( $course, $chain );
			$state = self::state( $user, $ctx );
			if ( LDAE_Progression::is_exhausted( $state ) ) {
				nocache_headers();
				wp_safe_redirect( add_query_arg( 'ldae_xexhausted', 1, LDAE_Progression::step_url( $ctx['first'], $course ) ) );
				exit;
			}
			$current = self::current_index( $user, $ctx, $state );
			if ( null !== $current ) {
				nocache_headers();
				wp_safe_redirect( add_query_arg( 'ldae_xblocked', 1, LDAE_Progression::step_url( $ctx['lessons'][ $current ], $course ) ) );
				exit;
			}
		}
	}

	/**
	 * The chain quiz of a lesson that is not the student's current one: send them to their current
	 * lesson. Chain quiz pages are never cached during a round. Lesson and topic pages are not locked.
	 */
	public static function gate() {
		if ( LDAE_Progression::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular( 'sfwd-quiz' ) ) {
			return;
		}
		$quiz_id = get_queried_object_id();
		$ctx     = self::context( $quiz_id, LDAE_Progression::primary_course( $quiz_id ) );
		if ( ! $ctx || ! $ctx['is_quiz'] ) {
			return;
		}
		$user    = get_current_user_id();
		$state   = self::state( $user, $ctx );
		if ( LDAE_Progression::is_exhausted( $state ) ) {
			nocache_headers(); // Every chain quiz is locked: the first lesson explains why.
			wp_safe_redirect( add_query_arg( 'ldae_xexhausted', 1, LDAE_Progression::step_url( $ctx['first'], $ctx['course'] ) ) );
			exit;
		}
		$current = self::current_index( $user, $ctx, $state );
		if ( null === $current ) {
			if ( LDAE_Progression::passed_retakes_locked( $state, 'cross', $ctx['course'], $ctx['first'] ) ) {
				nocache_headers(); // Passed with no rounds left: retakes are locked; the lesson explains why.
				wp_safe_redirect( add_query_arg( 'ldae_xdone', 1, LDAE_Progression::step_url( $ctx['step_lesson'], $ctx['course'] ) ) );
				exit;
			}
			return;
		}
		nocache_headers();
		if ( $ctx['index'] === $current ) {
			return;
		}
		$arg = ! empty( $state['restart'] ) ? 'ldae_xretry' : 'ldae_xorder';
		wp_safe_redirect( add_query_arg( $arg, 1, LDAE_Progression::step_url( $ctx['lessons'][ $current ], $ctx['course'] ) ) );
		exit;
	}

	/**
	 * LearnDash `learndash_previous_step_completed` filter: under Linear progression, open the
	 * student's current chain lesson although the chain lesson before it was not completed. Only a
	 * step of the chain lesson directly before the current one is reported as completed; nothing is
	 * saved.
	 *
	 * @param bool $completed    Whether LearnDash considers the previous step completed.
	 * @param int  $prev_step_id Previous step ID.
	 * @param int  $user_id      User ID.
	 * @return bool
	 */
	public static function allow_current_step( $completed, $prev_step_id = 0, $user_id = 0 ) {
		if ( $completed || ! self::enabled() ) {
			return $completed;
		}
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		$prev    = absint( $prev_step_id );
		if ( ! $user_id || ! $prev ) {
			return $completed;
		}
		$ctx = self::context( $prev, LDAE_Progression::primary_course( $prev ) );
		if ( ! $ctx ) {
			return $completed;
		}
		$state = self::state( $user_id, $ctx );
		if ( LDAE_Progression::is_exhausted( $state ) ) {
			return $completed;
		}
		$current = self::current_index( $user_id, $ctx, $state );
		return ( null !== $current && $ctx['index'] + 1 === $current ) ? true : $completed;
	}

	/**
	 * LearnDash `learndash_course_progression_enabled` filter: report Linear progression as off for
	 * the one request in which a student opens their current chain lesson, one of its topics or
	 * quizzes, or submits one of its quizzes (from the second lesson of the chain on).
	 *
	 * @param bool $enabled   Whether course progression is enabled.
	 * @param int  $course_id Course ID.
	 * @return bool
	 */
	public static function progression_for_current_step( $enabled, $course_id = 0 ) {
		$course_id = absint( $course_id );
		if ( ! $enabled || ! $course_id || self::$checking_progression || ! self::enabled() ) {
			return $enabled;
		}
		if ( ! isset( self::$progression_off[ $course_id ] ) ) {
			self::$checking_progression          = true;
			self::$progression_off[ $course_id ] = self::request_is_current_step( $course_id );
			self::$checking_progression          = false;
		}
		return self::$progression_off[ $course_id ] ? false : $enabled;
	}

	/**
	 * Whether this request is the logged-in student on a step of their current chain lesson
	 * (second lesson of the chain or later) during a round in this course.
	 *
	 * @param int $course_id Course ID.
	 * @return bool
	 */
	private static function request_is_current_step( $course_id ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		if ( ! wp_doing_ajax() && did_action( 'wp' ) && is_singular( array( 'sfwd-lessons', 'sfwd-topic' ) ) ) {
			$step = (int) get_queried_object_id();
		} else {
			$step = LDAE_Progression::request_quiz_id();
		}
		if ( ! $step ) {
			return false;
		}
		$ctx = self::context( $step, $course_id );
		if ( ! $ctx || $ctx['index'] < 1 ) {
			return false;
		}
		$state = self::state( $user_id, $ctx );
		return ! LDAE_Progression::is_exhausted( $state ) && self::current_index( $user_id, $ctx, $state ) === $ctx['index'];
	}

	// Continue button.

	/**
	 * LearnDash `learndash_quiz_continue_link` filter: on cross-lesson chain quizzes, LearnDash's
	 * "Continue" link goes through continue_router() (same URL plus ?ldae_xcontinue={first lesson}).
	 *
	 * @param string $html Continue link HTML.
	 * @param string $url  Continue link URL.
	 * @return string
	 */
	public static function continue_link( $html, $url = '' ) {
		if ( LDAE_Progression::bypass_user() ) {
			return $html; // Administrators bypass every quiz chain.
		}
		$url = (string) $url;
		if ( '' === $url || ! self::enabled() || ! is_user_logged_in() || ! is_singular( 'sfwd-quiz' ) ) {
			return $html;
		}
		$quiz_id = get_queried_object_id();
		$ctx     = self::context( $quiz_id, LDAE_Progression::primary_course( $quiz_id ) );
		if ( ! $ctx || ! $ctx['is_quiz'] ) {
			return $html;
		}
		$router = esc_url( add_query_arg( 'ldae_xcontinue', $ctx['first'], $url ) );
		foreach ( array_unique( array( esc_url( $url ), esc_attr( $url ), $url ) ) as $needle ) {
			if ( '' !== $needle && false !== strpos( (string) $html, $needle ) ) {
				return str_replace( $needle, $router, (string) $html );
			}
		}
		return $html;
	}

	/**
	 * "Continue" after a chain quiz: a student who passed the chain goes to the lesson after the
	 * chain (never back into it); a student in a round goes to their current lesson.
	 */
	public static function continue_router() {
		if ( LDAE_Progression::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		if ( ! isset( $_GET['ldae_xcontinue'] ) || ! self::enabled() || ! is_user_logged_in() ) {
			return;
		}
		$first = absint( wp_unslash( $_GET['ldae_xcontinue'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $first || 'sfwd-lessons' !== get_post_type( $first ) ) {
			return;
		}
		$ctx = self::context( $first, LDAE_Progression::primary_course( $first ) );
		if ( ! $ctx ) {
			return;
		}
		$user    = get_current_user_id();
		$state   = self::finalize( $user, $ctx );
		if ( LDAE_Progression::is_exhausted( $state ) ) {
			wp_safe_redirect( add_query_arg( 'ldae_xexhausted', 1, LDAE_Progression::step_url( $ctx['first'], $ctx['course'] ) ) );
			exit;
		}
		$current = self::current_index( $user, $ctx, $state );
		if ( ! empty( $state['passed'] ) && null === $current ) {
			wp_safe_redirect( self::after_chain_url( $user, $ctx ) );
			exit;
		}
		if ( null !== $current && isset( $state['pos'] ) ) {
			wp_safe_redirect( LDAE_Progression::step_url( $ctx['lessons'][ $current ], $ctx['course'] ) );
			exit;
		}
	}

	// Notices.

	/**
	 * Notices: the lesson a student was moved to after a failed quiz, and chain quizzes completed for
	 * them by passing another quiz of the chain.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function notices( $content ) {
		if ( LDAE_Progression::bypass_user() ) {
			return $content; // Administrators bypass every quiz chain.
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post_id = get_the_ID();
		$type    = get_post_type( $post_id );
		if ( ! in_array( $type, array( 'sfwd-lessons', 'sfwd-quiz' ), true ) ) {
			return $content;
		}
		$user_id = get_current_user_id();
		$course  = LDAE_Progression::primary_course( $post_id );
		$ctx     = self::context( $post_id, $course );
		if ( ! $ctx ) {
			return $content;
		}
		$state   = self::state( $user_id, $ctx );
		$current = self::current_index( $user_id, $ctx, $state );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( 'sfwd-lessons' === $type && LDAE_Progression::is_exhausted( $state ) ) {
			return isset( $_GET['ldae_xexhausted'] ) ? LDAE_Progression::notice_html( LDAE_Progression::exhausted_message( $state ), '', '', 'locked' ) . $content : $content;
		}
		if ( 'sfwd-lessons' === $type && isset( $_GET['ldae_xdone'] ) && null === $current && LDAE_Progression::passed_retakes_locked( $state, 'cross', $course, $ctx['first'] ) ) {
			return LDAE_Progression::notice_html( self::passed_locked_message(), __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ), self::after_chain_url( $user_id, $ctx ), 'info' ) . $content;
		}
		if ( 'sfwd-lessons' === $type && $current === $ctx['index'] ) {
			$topic  = $ctx['topics'][ $ctx['index'] ];
			$quiz   = $ctx['chain'][ $ctx['index'] ];
			$target = $topic ? $topic : $quiz; // Lesson-level chain quiz: no topic.
			/* translators: %s: topic or quiz title */
			$button = sprintf( __( 'Go to "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $target ) );
			$url    = LDAE_Progression::step_url( $target, $course );
			$study  = $topic
				/* translators: 1: topic title, 2: quiz title */
				? sprintf( __( 'study "%1$s", then take "%2$s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $topic ), get_the_title( $quiz ) )
				/* translators: %s: quiz title */
				: sprintf( __( 'study this lesson, then take "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $quiz ) );
			$last   = isset( $state['last'] ) ? (array) $state['last'] : array();
			$failed = ! empty( $last['quiz'] ) ? get_the_title( (int) $last['quiz'] ) : '';
			$vars   = array(
				'quiz'   => $failed,
				'next'   => get_the_title( $quiz ),
				'topic'  => $topic ? get_the_title( $topic ) : '',
				'lesson' => get_the_title( $post_id ),
			);
			if ( isset( $_GET['ldae_xblocked'] ) ) {
				/* translators: %s: what to do in this lesson */
				$message = sprintf( __( 'You need to pass a quiz of this lesson sequence before you can go further. Your current lesson is this one: %s.', 'quiz-answers-extender-bulk-import-for-learndash' ), $study );
				$message = LDAE_Progression::chain_message( 'cross', 'notice_blocked', $message, array( 'quiz' => '' ) + $vars );
				return LDAE_Progression::notice_html( $message, $button, $url, 'locked' ) . $content;
			}
			if ( isset( $_GET['ldae_xnext'] ) && '' !== $failed ) {
				$message = sprintf(
					/* translators: 1: failed quiz title, 2: what to do in this lesson */
					__( 'You didn\'t pass "%1$s". Continue with this lesson: %2$s.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					$failed,
					$study
				);
				$message = LDAE_Progression::chain_message( 'cross', 'notice_next', $message, $vars );
				return LDAE_Progression::notice_html( $message, $button, $url, 'info' ) . $content;
			}
			if ( isset( $_GET['ldae_xretry'] ) ) {
				$message = sprintf(
					/* translators: %s: what to do in this lesson */
					__( 'A new round starts here: %s.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					$study
				);
				if ( '' !== $failed ) {
					/* translators: %s: failed quiz title */
					$message = sprintf( __( 'You didn\'t pass "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), $failed ) . ' ' . $message;
				}
				$message = LDAE_Progression::chain_message( 'cross', 'notice_retry', $message, $vars );
				return LDAE_Progression::notice_html( $message, $button, $url, 'retry' ) . $content;
			}
			if ( isset( $_GET['ldae_xorder'] ) ) {
				/* translators: %s: quiz title */
				$message = sprintf( __( 'This is your current lesson. Take "%s" to continue; the quizzes of the other lessons in this sequence are locked until you finish it.', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $quiz ) );
				$message = LDAE_Progression::chain_message( 'cross', 'notice_order', $message, array( 'quiz' => '' ) + $vars );
				return LDAE_Progression::notice_html( $message, $button, $url, 'info' ) . $content;
			}
		}
		// phpcs:enable

		if ( 'sfwd-quiz' === $type && ! empty( $state['passed'] ) && null === $current ) {
			$skipped = isset( $state['skipped'] ) ? array_map( 'intval', (array) $state['skipped'] ) : array();
			if ( in_array( (int) $post_id, $skipped, true ) && LDAE_Progression::quiz_complete( $user_id, $post_id, $course ) ) {
				$message = LDAE_Progression::skipped_message( 'cross', $state, $post_id, $ctx['step_lesson'] );
				return LDAE_Progression::notice_html( $message, __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ), self::after_chain_url( $user_id, $ctx ), 'skip' ) . $content;
			}
		}
		return $content;
	}

	// Results screen.

	/**
	 * Load the results-screen script (shared with the other chains) on chain quiz pages.
	 */
	public static function enqueue() {
		if ( LDAE_Progression::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular( 'sfwd-quiz' ) ) {
			return;
		}
		$quiz_id = get_queried_object_id();
		$course  = LDAE_Progression::primary_course( $quiz_id );
		$ctx     = self::context( $quiz_id, $course );
		if ( ! $ctx || ! $ctx['is_quiz'] ) {
			return;
		}
		wp_enqueue_style( 'ldae-frontend', LDAE_URL . 'assets/css/frontend.css', array(), ldae_asset_version( 'assets/css/frontend.css' ) );
		wp_enqueue_script( 'ldae-progression', LDAE_URL . 'assets/js/progression.js', array( 'jquery' ), ldae_asset_version( 'assets/js/progression.js' ), true );
		wp_localize_script(
			'ldae-progression',
			'LDAE_Progress',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( self::NONCE ),
				'quizId'       => (int) $quiz_id,
				'courseId'     => (int) $course,
				'statusAction' => self::STATUS_ACTION,
				'i18n'         => array(
					/* translators: %d: seconds */
					'countdown' => __( 'Moving on in %d seconds...', 'quiz-answers-extender-bulk-import-for-learndash' ),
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
		if ( LDAE_Progression::bypass_user() ) {
			wp_send_json_success( array( 'action' => 'none' ) ); // Administrators bypass every quiz chain.
		}
		$user_id = get_current_user_id();
		$quiz_id = isset( $_POST['quiz_post_id'] ) ? absint( wp_unslash( $_POST['quiz_post_id'] ) ) : 0;
		$course  = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;
		if ( ! $course && $quiz_id ) {
			$course = LDAE_Progression::primary_course( $quiz_id );
		}
		$ctx = ( $user_id && $quiz_id && $course && self::enabled() ) ? self::context( $quiz_id, $course ) : null;
		if ( ! $ctx || ! $ctx['is_quiz'] ) {
			wp_send_json_success( array( 'action' => 'none' ) );
		}
		wp_send_json_success( LDAE_Progression::with_message_colors( self::status_data( $user_id, $quiz_id, $ctx ) ) );
	}

	/**
	 * Results-screen data for the latest attempt of a student on a chain quiz.
	 *
	 * @param int   $user_id Student.
	 * @param int   $quiz_id Quiz.
	 * @param array $ctx     Chain context of the quiz.
	 * @return array
	 */
	public static function status_data( $user_id, $quiz_id, array $ctx ) {
		$none   = array( 'action' => 'none' );
		$course = $ctx['course'];
		$state  = self::finalize( $user_id, $ctx );
		$last   = isset( $state['last'] ) ? (array) $state['last'] : array();
		if ( empty( $last['quiz'] ) || (int) $last['quiz'] !== (int) $quiz_id || empty( $last['time'] ) || time() - (int) $last['time'] > LDAE_Progression::STATUS_WINDOW ) {
			return $none;
		}
		$outcome   = isset( $last['outcome'] ) ? (string) $last['outcome'] : '';
		$next      = ! empty( $last['next'] ) ? (int) $last['next'] : 0;
		$countdown = (int) apply_filters( 'ldae_cross_progression_countdown', 0, $quiz_id, $course, $outcome );
		$vars      = array(
			'quiz'   => get_the_title( $quiz_id ),
			'lesson' => get_the_title( ! empty( $ctx['step_lesson'] ) ? $ctx['step_lesson'] : $ctx['lesson'] ),
			'next'   => $next ? get_the_title( $next ) : '',
		);

		switch ( $outcome ) {
			case 'exhausted':
				return LDAE_Progression::exhausted_status( $state );
			case 'passed_locked':
				$url = self::after_chain_url( $user_id, $ctx );
				return array(
					'action'       => 'locked',
					'message'      => self::passed_locked_message(),
					'label'        => __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => $url,
					'continue_url' => $url,
					'no_restart'   => true,
				);
			case 'passed_retake':
				$url  = self::after_chain_url( $user_id, $ctx );
				$left = LDAE_Progression::passed_rounds_left( $state, 'cross', $course, $ctx['first'] );
				return array(
					'action'       => 'info',
					/* translators: %d: retakes left */
					'message'      => sprintf( _n( 'This retake used one of your rounds. You have %d retake left.', 'This retake used one of your rounds. You have %d retakes left.', $left, 'quiz-answers-extender-bulk-import-for-learndash' ), $left ),
					'label'        => __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => $url,
					'continue_url' => $url,
				);
			case 'lesson_done':
			case 'passed':
				$url    = self::after_chain_url( $user_id, $ctx );
				$done   = 'lesson_done' === $outcome;
				$closed = LDAE_Progression::passed_retakes_locked( $state, 'cross', $course, $ctx['first'] );
				$passed = $done
					? LDAE_Progression::chain_message( 'cross', 'pass', __( 'You passed! The remaining lessons, topics and quizzes of this sequence have been completed for you.', 'quiz-answers-extender-bulk-import-for-learndash' ), $vars )
					: LDAE_Progression::chain_message( 'cross', 'pass_partial', __( 'You passed, and the lessons of this sequence have been completed for you as far as possible. Finish the remaining steps to continue.', 'quiz-answers-extender-bulk-import-for-learndash' ), $vars );
				if ( $closed ) {
					// No rounds left after this pass: the chain's quizzes can't be retaken.
					return array(
						'action'       => $done ? 'lesson' : 'skip',
						'message'      => $passed . ' ' . __( 'The quizzes of this sequence are now closed for retakes.', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'label'        => $done ? __( 'Continue to the next lesson', 'quiz-answers-extender-bulk-import-for-learndash' ) : __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'url'          => $url,
						'continue_url' => $url,
						'countdown'    => $done ? $countdown : 0,
						'no_restart'   => true,
					);
				}
				return array(
					'action'       => $done ? 'lesson' : 'skip',
					'message'      => $passed,
					'label'        => $done ? __( 'Continue to the next lesson', 'quiz-answers-extender-bulk-import-for-learndash' ) : __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => $url,
					'continue_url' => $url,
					'countdown'    => $done ? $countdown : 0,
				);
			case 'next':
				$url = $next ? add_query_arg( 'ldae_xnext', 1, LDAE_Progression::step_url( $next, $course ) ) : '';
				return array(
					'action'       => 'next',
					'message'      => LDAE_Progression::chain_message(
						'cross',
						'fail_next',
						/* translators: %s: next lesson title */
						sprintf( __( 'You didn\'t pass this quiz. Continue with the lesson "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
						$vars
					),
					/* translators: %s: next lesson title */
					'label'        => sprintf( __( 'Continue to "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					'url'          => $url,
					'continue_url' => $url,
					'countdown'    => $countdown,
				);
			case 'retry':
				$url = $next ? add_query_arg( 'ldae_xretry', 1, LDAE_Progression::step_url( $next, $course ) ) : '';
				return array(
					'action'       => 'retry',
					'message'      => LDAE_Progression::chain_message(
						'cross',
						'fail_last',
						/* translators: %s: first lesson title */
						sprintf( __( 'You didn\'t pass this quiz. A new round starts with the lesson "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
						$vars,
						LDAE_Progression::rounds_left_text( $state, 'cross', $course, $ctx['first'] )
					),
					/* translators: %s: first lesson title */
					'label'        => sprintf( __( 'Go to "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					'url'          => $url,
					'continue_url' => $url,
					'countdown'    => $countdown,
				);
			case 'locked':
				$url = $next ? add_query_arg( 'ldae_xorder', 1, LDAE_Progression::step_url( $next, $course ) ) : '';
				return array(
					'action'       => 'locked',
					/* translators: %s: current lesson title */
					'message'      => sprintf( __( 'This quiz is locked in the current round, so this attempt doesn\'t change your progress. Continue with the lesson "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					/* translators: %s: current lesson title */
					'label'        => sprintf( __( 'Go to "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					'url'          => $url,
					'continue_url' => $url,
				);
		}
		return $none;
	}

	// Lesson box.

	/**
	 * "Cross-lesson quiz chain" box on the lesson edit screen.
	 */
	public static function add_lesson_box() {
		add_meta_box(
			'ldae-cross-chain',
			__( 'Cross-lesson quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
			array( __CLASS__, 'render_lesson_box' ),
			'sfwd-lessons',
			'side',
			'default'
		);
	}

	/**
	 * Render the lesson box.
	 *
	 * @param WP_Post $post Lesson.
	 */
	public static function render_lesson_box( $post ) {
		wp_nonce_field( self::BOX_NONCE, self::BOX_NONCE );
		$lesson = (int) $post->ID;
		$on     = self::flagged( $lesson );
		$course = LDAE_Progression::primary_course( $lesson );

		echo '<div class="ldae-chain-box">';
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '" value="0" />';
		echo '<label class="ldae-toggle">';
		echo '<input type="checkbox" class="ldae-toggle__input" id="ldae-cross-chain" name="' . esc_attr( self::FIELD ) . '" value="1" role="switch"' . ( $on ? ' checked="checked"' : '' ) . ' aria-describedby="ldae-cross-chain-description" />';
		echo '<span class="ldae-toggle__track" aria-hidden="true"><span class="ldae-toggle__thumb"></span></span>';
		echo '<span class="ldae-chain-box__label">' . esc_html__( 'Include this lesson in a cross-lesson quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
		echo '</label>';
		echo '<p class="description" id="ldae-cross-chain-description">' . esc_html__( 'Consecutive lessons with this switch on form one chain. Students take the quiz of one lesson at a time (the first quiz in its topics, or else the first quiz placed directly in it): failing moves them to the next lesson of the chain (after the last, back to the first); passing completes every lesson, topic and quiz of the chain and leads to the lesson after it. Lessons after the chain stay locked until then. Don\'t limit retakes on these quizzes and avoid essay questions.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		echo LDAE_Progression::structure_html( 'cross' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside structure_html().

		$owner = $course ? self::owned_by_other_chain( $course, $lesson ) : '';
		$step  = $course ? self::lesson_step( $course, $lesson ) : null;
		$chain = $course ? self::chain( $course, $lesson ) : null;
		if ( 'lesson' === $owner ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'This lesson uses a lesson quiz chain, which takes priority: it is not part of a cross-lesson chain and ends any chain around it.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		} elseif ( 'topic' === $owner ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'This lesson uses a topic quiz chain, which takes priority: it is not part of a cross-lesson chain and ends any chain around it.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		} elseif ( $on && ! $step ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'This lesson contains no quiz (in its topics or placed directly in it), so it can\'t be part of a cross-lesson chain.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		if ( $chain ) {
			echo '<p class="ldae-chain-box__heading">' . esc_html__( 'Chain order (from the course builder):', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p><ol class="ldae-chain-box__list">';
			foreach ( $chain['lessons'] as $i => $chain_lesson ) {
				$label = get_the_title( $chain_lesson ) . ' → ' . get_the_title( $chain['quizzes'][ $i ] );
				echo '<li>' . ( $chain_lesson === $lesson ? '<strong>' . esc_html( $label ) . '</strong>' : esc_html( $label ) ) . '</li>';
			}
			echo '</ol>';
		} elseif ( $on && $step && '' === $owner ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'A cross-lesson chain needs at least two consecutive lessons with this switch on.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		LDAE_Progression::render_max_cycles_field( 'cross', $course, $lesson );
		if ( ! self::enabled() ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'Cross-lesson conditional quiz progression is turned off in the plugin settings, so this has no effect yet.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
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
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! empty( $_POST[ self::FIELD ] ) ) {
			update_post_meta( $post_id, self::CHAIN_META, 1 );
		} else {
			delete_post_meta( $post_id, self::CHAIN_META );
		}
		LDAE_Progression::save_max_cycles_field( 'cross', $post_id );
		self::flush_cache();
	}

	/**
	 * Read-only chain information in the quiz "Answer explanations" box (quizzes of flagged lessons).
	 *
	 * @param WP_Post $post Quiz.
	 */
	public static function render_quiz_info( $post ) {
		$course = LDAE_Progression::primary_course( $post->ID );
		$lesson = $course ? self::lesson_of_step( $post->ID, $course ) : 0;
		if ( ! $lesson || ! self::flagged( $lesson ) ) {
			return;
		}
		$ctx = self::context( $post->ID, $course );
		echo '<div class="ldae-quiz-settings__field ldae-quiz-settings__pair">';
		echo '<span class="ldae-quiz-settings__heading">' . esc_html__( 'Cross-lesson quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
		if ( $ctx && $ctx['is_quiz'] ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: position, 2: number of lessons, 3: first lesson title */
					__( 'Lesson %1$d of %2$d in the cross-lesson chain starting with "%3$s".', 'quiz-answers-extender-bulk-import-for-learndash' ),
					$ctx['index'] + 1,
					count( $ctx['lessons'] ),
					get_the_title( $ctx['first'] )
				)
			) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Not the chain quiz of a cross-lesson chain.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		echo '<p class="description"><a href="' . esc_url( (string) get_edit_post_link( $lesson ) ) . '">' . esc_html__( 'Edit the lesson\'s chain settings', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</a></p>';
		echo '</div>';
	}
}
