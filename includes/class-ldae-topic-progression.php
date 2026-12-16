<?php
/**
 * Topic-based conditional quiz progression: topic quiz chains in lessons.
 *
 * A lesson with "Treat this lesson's topic quizzes as a chain" on uses its topics that contain a
 * quiz, in course builder order (at least two). Each topic's chain quiz is the first quiz placed
 * in that topic.
 *
 *  - Pass the current topic's quiz -> every topic of the lesson and every quiz inside those topics
 *                                     is completed for the student, the lesson is completed and
 *                                     the results screen (and LearnDash's "Continue" button)
 *                                     leads to the next lesson.
 *  - Fail it (not the last topic)  -> the results screen leads to the next topic. Nothing is
 *                                     written to the student's LearnDash progress.
 *  - Fail the last topic's quiz    -> back to the first topic: a new round starts. Repeats until
 *                                     the student passes one of the quizzes.
 *
 * This is the topic version of LDAE_Progression (lesson quiz chains) and reuses it for state
 * storage, round logic (current_index), completions, lesson completion, next-lesson URLs and the
 * audit log. It has its own site setting (LDAE_Settings::TOPIC_PROGRESSION), its own lesson meta
 * (CHAIN_META) and its own state keys ("{course}_T{lesson}" in LDAE_Progression::STATE_META), so
 * lesson quiz chains are not affected by it. Lesson quiz chains use quizzes placed directly in the
 * lesson; topic chains use quizzes placed in topics, so a quiz is never in both.
 *
 * During a round only the chain quiz of the student's current topic can be opened; other chain
 * quizzes redirect to the current topic. Under Linear progression the current topic and its quiz
 * (from the second topic on) are opened for the request in which the student views or submits
 * them, through LearnDash's `learndash_course_progression_enabled` filter, exactly as lesson
 * chains do. Topic pages themselves are never locked.
 *
 * Passing (see complete_chain()): the other topic quizzes are completed one by one (as an
 * administrator's "mark complete"), then every topic and the lesson in ONE LearnDash progress update,
 * the same call LearnDash's profile screen makes. LearnDash caches a student's course progress during
 * a request, so completions are verified against the stored progress, not that cache. Whatever could
 * not be finished in the request of the attempt is finished on the student's next request (results
 * status, "Continue", or any page of the lesson) by finalize().
 *
 * The results screen never moves on by itself; students click the button (the
 * `ldae_topic_progression_countdown` filter can turn a countdown on).
 *
 * Only logged-in students are handled (LearnDash keeps no progress for guests).
 *
 * @package LDAE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Topic quiz chains.
 */
final class LDAE_Topic_Progression {

	/** Lesson post meta: 1 when the lesson's topic quizzes form a chain. */
	const CHAIN_META = '_ldae_topic_chain';

	/** Lesson box nonce. */
	const BOX_NONCE = 'ldae_topic_chain_nonce';

	/** Lesson box field. */
	const FIELD = 'ldae_topic_chain';

	/** AJAX nonce action. */
	const NONCE = 'ldae_topic_progression';

	/** AJAX action of the results-screen status request. */
	const STATUS_ACTION = 'ldae_topic_progression_status';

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
	 * Register hooks. Every handler returns immediately while the setting is off.
	 */
	public static function init() {
		add_action( 'learndash_quiz_submitted', array( __CLASS__, 'on_quiz_submitted' ), 20, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'finalize_on_view' ), 4 );
		add_action( 'template_redirect', array( __CLASS__, 'continue_router' ), 5 );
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
		return LDAE_Settings::is_enabled( LDAE_Settings::TOPIC_PROGRESSION );
	}

	// Chains.

	/**
	 * Whether a lesson has its topic chain switched on.
	 *
	 * @param int $lesson_id Lesson ID.
	 * @return bool
	 */
	public static function chain_enabled( $lesson_id ) {
		return $lesson_id && (bool) get_post_meta( (int) $lesson_id, self::CHAIN_META, true );
	}

	/**
	 * Topics of a lesson that contain a quiz, each with its chain quiz (the topic's first quiz),
	 * in course builder order. Ignores the lesson's chain switch.
	 *
	 * @param int $course_id Course ID.
	 * @param int $lesson_id Lesson ID.
	 * @return array[] List of array( 'topic' => int, 'quiz' => int ).
	 */
	public static function steps( $course_id, $lesson_id ) {
		$steps = array();
		foreach ( LDAE_Progression::lesson_children( $course_id, $lesson_id, 'sfwd-topic' ) as $topic_id ) {
			$quizzes = LDAE_Progression::lesson_children( $course_id, $topic_id, 'sfwd-quiz' );
			if ( $quizzes ) {
				$steps[] = array(
					'topic' => (int) $topic_id,
					'quiz'  => (int) $quizzes[0],
				);
			}
		}
		return $steps;
	}

	/**
	 * The topic chain of a lesson: topics in order (empty when the chain is off or fewer than two
	 * topics have a quiz).
	 *
	 * @param int $course_id Course ID.
	 * @param int $lesson_id Lesson ID.
	 * @return int[]
	 */
	public static function chain_topics( $course_id, $lesson_id ) {
		if ( ! self::chain_enabled( $lesson_id ) ) {
			return array();
		}
		$steps = self::steps( $course_id, $lesson_id );
		return count( $steps ) >= 2 ? wp_list_pluck( $steps, 'topic' ) : array();
	}

	/**
	 * Topic a quiz is placed in (0 if none).
	 *
	 * @param int $quiz_id   Quiz post ID.
	 * @param int $course_id Course ID.
	 * @return int
	 */
	public static function topic_of( $quiz_id, $course_id ) {
		$topic = 0;
		if ( $course_id && function_exists( 'learndash_course_get_single_parent_step' ) ) {
			$topic = absint( learndash_course_get_single_parent_step( (int) $course_id, (int) $quiz_id, 'sfwd-topic' ) );
		}
		if ( ! $topic && function_exists( 'learndash_get_setting' ) ) {
			$topic = absint( learndash_get_setting( (int) $quiz_id, 'lesson' ) ); // Legacy: a quiz's parent step.
		}
		return ( $topic && 'sfwd-topic' === get_post_type( $topic ) ) ? $topic : 0;
	}

	/**
	 * Chain context of a topic or of a topic's chain quiz.
	 *
	 * Same keys as LDAE_Progression::context() ('course', 'lesson', 'chain' = the chain quizzes,
	 * 'index'), so LDAE_Progression::current_index() works on it, plus 'topics' (parallel to
	 * 'chain') and 'is_quiz'.
	 *
	 * @param int $step_id   Topic or quiz.
	 * @param int $course_id Course.
	 * @return array|null Null when the step is not in an active topic chain.
	 */
	public static function context( $step_id, $course_id ) {
		$step_id = absint( $step_id );
		$type    = get_post_type( $step_id );
		if ( ! $course_id || ! in_array( $type, array( 'sfwd-quiz', 'sfwd-topic' ), true ) ) {
			return null;
		}
		$topic = 'sfwd-topic' === $type ? $step_id : self::topic_of( $step_id, $course_id );
		if ( ! $topic ) {
			return null;
		}
		$lesson = LDAE_Progression::lesson_of( $topic, $course_id );
		if ( ! $lesson || ! self::chain_enabled( $lesson ) ) {
			return null;
		}
		$steps = self::steps( $course_id, $lesson );
		if ( count( $steps ) < 2 ) {
			return null;
		}
		$topics  = wp_list_pluck( $steps, 'topic' );
		$quizzes = wp_list_pluck( $steps, 'quiz' );
		$index   = array_search( (int) $topic, $topics, true );
		if ( false === $index ) {
			return null; // A topic without a quiz.
		}
		if ( 'sfwd-quiz' === $type && $quizzes[ $index ] !== $step_id ) {
			return null; // A second quiz in the same topic: LearnDash only.
		}
		return array(
			'course'  => (int) $course_id,
			'lesson'  => (int) $lesson,
			'chain'   => array_map( 'intval', $quizzes ),
			'topics'  => array_map( 'intval', $topics ),
			'index'   => (int) $index,
			'is_quiz' => 'sfwd-quiz' === $type,
		);
	}

	// State (stored with the lesson chain states, under its own keys).

	/**
	 * State key of a topic chain.
	 *
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return string
	 */
	public static function state_key( $course_id, $lesson_id ) {
		return absint( $course_id ) . '_T' . absint( $lesson_id );
	}

	/**
	 * State of one topic chain for a student.
	 *
	 * @param int $user_id   Student.
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return array
	 */
	public static function state( $user_id, $course_id, $lesson_id ) {
		$states = LDAE_Progression::get_states( $user_id );
		$key    = self::state_key( $course_id, $lesson_id );
		return isset( $states[ $key ] ) && is_array( $states[ $key ] ) ? $states[ $key ] : array();
	}

	/**
	 * The student's current topic in a chain (index), or null when the chain is open (passed,
	 * or the lesson was completed before the chain was switched on). Same rules as lesson chains.
	 *
	 * @param int        $user_id Student.
	 * @param array      $ctx     Topic chain context.
	 * @param array|null $state   State (read when null).
	 * @return int|null
	 */
	public static function current_index( $user_id, array $ctx, $state = null ) {
		$state = is_array( $state ) ? $state : self::state( $user_id, $ctx['course'], $ctx['lesson'] );
		return LDAE_Progression::current_index( $user_id, $ctx, $state );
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
			return; // Not a topic chain quiz: LearnDash only.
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
	 * Apply the topic chain rules to one attempt. Safe to call twice for the same attempt.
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
		$topics = $ctx['topics'];
		$index  = $ctx['index'];
		$lesson = $ctx['lesson'];
		$last   = count( $topics ) - 1;

		$states = LDAE_Progression::get_states( $user );
		$key    = self::state_key( $course, $lesson );
		$state  = isset( $states[ $key ] ) && is_array( $states[ $key ] ) ? $states[ $key ] : array();
		$done   = isset( $state['processed'] ) ? (array) $state['processed'] : array();
		if ( in_array( $item['attempt'], $done, true ) ) {
			return 'duplicate';
		}
		if ( ! empty( $state['passed'] ) && null !== self::current_index( $user, $ctx, $state ) ) {
			// Passed before, but progress was reset since (administrator, retest): fresh round.
			LDAE_Progression::log( $user, $course, $lesson, 'chain_reset_detected', null );
			$state = array( 'processed' => $done );
		}

		$next    = 0;
		$current = self::current_index( $user, $ctx, $state );
		if ( LDAE_Progression::is_exhausted( $state ) ) {
			// All rounds used: locked until an administrator resets the chain.
			LDAE_Progression::log( $user, $course, $quiz, 'attempt_after_lock', $item['percentage'] );
			$outcome = 'exhausted';
		} elseif ( null === $current ) {
			// Chain passed (or lesson already complete outside a round): LearnDash only.
			LDAE_Progression::log( $user, $course, $quiz, $item['pass'] ? 'retake_passed_after_chain' : 'retake_failed_after_chain', $item['percentage'] );
			$outcome = 'none';
		} elseif ( $index !== $current ) {
			// The quiz of a topic that is not the current one (e.g. from a tab opened earlier).
			LDAE_Progression::log( $user, $course, $quiz, 'locked_attempt_ignored', $item['percentage'] );
			$next    = $topics[ $current ];
			$outcome = 'locked';
		} elseif ( ! $item['pass'] && $item['graded'] ) {
			// Essay answers awaiting grading: the result is not final, so nothing is changed.
			LDAE_Progression::log( $user, $course, $quiz, 'pending_grading', $item['percentage'] );
			$outcome = 'pending';
		} elseif ( $item['pass'] ) {
			list( $skipped, $lesson_result ) = self::complete_chain( $user, $course, $lesson, $quiz );
			LDAE_Progression::log( $user, $course, $lesson, 'lesson_' . $lesson_result, $item['percentage'] );
			$lesson_done          = in_array( $lesson_result, array( 'completed', 'already_complete' ), true );
			$state['passed']      = true;
			$state['passed_quiz'] = $quiz;
			$state['lesson_done'] = $lesson_done;
			$state['skipped']     = $skipped;
			$state['pos']         = 0;
			$state['restart']     = false;
			$outcome              = $lesson_done ? 'lesson_done' : 'passed';
		} elseif ( LDAE_Progression::is_retake( $state ) ) {
			// The single retake an administrator allowed was failed: lock the chain again, no next quiz.
			LDAE_Progression::log( $user, $course, $quiz, 'retake_failed_locked', $item['percentage'] );
			LDAE_Progression::retake_failed( $state );
			$outcome = 'exhausted';
		} elseif ( $index < $last ) {
			// Nothing is completed: the next topic opens through the access filters.
			LDAE_Progression::log( $user, $course, $quiz, 'topic_failed_next', $item['percentage'] );
			$state['pos']     = $index + 1;
			$state['restart'] = false;
			$next             = $topics[ $index + 1 ];
			$outcome          = 'next';
		} elseif ( LDAE_Progression::count_failed_round( $state, 'topic', $course, $lesson ) ) {
			LDAE_Progression::log( $user, $course, $quiz, 'chain_exhausted', $item['percentage'] );
			$state['pos']     = 0;
			$state['restart'] = false;
			$outcome          = 'exhausted';
		} else {
			LDAE_Progression::log( $user, $course, $quiz, 'topic_last_failed_restart', $item['percentage'] );
			$state['pos']     = 0;
			$state['restart'] = true;
			$next             = $topics[0];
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
	 * The chain was passed: complete every quiz inside the lesson's topics (except the one just
	 * passed, which LearnDash recorded itself), then every topic and the lesson. Only steps of this
	 * lesson are touched.
	 *
	 * @param int $user   Student.
	 * @param int $course Course.
	 * @param int $lesson Lesson.
	 * @param int $passed Quiz that was passed.
	 * @return array array( int[] quizzes completed by the chain, string lesson result ).
	 */
	private static function complete_chain( $user, $course, $lesson, $passed ) {
		$skipped = array();
		$topics  = LDAE_Progression::lesson_children( $course, $lesson, 'sfwd-topic' );
		foreach ( $topics as $topic ) {
			foreach ( LDAE_Progression::lesson_children( $course, $topic, 'sfwd-quiz' ) as $other ) {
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
		$result = self::complete_topics_and_lesson( $user, $course, $lesson, true );
		return array( $skipped, $result['lesson'] );
	}

	/**
	 * Complete every topic of the lesson and then the lesson itself (complete_lessons() for one
	 * lesson).
	 *
	 * @param int  $user   Student.
	 * @param int  $course Course.
	 * @param int  $lesson Lesson.
	 * @param bool $log    Log the result of each topic.
	 * @return array array( 'lesson' => result, 'topics' => array( topic => result ) ).
	 */
	private static function complete_topics_and_lesson( $user, $course, $lesson, $log ) {
		$result = self::complete_lessons( $user, $course, array( $lesson ), $log );
		return array(
			'lesson' => $result['lessons'][ (int) $lesson ],
			'topics' => $result['topics'],
		);
	}

	/**
	 * Complete every topic of the given lessons and then the lessons themselves. Shared by topic
	 * quiz chains (one lesson) and cross-lesson quiz chains (LDAE_Cross_Progression, several).
	 *
	 * By default (`ldae_progression_force_lesson_completion` true) this is ONE call to LearnDash's
	 * learndash_process_user_course_progress_update(), as when an administrator ticks the steps in
	 * the student's profile. Two LearnDash behaviours shape it:
	 *  - LearnDash checks steps against the course progress it loaded at the start of the request,
	 *    so completing step by step fails (a topic completed a moment earlier still counts as open).
	 *  - The update is built for the profile screen, which sends a student's complete course record.
	 *    A partial record can be saved as is (or merged into the early copy), making steps completed
	 *    elsewhere incomplete again. So it goes through LDAE_Progression::update_course_steps(), which
	 *    sends the student's full stored course record with these steps added.
	 * Topics or lessons with an assignment that is not done are never forced, and a lesson is only
	 * included when every quiz placed directly in it is complete.
	 *
	 * @param int   $user    Student.
	 * @param int   $course  Course.
	 * @param int[] $lessons Lessons.
	 * @param bool  $log     Log the result of each topic.
	 * @return array array( 'lessons' => array( lesson => 'completed'|'already_complete'|
	 *               'needs_assignment'|'not_ready' ), 'topics' => array( topic => same values ) ).
	 */
	public static function complete_lessons( $user, $course, array $lessons, $log ) {
		$topic_before  = array(); // topic => status before.
		$topic_lesson  = array(); // topic => lesson.
		$include       = array(); // lesson => topics to state as complete.
		$lesson_before = array(); // lesson => status before.
		foreach ( array_map( 'intval', $lessons ) as $lesson ) {
			$waiting = false;
			foreach ( LDAE_Progression::lesson_children( $course, $lesson, 'sfwd-topic' ) as $topic ) {
				$topic                  = (int) $topic;
				$topic_lesson[ $topic ] = $lesson;
				if ( self::topic_done( $user, $course, $lesson, $topic ) ) {
					$topic_before[ $topic ] = 'already_complete';
					$include[ $lesson ][]   = $topic; // Re-stated so the update cannot drop it.
				} elseif ( LDAE_Progression::lesson_has_assignments( $topic ) ) {
					$topic_before[ $topic ] = 'needs_assignment';
					$waiting                = true;
				} else {
					$topic_before[ $topic ] = 'pending';
					$include[ $lesson ][]   = $topic;
				}
			}
			if ( self::lesson_done( $user, $course, $lesson ) ) {
				$lesson_before[ $lesson ] = 'already_complete';
			} elseif ( $waiting ) {
				$lesson_before[ $lesson ] = 'not_ready';
			} elseif ( LDAE_Progression::lesson_has_assignments( $lesson ) ) {
				$lesson_before[ $lesson ] = 'needs_assignment';
			} else {
				$lesson_before[ $lesson ] = 'pending';
				foreach ( LDAE_Progression::lesson_children( $course, $lesson, 'sfwd-quiz' ) as $lesson_quiz ) {
					if ( ! LDAE_Progression::quiz_complete( $user, $lesson_quiz, $course ) ) {
						$lesson_before[ $lesson ] = 'not_ready'; // A quiz placed directly in the lesson is still open.
						break;
					}
				}
			}
		}
		$included = array_keys( array_intersect( $lesson_before, array( 'pending', 'already_complete' ) ) );

		$force = function_exists( 'learndash_process_user_course_progress_update' );
		foreach ( $lessons as $lesson ) {
			$force = $force && (bool) apply_filters( 'ldae_progression_force_lesson_completion', true, (int) $lesson, $course, $user );
		}
		LDAE_Progression::set_internal( true );
		if ( $force ) {
			// The student's full course record plus these steps (see LDAE_Progression::update_course_steps()).
			LDAE_Progression::update_course_steps( $user, $course, $included, $include );
		} elseif ( function_exists( 'learndash_process_mark_complete' ) ) {
			// LearnDash's own rules only (timer, video): steps it refuses are tried again later.
			foreach ( $topic_before as $topic => $status ) {
				if ( 'pending' === $status ) {
					learndash_process_mark_complete( (int) $user, (int) $topic, false, (int) $course );
				}
			}
			foreach ( $lesson_before as $lesson => $status ) {
				if ( 'pending' === $status ) {
					learndash_process_mark_complete( (int) $user, (int) $lesson, false, (int) $course );
				}
			}
		}
		LDAE_Progression::set_internal( false );

		// Verify against the stored progress, after the update.
		$topics_result = array();
		foreach ( $topic_before as $topic => $status ) {
			if ( 'needs_assignment' === $status ) {
				$topics_result[ $topic ] = $status;
			} elseif ( ! self::topic_done( $user, $course, $topic_lesson[ $topic ], $topic ) ) {
				$topics_result[ $topic ] = 'not_ready';
			} else {
				$topics_result[ $topic ] = 'already_complete' === $status ? 'already_complete' : 'completed';
			}
		}
		$lessons_result = array();
		foreach ( $lesson_before as $lesson => $status ) {
			if ( in_array( $lesson, $included, true ) ) {
				$lessons_result[ $lesson ] = self::lesson_done( $user, $course, $lesson ) ? ( 'already_complete' === $status ? 'already_complete' : 'completed' ) : 'not_ready';
			} else {
				$lessons_result[ $lesson ] = $status;
			}
		}
		if ( $log ) {
			foreach ( $topics_result as $topic => $result ) {
				LDAE_Progression::log( $user, $course, $topic, 'topic_' . $result . '_after_pass', null );
			}
		}
		return array(
			'lessons' => $lessons_result,
			'topics'  => $topics_result,
		);
	}

	/**
	 * Whether every topic of a lesson and the lesson itself are complete.
	 *
	 * @param int $user   Student.
	 * @param int $course Course.
	 * @param int $lesson Lesson.
	 * @return bool
	 */
	private static function all_done( $user, $course, $lesson ) {
		return self::all_lessons_done( $user, $course, array( $lesson ) );
	}

	/**
	 * Whether every topic of the given lessons and the lessons themselves are complete.
	 *
	 * @param int   $user    Student.
	 * @param int   $course  Course.
	 * @param int[] $lessons Lessons.
	 * @return bool
	 */
	public static function all_lessons_done( $user, $course, array $lessons ) {
		foreach ( $lessons as $lesson ) {
			if ( ! self::lesson_done( $user, $course, $lesson ) ) {
				return false;
			}
			foreach ( LDAE_Progression::lesson_children( $course, $lesson, 'sfwd-topic' ) as $topic ) {
				if ( ! self::topic_done( $user, $course, $lesson, $topic ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Safety net for a passed chain: on the student's requests after the attempt (results status,
	 * "Continue", pages of the lesson), where LearnDash loads the course progress fresh, make sure
	 * every topic of the lesson and the lesson are complete, and complete what is missing. Once one
	 * such request finds everything complete, the chain is marked verified and this stops. Does
	 * nothing while the chain is in a round or after a progress reset.
	 *
	 * @param int $user   Student.
	 * @param int $course Course.
	 * @param int $lesson Lesson.
	 * @return array The chain state (updated when something changed).
	 */
	public static function finalize( $user, $course, $lesson ) {
		$states = LDAE_Progression::get_states( $user );
		$key    = self::state_key( $course, $lesson );
		$state  = isset( $states[ $key ] ) && is_array( $states[ $key ] ) ? $states[ $key ] : array();
		if ( empty( $state['passed'] ) || ! empty( $state['verified'] ) || ! self::enabled() ) {
			return $state;
		}
		$steps = self::steps( $course, $lesson );
		$ctx   = array(
			'course' => (int) $course,
			'lesson' => (int) $lesson,
			'chain'  => array_map( 'intval', wp_list_pluck( $steps, 'quiz' ) ),
			'index'  => -1,
		);
		if ( count( $steps ) < 2 || null !== LDAE_Progression::current_index( $user, $ctx, $state ) ) {
			return $state; // Chain switched off, or progress was reset (a new round decides).
		}
		if ( ! self::all_done( $user, $course, $lesson ) ) {
			$result = self::complete_topics_and_lesson( $user, $course, $lesson, false );
			foreach ( $result['topics'] as $topic => $topic_result ) {
				if ( 'completed' === $topic_result ) {
					LDAE_Progression::log( $user, $course, $topic, 'topic_completed_later', null );
				}
			}
			if ( 'completed' === $result['lesson'] ) {
				LDAE_Progression::log( $user, $course, $lesson, 'lesson_completed_later', null );
			}
		}
		$changed = false;
		if ( empty( $state['lesson_done'] ) && self::lesson_done( $user, $course, $lesson ) ) {
			$state['lesson_done'] = true;
			if ( isset( $state['last']['outcome'] ) && 'passed' === $state['last']['outcome'] ) {
				$state['last']['outcome'] = 'lesson_done';
			}
			$changed = true;
		}
		if ( self::all_done( $user, $course, $lesson ) ) {
			$state['verified'] = true; // Confirmed in a later request: nothing more to do.
			$changed           = true;
		}
		if ( $changed ) {
			$states[ $key ] = $state;
			update_user_meta( (int) $user, LDAE_Progression::STATE_META, $states );
		}
		return $state;
	}

	/**
	 * Run finalize() when the student opens the lesson, one of its topics or a topic quiz.
	 */
	public static function finalize_on_view() {
		if ( LDAE_Progression::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular( array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) ) ) {
			return;
		}
		$step   = (int) get_queried_object_id();
		$course = LDAE_Progression::primary_course( $step );
		$type   = get_post_type( $step );
		if ( 'sfwd-quiz' === $type ) {
			$step = self::topic_of( $step, $course );
		}
		$lesson = 'sfwd-lessons' === $type ? $step : ( $step ? LDAE_Progression::lesson_of( $step, $course ) : 0 );
		if ( $course && $lesson && self::chain_enabled( $lesson ) ) {
			self::finalize( get_current_user_id(), $course, $lesson );
		}
	}

	/**
	 * Whether a topic is complete: LearnDash's check, or LearnDash's stored course progress (which
	 * already holds completions made earlier in this request).
	 *
	 * @param int $user   Student.
	 * @param int $course Course.
	 * @param int $lesson Lesson.
	 * @param int $topic  Topic.
	 * @return bool
	 */
	public static function topic_done( $user, $course, $lesson, $topic ) {
		if ( function_exists( 'learndash_is_topic_complete' ) && learndash_is_topic_complete( (int) $user, (int) $topic, (int) $course ) ) {
			return true;
		}
		$progress = self::stored_progress( $user, $course );
		return ! empty( $progress['topics'][ (int) $lesson ][ (int) $topic ] );
	}

	/**
	 * Whether a lesson is complete (same sources as topic_done()).
	 *
	 * @param int $user   Student.
	 * @param int $course Course.
	 * @param int $lesson Lesson.
	 * @return bool
	 */
	public static function lesson_done( $user, $course, $lesson ) {
		if ( function_exists( 'learndash_is_lesson_complete' ) && learndash_is_lesson_complete( (int) $user, (int) $lesson, (int) $course ) ) {
			return true;
		}
		$progress = self::stored_progress( $user, $course );
		return ! empty( $progress['lessons'][ (int) $lesson ] );
	}

	/**
	 * LearnDash's stored progress of a student in a course (user meta `_sfwd-course_progress`).
	 *
	 * @param int $user   Student.
	 * @param int $course Course.
	 * @return array
	 */
	private static function stored_progress( $user, $course ) {
		$all = get_user_meta( (int) $user, '_sfwd-course_progress', true );
		return ( is_array( $all ) && isset( $all[ (int) $course ] ) && is_array( $all[ (int) $course ] ) ) ? $all[ (int) $course ] : array();
	}

	// Access.

	/**
	 * The chain quiz of a topic that is not the student's current one: send them to their current
	 * topic. Chain quiz pages are never cached during a round. Topic pages are not locked.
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
		$state   = self::state( $user, $ctx['course'], $ctx['lesson'] );
		if ( LDAE_Progression::is_exhausted( $state ) ) {
			nocache_headers(); // Every chain quiz is locked: the lesson explains why.
			wp_safe_redirect( add_query_arg( 'ldae_texhausted', 1, LDAE_Progression::step_url( $ctx['lesson'], $ctx['course'] ) ) );
			exit;
		}
		$current = self::current_index( $user, $ctx, $state );
		if ( null === $current ) {
			return; // Chain open: LearnDash only.
		}
		nocache_headers();
		if ( $ctx['index'] === $current ) {
			return;
		}
		$arg = ! empty( $state['restart'] ) ? 'ldae_tretry' : 'ldae_torder';
		wp_safe_redirect( add_query_arg( $arg, 1, LDAE_Progression::step_url( $ctx['topics'][ $current ], $ctx['course'] ) ) );
		exit;
	}

	/**
	 * LearnDash `learndash_previous_step_completed` filter: under Linear progression, open the
	 * student's current topic (and its quiz) although the topic quiz before it was failed. Only
	 * the topic chain step directly before the current topic is reported as completed; nothing is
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
		$state = self::state( $user_id, $ctx['course'], $ctx['lesson'] );
		if ( LDAE_Progression::is_exhausted( $state ) ) {
			return $completed;
		}
		$current = self::current_index( $user_id, $ctx, $state );
		return ( null !== $current && $ctx['index'] + 1 === $current ) ? true : $completed;
	}

	/**
	 * LearnDash `learndash_course_progression_enabled` filter: report Linear progression as off for
	 * the one request in which a student views their current topic, or views or submits its quiz
	 * (from the second topic of the chain on). Every other page keeps Linear progression.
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
	 * Whether this request is the logged-in student viewing their current topic, or viewing or
	 * submitting its chain quiz (second topic or later) during a round in this course.
	 *
	 * @param int $course_id Course ID.
	 * @return bool
	 */
	private static function request_is_current_step( $course_id ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}
		$step = 0;
		if ( ! wp_doing_ajax() && did_action( 'wp' ) && is_singular( 'sfwd-topic' ) ) {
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
		$state = self::state( $user_id, $ctx['course'], $ctx['lesson'] );
		return ! LDAE_Progression::is_exhausted( $state ) && self::current_index( $user_id, $ctx, $state ) === $ctx['index'];
	}

	// Continue button.

	/**
	 * LearnDash `learndash_quiz_continue_link` filter: on topic chain quizzes, LearnDash's
	 * "Continue" link goes through continue_router() (the same URL plus ?ldae_tcontinue={lesson}).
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
		$router = esc_url( add_query_arg( 'ldae_tcontinue', $ctx['lesson'], $url ) );
		foreach ( array_unique( array( esc_url( $url ), esc_attr( $url ), $url ) ) as $needle ) {
			if ( '' !== $needle && false !== strpos( (string) $html, $needle ) ) {
				return str_replace( $needle, $router, (string) $html );
			}
		}
		return $html;
	}

	/**
	 * "Continue" after a topic chain quiz: a student who passed the chain (lesson complete) goes to
	 * the next lesson; a student in a round goes to their current topic; otherwise LearnDash's own
	 * target shows as usual.
	 */
	public static function continue_router() {
		if ( LDAE_Progression::bypass_user() ) {
			return; // Administrators bypass every quiz chain.
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		if ( ! isset( $_GET['ldae_tcontinue'] ) || ! self::enabled() || ! is_user_logged_in() ) {
			return;
		}
		$lesson = absint( wp_unslash( $_GET['ldae_tcontinue'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $lesson || 'sfwd-lessons' !== get_post_type( $lesson ) ) {
			return;
		}
		$user   = get_current_user_id();
		$course = LDAE_Progression::primary_course( $lesson );
		$topics = self::chain_topics( $course, $lesson );
		if ( ! $topics ) {
			return;
		}
		$state   = self::finalize( $user, $course, $lesson );
		if ( LDAE_Progression::is_exhausted( $state ) ) {
			wp_safe_redirect( add_query_arg( 'ldae_texhausted', 1, LDAE_Progression::step_url( $lesson, $course ) ) );
			exit;
		}
		$ctx     = array(
			'course' => $course,
			'lesson' => $lesson,
			'chain'  => array_map( 'intval', wp_list_pluck( self::steps( $course, $lesson ), 'quiz' ) ),
			'index'  => -1,
		);
		$current = self::current_index( $user, $ctx, $state );
		if ( ! empty( $state['passed'] ) && null === $current ) {
			// Chain passed: the next lesson, or the lesson itself while something there is unfinished.
			$target = self::lesson_done( $user, $course, $lesson ) ? self::next_lesson_url( $user, $course, $lesson ) : LDAE_Progression::step_url( $lesson, $course );
			wp_safe_redirect( $target );
			exit;
		}
		if ( null !== $current && isset( $state['pos'] ) && isset( $topics[ $current ] ) ) {
			wp_safe_redirect( LDAE_Progression::step_url( $topics[ $current ], $course ) );
			exit;
		}
	}

	/**
	 * Next lesson after a completed lesson (LDAE_Progression::next_url(), which also covers the
	 * last lesson of the course).
	 *
	 * @param int $user   Student.
	 * @param int $course Course.
	 * @param int $lesson Lesson.
	 * @return string
	 */
	public static function next_lesson_url( $user, $course, $lesson ) {
		$url = LDAE_Progression::next_url( $user, $course, $lesson );
		if ( $url !== LDAE_Progression::step_url( $lesson, $course ) ) {
			return $url;
		}
		// LearnDash's own check may still be cached in this request: the next lesson in course order.
		if ( function_exists( 'learndash_course_get_steps_by_type' ) ) {
			$lessons = array_values( array_filter( array_map( 'absint', (array) learndash_course_get_steps_by_type( (int) $course, 'sfwd-lessons' ) ) ) );
			$index   = array_search( (int) $lesson, $lessons, true );
			if ( false !== $index ) {
				return isset( $lessons[ $index + 1 ] ) ? LDAE_Progression::step_url( $lessons[ $index + 1 ], $course ) : (string) get_permalink( (int) $course );
			}
		}
		return $url;
	}

	// Notices.

	/**
	 * Notices: the topic a student was moved to after a failed quiz, and topic quizzes completed
	 * for them by passing another topic quiz of the chain.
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
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( 'sfwd-lessons' === $type && isset( $_GET['ldae_texhausted'] ) ) {
			$course = LDAE_Progression::primary_course( $post_id );
			$state  = self::state( get_current_user_id(), $course, $post_id );
			if ( self::chain_topics( $course, $post_id ) && LDAE_Progression::is_exhausted( $state ) ) {
				return LDAE_Progression::notice_html( LDAE_Progression::exhausted_message( $state ), '', '', 'locked' ) . $content;
			}
			return $content;
		}
		if ( ! in_array( $type, array( 'sfwd-topic', 'sfwd-quiz' ), true ) ) {
			return $content;
		}
		$user_id = get_current_user_id();
		$course  = LDAE_Progression::primary_course( $post_id );
		$ctx     = self::context( $post_id, $course );
		if ( ! $ctx ) {
			return $content;
		}
		$state   = self::state( $user_id, $course, $ctx['lesson'] );
		$current = self::current_index( $user_id, $ctx, $state );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( 'sfwd-topic' === $type && $current === $ctx['index'] ) {
			$quiz  = $ctx['chain'][ $ctx['index'] ];
			/* translators: %s: quiz title */
			$button = sprintf( __( 'Start "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $quiz ) );
			$url    = LDAE_Progression::step_url( $quiz, $course );
			$last   = isset( $state['last'] ) ? (array) $state['last'] : array();
			$failed = ! empty( $last['quiz'] ) ? get_the_title( (int) $last['quiz'] ) : '';
			$vars   = array(
				'quiz'   => $failed,
				'next'   => get_the_title( $quiz ),
				'topic'  => get_the_title( $post_id ),
				'lesson' => get_the_title( $ctx['lesson'] ),
			);
			if ( isset( $_GET['ldae_tnext'] ) && '' !== $failed ) {
				$message = LDAE_Progression::chain_message(
					'topic',
					'notice_next',
					sprintf(
						/* translators: 1: failed quiz title, 2: this topic's quiz title */
						__( 'You didn\'t pass "%1$s". Study this topic, then take "%2$s".', 'quiz-answers-extender-bulk-import-for-learndash' ),
						$failed,
						get_the_title( $quiz )
					),
					$vars
				);
				return LDAE_Progression::notice_html( $message, $button, $url, 'info' ) . $content;
			}
			if ( isset( $_GET['ldae_tretry'] ) ) {
				$message = '' !== $failed
					? sprintf(
						/* translators: 1: failed quiz title, 2: this topic's quiz title */
						__( 'You didn\'t pass "%1$s". A new round starts here: study this topic again, then take "%2$s".', 'quiz-answers-extender-bulk-import-for-learndash' ),
						$failed,
						get_the_title( $quiz )
					)
					/* translators: %s: this topic's quiz title */
					: sprintf( __( 'A new round starts here: study this topic again, then take "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $quiz ) );
				$message = LDAE_Progression::chain_message( 'topic', 'notice_retry', $message, $vars );
				return LDAE_Progression::notice_html( $message, $button, $url, 'retry' ) . $content;
			}
			if ( isset( $_GET['ldae_torder'] ) ) {
				/* translators: %s: this topic's quiz title */
				$message = LDAE_Progression::chain_message( 'topic', 'notice_order', sprintf( __( 'This is your current topic in this lesson. Take "%s" to continue; the other topic quizzes are locked until you finish it.', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $quiz ) ), array( 'quiz' => '' ) + $vars );
				return LDAE_Progression::notice_html( $message, $button, $url, 'info' ) . $content;
			}
		}
		// phpcs:enable

		if ( 'sfwd-quiz' === $type && ! empty( $state['passed'] ) ) {
			$skipped = isset( $state['skipped'] ) ? array_map( 'intval', (array) $state['skipped'] ) : array();
			if ( in_array( (int) $post_id, $skipped, true ) && LDAE_Progression::quiz_complete( $user_id, $post_id, $course ) ) {
				$message = LDAE_Progression::skipped_message( 'topic', $state, $post_id, $ctx['lesson'] );
				$url     = self::lesson_done( $user_id, $course, $ctx['lesson'] ) ? self::next_lesson_url( $user_id, $course, $ctx['lesson'] ) : LDAE_Progression::step_url( $ctx['lesson'], $course );
				return LDAE_Progression::notice_html( $message, __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ), $url, 'skip' ) . $content;
			}
		}
		return $content;
	}

	// Results screen.

	/**
	 * Load the results-screen script (shared with lesson chains) on topic chain quiz pages.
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
					'countdown' => __( 'Moving on to the next lesson in %d seconds...', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'stopped'   => __( 'Automatic move stopped. Continue when you are ready.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
			)
		);
	}

	/**
	 * AJAX: what to show on the results screen of a topic chain quiz after the latest attempt.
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
		$none = array( 'action' => 'none' );
		$ctx  = ( $user_id && $quiz_id && $course && self::enabled() ) ? self::context( $quiz_id, $course ) : null;
		if ( ! $ctx || ! $ctx['is_quiz'] ) {
			wp_send_json_success( $none );
		}
		wp_send_json_success( LDAE_Progression::with_message_colors( self::status_data( $user_id, $quiz_id, $ctx ) ) );
	}

	/**
	 * Results-screen data for the latest attempt of a student on a topic chain quiz.
	 *
	 * @param int   $user_id Student.
	 * @param int   $quiz_id Quiz.
	 * @param array $ctx     Topic chain context of the quiz.
	 * @return array
	 */
	public static function status_data( $user_id, $quiz_id, array $ctx ) {
		$none   = array( 'action' => 'none' );
		$course = $ctx['course'];
		$state  = self::finalize( $user_id, $course, $ctx['lesson'] );
		$last   = isset( $state['last'] ) ? (array) $state['last'] : array();
		if ( empty( $last['quiz'] ) || (int) $last['quiz'] !== (int) $quiz_id || empty( $last['time'] ) || time() - (int) $last['time'] > LDAE_Progression::STATUS_WINDOW ) {
			return $none;
		}
		$outcome   = isset( $last['outcome'] ) ? (string) $last['outcome'] : '';
		$next      = ! empty( $last['next'] ) ? (int) $last['next'] : 0;
		// No automatic move by default: students click the button. A filter can set seconds.
		$countdown = (int) apply_filters( 'ldae_topic_progression_countdown', 0, $quiz_id, $course, $outcome );
		$vars      = array(
			'quiz'   => get_the_title( $quiz_id ),
			'lesson' => get_the_title( $ctx['lesson'] ),
			'next'   => $next ? get_the_title( $next ) : '',
		);

		switch ( $outcome ) {
			case 'exhausted':
				return LDAE_Progression::exhausted_status( $state );
			case 'lesson_done':
				$url = self::next_lesson_url( $user_id, $course, $ctx['lesson'] );
				return array(
					'action'       => 'lesson',
					'message'      => LDAE_Progression::chain_message( 'topic', 'pass', __( 'You passed! The remaining topics and quizzes of this lesson have been completed for you, and the lesson is complete.', 'quiz-answers-extender-bulk-import-for-learndash' ), $vars ),
					'label'        => __( 'Continue to the next lesson', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => $url,
					'continue_url' => $url, // LearnDash's own "Continue" button goes here too.
					'countdown'    => $countdown,
				);
			case 'passed':
				$url = LDAE_Progression::step_url( $ctx['lesson'], $course );
				return array(
					'action'       => 'skip',
					'message'      => LDAE_Progression::chain_message( 'topic', 'pass_partial', __( 'You passed, and the topics and topic quizzes of this lesson have been completed for you. Finish the rest of the lesson to continue.', 'quiz-answers-extender-bulk-import-for-learndash' ), $vars ),
					'label'        => __( 'Back to the lesson', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => $url,
					'continue_url' => $url,
				);
			case 'next':
				return array(
					'action'         => 'next',
					'message'        => LDAE_Progression::chain_message(
						'topic',
						'fail_next',
						/* translators: %s: next topic title */
						sprintf( __( 'You didn\'t pass this quiz. Continue with the topic "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
						$vars
					),
					/* translators: %s: next topic title */
					'label'          => sprintf( __( 'Continue to "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					'url'            => $next ? add_query_arg( 'ldae_tnext', 1, LDAE_Progression::step_url( $next, $course ) ) : '',
					'countdown'      => $countdown,
					/* translators: %d: seconds */
					'countdown_text' => __( 'Moving on to the next topic in %d seconds...', 'quiz-answers-extender-bulk-import-for-learndash' ),
				);
			case 'retry':
				return array(
					'action'         => 'retry',
					'message'        => LDAE_Progression::chain_message(
						'topic',
						'fail_last',
						/* translators: %s: first topic title */
						sprintf( __( 'You didn\'t pass this quiz. A new round starts with the topic "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
						$vars,
						LDAE_Progression::rounds_left_text( $state, 'topic', $course, $ctx['lesson'] )
					),
					/* translators: %s: first topic title */
					'label'          => sprintf( __( 'Go to "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					'url'            => $next ? add_query_arg( 'ldae_tretry', 1, LDAE_Progression::step_url( $next, $course ) ) : '',
					'countdown'      => $countdown,
					/* translators: %d: seconds */
					'countdown_text' => __( 'Going back to the first topic in %d seconds...', 'quiz-answers-extender-bulk-import-for-learndash' ),
				);
			case 'locked':
				return array(
					'action'  => 'locked',
					/* translators: %s: current topic title */
					'message' => sprintf( __( 'This quiz is locked in the current round, so this attempt doesn\'t change your progress. Continue with the topic "%s".', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					/* translators: %s: current topic title */
					'label'   => sprintf( __( 'Go to "%s"', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $next ) ),
					'url'     => $next ? add_query_arg( 'ldae_torder', 1, LDAE_Progression::step_url( $next, $course ) ) : '',
				);
		}
		return $none;
	}

	// Lesson box.

	/**
	 * "Topic quiz chain" box on the lesson edit screen (next to the "Quiz chain" box).
	 */
	public static function add_lesson_box() {
		add_meta_box(
			'ldae-topic-chain',
			__( 'Topic quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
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
		$on     = self::chain_enabled( $lesson );
		$course = LDAE_Progression::primary_course( $lesson );
		$steps  = self::steps( $course, $lesson );

		echo '<div class="ldae-chain-box">';
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '" value="0" />';
		echo '<label class="ldae-toggle">';
		echo '<input type="checkbox" class="ldae-toggle__input" id="ldae-topic-chain" name="' . esc_attr( self::FIELD ) . '" value="1" role="switch"' . ( $on ? ' checked="checked"' : '' ) . ' aria-describedby="ldae-topic-chain-description" />';
		echo '<span class="ldae-toggle__track" aria-hidden="true"><span class="ldae-toggle__thumb"></span></span>';
		echo '<span class="ldae-chain-box__label">' . esc_html__( 'Treat this lesson\'s topic quizzes as a chain', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
		echo '</label>';
		echo '<p class="description" id="ldae-topic-chain-description">' . esc_html__( 'Students take one topic quiz at a time. Passing it completes every topic of this lesson and the quizzes in them, and the lesson, then leads the student to the next lesson. Failing it moves them to the next topic; failing the last one sends them back to the first topic, until they pass. Don\'t limit retakes on these quizzes, don\'t set quiz prerequisites, and avoid essay questions.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		echo LDAE_Progression::structure_html( 'topic' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside structure_html().

		if ( $steps ) {
			echo '<p class="ldae-chain-box__heading">' . esc_html__( 'Chain order (from the course builder):', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p><ol class="ldae-chain-box__list">';
			foreach ( $steps as $step ) {
				echo '<li>' . esc_html( get_the_title( $step['topic'] ) . ' → ' . get_the_title( $step['quiz'] ) ) . '</li>';
			}
			echo '</ol>';
		}
		LDAE_Progression::render_max_cycles_field( 'topic', $course, $lesson );
		if ( count( $steps ) < 2 ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'A topic chain needs at least two topics in this lesson that each contain a quiz.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		if ( ! self::enabled() ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'Topic-based conditional quiz progression is turned off in the plugin settings, so this chain has no effect yet.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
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
		LDAE_Progression::save_max_cycles_field( 'topic', $post_id );
	}

	/**
	 * Read-only topic chain information in the quiz "Answer explanations" box (topic quizzes only).
	 *
	 * @param WP_Post $post Quiz.
	 */
	public static function render_quiz_info( $post ) {
		$course = LDAE_Progression::primary_course( $post->ID );
		$topic  = self::topic_of( $post->ID, $course );
		$lesson = $topic ? LDAE_Progression::lesson_of( $topic, $course ) : 0;
		if ( ! $lesson ) {
			return;
		}
		$steps = self::steps( $course, $lesson );
		echo '<div class="ldae-quiz-settings__field ldae-quiz-settings__pair">';
		echo '<span class="ldae-quiz-settings__heading">' . esc_html__( 'Topic quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
		$position = array_search( (int) $post->ID, array_map( 'intval', wp_list_pluck( $steps, 'quiz' ) ), true );
		if ( self::chain_enabled( $lesson ) && count( $steps ) >= 2 && false !== $position ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: position, 2: number of topics, 3: lesson title */
					__( 'Topic %1$d of %2$d in the topic quiz chain of "%3$s".', 'quiz-answers-extender-bulk-import-for-learndash' ),
					$position + 1,
					count( $steps ),
					get_the_title( $lesson )
				)
			) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Not in a topic quiz chain.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		echo '<p class="description"><a href="' . esc_url( (string) get_edit_post_link( $lesson ) ) . '">' . esc_html__( 'Edit the lesson\'s topic quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</a></p>';
		echo '</div>';
	}
}
