<?php
/**
 * Exam versions (random rotation), added in 1.0.30.
 *
 * Several quizzes of one course are marked as versions of the same exam by giving them the same
 * "Exam group" name in their "Exam versions" box. For each student:
 *
 *  - The first time the student opens any version of the exam, one version is chosen at random
 *    and becomes their exam. The other versions redirect to it.
 *  - Fail it: if attempts are left, a different version is chosen at random from the versions
 *    the student has not had yet (when every version has been used, from every version except
 *    the one just failed). It becomes their exam for the next attempt.
 *  - Fail the last allowed attempt: the exam locks; every version redirects to the course page
 *    with a message, until an administrator resets it in the student's profile.
 *  - Pass: the other versions are completed for the student (as an administrator's "mark
 *    complete", so LearnDash can complete the lesson or course), and the student moves on. From
 *    then on no version can be taken again, including the one passed: every version redirects
 *    to the step after the exam with a notice (until an administrator resets the exam).
 *
 * Attempts allowed per student: Settings > "Attempts allowed per exam" (default 2), filter
 * `ldae_exam_rotation_attempts`. Pass or fail always comes from LearnDash, using each quiz's own
 * passing score. Real attempts and scores are never changed. Only logged-in students are handled;
 * administrators bypass it like quiz chains (`ldae_progression_bypass_user`). A quiz that is part
 * of an active quiz chain is never treated as an exam version.
 *
 * Under Linear progression the student's version is opened (shown and graded) through LearnDash's
 * `learndash_course_progression_enabled` and `learndash_previous_step_completed` filters, only for
 * the request about that version, and only once the step before the first version of the exam is
 * complete, so the exam never opens early.
 *
 * Waiting period (1.0.34): Settings > "Wait before the next attempt" (hours, default 0 = none),
 * filter `ldae_exam_rotation_wait` (seconds). After a failed attempt with attempts left, every
 * version's quiz sends the student to the course page (or to the own lesson of their next version)
 * with a notice until the period is over; attempts submitted during it are not counted. An
 * administrator can end the wait early in the student's profile. The fail time is state field
 * `failed_at` (or, for fails stored before 1.0.34, the last counted failed attempt in `history`);
 * `wait_ended` records an administrator ending the wait.
 *
 * Layouts (1.0.33): all versions in one lesson (or placed directly in the course), or each version
 * in its own lesson (for example a proctor form lesson per version, with or without topics). A
 * version's own lesson is a lesson whose only quiz is that version; its lesson page and topics
 * then belong to the version: other students' lessons redirect to the student's own lesson, the
 * student starts each attempt there, and passing completes the other versions' lessons and topics.
 *
 * Storage: quiz post meta `_ldae_exam_group` (group name); user meta `_ldae_exam_rotation`
 * (state per "{course}|{group key}"); events in the shared chain activity log.
 *
 * @package LDAE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exam versions (random rotation).
 */
final class LDAE_Exam_Rotation {

	/** Quiz post meta: exam group name ('' = not an exam version). */
	const GROUP_META = '_ldae_exam_group';

	/** User meta: state per exam, keyed "{course}|{group key}". */
	const STATE_META = '_ldae_exam_rotation';

	/** Quiz box nonce. */
	const BOX_NONCE = 'ldae_exam_group_nonce';

	/** Quiz box field. */
	const FIELD = 'ldae_exam_group';

	/** AJAX nonce action. */
	const NONCE = 'ldae_exam_rotation';

	/** AJAX action of the results-screen status request. */
	const STATUS_ACTION = 'ldae_exam_rotation_status';

	/** Processed attempt keys kept per exam (duplicate protection). */
	const PROCESSED_MAX = 30;

	/**
	 * Attempts waiting for shutdown processing.
	 *
	 * @var array
	 */
	private static $queue = array();

	/**
	 * Request cache of members(): "{course}|{key}" => int[].
	 *
	 * @var array
	 */
	private static $members = array();

	/**
	 * Request cache for progression_for_current(): course ID => bool (Linear off).
	 *
	 * @var array
	 */
	private static $progression_off = array();

	/**
	 * Re-entry guard for the Linear progression filters.
	 *
	 * @var bool
	 */
	private static $checking = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'learndash_quiz_submitted', array( __CLASS__, 'on_quiz_submitted' ), 20, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'gate' ) );
		add_filter( 'learndash_previous_step_completed', array( __CLASS__, 'allow_current' ), 10, 3 );
		add_filter( 'learndash_course_progression_enabled', array( __CLASS__, 'progression_for_current' ), 10, 2 );
		add_filter( 'the_content', array( __CLASS__, 'notices' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::STATUS_ACTION, array( __CLASS__, 'ajax_status' ) );
		add_action( 'add_meta_boxes_sfwd-quiz', array( __CLASS__, 'add_quiz_box' ) );
		add_action( 'save_post_sfwd-quiz', array( __CLASS__, 'save_quiz_box' ), 10, 2 );
		add_action( 'show_user_profile', array( __CLASS__, 'render_user_exams' ), 11 );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_user_exams' ), 11 );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_resets' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_resets' ) );
	}

	/**
	 * Whether the feature is on (site setting).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return LDAE_Settings::is_enabled( LDAE_Settings::EXAM_ROTATION );
	}

	// Groups.

	/**
	 * Group name of a quiz as entered ('' when the quiz is not an exam version).
	 *
	 * @param int $quiz_id Quiz.
	 * @return string
	 */
	public static function group_name( $quiz_id ) {
		$name = get_post_meta( (int) $quiz_id, self::GROUP_META, true );
		return is_scalar( $name ) ? trim( (string) $name ) : '';
	}

	/**
	 * Comparison key of a group name: case, spaces and punctuation ignored.
	 *
	 * @param string $name Group name.
	 * @return string
	 */
	public static function group_key( $name ) {
		return sanitize_title( (string) $name );
	}

	/**
	 * Quizzes of a course in course order (all levels).
	 *
	 * @param int $course_id Course.
	 * @return int[]
	 */
	private static function course_quizzes( $course_id ) {
		$ids = array();
		if ( $course_id && function_exists( 'learndash_course_get_steps_by_type' ) ) {
			$ids = (array) learndash_course_get_steps_by_type( (int) $course_id, 'sfwd-quiz' );
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * Versions of an exam in a course, in course order.
	 *
	 * @param int    $course_id Course.
	 * @param string $key       Group key.
	 * @return int[]
	 */
	public static function members( $course_id, $key ) {
		$cache = (int) $course_id . '|' . $key;
		if ( ! isset( self::$members[ $cache ] ) ) {
			$out = array();
			if ( '' !== $key ) {
				foreach ( self::course_quizzes( $course_id ) as $quiz_id ) {
					if ( self::group_key( self::group_name( $quiz_id ) ) === $key ) {
						$out[] = (int) $quiz_id;
					}
				}
			}
			self::$members[ $cache ] = $out;
		}
		return self::$members[ $cache ];
	}

	/**
	 * Whether a quiz is handled by an active quiz chain (chains take priority).
	 *
	 * @param int $quiz_id   Quiz.
	 * @param int $course_id Course.
	 * @return bool
	 */
	public static function in_chain( $quiz_id, $course_id ) {
		if ( LDAE_Progression::enabled() && LDAE_Progression::context( $quiz_id, $course_id ) ) {
			return true;
		}
		if ( LDAE_Topic_Progression::enabled() ) {
			$ctx = LDAE_Topic_Progression::context( $quiz_id, $course_id );
			if ( $ctx && ! empty( $ctx['is_quiz'] ) ) {
				return true;
			}
		}
		if ( LDAE_Cross_Progression::enabled() ) {
			$ctx = LDAE_Cross_Progression::context( $quiz_id, $course_id );
			if ( $ctx && ! empty( $ctx['is_quiz'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Exam context of a quiz: course, group and its versions (at least two), or null.
	 *
	 * @param int $quiz_id   Quiz.
	 * @param int $course_id Course.
	 * @return array|null array( 'course', 'key', 'name', 'members', 'quiz', 'state_key' ).
	 */
	public static function context( $quiz_id, $course_id ) {
		$quiz_id   = (int) $quiz_id;
		$course_id = (int) $course_id;
		if ( ! $quiz_id || ! $course_id ) {
			return null;
		}
		$name = self::group_name( $quiz_id );
		$key  = self::group_key( $name );
		if ( '' === $key ) {
			return null;
		}
		$members = self::members( $course_id, $key );
		if ( count( $members ) < 2 || ! in_array( $quiz_id, $members, true ) || self::in_chain( $quiz_id, $course_id ) ) {
			return null;
		}
		return array(
			'course'    => $course_id,
			'key'       => $key,
			'name'      => $name,
			'members'   => $members,
			'quiz'      => $quiz_id,
			'state_key' => $course_id . '|' . $key,
		);
	}

	/**
	 * Attempts allowed per student for an exam.
	 *
	 * @param array $ctx Exam context.
	 * @return int At least 1.
	 */
	public static function attempts_allowed( array $ctx ) {
		$max = (int) LDAE_Settings::get( LDAE_Settings::EXAM_ATTEMPTS );
		$max = (int) apply_filters( 'ldae_exam_rotation_attempts', $max, $ctx['course'], $ctx['key'], $ctx['members'] );
		return max( 1, $max );
	}

	/**
	 * Waiting period after a failed attempt, in seconds (1.0.34). 0 = no wait.
	 *
	 * @param array $ctx Exam context.
	 * @return int
	 */
	public static function wait_seconds( array $ctx ) {
		$hours   = max( 0, (int) LDAE_Settings::get( LDAE_Settings::EXAM_WAIT ) );
		$seconds = (int) apply_filters( 'ldae_exam_rotation_wait', $hours * HOUR_IN_SECONDS, $ctx['course'], $ctx['key'], $ctx['members'] );
		return max( 0, $seconds );
	}

	/**
	 * Time of the student's last counted failed attempt that started a wait (0 = none). Uses
	 * `failed_at` (1.0.34); for fails stored before 1.0.34 the last counted failed attempt of the
	 * history (not before a reset), so the waiting period also covers them.
	 *
	 * @param array $state Exam state.
	 * @return int
	 */
	private static function last_fail_time( array $state ) {
		if ( ! empty( $state['failed_at'] ) ) {
			return (int) $state['failed_at'];
		}
		$history = isset( $state['history'] ) ? array_reverse( (array) $state['history'] ) : array();
		foreach ( $history as $entry ) {
			if ( ! is_array( $entry ) || ! empty( $entry['before_reset'] ) || empty( $entry['counted'] ) ) {
				continue;
			}
			return empty( $entry['pass'] ) && ! empty( $entry['time'] ) ? (int) $entry['time'] : 0;
		}
		return 0;
	}

	/**
	 * When the student's next attempt opens, if they are still waiting after a failed attempt
	 * (1.0.34). 0 = not waiting (no wait set, no fail yet, wait over or ended by an
	 * administrator, exam passed or locked).
	 *
	 * @param array $state Exam state.
	 * @param array $ctx   Exam context.
	 * @return int Unix time.
	 */
	public static function wait_until( array $state, array $ctx ) {
		if ( ! empty( $state['locked'] ) || ! empty( $state['passed'] ) || empty( $state['attempts'] ) ) {
			return 0;
		}
		$wait = self::wait_seconds( $ctx );
		$fail = self::last_fail_time( $state );
		if ( ! $wait || ! $fail || ( ! empty( $state['wait_ended'] ) && (int) $state['wait_ended'] >= $fail ) ) {
			return 0;
		}
		$until = $fail + $wait;
		return $until > time() ? $until : 0;
	}

	/**
	 * Readable waiting period, for example "24 hours" (1.0.34).
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	public static function wait_text( $seconds ) {
		$seconds = (int) $seconds;
		if ( $seconds > 0 && 0 === $seconds % HOUR_IN_SECONDS ) {
			$hours = (int) ( $seconds / HOUR_IN_SECONDS );
			/* translators: %d: number of hours */
			return sprintf( _n( '%d hour', '%d hours', $hours, 'quiz-answers-extender-bulk-import-for-learndash' ), $hours );
		}
		return human_time_diff( 0, max( 1, $seconds ) );
	}

	/**
	 * Placeholder values of the waiting messages (1.0.34): wait, available, time_left.
	 *
	 * @param int   $until When the next attempt opens.
	 * @param array $ctx   Exam context.
	 * @return array
	 */
	public static function wait_vars( $until, array $ctx ) {
		$format = trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		return array(
			'wait'      => self::wait_text( self::wait_seconds( $ctx ) ),
			'available' => (string) wp_date( '' !== $format ? $format : 'Y-m-d H:i', (int) $until ),
			'time_left' => human_time_diff( time(), max( time() + 60, (int) $until ) ),
		);
	}

	/**
	 * Where a waiting student is sent (1.0.34): the own lesson of their next version when it has
	 * one (readable while waiting), else the course page. Carries `ldae_ewait` for the notice.
	 *
	 * @param int   $current The student's next version.
	 * @param array $ctx     Exam context.
	 * @return string
	 */
	public static function wait_url( $current, array $ctx ) {
		$lesson = $current ? self::own_lesson( $current, $ctx ) : 0;
		$url    = $lesson ? LDAE_Progression::step_url( $lesson, $ctx['course'] ) : (string) get_permalink( $ctx['course'] );
		return add_query_arg( 'ldae_ewait', rawurlencode( $ctx['key'] ), $url );
	}

	/**
	 * Waiting notice text for a student (1.0.34).
	 *
	 * @param array $state Exam state.
	 * @param array $ctx   Exam context.
	 * @param int   $until When the next attempt opens.
	 * @return string
	 */
	public static function wait_message( array $state, array $ctx, $until ) {
		$vars     = self::wait_vars( $until, $ctx );
		$attempts = isset( $state['attempts'] ) ? (int) $state['attempts'] : 0;
		$allowed  = self::attempts_allowed( $ctx );
		$current  = isset( $state['current'] ) ? (int) $state['current'] : 0;
		return self::message(
			'wait',
			sprintf(
				/* translators: 1: date and time the next attempt opens, 2: time left (for example "5 hours"), 3: waiting period (for example "24 hours") */
				__( 'Your next attempt at this exam opens on %1$s (in about %2$s). There is a waiting period of %3$s after a failed attempt.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				$vars['available'],
				$vars['time_left'],
				$vars['wait']
			),
			$ctx,
			$vars + array(
				'next'          => $current ? get_the_title( $current ) : '',
				'attempt'       => (string) ( $attempts + 1 ),
				'attempts_left' => (string) max( 0, $allowed - $attempts ),
			)
		);
	}

	// State.

	/**
	 * All exam states of a student, read fresh from the database.
	 *
	 * @param int $user_id Student.
	 * @return array
	 */
	public static function get_states( $user_id ) {
		$states = get_user_meta( (int) $user_id, self::STATE_META, true );
		return is_array( $states ) ? $states : array();
	}

	/**
	 * State of one exam for a student.
	 *
	 * @param int   $user_id Student.
	 * @param array $ctx     Exam context.
	 * @return array
	 */
	public static function state( $user_id, array $ctx ) {
		$states = self::get_states( $user_id );
		return isset( $states[ $ctx['state_key'] ] ) && is_array( $states[ $ctx['state_key'] ] ) ? $states[ $ctx['state_key'] ] : array();
	}

	/**
	 * Save one exam state. The stored states are re-read just before writing, so a change made
	 * to another exam in the meantime is kept.
	 *
	 * @param int   $user_id Student.
	 * @param array $ctx     Exam context.
	 * @param array $state   State.
	 */
	public static function save_state( $user_id, array $ctx, array $state ) {
		wp_cache_delete( (int) $user_id, 'user_meta' );
		$states                      = self::get_states( $user_id );
		$states[ $ctx['state_key'] ] = $state;
		update_user_meta( (int) $user_id, self::STATE_META, $states );
	}

	/**
	 * Choose a version at random.
	 *
	 * Candidates: the versions the student has not had yet; when every version has been used,
	 * every version except the one just taken; when that leaves nothing, every version.
	 *
	 * @param array $members Versions.
	 * @param array $used    Versions already assigned, in order.
	 * @param int   $last    Version just taken (0 = none).
	 * @return int
	 */
	public static function pick( array $members, array $used, $last = 0 ) {
		$members    = array_values( array_map( 'intval', $members ) );
		$used       = array_map( 'intval', $used );
		$candidates = array_values( array_diff( $members, $used ) );
		if ( ! $candidates ) {
			$candidates = array_values( array_diff( $members, array( (int) $last ) ) );
		}
		if ( ! $candidates ) {
			$candidates = $members;
		}
		if ( ! $candidates ) {
			return 0;
		}
		$choice = $candidates[ random_int( 0, count( $candidates ) - 1 ) ];
		$choice = (int) apply_filters( 'ldae_exam_rotation_pick', $choice, $candidates, $members, $used );
		return in_array( $choice, $members, true ) ? $choice : $candidates[0];
	}

	/**
	 * The student's current version, choosing the first one at random when none is set yet.
	 * Returns 0 when the exam is locked or passed.
	 *
	 * @param int   $user_id Student.
	 * @param array $ctx     Exam context.
	 * @param bool  $assign  Whether to choose and save a version when none is set.
	 * @return int
	 */
	public static function current_version( $user_id, array $ctx, $assign = true ) {
		$state = self::state( $user_id, $ctx );
		if ( ! empty( $state['locked'] ) || ! empty( $state['passed'] ) ) {
			return 0;
		}
		$current = isset( $state['current'] ) ? (int) $state['current'] : 0;
		if ( $current && in_array( $current, $ctx['members'], true ) ) {
			return $current;
		}
		if ( ! $assign ) {
			return 0;
		}
		// No version yet, or the assigned one was removed from the exam: choose one now.
		$used    = isset( $state['used'] ) ? array_map( 'intval', (array) $state['used'] ) : array();
		$current = self::pick( $ctx['members'], $used, $current );
		if ( ! $current ) {
			return 0;
		}
		$state['current'] = $current;
		$state['used']    = array_values( array_unique( array_merge( $used, array( $current ) ) ) );
		if ( ! isset( $state['attempts'] ) ) {
			$state['attempts'] = 0;
		}
		self::save_state( $user_id, $ctx, $state );
		LDAE_Progression::log( $user_id, $ctx['course'], $current, 'exam_version_assigned', null );
		return $current;
	}

	// Results.

	/**
	 * A quiz was submitted: queue the exam logic for the end of the request, after LearnDash has
	 * saved the attempt.
	 *
	 * @param array        $quiz_data LearnDash quiz data.
	 * @param WP_User|null $user      Student.
	 */
	public static function on_quiz_submitted( $quiz_data, $user = null ) {
		if ( LDAE_Progression::is_internal() || ! is_array( $quiz_data ) || ! self::enabled() ) {
			return;
		}
		$user_id = ( $user instanceof WP_User ) ? (int) $user->ID : get_current_user_id();
		if ( ! $user_id || LDAE_Progression::bypass_user( $user_id ) ) {
			return;
		}
		$quiz_id   = LDAE_Progression::id_of( isset( $quiz_data['quiz'] ) ? $quiz_data['quiz'] : 0 );
		$course_id = LDAE_Progression::id_of( isset( $quiz_data['course'] ) ? $quiz_data['course'] : 0 );
		if ( ! $course_id && $quiz_id ) {
			$course_id = LDAE_Progression::primary_course( $quiz_id );
		}
		if ( ! $quiz_id || ! self::context( $quiz_id, $course_id ) ) {
			return;
		}
		$percentage = isset( $quiz_data['percentage'] ) && is_numeric( $quiz_data['percentage'] ) ? (float) $quiz_data['percentage'] : null;
		$ref        = ! empty( $quiz_data['statistic_ref_id'] ) ? absint( $quiz_data['statistic_ref_id'] ) : 0;
		$at         = ! empty( $quiz_data['time'] ) ? absint( $quiz_data['time'] ) : ( ! empty( $quiz_data['completed'] ) ? absint( $quiz_data['completed'] ) : time() );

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
	 * Apply the exam rules to one attempt. Safe to call twice for the same attempt.
	 *
	 * @param array $item Queued attempt.
	 * @return string Outcome: 'passed', 'next', 'locked', 'none', 'wrong_version', 'too_early'
	 *                (1.0.34), 'pending', 'duplicate' or 'invalid'.
	 */
	public static function process( array $item ) {
		$user   = (int) $item['user'];
		$course = (int) $item['course'];
		$quiz   = (int) $item['quiz'];
		$ctx    = self::context( $quiz, $course );
		if ( ! $ctx ) {
			return 'invalid';
		}
		$state = self::state( $user, $ctx );
		$done  = isset( $state['processed'] ) ? (array) $state['processed'] : array();
		if ( in_array( $item['attempt'], $done, true ) ) {
			return 'duplicate';
		}
		$used     = isset( $state['used'] ) ? array_map( 'intval', (array) $state['used'] ) : array();
		$current  = isset( $state['current'] ) ? (int) $state['current'] : 0;
		$attempts = isset( $state['attempts'] ) ? (int) $state['attempts'] : 0;
		$allowed  = self::attempts_allowed( $ctx );
		$next     = 0;

		if ( ! $current && empty( $state['locked'] ) && empty( $state['passed'] ) ) {
			// Reached without the page gate (for example a quiz shown by shortcode): this is their version.
			$current          = $quiz;
			$used[]           = $quiz;
			$state['current'] = $quiz;
			LDAE_Progression::log( $user, $course, $quiz, 'exam_version_assigned', null );
		}

		if ( ! empty( $state['locked'] ) ) {
			LDAE_Progression::log( $user, $course, $quiz, 'exam_attempt_after_lock', $item['percentage'] );
			$outcome = 'locked';
		} elseif ( ! empty( $state['passed'] ) ) {
			LDAE_Progression::log( $user, $course, $quiz, 'exam_retake_after_pass', $item['percentage'] );
			$outcome = 'none';
		} elseif ( $quiz !== $current ) {
			// Not the student's version (for example from a tab opened earlier): LearnDash keeps the attempt; the exam ignores it.
			LDAE_Progression::log( $user, $course, $quiz, 'exam_attempt_ignored', $item['percentage'] );
			$next    = $current;
			$outcome = 'wrong_version';
		} elseif ( self::wait_until( $state, $ctx ) ) {
			// Submitted during the waiting period after a fail (1.0.34): LearnDash keeps the attempt; the exam ignores it.
			LDAE_Progression::log( $user, $course, $quiz, 'exam_attempt_too_early', $item['percentage'] );
			$next    = $current;
			$outcome = 'too_early';
		} elseif ( ! $item['pass'] && $item['graded'] ) {
			LDAE_Progression::log( $user, $course, $quiz, 'pending_grading', $item['percentage'] );
			$outcome = 'pending';
		} elseif ( $item['pass'] ) {
			++$attempts;
			$completed = array();
			foreach ( $ctx['members'] as $other ) {
				if ( $other === $quiz ) {
					continue;
				}
				$result = LDAE_Progression::complete_quiz( $user, $course, $other );
				if ( 'completed' === $result ) {
					$completed[] = $other;
				}
				LDAE_Progression::log( $user, $course, $other, 'exam_version_' . $result . '_after_pass', null );
			}
			// Versions in their own lessons (1.0.33): the other versions' lessons and their topics
			// are completed in one LearnDash update with the student's full course record.
			$lessons = array();
			$topics  = array();
			foreach ( $ctx['members'] as $other ) {
				$own = $other === $quiz ? 0 : self::own_lesson( $other, $ctx );
				if ( $own ) {
					$lessons[]      = $own;
					$topics[ $own ] = LDAE_Progression::lesson_children( $course, $own, 'sfwd-topic' );
				}
			}
			if ( $lessons && LDAE_Progression::update_course_steps( $user, $course, $lessons, $topics ) ) {
				foreach ( $lessons as $done_lesson ) {
					LDAE_Progression::log( $user, $course, $done_lesson, 'exam_lesson_completed_after_pass', null );
				}
			}
			$lesson = self::own_lesson( $quiz, $ctx );
			$lesson = $lesson ? $lesson : self::shared_lesson( $ctx );
			if ( $lesson ) {
				$lesson_result = LDAE_Progression::maybe_complete_lesson( $user, $course, $lesson );
				LDAE_Progression::log( $user, $course, $lesson, 'lesson_' . $lesson_result, null );
			}
			LDAE_Progression::log( $user, $course, $quiz, 'exam_passed', $item['percentage'] );
			$state['passed']      = true;
			$state['passed_quiz'] = $quiz;
			$state['completed']   = $completed;
			$outcome              = 'passed';
		} else {
			++$attempts;
			if ( $attempts >= $allowed ) {
				LDAE_Progression::log( $user, $course, $quiz, 'exam_locked', $item['percentage'] );
				$state['locked'] = true;
				$outcome         = 'locked';
			} else {
				$next             = self::pick( $ctx['members'], $used, $quiz );
				$used[]           = $next;
				$state['current']   = $next;
				$state['failed_at'] = time(); // Start of the waiting period, if one is set (1.0.34).
				unset( $state['wait_ended'] ); // A new fail starts a new wait, even after an administrator ended the last one.
				LDAE_Progression::log( $user, $course, $quiz, 'exam_failed_next', $item['percentage'] );
				LDAE_Progression::log( $user, $course, $next, 'exam_version_assigned', null );
				$outcome = 'next';
			}
		}

		$done[]             = $item['attempt'];
		$state['processed'] = array_slice( $done, -self::PROCESSED_MAX );
		$state['used']      = array_values( array_unique( array_map( 'intval', $used ) ) );
		$state['attempts']  = $attempts;
		$state['history'][] = array(
			'quiz'       => $quiz,
			'pass'       => (bool) $item['pass'],
			'percentage' => $item['percentage'],
			'time'       => time(),
			'counted'    => in_array( $outcome, array( 'passed', 'next', 'locked' ), true ) && empty( $state['locked_before'] ),
		);
		$state['history']   = array_slice( $state['history'], -20 );
		$state['last']      = array(
			'quiz'    => $quiz,
			'outcome' => $outcome,
			'next'    => $next,
			'time'    => time(),
		);
		if ( ! empty( $state['locked'] ) ) {
			$state['locked_before'] = true; // Later attempts after the lock are not counted in the history.
		}
		self::save_state( $user, $ctx, $state );
		return $outcome;
	}

	/**
	 * Lesson that holds every version, when they all sit directly in one lesson (0 otherwise).
	 *
	 * @param array $ctx Exam context.
	 * @return int
	 */
	private static function shared_lesson( array $ctx ) {
		$lessons = array();
		foreach ( $ctx['members'] as $quiz ) {
			$lessons[] = LDAE_Progression::lesson_of( $quiz, $ctx['course'] );
		}
		$lessons = array_unique( $lessons );
		return ( 1 === count( $lessons ) ) ? (int) reset( $lessons ) : 0;
	}

	// Versions in their own lessons (1.0.33).

	/**
	 * Request cache of own_lesson(): "{course}|{quiz}" => lesson ID or 0.
	 *
	 * @var array
	 */
	private static $own_lessons = array();

	/**
	 * Quizzes inside a lesson: placed directly in it and inside its topics.
	 *
	 * @param int $course_id Course.
	 * @param int $lesson_id Lesson.
	 * @return int[]
	 */
	private static function lesson_quizzes( $course_id, $lesson_id ) {
		$quizzes = LDAE_Progression::lesson_children( $course_id, $lesson_id, 'sfwd-quiz' );
		foreach ( LDAE_Progression::lesson_children( $course_id, $lesson_id, 'sfwd-topic' ) as $topic ) {
			$quizzes = array_merge( $quizzes, LDAE_Progression::lesson_children( $course_id, $topic, 'sfwd-quiz' ) );
		}
		return array_values( array_unique( array_map( 'intval', $quizzes ) ) );
	}

	/**
	 * The lesson that belongs to one version only: the version's lesson when that version is the
	 * only quiz in it (directly or in its topics), for example "Proctor Form Final Exam 2" holding
	 * only "Final Exam 2". 0 when the versions share a lesson or the lesson has other quizzes.
	 *
	 * @param int   $quiz Version.
	 * @param array $ctx  Exam context.
	 * @return int
	 */
	public static function own_lesson( $quiz, array $ctx ) {
		$cache = $ctx['course'] . '|' . (int) $quiz;
		if ( ! isset( self::$own_lessons[ $cache ] ) ) {
			$lesson = LDAE_Progression::lesson_of( $quiz, $ctx['course'] );
			$own    = 0;
			if ( $lesson && array( (int) $quiz ) === self::lesson_quizzes( $ctx['course'], $lesson ) ) {
				$own = (int) $lesson;
			}
			self::$own_lessons[ $cache ] = $own;
		}
		return self::$own_lessons[ $cache ];
	}

	/**
	 * Steps of one version: its quiz, plus its own lesson and that lesson's topics when it has one.
	 *
	 * @param int   $quiz Version.
	 * @param array $ctx  Exam context.
	 * @return int[]
	 */
	public static function block_steps( $quiz, array $ctx ) {
		$steps  = array( (int) $quiz );
		$lesson = self::own_lesson( $quiz, $ctx );
		if ( $lesson ) {
			$steps[] = $lesson;
			$steps   = array_merge( $steps, LDAE_Progression::lesson_children( $ctx['course'], $lesson, 'sfwd-topic' ) );
		}
		return array_values( array_unique( array_map( 'intval', $steps ) ) );
	}

	/**
	 * Every step of the exam: all versions and their own lessons and topics.
	 *
	 * @param array $ctx Exam context.
	 * @return int[]
	 */
	public static function exam_steps( array $ctx ) {
		$steps = array();
		foreach ( $ctx['members'] as $quiz ) {
			$steps = array_merge( $steps, self::block_steps( $quiz, $ctx ) );
		}
		return array_values( array_unique( $steps ) );
	}

	/**
	 * Where a student starts a version: its own lesson when it has one, else the quiz.
	 *
	 * @param int   $quiz Version.
	 * @param array $ctx  Exam context.
	 * @return string
	 */
	public static function entry_url( $quiz, array $ctx ) {
		$lesson = self::own_lesson( $quiz, $ctx );
		return LDAE_Progression::step_url( $lesson ? $lesson : (int) $quiz, $ctx['course'] );
	}

	/**
	 * Exam context and version of any course step (a version, or the own lesson or a topic of a
	 * version), or null when the step is not part of an exam.
	 *
	 * @param int $step_id   Step.
	 * @param int $course_id Course (0 = the step's course).
	 * @return array|null array( 'ctx' => exam context, 'version' => quiz ID ).
	 */
	public static function step_context( $step_id, $course_id = 0 ) {
		$step_id   = (int) $step_id;
		$course_id = $course_id ? (int) $course_id : LDAE_Progression::primary_course( $step_id );
		$type      = get_post_type( $step_id );
		if ( ! $step_id || ! $course_id ) {
			return null;
		}
		if ( 'sfwd-quiz' === $type ) {
			$ctx = self::context( $step_id, $course_id );
			return $ctx ? array(
				'ctx'     => $ctx,
				'version' => $step_id,
			) : null;
		}
		if ( 'sfwd-topic' === $type ) {
			$lesson = function_exists( 'learndash_course_get_single_parent_step' ) ? absint( learndash_course_get_single_parent_step( $course_id, $step_id, 'sfwd-lessons' ) ) : 0;
		} elseif ( 'sfwd-lessons' === $type ) {
			$lesson = $step_id;
		} else {
			return null;
		}
		if ( ! $lesson ) {
			return null;
		}
		$quizzes = self::lesson_quizzes( $course_id, $lesson );
		if ( 1 !== count( $quizzes ) ) {
			return null; // Versions sharing a lesson: the lesson itself is not gated.
		}
		$ctx = self::context( $quizzes[0], $course_id );
		if ( ! $ctx || ! in_array( $step_id, self::block_steps( $quizzes[0], $ctx ), true ) ) {
			return null;
		}
		return array(
			'ctx'     => $ctx,
			'version' => (int) $quizzes[0],
		);
	}

	/**
	 * Where to go after the exam: the first course step after the last version that is not a
	 * version itself, else the course page.
	 *
	 * @param int   $user_id Student.
	 * @param array $ctx     Exam context.
	 * @return string
	 */
	public static function after_exam_url( $user_id, array $ctx ) {
		$course = $ctx['course'];
		$exam   = self::exam_steps( $ctx ); // Versions and their own lessons and topics (1.0.33).
		if ( function_exists( 'learndash_course_get_linear_step_ids' ) ) {
			$steps = array_values( array_map( 'absint', (array) learndash_course_get_linear_step_ids( $course, (int) $user_id ) ) );
			$last  = -1;
			foreach ( $steps as $i => $step ) {
				if ( in_array( $step, $exam, true ) ) {
					$last = $i;
				}
			}
			for ( $i = $last + 1, $n = count( $steps ); $last >= 0 && $i < $n; $i++ ) {
				if ( ! in_array( $steps[ $i ], $exam, true ) ) {
					return LDAE_Progression::step_url( $steps[ $i ], $course );
				}
			}
		}
		return (string) get_permalink( $course );
	}

	/**
	 * Whether the exam may be reached in this course: the step before the first version (course
	 * order, versions skipped) is complete, or there is none. Used before Linear progression is
	 * relaxed for the student's version, so the exam never opens early.
	 *
	 * @param int   $user_id Student.
	 * @param array $ctx     Exam context.
	 * @return bool
	 */
	public static function reachable( $user_id, array $ctx ) {
		if ( ! function_exists( 'learndash_course_get_linear_step_ids' ) ) {
			return false;
		}
		$steps = array_values( array_map( 'absint', (array) learndash_course_get_linear_step_ids( $ctx['course'], (int) $user_id ) ) );
		$exam  = self::exam_steps( $ctx ); // Versions and their own lessons and topics (1.0.33).
		$first = -1;
		foreach ( $steps as $i => $step ) {
			if ( in_array( $step, $exam, true ) ) {
				$first = $i;
				break;
			}
		}
		if ( $first < 0 ) {
			return false;
		}
		for ( $i = $first - 1; $i >= 0; $i-- ) {
			if ( in_array( $steps[ $i ], $exam, true ) ) {
				continue;
			}
			return self::step_complete( $user_id, $steps[ $i ], $ctx['course'] );
		}
		return true; // The exam is the first step of the course.
	}

	/**
	 * Whether a course step is complete for a student (LearnDash's own checks).
	 *
	 * @param int $user_id   Student.
	 * @param int $step_id   Step.
	 * @param int $course_id Course.
	 * @return bool
	 */
	private static function step_complete( $user_id, $step_id, $course_id ) {
		switch ( get_post_type( $step_id ) ) {
			case 'sfwd-lessons':
				return function_exists( 'learndash_is_lesson_complete' ) && (bool) learndash_is_lesson_complete( (int) $user_id, (int) $step_id, (int) $course_id );
			case 'sfwd-topic':
				return function_exists( 'learndash_is_topic_complete' ) && (bool) learndash_is_topic_complete( (int) $user_id, (int) $step_id, (int) $course_id );
			case 'sfwd-quiz':
				return LDAE_Progression::quiz_complete( $user_id, $step_id, $course_id );
		}
		return false;
	}

	// Access.

	/**
	 * Exam version pages: send the student to their own version, to the course page when the
	 * exam is locked, or past the exam (with a notice) when it is passed; a passed exam can't be
	 * taken again, not even the version that was passed.
	 */
	public static function gate() {
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular( array( 'sfwd-quiz', 'sfwd-lessons', 'sfwd-topic' ) ) || LDAE_Progression::bypass_user() ) {
			return;
		}
		$step_id = (int) get_queried_object_id();
		$found   = self::step_context( $step_id );
		if ( ! $found ) {
			return;
		}
		$ctx     = $found['ctx'];
		$version = (int) $found['version'];
		$is_quiz = 'sfwd-quiz' === get_post_type( $step_id );
		$user    = get_current_user_id();
		$state   = self::state( $user, $ctx );
		if ( ! empty( $state['locked'] ) ) {
			if ( $is_quiz ) {
				nocache_headers();
				wp_safe_redirect( add_query_arg( 'ldae_elocked', rawurlencode( $ctx['key'] ), get_permalink( $ctx['course'] ) ) );
				exit;
			}
			return; // Lesson and topic pages stay readable; every version quiz is locked.
		}
		if ( ! empty( $state['passed'] ) ) {
			// Passed: no version can be taken again, including the one passed. The lesson and topics
			// of the version passed stay readable.
			$passed = isset( $state['passed_quiz'] ) ? (int) $state['passed_quiz'] : 0;
			if ( $is_quiz || $version !== $passed ) {
				nocache_headers();
				wp_safe_redirect( add_query_arg( 'ldae_epassed', rawurlencode( $ctx['key'] ), self::after_exam_url( $user, $ctx ) ) );
				exit;
			}
			return;
		}
		nocache_headers();
		$current = self::current_version( $user, $ctx );
		if ( $current && self::wait_until( $state, $ctx ) && ( $is_quiz || $current !== $version ) ) {
			// Waiting period after a fail (1.0.34): no version can be taken yet. The lesson and topics
			// of the student's next version stay readable.
			wp_safe_redirect( self::wait_url( $current, $ctx ) );
			exit;
		}
		if ( $current && $current !== $version ) {
			wp_safe_redirect( add_query_arg( 'ldae_eorder', 1, self::entry_url( $current, $ctx ) ) );
			exit;
		}
	}

	/**
	 * Course step this request is about: a quiz AJAX request, the step page being viewed, or the
	 * step of a LearnDash "Mark Complete" form (its `post` field).
	 *
	 * @return int
	 */
	private static function request_step_id() {
		if ( wp_doing_ajax() ) {
			return LDAE_Progression::request_quiz_id();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- LearnDash verifies its own form; only an ID is read.
		$posted = isset( $_POST['post'] ) && is_scalar( $_POST['post'] ) ? absint( wp_unslash( $_POST['post'] ) ) : 0;
		if ( $posted && in_array( get_post_type( $posted ), array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ), true ) ) {
			return $posted;
		}
		if ( did_action( 'parse_query' ) && is_singular( array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) ) ) {
			return (int) get_queried_object_id();
		}
		return 0;
	}

	/**
	 * Whether this request is the student viewing or submitting their current exam version.
	 *
	 * @param int $course_id Course (0 = the quiz's course).
	 * @return array|null Exam context when it is, else null.
	 */
	private static function request_is_current( $course_id = 0 ) {
		$user_id = get_current_user_id();
		if ( ! $user_id || ! self::enabled() || LDAE_Progression::bypass_user( $user_id ) ) {
			return null;
		}
		$step_id = self::request_step_id();
		if ( ! $step_id ) {
			return null;
		}
		$found = self::step_context( $step_id, $course_id );
		if ( ! $found || self::current_version( $user_id, $found['ctx'], false ) !== (int) $found['version'] ) {
			return null;
		}
		return self::reachable( $user_id, $found['ctx'] ) ? $found['ctx'] : null;
	}

	/**
	 * LearnDash `learndash_previous_step_completed` filter: under Linear progression, open the
	 * student's current version although an earlier version (not theirs) is not complete. Only
	 * answered for the request about their own version; nothing is saved.
	 *
	 * @param bool $completed    Whether LearnDash considers the previous step completed.
	 * @param int  $prev_step_id Previous step ID.
	 * @param int  $user_id      User ID.
	 * @return bool
	 */
	public static function allow_current( $completed, $prev_step_id = 0, $user_id = 0 ) {
		if ( $completed || self::$checking || ! self::enabled() ) {
			return $completed;
		}
		$prev = absint( $prev_step_id );
		if ( ! $prev || ! in_array( get_post_type( $prev ), array( 'sfwd-quiz', 'sfwd-lessons', 'sfwd-topic' ), true ) ) {
			return $completed;
		}
		self::$checking = true;
		$ctx            = self::request_is_current();
		$exam           = $ctx ? self::exam_steps( $ctx ) : array();
		self::$checking = false;
		return ( $ctx && in_array( $prev, $exam, true ) ) ? true : $completed;
	}

	/**
	 * LearnDash `learndash_course_progression_enabled` filter: report Linear progression as off
	 * for the one request in which a student opens or submits their own exam version, once the
	 * exam may be reached (see reachable()). Every other page keeps Linear progression.
	 *
	 * @param bool $enabled   Whether course progression is enabled.
	 * @param int  $course_id Course ID.
	 * @return bool
	 */
	public static function progression_for_current( $enabled, $course_id = 0 ) {
		$course_id = absint( $course_id );
		if ( ! $enabled || ! $course_id || self::$checking || ! self::enabled() ) {
			return $enabled;
		}
		if ( ! isset( self::$progression_off[ $course_id ] ) ) {
			self::$checking                      = true;
			self::$progression_off[ $course_id ] = (bool) self::request_is_current( $course_id );
			self::$checking                      = false;
		}
		return self::$progression_off[ $course_id ] ? false : $enabled;
	}

	// Notices.

	/**
	 * A message shown to students: the administrator's own text from Settings > "Exam messages"
	 * when set (with placeholders filled in), otherwise the built-in message. Passed through
	 * `ldae_chain_message` (type 'exam') and `ldae_exam_rotation_message`. Its colours from the
	 * settings are applied wherever it is shown (1.0.32).
	 *
	 * @param string $which   Message key: 'pass', 'fail_next', 'locked_results', 'wrong_version',
	 *                        'attempt', 'order', 'locked', 'passed_closed'.
	 * @param string $default Built-in message (translated, filled in).
	 * @param array  $ctx     Exam context.
	 * @param array  $vars    Extra placeholder values (quiz, next, passed, attempt, attempts_left).
	 * @return string
	 */
	public static function message( $which, $default, array $ctx, array $vars = array() ) {
		$vars    += array(
			'exam'     => isset( $ctx['name'] ) ? (string) $ctx['name'] : '',
			'course'   => get_the_title( $ctx['course'] ),
			'attempts' => (string) self::attempts_allowed( $ctx ),
		);
		$message  = LDAE_Progression::chain_message( 'exam', $which, $default, $vars );
		$filtered = (string) apply_filters( 'ldae_exam_rotation_message', $message, $which, $ctx );
		if ( $filtered !== $message ) {
			LDAE_Progression::remember_message( $filtered, 'exam', $which ); // Keep its colours.
		}
		return $filtered;
	}

	/**
	 * Locked message (results screen: 'locked_results'; course page notice: 'locked').
	 *
	 * @param array  $ctx   Exam context.
	 * @param string $which Message key.
	 * @param array  $vars  Extra placeholder values.
	 * @return string
	 */
	public static function locked_message( array $ctx, $which = 'locked', array $vars = array() ) {
		$allowed = self::attempts_allowed( $ctx );
		return self::message(
			$which,
			sprintf(
				/* translators: %d: number of attempts */
				_n( 'You have used your %d attempt for this exam without passing, so it is locked. Please contact your instructor.', 'You have used all %d attempts for this exam without passing, so it is locked. Please contact your instructor.', $allowed, 'quiz-answers-extender-bulk-import-for-learndash' ),
				$allowed
			),
			$ctx,
			$vars
		);
	}

	/**
	 * Notices: exam already passed (the page after the exam), locked exam (course page), and the
	 * student's own exam version.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function notices( $content ) {
		if ( ! self::enabled() || ! is_user_logged_in() || ! is_singular() || ! in_the_loop() || ! is_main_query() || LDAE_Progression::bypass_user() ) {
			return $content;
		}
		$post_id = get_the_ID();
		$user    = get_current_user_id();
		$type    = get_post_type( $post_id );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['ldae_epassed'] ) && in_array( $type, array( 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ), true ) ) {
			$course = 'sfwd-courses' === $type ? (int) $post_id : LDAE_Progression::primary_course( $post_id );
			$key    = sanitize_title( wp_unslash( $_GET['ldae_epassed'] ) );
			foreach ( self::members( $course, $key ) as $quiz ) {
				$ctx = self::context( $quiz, $course );
				$state = $ctx ? self::state( $user, $ctx ) : array();
				if ( ! empty( $state['passed'] ) ) {
					$passed  = ! empty( $state['passed_quiz'] ) ? get_the_title( (int) $state['passed_quiz'] ) : '';
					$message = self::message( 'passed_closed', __( 'You have already passed this exam, so it can\'t be taken again.', 'quiz-answers-extender-bulk-import-for-learndash' ), $ctx, array( 'passed' => $passed ) );
					return LDAE_Progression::notice_html( $message, '', '', 'skip' ) . $content;
				}
				break;
			}
		}
		if ( 'sfwd-courses' === $type && isset( $_GET['ldae_elocked'] ) ) {
			$key = sanitize_title( wp_unslash( $_GET['ldae_elocked'] ) );
			foreach ( self::members( $post_id, $key ) as $quiz ) {
				$ctx = self::context( $quiz, $post_id );
				if ( $ctx && ! empty( self::state( $user, $ctx )['locked'] ) ) {
					return LDAE_Progression::notice_html( self::locked_message( $ctx ), '', '', 'locked' ) . $content;
				}
				break;
			}
		}
		$found = in_array( $type, array( 'sfwd-quiz', 'sfwd-lessons', 'sfwd-topic' ), true ) ? self::step_context( $post_id ) : null;
		if ( isset( $_GET['ldae_ewait'] ) && ! $found && in_array( $type, array( 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic' ), true ) ) {
			// Sent here during the waiting period after a fail (1.0.34).
			$course = 'sfwd-courses' === $type ? (int) $post_id : LDAE_Progression::primary_course( $post_id );
			$key    = sanitize_title( wp_unslash( $_GET['ldae_ewait'] ) );
			foreach ( self::members( $course, $key ) as $quiz ) {
				$ctx   = self::context( $quiz, $course );
				$state = $ctx ? self::state( $user, $ctx ) : array();
				$until = $ctx ? self::wait_until( $state, $ctx ) : 0;
				if ( $until ) {
					return LDAE_Progression::notice_html( self::wait_message( $state, $ctx, $until ), '', '', 'locked' ) . $content;
				}
				break;
			}
		}
		if ( $found && in_array( $type, array( 'sfwd-quiz', 'sfwd-lessons' ), true ) ) {
			$ctx     = $found['ctx'];
			$version = (int) $found['version'];
			if ( self::current_version( $user, $ctx, false ) === $version ) {
				$state    = self::state( $user, $ctx );
				$until    = self::wait_until( $state, $ctx );
				if ( $until ) {
					// The own lesson of the next version during the waiting period (1.0.34).
					return LDAE_Progression::notice_html( self::wait_message( $state, $ctx, $until ), '', '', 'locked' ) . $content;
				}
				$attempts = isset( $state['attempts'] ) ? (int) $state['attempts'] : 0;
				$allowed  = self::attempts_allowed( $ctx );
				if ( $attempts > 0 ) {
					$message = self::message(
						'attempt',
						sprintf(
							/* translators: 1: this attempt number, 2: attempts allowed */
							__( 'This is attempt %1$d of %2$d for this exam. It is a different version from the one you took before.', 'quiz-answers-extender-bulk-import-for-learndash' ),
							$attempts + 1,
							$allowed
						),
						$ctx,
						array(
							'quiz'          => get_the_title( $version ),
							'attempt'       => (string) ( $attempts + 1 ),
							'attempts_left' => (string) max( 0, $allowed - $attempts ),
						)
					);
					return LDAE_Progression::notice_html( $message, '', '', 'info' ) . $content;
				}
				if ( isset( $_GET['ldae_eorder'] ) ) {
					$message = self::message( 'order', __( 'This is your version of the exam. The other versions are not available to you.', 'quiz-answers-extender-bulk-import-for-learndash' ), $ctx, array( 'quiz' => get_the_title( $version ) ) );
					return LDAE_Progression::notice_html( $message, '', '', 'info' ) . $content;
				}
			}
		}
		// phpcs:enable
		return $content;
	}

	// Results screen.

	/**
	 * Load the results-screen script (shared with quiz chains) on exam version pages.
	 */
	public static function enqueue() {
		if ( ! self::enabled() || ! is_user_logged_in() || LDAE_Progression::bypass_user() ) {
			return;
		}
		// Notice styles on the page a student is sent to (1.0.34), even when explanations are off.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( ( isset( $_GET['ldae_ewait'] ) || isset( $_GET['ldae_elocked'] ) || isset( $_GET['ldae_epassed'] ) || isset( $_GET['ldae_eorder'] ) ) && is_singular( array( 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) ) ) {
			wp_enqueue_style( 'ldae-frontend', LDAE_URL . 'assets/css/frontend.css', array(), ldae_asset_version( 'assets/css/frontend.css' ) );
		} elseif ( is_singular( 'sfwd-lessons' ) && self::step_context( get_queried_object_id() ) ) {
			wp_enqueue_style( 'ldae-frontend', LDAE_URL . 'assets/css/frontend.css', array(), ldae_asset_version( 'assets/css/frontend.css' ) );
		}
		if ( ! is_singular( 'sfwd-quiz' ) ) {
			return;
		}
		$quiz_id = get_queried_object_id();
		$course  = LDAE_Progression::primary_course( $quiz_id );
		if ( ! self::context( $quiz_id, $course ) ) {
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
	 * AJAX: what to show on the results screen of an exam version after the latest attempt.
	 */
	public static function ajax_status() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'bad_nonce' ), 403 );
		}
		$none = array( 'action' => 'none' );
		if ( LDAE_Progression::bypass_user() ) {
			wp_send_json_success( $none );
		}
		$user_id = get_current_user_id();
		$quiz_id = isset( $_POST['quiz_post_id'] ) ? absint( wp_unslash( $_POST['quiz_post_id'] ) ) : 0;
		$course  = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;
		if ( ! $course && $quiz_id ) {
			$course = LDAE_Progression::primary_course( $quiz_id );
		}
		$ctx = ( $user_id && $quiz_id && $course && self::enabled() ) ? self::context( $quiz_id, $course ) : null;
		if ( ! $ctx ) {
			wp_send_json_success( $none );
		}
		$state = self::state( $user_id, $ctx );
		$last  = isset( $state['last'] ) ? (array) $state['last'] : array();
		if ( empty( $last['quiz'] ) || (int) $last['quiz'] !== $quiz_id || empty( $last['time'] ) || time() - (int) $last['time'] > LDAE_Progression::STATUS_WINDOW ) {
			wp_send_json_success( $none );
		}
		$next = ! empty( $last['next'] ) ? (int) $last['next'] : 0;
		$vars = array(
			'quiz' => get_the_title( $quiz_id ),
			'next' => $next ? get_the_title( $next ) : '',
		);
		switch ( isset( $last['outcome'] ) ? $last['outcome'] : '' ) {
			case 'passed':
				$url  = self::after_exam_url( $user_id, $ctx );
				$data = array(
					'action'       => 'lesson',
					'message'      => self::message( 'pass', __( 'You passed the exam!', 'quiz-answers-extender-bulk-import-for-learndash' ), $ctx, $vars ),
					'label'        => __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => $url,
					'continue_url' => $url,
					'no_restart'   => true, // A passed exam can't be taken again.
				);
				break;
			case 'next':
				$left  = max( 0, self::attempts_allowed( $ctx ) - ( isset( $state['attempts'] ) ? (int) $state['attempts'] : 0 ) );
				$until = self::wait_until( $state, $ctx );
				if ( $until ) {
					// Waiting period before the next attempt (1.0.34).
					$wait = self::wait_vars( $until, $ctx );
					$url  = self::wait_url( $next, $ctx );
					$data = array(
						'action'       => 'next',
						'message'      => self::message(
							'fail_wait',
							sprintf(
								/* translators: 1: attempts left, 2: date and time the next attempt opens, 3: time left (for example "23 hours") */
								_n( 'You didn\'t pass this exam. You have %1$d attempt left, with a different version of the exam. It opens on %2$s (in about %3$s).', 'You didn\'t pass this exam. You have %1$d attempts left, each with a different version of the exam. Your next attempt opens on %2$s (in about %3$s).', $left, 'quiz-answers-extender-bulk-import-for-learndash' ),
								$left,
								$wait['available'],
								$wait['time_left']
							),
							$ctx,
							$vars + $wait + array( 'attempts_left' => (string) $left )
						),
						'label'        => __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'url'          => $url,
						'continue_url' => $url,
						'no_restart'   => true,
					);
					break;
				}
				$data = array(
					'action'       => 'next',
					'message'      => self::message(
						'fail_next',
						sprintf(
							/* translators: %d: attempts left */
							_n( 'You didn\'t pass this exam. You have %d attempt left, with a different version of the exam.', 'You didn\'t pass this exam. You have %d attempts left, each with a different version of the exam.', $left, 'quiz-answers-extender-bulk-import-for-learndash' ),
							$left
						),
						$ctx,
						$vars + array( 'attempts_left' => (string) $left )
					),
					'label'        => __( 'Take your next attempt', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => $next ? self::entry_url( $next, $ctx ) : '',
					'continue_url' => $next ? self::entry_url( $next, $ctx ) : '',
				);
				break;
			case 'wrong_version':
				$data = array(
					'action'  => 'locked',
					'message' => self::message( 'wrong_version', __( 'This is not your version of the exam, so this attempt doesn\'t count. Please take your own version.', 'quiz-answers-extender-bulk-import-for-learndash' ), $ctx, $vars ),
					'label'   => __( 'Go to your exam', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'     => $next ? self::entry_url( $next, $ctx ) : '',
				);
				break;
			case 'too_early':
				$until = self::wait_until( $state, $ctx );
				$data  = array(
					'action'       => 'locked',
					'message'      => $until ? self::wait_message( $state, $ctx, $until ) : self::message( 'wrong_version', __( 'This is not your version of the exam, so this attempt doesn\'t count. Please take your own version.', 'quiz-answers-extender-bulk-import-for-learndash' ), $ctx, $vars ),
					'label'        => __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => self::wait_url( $next, $ctx ),
					'continue_url' => self::wait_url( $next, $ctx ),
					'no_restart'   => true,
				);
				break;
			case 'locked':
				$data = array(
					'action'       => 'locked',
					'message'      => self::locked_message( $ctx, 'locked_results', $vars ),
					'label'        => __( 'Back to the course', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => (string) get_permalink( $course ),
					'continue_url' => (string) get_permalink( $course ),
					'no_restart'   => true,
				);
				break;
			default:
				$data = $none;
		}
		wp_send_json_success( LDAE_Progression::with_message_colors( $data ) );
	}

	// Quiz box.

	/**
	 * Register the "Exam versions" box on quizzes.
	 */
	public static function add_quiz_box() {
		add_meta_box(
			'ldae-exam-group',
			__( 'Exam versions', 'quiz-answers-extender-bulk-import-for-learndash' ),
			array( __CLASS__, 'render_quiz_box' ),
			'sfwd-quiz',
			'side',
			'default'
		);
	}

	/**
	 * Render the "Exam versions" box.
	 *
	 * @param WP_Post $post Quiz.
	 */
	public static function render_quiz_box( $post ) {
		wp_nonce_field( self::BOX_NONCE, self::BOX_NONCE );
		$name = self::group_name( $post->ID );
		echo '<p><label for="ldae-exam-group"><strong>' . esc_html__( 'Exam group', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</strong></label></p>';
		echo '<input type="text" class="widefat" id="ldae-exam-group" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( $name ) . '" maxlength="100" aria-describedby="ldae-exam-group-description" />';
		echo '<p class="description" id="ldae-exam-group-description">' . esc_html__( 'Give every version of the same exam the same name (for example "Final exam"). Each student gets one version at random; after a fail, the next attempt is a different version they have not had yet. Leave empty for a normal quiz.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Versions can share one lesson, or each sit in its own lesson (for example a proctor form lesson per version, with or without topics). A lesson whose only quiz is a version belongs to that version: students only reach the lesson of their own version, and passing completes the other versions\' lessons.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';

		if ( '' === $name ) {
			if ( ! self::enabled() ) {
				echo '<p class="ldae-field__note">' . esc_html__( 'Exam versions are turned off in the plugin settings.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
			}
			return;
		}
		$course  = LDAE_Progression::primary_course( $post->ID );
		$members = $course ? self::members( $course, self::group_key( $name ) ) : array();
		if ( $members ) {
			echo '<p class="ldae-chain-box__heading">' . esc_html__( 'Versions of this exam in the course:', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p><ol class="ldae-chain-box__list">';
			foreach ( $members as $quiz ) {
				echo '<li>' . esc_html( get_the_title( $quiz ) ) . '</li>';
			}
			echo '</ol>';
		}
		if ( ! $course ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'Add this quiz to a course to use it as an exam version.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		} elseif ( count( $members ) < 2 ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'An exam needs at least two quizzes with the same exam group in the same course.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		if ( $course && self::in_chain( $post->ID, $course ) ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'This quiz is part of a quiz chain, so it is not used as an exam version.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		if ( ! self::enabled() ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'Exam versions are turned off in the plugin settings, so this has no effect yet.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		} elseif ( $course && count( $members ) >= 2 ) {
			$allowed = max( 1, (int) LDAE_Settings::get( LDAE_Settings::EXAM_ATTEMPTS ) );
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %d: attempts allowed */
					_n( 'Each student gets %d attempt (setting: Attempts allowed per exam).', 'Each student gets %d attempts, each on a different version (setting: Attempts allowed per exam).', $allowed, 'quiz-answers-extender-bulk-import-for-learndash' ),
					$allowed
				)
			) . '</p>';
			$hours = max( 0, (int) LDAE_Settings::get( LDAE_Settings::EXAM_WAIT ) );
			if ( $hours && $allowed > 1 ) {
				echo '<p class="description">' . esc_html(
					sprintf(
						/* translators: %d: hours */
						_n( 'After a failed attempt the student waits %d hour before the next one (setting: Wait before the next attempt).', 'After a failed attempt the student waits %d hours before the next one (setting: Wait before the next attempt).', $hours, 'quiz-answers-extender-bulk-import-for-learndash' ),
						$hours
					)
				) . '</p>';
			}
		}
	}

	/**
	 * Save the "Exam versions" box.
	 *
	 * @param int     $post_id Quiz.
	 * @param WP_Post $post    Quiz post.
	 */
	public static function save_quiz_box( $post_id, $post ) {
		if ( ! ( $post instanceof WP_Post ) || 'sfwd-quiz' !== $post->post_type ) {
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
		$name = isset( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : '';
		$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 100, 'UTF-8' ) : substr( $name, 0, 100 );
		if ( '' !== $name && '' !== self::group_key( $name ) ) {
			update_post_meta( $post_id, self::GROUP_META, $name );
		} else {
			delete_post_meta( $post_id, self::GROUP_META );
		}
		self::$members = array();
	}

	// Student profile.

	/**
	 * "Exam versions" on a student's profile: versions taken, attempts, status and a reset.
	 *
	 * @param WP_User $user Profile user.
	 */
	public static function render_user_exams( $user ) {
		if ( ! ( $user instanceof WP_User ) || ! current_user_can( LDAE_Settings::capability() ) ) {
			return;
		}
		$states = self::get_states( $user->ID );
		if ( ! $states ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Exam versions', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</h2>';
		wp_nonce_field( 'ldae_reset_exams_' . $user->ID, 'ldae_reset_exams_nonce' );
		echo '<table class="widefat striped" style="max-width:900px;margin-bottom:16px"><thead><tr><th>' . esc_html__( 'Course and exam', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Versions and attempts', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Status', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Reset', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th></tr></thead><tbody>';
		foreach ( $states as $key => $state ) {
			if ( ! is_array( $state ) || ! preg_match( '/^(\d+)\|(.+)$/', (string) $key, $m ) ) {
				continue;
			}
			$course   = (int) $m[1];
			$members  = self::members( $course, $m[2] );
			$name     = $members ? self::group_name( $members[0] ) : $m[2];
			$attempts = isset( $state['attempts'] ) ? (int) $state['attempts'] : 0;
			$allowed  = $members ? self::attempts_allowed(
				array(
					'course'  => $course,
					'key'     => $m[2],
					'members' => $members,
				)
			) : 0;

			$lines = array();
			foreach ( isset( $state['history'] ) ? (array) $state['history'] : array() as $entry ) {
				if ( empty( $entry['counted'] ) ) {
					continue;
				}
				$lines[] = sprintf(
					/* translators: 1: quiz title, 2: passed or failed, 3: score */
					__( '%1$s: %2$s %3$s', 'quiz-answers-extender-bulk-import-for-learndash' ),
					get_the_title( (int) $entry['quiz'] ),
					! empty( $entry['pass'] ) ? __( 'passed', 'quiz-answers-extender-bulk-import-for-learndash' ) : __( 'failed', 'quiz-answers-extender-bulk-import-for-learndash' ),
					isset( $entry['percentage'] ) && null !== $entry['percentage'] ? '(' . round( (float) $entry['percentage'], 1 ) . '%)' : ''
				);
			}
			if ( ! empty( $state['current'] ) && empty( $state['passed'] ) && empty( $state['locked'] ) ) {
				/* translators: %s: quiz title */
				$lines[] = sprintf( __( 'Current version: %s', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( (int) $state['current'] ) );
			}
			/* translators: 1: attempts used, 2: attempts allowed */
			$lines[] = sprintf( __( 'Attempts used: %1$d of %2$d', 'quiz-answers-extender-bulk-import-for-learndash' ), $attempts, $allowed );
			$until   = $members ? self::wait_until(
				$state,
				array(
					'course'  => $course,
					'key'     => $m[2],
					'members' => $members,
				)
			) : 0;
			if ( $until ) {
				$format = trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
				/* translators: %s: date and time */
				$lines[] = sprintf( __( 'Next attempt opens: %s', 'quiz-answers-extender-bulk-import-for-learndash' ), wp_date( $format, $until ) );
			}

			if ( ! empty( $state['passed'] ) ) {
				$status = __( 'Passed', 'quiz-answers-extender-bulk-import-for-learndash' );
			} elseif ( ! empty( $state['locked'] ) ) {
				$status = __( 'Locked (all attempts used)', 'quiz-answers-extender-bulk-import-for-learndash' );
			} elseif ( $until ) {
				$status = __( 'Waiting for the next attempt', 'quiz-answers-extender-bulk-import-for-learndash' );
			} else {
				$status = __( 'In progress', 'quiz-answers-extender-bulk-import-for-learndash' );
			}

			echo '<tr><td>' . esc_html( get_the_title( $course ) ) . '<br /><em>' . esc_html( $name ) . '</em></td><td>';
			echo implode( '<br />', array_map( 'esc_html', $lines ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each line escaped.
			echo '</td><td>' . esc_html( $status ) . '</td>';
			echo '<td><label><input type="checkbox" name="ldae_reset_exams[]" value="' . esc_attr( $key ) . '" /> ' . esc_html__( 'Reset', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</label>';
			if ( $until ) {
				echo '<br /><label><input type="checkbox" name="ldae_end_exam_wait[]" value="' . esc_attr( $key ) . '" /> ' . esc_html__( 'End the wait now', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</label>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( '"Reset" clears the student\'s attempts and lock for that exam: the next time they open it, a new version is chosen at random from all versions. Then update the profile. LearnDash attempts, scores and progress are not changed.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		echo '<p class="description">' . esc_html__( '"End the wait now" (shown while a student waits after a failed attempt) lets them take their next attempt straight away; their attempts and versions are kept.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
	}

	/**
	 * Profile save: reset the exams ticked in the "Exam versions" table.
	 *
	 * @param int $user_id Student whose profile is saved.
	 */
	public static function save_user_resets( $user_id ) {
		$user_id = (int) $user_id;
		if ( ( empty( $_POST['ldae_reset_exams'] ) && empty( $_POST['ldae_end_exam_wait'] ) ) || ! isset( $_POST['ldae_reset_exams_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ldae_reset_exams_nonce'] ) ), 'ldae_reset_exams_' . $user_id ) ) {
			return;
		}
		if ( ! current_user_can( LDAE_Settings::capability() ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		$keys    = isset( $_POST['ldae_reset_exams'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['ldae_reset_exams'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by array_map.
		$ends    = isset( $_POST['ldae_end_exam_wait'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['ldae_end_exam_wait'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by array_map.
		$states  = self::get_states( $user_id );
		$changed = false;
		// End the waiting period (1.0.34); a reset ticked for the same exam clears it anyway.
		foreach ( array_diff( $ends, $keys ) as $key ) {
			if ( ! isset( $states[ $key ] ) || ! is_array( $states[ $key ] ) || ! preg_match( '/^(\d+)\|/', $key, $m ) ) {
				continue;
			}
			$states[ $key ]['wait_ended'] = time();
			$step                         = ! empty( $states[ $key ]['current'] ) ? (int) $states[ $key ]['current'] : 0;
			LDAE_Progression::log( $user_id, (int) $m[1], $step, 'exam_wait_ended_by_admin', null );
			$changed = true;
		}
		foreach ( $keys as $key ) {
			if ( ! isset( $states[ $key ] ) || ! preg_match( '/^(\d+)\|/', $key, $m ) ) {
				continue;
			}
			$old     = is_array( $states[ $key ] ) ? $states[ $key ] : array();
			$history = isset( $old['history'] ) ? (array) $old['history'] : array();
			foreach ( $history as $i => $entry ) {
				if ( is_array( $entry ) ) {
					$history[ $i ]['before_reset'] = true;
				}
			}
			$states[ $key ] = array(
				'processed' => isset( $old['processed'] ) ? (array) $old['processed'] : array(),
				'history'   => $history,
			);
			$step           = ! empty( $old['current'] ) ? (int) $old['current'] : ( ! empty( $old['passed_quiz'] ) ? (int) $old['passed_quiz'] : 0 );
			LDAE_Progression::log( $user_id, (int) $m[1], $step, 'exam_reset_by_admin', null );
			$changed = true;
		}
		if ( $changed ) {
			update_user_meta( $user_id, self::STATE_META, $states );
		}
	}
}
