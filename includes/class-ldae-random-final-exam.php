<?php
/**
 * Random final exam (1.0.41): two exam lessons that each show one quiz drawn
 * at random from a pool of standalone quizzes.
 *
 * Setup: edit the "Final Exam 1" lesson, turn on "Random final exam" in the sidebar box,
 * choose the "Final Exam 2" lesson and tick the exam quizzes. The quiz then appears in both
 * lessons on its own (the [random_final_exam] shortcode is still supported, for example to place
 * the quiz somewhere else in the content). One random final exam per course.
 *
 * Courses (1.0.42): with LearnDash's shared course steps one lesson can be in several courses. A
 * setup belongs to one lesson IN ONE COURSE: the box edits the course it names, and the exam works
 * only when the lesson is opened in that course (current_course()). The same lessons and quizzes
 * in any other course are left to LearnDash.
 *
 * - Both exam lessons are empty in the course builder (no quizzes or topics inside).
 * - The exam quizzes are standalone quizzes, NOT in the course builder.
 *
 * Final Exam 1: on the first visit one quiz of the pool is chosen at random and saved for the
 * student (a refresh never changes it). One attempt. Pass: both exam lessons are completed and the
 * student moves to the lesson after Final Exam 2. Fail: Final Exam 1 is completed anyway, so
 * Final Exam 2 opens under Linear progression, and the student moves there.
 *
 * Final Exam 2: only after a failed Final Exam 1. One quiz of the remaining pool (never the Final
 * Exam 1 quiz) is chosen at random and saved. Pass: Final Exam 2 is completed and the student
 * moves on. Fail: the lesson stays incomplete, the same quiz can be retaken until it is passed (or,
 * with "Attempts allowed on Final Exam 2" set, until those attempts are used: then it locks),
 * and every lesson, topic and quiz after Final Exam 2 redirects back to it.
 *
 * While an exam is being taken, LearnDash's "Previous Lesson" and "Next Lesson" buttons are disabled
 * (1.0.43, enqueue_nav_lock()): from "Start Quiz" until the results are shown.
 *
 * Pass or fail always comes from LearnDash (the quiz's passing score). LearnDash's own attempts,
 * scores and statistics are never changed. Administrators (and LearnDash admins) bypass all of
 * it through `ldae_progression_bypass_user`.
 *
 * @package LDAE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Random final exam.
 */
class LDAE_Random_Final_Exam {

	/*
	 * Optional: an exam set up in code instead of the lesson box. Leave at 0 to use only
	 * the lesson box. A plugin update replaces this file, so prefer the lesson box, or the
	 * `ldae_random_final_exam_config` filter in a must-use plugin.
	 */

	/** Course ID (code setup). */
	const COURSE_ID = 0;

	/** Lesson ID of "Final Exam 1" (code setup). */
	const LESSON_1_ID = 0;

	/** Lesson ID of "Final Exam 2" (code setup). */
	const LESSON_2_ID = 0;

	/** Quiz IDs of the exam pool (code setup). */
	const QUIZ_IDS = array( 0, 0, 0, 0 );

	/** Attempts allowed on Final Exam 2 (code setup; 0 = unlimited). */
	const ATTEMPTS_2 = 0;

	/** Shortcode tag. */
	const SHORTCODE = 'random_final_exam';

	/** AJAX action of the results-screen status request. */
	const STATUS_ACTION = 'ldae_random_final_exam_status';

	/** Nonce action of the status request. */
	const NONCE = 'ldae_random_final_exam';

	/** User meta key prefix; keys are {prefix}{course}_{name}. */
	const META_PREFIX = '_ldae_rfe_';

	/**
	 * Lesson post meta (on the Final Exam 1 lesson): array( course, lesson_2, quizzes, attempts_2,
	 * courses ). `courses` (1.0.42) holds the setup of each course: course ID => array( lesson_2,
	 * quizzes, attempts_2 ). The other keys repeat the first course, in the 1.0.41 format, so a
	 * rollback to 1.0.41 still works.
	 */
	const SETUP_META = '_ldae_rfe_setup';

	/** Option: version of the stored setups ('1.0.42' once they are stored per course). */
	const VERSION_OPTION = 'ldae_rfe_version';

	/** Option: IDs of lessons with a setup (so no query is needed on every page). */
	const INDEX_OPTION = 'ldae_rfe_lessons';

	/** Lesson box nonce. */
	const BOX_NONCE = 'ldae_rfe_box_nonce';

	/** Lesson box field name. */
	const FIELD = 'ldae_rfe';

	/** Query argument for notices after a redirect. */
	const QUERY_ARG = 'ldae_rfe';

	/**
	 * Attempts waiting for shutdown processing.
	 *
	 * @var array
	 */
	private static $queue = array();

	/**
	 * Attempt keys handled in this request (learndash_quiz_completed and learndash_quiz_submitted
	 * both report the same attempt).
	 *
	 * @var array
	 */
	private static $seen = array();

	/**
	 * True while this class completes an exam lesson.
	 *
	 * @var bool
	 */
	private static $completing = false;

	/**
	 * Course whose setup was saved from the lesson box in this request (for the redirect).
	 *
	 * @var int
	 */
	private static $saved_course = 0;

	/**
	 * Request cache of configs(): course ID => config.
	 *
	 * @var array|null
	 */
	private static $configs = null;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_migrate' ), 99 ); // After LearnDash registered its post types.
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		add_filter( 'the_content', array( __CLASS__, 'auto_insert' ), 6 );
		add_action( 'learndash_quiz_completed', array( __CLASS__, 'on_quiz_completed' ), 20, 2 );
		add_action( 'learndash_quiz_submitted', array( __CLASS__, 'on_quiz_completed' ), 20, 2 ); // Same attempt; handled once.
		add_action( 'template_redirect', array( __CLASS__, 'gate' ), 8 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::STATUS_ACTION, array( __CLASS__, 'ajax_status' ) );
		add_filter( 'learndash_mark_complete', array( __CLASS__, 'hide_mark_complete' ), 99, 2 );
		add_filter( 'learndash_process_mark_complete', array( __CLASS__, 'block_mark_complete' ), 99, 3 );
		add_action( 'add_meta_boxes_sfwd-lessons', array( __CLASS__, 'add_lesson_box' ) );
		add_action( 'save_post_sfwd-lessons', array( __CLASS__, 'save_lesson_box' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'unpublished_course_notice' ) );
		add_filter( 'redirect_post_location', array( __CLASS__, 'keep_course_after_save' ), 20, 2 );
		add_action( 'show_user_profile', array( __CLASS__, 'render_profile' ), 20 );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_profile' ), 20 );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile' ) );
	}

	// Configuration.

	/**
	 * Every set-up exam, keyed by course: array( course, lesson_1, lesson_2, quizzes, source ).
	 * From the lesson boxes first, then the code setup. One exam per course (the first one wins).
	 *
	 * @return array
	 */
	public static function configs() {
		if ( null !== self::$configs ) {
			return self::$configs;
		}
		$list = array();
		foreach ( self::indexed_lessons() as $lesson ) {
			if ( 'trash' === get_post_status( $lesson ) ) {
				continue;
			}
			foreach ( self::setups( $lesson ) as $course => $setup ) {
				$config = self::normalise(
					array(
						'course'   => $course,
						'lesson_1' => $lesson,
						'source'   => 'lesson',
					) + $setup
				);
				if ( self::valid( $config ) && ! isset( $list[ $config['course'] ] ) ) {
					$list[ $config['course'] ] = $config;
				}
			}
		}

		// Code setup: constants, or the `ldae_random_final_exam_config` filter.
		$code = apply_filters(
			'ldae_random_final_exam_config',
			array(
				'course'     => self::COURSE_ID,
				'lesson_1'   => self::LESSON_1_ID,
				'lesson_2'   => self::LESSON_2_ID,
				'quizzes'    => self::QUIZ_IDS,
				'attempts_2' => self::ATTEMPTS_2,
			)
		);
		$code = self::normalise( is_array( $code ) ? $code + array( 'source' => 'code' ) : array() );
		if ( self::valid( $code ) && ! isset( $list[ $code['course'] ] ) ) {
			$list[ $code['course'] ] = $code;
		}

		$list          = apply_filters( 'ldae_random_final_exam_configs', $list );
		self::$configs = is_array( $list ) ? $list : array();
		return self::$configs;
	}

	/**
	 * A config with clean values.
	 *
	 * @param array $config Raw config.
	 * @return array
	 */
	private static function normalise( array $config ) {
		return array(
			'course'     => isset( $config['course'] ) ? absint( $config['course'] ) : 0,
			'lesson_1'   => isset( $config['lesson_1'] ) ? absint( $config['lesson_1'] ) : 0,
			'lesson_2'   => isset( $config['lesson_2'] ) ? absint( $config['lesson_2'] ) : 0,
			'quizzes'    => isset( $config['quizzes'] ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) $config['quizzes'] ) ) ) ) : array(),
			'attempts_2' => isset( $config['attempts_2'] ) ? min( 100, absint( $config['attempts_2'] ) ) : 0, // 0 = unlimited.
			'source'     => isset( $config['source'] ) ? (string) $config['source'] : 'code',
		);
	}

	/**
	 * Whether a config is complete: a course, two different lessons and at least two quizzes.
	 *
	 * @param array $c Config.
	 * @return bool
	 */
	public static function valid( array $c ) {
		return ! empty( $c['course'] ) && ! empty( $c['lesson_1'] ) && ! empty( $c['lesson_2'] ) && $c['lesson_1'] !== $c['lesson_2'] && count( $c['quizzes'] ) >= 2;
	}

	/**
	 * Lesson IDs with a lesson-box setup.
	 *
	 * @return int[]
	 */
	private static function indexed_lessons() {
		$ids = get_option( self::INDEX_OPTION, array() );
		return is_array( $ids ) ? array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ) : array();
	}

	/**
	 * The setups saved on a Final Exam 1 lesson, one per course (1.0.42). Also reads the 1.0.41
	 * format (one setup with its course).
	 *
	 * @param int $lesson_id Lesson.
	 * @return array Course ID => array( lesson_2, quizzes, attempts_2 ).
	 */
	public static function setups( $lesson_id ) {
		$meta = get_post_meta( (int) $lesson_id, self::SETUP_META, true );
		if ( ! is_array( $meta ) ) {
			return array();
		}
		$list = isset( $meta['courses'] ) && is_array( $meta['courses'] ) ? $meta['courses'] : array( ( isset( $meta['course'] ) ? absint( $meta['course'] ) : 0 ) => $meta );
		$out  = array();
		foreach ( $list as $course => $setup ) {
			if ( absint( $course ) && is_array( $setup ) ) {
				$out[ absint( $course ) ] = array(
					'lesson_2'   => isset( $setup['lesson_2'] ) ? absint( $setup['lesson_2'] ) : 0,
					'quizzes'    => isset( $setup['quizzes'] ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) $setup['quizzes'] ) ) ) ) : array(),
					'attempts_2' => isset( $setup['attempts_2'] ) ? min( 100, absint( $setup['attempts_2'] ) ) : 0,
				);
			}
		}
		return $out;
	}

	/**
	 * Save the setups of a lesson (an empty list removes them) and keep the lesson index in step.
	 *
	 * @param int   $lesson_id Lesson.
	 * @param array $setups    Course ID => array( lesson_2, quizzes, attempts_2 ).
	 */
	private static function save_setups( $lesson_id, array $setups ) {
		$lesson_id = (int) $lesson_id;
		$index     = array_values( array_diff( self::indexed_lessons(), array( $lesson_id ) ) );
		if ( $setups ) {
			$first = (int) key( $setups );
			update_post_meta( $lesson_id, self::SETUP_META, array( 'course' => $first ) + $setups[ $first ] + array( 'courses' => $setups ) );
			$index[] = $lesson_id;
		} else {
			delete_post_meta( $lesson_id, self::SETUP_META );
		}
		update_option( self::INDEX_OPTION, $index, false );
		self::$configs = null;
	}

	/**
	 * One-time update of 1.0.41 setups to one setup per course. 1.0.41 saved the lesson's primary
	 * course, which with shared course steps can be another course than the one being edited (for
	 * example an old draft). When the saved course is not a published course with both exam lessons
	 * and exactly one published course has both, the setup moves to that course. In every other case
	 * the saved course is kept, and the lesson box shows which course it is for. Students' data is
	 * not touched.
	 */
	public static function maybe_migrate() {
		if ( '1.0.42' === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		foreach ( self::indexed_lessons() as $lesson ) {
			$meta = get_post_meta( $lesson, self::SETUP_META, true );
			if ( ! is_array( $meta ) || isset( $meta['courses'] ) ) {
				continue;
			}
			$course = isset( $meta['course'] ) ? absint( $meta['course'] ) : 0;
			$both   = array_intersect( self::courses_of( $lesson ), self::courses_of( isset( $meta['lesson_2'] ) ? absint( $meta['lesson_2'] ) : 0 ) );
			$live   = array_values(
				array_filter(
					$both,
					function ( $id ) {
						return 'publish' === get_post_status( $id );
					}
				)
			);
			if ( 1 === count( $live ) && $live[0] !== $course ) {
				$course = $live[0];
			}
			if ( $course ) {
				$setups = self::setups( $lesson );
				$setup  = $setups ? reset( $setups ) : self::normalise( $meta );
				self::save_setups( $lesson, array( $course => array_intersect_key( $setup, array_flip( array( 'lesson_2', 'quizzes', 'attempts_2' ) ) ) ) );
			}
		}
		update_option( self::VERSION_OPTION, '1.0.42' );
	}

	// Which course.

	/**
	 * Every course a step is in, whatever course the page or edit screen is about.
	 * (learndash_get_course_id() answers with the course of the current request, so it can't be used
	 * to find out whether a step really is in a course.)
	 *
	 * @param int $step_id Lesson, topic or quiz.
	 * @return int[]
	 */
	public static function courses_of( $step_id ) {
		$step_id = (int) $step_id;
		if ( ! $step_id ) {
			return array();
		}
		$ids = array();
		if ( function_exists( 'learndash_get_courses_for_step' ) ) {
			$ids = array_keys( (array) learndash_get_courses_for_step( $step_id, true ) );
		}
		$ids[] = get_post_meta( $step_id, 'course_id', true );
		$ids   = array_unique( array_filter( array_map( 'absint', $ids ) ) );
		return array_values(
			array_filter(
				$ids,
				function ( $id ) {
					return 'sfwd-courses' === get_post_type( $id ) && 'trash' !== get_post_status( $id );
				}
			)
		);
	}

	/**
	 * Whether the request itself names the course (its slug in a nested URL, or a course ID), so
	 * learndash_get_course_id() did not have to fall back to the step's primary course.
	 *
	 * @param int $course_id Course LearnDash answered with.
	 * @return bool
	 */
	private static function course_in_request( $course_id ) {
		if ( ! is_admin() && did_action( 'parse_request' ) && get_query_var( 'sfwd-courses' ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- only compared with a course ID.
		$requested = isset( $_REQUEST['course_id'] ) && is_scalar( $_REQUEST['course_id'] ) ? absint( $_REQUEST['course_id'] ) : 0;
		return $requested && $requested === (int) $course_id;
	}

	/**
	 * The course a step is being opened in: the course LearnDash shows it in. Only when the request
	 * doesn't name a course and LearnDash's answer (the step's primary course) isn't published, a
	 * course with a random final exam that contains the step and that the student is enrolled in is
	 * used instead.
	 *
	 * @param int $step_id Lesson, topic or quiz.
	 * @return int
	 */
	public static function current_course( $step_id ) {
		$course = LDAE_Progression::primary_course( $step_id );
		if ( ( $course && 'publish' === get_post_status( $course ) ) || self::course_in_request( $course ) || ! self::configs() ) {
			return $course;
		}
		$user = get_current_user_id();
		foreach ( self::courses_of( $step_id ) as $id ) {
			$c = self::for_course( $id );
			if ( $c && 'publish' === get_post_status( $id ) && ( ! $user || LDAE_Progression::bypass_user() || self::enrolled( $user, $c ) ) ) {
				return $id;
			}
		}
		return $course;
	}

	/**
	 * The exam of a course.
	 *
	 * @param int $course_id Course.
	 * @return array|null
	 */
	public static function for_course( $course_id ) {
		$configs = self::configs();
		return isset( $configs[ (int) $course_id ] ) ? $configs[ (int) $course_id ] : null;
	}

	/**
	 * The exam and slot of an exam lesson in a course. The same lesson in a course without the exam
	 * is an ordinary lesson.
	 *
	 * @param int $lesson_id Lesson.
	 * @param int $course_id Course (0 = the course the lesson is being opened in).
	 * @return array|null array( config, slot ).
	 */
	public static function for_lesson( $lesson_id, $course_id = 0 ) {
		$lesson_id = (int) $lesson_id;
		if ( ! $lesson_id || ! self::configs() ) {
			return null;
		}
		$c = self::for_course( $course_id ? $course_id : self::current_course( $lesson_id ) );
		if ( ! $c ) {
			return null;
		}
		if ( $lesson_id === $c['lesson_1'] ) {
			return array( $c, 1 );
		}
		return $lesson_id === $c['lesson_2'] ? array( $c, 2 ) : null;
	}

	/**
	 * Exams whose pool contains a quiz.
	 *
	 * @param int $quiz_id Quiz.
	 * @return array[]
	 */
	public static function for_quiz( $quiz_id ) {
		$found = array();
		foreach ( self::configs() as $c ) {
			if ( in_array( (int) $quiz_id, $c['quizzes'], true ) ) {
				$found[] = $c;
			}
		}
		return $found;
	}

	/**
	 * Lesson ID of a slot.
	 *
	 * @param array $c    Config.
	 * @param int   $slot 1 or 2.
	 * @return int
	 */
	public static function lesson_of_slot( array $c, $slot ) {
		return 1 === (int) $slot ? $c['lesson_1'] : $c['lesson_2'];
	}

	// Stored data (user meta, keys include the course ID).

	/**
	 * User meta key.
	 *
	 * @param array  $c    Config.
	 * @param string $name slot1_quiz, slot2_quiz, slot1_result, slot2_result, slot2_attempts or last.
	 * @return string
	 */
	public static function meta_key( array $c, $name ) {
		return self::META_PREFIX . (int) $c['course'] . '_' . $name;
	}

	/**
	 * A stored value.
	 *
	 * @param int    $user_id Student.
	 * @param array  $c       Config.
	 * @param string $name    Key name (see meta_key()).
	 * @return mixed
	 */
	public static function get( $user_id, array $c, $name ) {
		return get_user_meta( (int) $user_id, self::meta_key( $c, $name ), true );
	}

	/**
	 * Assigned quiz of a slot (0 = none yet).
	 *
	 * @param int   $user_id Student.
	 * @param array $c       Config.
	 * @param int   $slot    1 or 2.
	 * @return int
	 */
	public static function assigned( $user_id, array $c, $slot ) {
		return absint( self::get( $user_id, $c, 'slot' . (int) $slot . '_quiz' ) );
	}

	/**
	 * Result of a slot: 'pass', 'fail' or ''.
	 *
	 * @param int   $user_id Student.
	 * @param array $c       Config.
	 * @param int   $slot    1 or 2.
	 * @return string
	 */
	public static function result( $user_id, array $c, $slot ) {
		$value = self::get( $user_id, $c, 'slot' . (int) $slot . '_result' );
		return in_array( $value, array( 'pass', 'fail' ), true ) ? $value : '';
	}

	/**
	 * Whether the student has passed the final exam (either slot).
	 *
	 * @param int   $user_id Student.
	 * @param array $c       Config.
	 * @return bool
	 */
	public static function passed( $user_id, array $c ) {
		return 'pass' === self::result( $user_id, $c, 1 ) || 'pass' === self::result( $user_id, $c, 2 );
	}

	/**
	 * Attempts used on Final Exam 2.
	 *
	 * @param int   $user_id Student.
	 * @param array $c       Config.
	 * @return int
	 */
	public static function slot2_attempts( $user_id, array $c ) {
		return absint( self::get( $user_id, $c, 'slot2_attempts' ) );
	}

	/**
	 * Whether Final Exam 2 is locked: failed, and every allowed attempt used. Never with
	 * "Attempts allowed on Final Exam 2" at 0 (unlimited).
	 *
	 * @param int   $user_id Student.
	 * @param array $c       Config.
	 * @return bool
	 */
	public static function slot2_locked( $user_id, array $c ) {
		$allowed = (int) apply_filters( 'ldae_random_final_exam_attempts', (int) $c['attempts_2'], $c['course'], (int) $user_id );
		return $allowed > 0 && 'fail' === self::result( $user_id, $c, 2 ) && self::slot2_attempts( $user_id, $c ) >= $allowed;
	}

	/**
	 * The quiz of a slot, choosing it at random and saving it on the first call. Slot 2 is chosen
	 * only after a failed slot 1, from the pool without the slot 1 quiz. Once saved it never changes
	 * (until an administrator resets it).
	 *
	 * @param int   $user_id Student.
	 * @param array $c       Config.
	 * @param int   $slot    1 or 2.
	 * @return int Quiz ID, 0 when the slot is not available yet.
	 */
	public static function ensure_assignment( $user_id, array $c, $slot ) {
		$user_id = (int) $user_id;
		$slot    = (int) $slot;
		$current = self::assigned( $user_id, $c, $slot );
		if ( $current ) {
			return $current;
		}
		$pool = $c['quizzes'];
		if ( 2 === $slot ) {
			if ( 'fail' !== self::result( $user_id, $c, 1 ) ) {
				return 0; // Slot 2 is only for students who failed slot 1.
			}
			$pool = array_values( array_diff( $pool, array( self::assigned( $user_id, $c, 1 ) ) ) );
		}
		$pool = array_values(
			array_filter(
				$pool,
				function ( $quiz_id ) {
					return 'publish' === get_post_status( $quiz_id ) && 'sfwd-quiz' === get_post_type( $quiz_id );
				}
			)
		);
		if ( ! $pool ) {
			return 0;
		}
		$choice = $pool[ random_int( 0, count( $pool ) - 1 ) ];
		$choice = absint( apply_filters( 'ldae_random_final_exam_pick', $choice, $pool, $slot, $user_id, $c['course'] ) );
		if ( ! in_array( $choice, $pool, true ) ) {
			$choice = $pool[0];
		}

		// add_user_meta( ..., unique ) never overwrites: two tabs opened at once keep one choice.
		if ( add_user_meta( $user_id, self::meta_key( $c, 'slot' . $slot . '_quiz' ), $choice, true ) ) {
			LDAE_Progression::log( $user_id, $c['course'], $choice, 'rfe_slot' . $slot . '_assigned', null );
			return $choice;
		}
		return self::assigned( $user_id, $c, $slot );
	}

	/**
	 * Clear every stored value of a student, so new exams are chosen next time. LearnDash progress
	 * (lesson completion, attempts, scores) is not changed: reset it in LearnDash if needed.
	 *
	 * @param int $user_id   Student.
	 * @param int $course_id Course (0 = every course).
	 * @return bool Whether anything was cleared.
	 */
	public static function reset( $user_id, $course_id = 0 ) {
		$user_id = (int) $user_id;
		$cleared = false;
		foreach ( self::configs() as $c ) {
			if ( $course_id && (int) $course_id !== $c['course'] ) {
				continue;
			}
			$done = false;
			foreach ( array( 'slot1_quiz', 'slot2_quiz', 'slot1_result', 'slot2_result', 'slot2_attempts', 'last' ) as $name ) {
				if ( metadata_exists( 'user', $user_id, self::meta_key( $c, $name ) ) ) {
					delete_user_meta( $user_id, self::meta_key( $c, $name ) );
					$done = true;
				}
			}
			if ( $done ) {
				LDAE_Progression::log( $user_id, $c['course'], $c['lesson_1'], 'rfe_reset_by_admin', null );
				$cleared = true;
			}
		}
		return $cleared;
	}

	// Who is affected.

	/**
	 * Whether a user is enrolled in the exam course.
	 *
	 * @param int   $user_id User.
	 * @param array $c       Config.
	 * @return bool
	 */
	public static function enrolled( $user_id, array $c ) {
		if ( ! function_exists( 'sfwd_lms_has_access' ) ) {
			return true;
		}
		return (bool) sfwd_lms_has_access( $c['course'], (int) $user_id );
	}

	// URLs.

	/**
	 * URL of an exam lesson.
	 *
	 * @param array $c    Config.
	 * @param int   $slot 1 or 2.
	 * @return string
	 */
	public static function lesson_url( array $c, $slot ) {
		return LDAE_Progression::step_url( self::lesson_of_slot( $c, $slot ), $c['course'] );
	}

	/**
	 * Lessons of a course in course builder order.
	 *
	 * @param int $course_id Course.
	 * @return int[]
	 */
	public static function course_lessons( $course_id ) {
		$lessons = array();
		if ( function_exists( 'learndash_get_course_steps' ) ) {
			$lessons = array_values( array_filter( array_map( 'absint', (array) learndash_get_course_steps( (int) $course_id, array( 'sfwd-lessons' ) ) ) ) );
		}
		if ( ! $lessons && function_exists( 'learndash_course_get_steps_by_type' ) ) {
			$lessons = array_values( array_filter( array_map( 'absint', (array) learndash_course_get_steps_by_type( (int) $course_id, 'sfwd-lessons' ) ) ) );
		}
		return $lessons;
	}

	/**
	 * Where to go after the final exam is passed: the next lesson after Final Exam 2, or the course
	 * page when there is none.
	 *
	 * @param int   $user_id Student.
	 * @param array $c       Config.
	 * @return string
	 */
	public static function after_exam_url( $user_id, array $c ) {
		$lessons = self::course_lessons( $c['course'] );
		$url     = (string) get_permalink( $c['course'] );
		$index   = array_search( $c['lesson_2'], $lessons, true );
		if ( false !== $index && isset( $lessons[ $index + 1 ] ) ) {
			$url = LDAE_Progression::step_url( $lessons[ $index + 1 ], $c['course'] );
		}
		return (string) apply_filters( 'ldae_random_final_exam_next_url', $url, $c['course'], (int) $user_id );
	}

	/**
	 * The exam lesson a student belongs on right now.
	 *
	 * @param int   $user_id Student.
	 * @param array $c       Config.
	 * @return int 1 or 2.
	 */
	private static function current_slot( $user_id, array $c ) {
		return 'fail' === self::result( $user_id, $c, 1 ) ? 2 : 1;
	}

	// Messages.

	/**
	 * Built-in text of a message (shown greyed out in the settings when a box is empty).
	 *
	 * @param string $key Message key.
	 * @return string
	 */
	public static function default_message( $key ) {
		$messages = array(
			'slot1_pass'     => __( 'Congratulations, you passed the final exam!', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'slot1_fail'     => __( 'You did not pass Final Exam 1. You will now take Final Exam 2, a different exam.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'slot2_pass'     => __( 'Congratulations, you passed the final exam!', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'slot2_fail'     => __( 'You didn\'t pass this exam, so you cannot go ahead.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'already_passed' => __( 'You already passed the final exam.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'take_exam_2'    => __( 'You did not pass Final Exam 1. Please take Final Exam 2.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_1_first'   => __( 'Please complete Final Exam 1 first.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_2_first'   => __( 'Please complete Final Exam 2 before going ahead.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_1_locked'  => __( 'Please complete Final Exam 1 before going ahead.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'exam_locked'    => __( 'You have used all your attempts at the final exam without passing, so it is locked. Please contact your instructor.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'card_title'     => __( 'Ready to begin your exam?', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'pending'        => __( 'Your exam has answers waiting to be graded. Your result will count once grading is finished.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'login'          => __( 'Please log in to take this exam.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'enroll'         => __( 'Please enroll in this course to take this exam.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'unavailable'    => __( 'This exam is not available right now. Please contact your instructor.', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);
		return isset( $messages[ $key ] ) ? $messages[ $key ] : '';
	}

	/**
	 * A message shown to students: the administrator's text from Settings > Random final exam
	 * or the built-in one. Its colours from the settings are applied where it is shown.
	 * Filter `ldae_random_final_exam_message` changes any of them.
	 *
	 * @param string     $key Message key.
	 * @param array|null $c   Config (for placeholders).
	 * @return string
	 */
	public static function message( $key, $c = null ) {
		$vars = array();
		if ( is_array( $c ) ) {
			$vars = array(
				'course'   => get_the_title( $c['course'] ),
				'exam1'    => get_the_title( $c['lesson_1'] ),
				'exam2'    => get_the_title( $c['lesson_2'] ),
				'attempts' => (string) (int) $c['attempts_2'],
			);
		}
		$message = LDAE_Progression::chain_message( 'rfe', $key, self::default_message( $key ), $vars );
		$message = (string) apply_filters( 'ldae_random_final_exam_message', $message, $key );
		LDAE_Progression::remember_message( $message, 'rfe', $key );
		return $message;
	}

	/**
	 * A notice box (same look as the quiz chain notices).
	 *
	 * @param array  $c      Config (for placeholders).
	 * @param string $key    Message key.
	 * @param string $kind   lesson (green), next or retry (red), locked (amber), info (blue).
	 * @param string $button Button label.
	 * @param string $url    Button URL.
	 * @return string
	 */
	private static function notice( array $c, $key, $kind, $button = '', $url = '' ) {
		return LDAE_Progression::notice_html( self::message( $key, $c ), $button, $url, $kind );
	}

	// Showing the exam.

	/**
	 * the_content (priority 6, before shortcodes run): add the exam to an exam lesson that does not
	 * already contain the [random_final_exam] shortcode.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function auto_insert( $content ) {
		if ( is_admin() || ! is_singular( 'sfwd-lessons' ) || (int) get_the_ID() !== (int) get_queried_object_id() ) {
			return $content;
		}
		if ( ! self::for_lesson( get_the_ID() ) || has_shortcode( (string) $content, self::SHORTCODE ) ) {
			return $content;
		}
		if ( ! apply_filters( 'ldae_random_final_exam_auto_insert', true, get_the_ID() ) ) {
			return $content;
		}
		return $content . "\n\n[" . self::SHORTCODE . ']';
	}

	/**
	 * [random_final_exam]: the exam of the current exam lesson. Optional: the exam is added to
	 * both exam lessons on its own. A `slot` attribute is ignored; the lesson decides the slot.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$found = self::for_lesson( (int) get_the_ID() );
		if ( ! $found ) {
			return current_user_can( LDAE_Settings::capability() )
				? '<p class="ldae-rfe-admin">' . esc_html__( 'Random final exam: this page is not an exam lesson. Turn on "Random final exam" in the Final Exam 1 lesson\'s sidebar box and choose the Final Exam 2 lesson and the exam quizzes.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>'
				: '';
		}
		list( $c, $slot ) = $found;

		if ( ! is_user_logged_in() ) {
			return self::notice( $c, 'login', 'info', __( 'Log in', 'quiz-answers-extender-bulk-import-for-learndash' ), wp_login_url( (string) get_permalink() ) );
		}
		if ( LDAE_Progression::bypass_user() ) {
			return self::admin_preview( $c, $slot );
		}
		$user = get_current_user_id();
		if ( ! self::enrolled( $user, $c ) ) {
			return self::notice( $c, 'enroll', 'info', __( 'Go to the course', 'quiz-answers-extender-bulk-import-for-learndash' ), (string) get_permalink( $c['course'] ) );
		}
		return '<div class="ldae-rfe ldae-rfe--slot' . (int) $slot . '">' . self::shortcode_body( $user, $c, $slot ) . '</div>';
	}

	/**
	 * What a student sees in an exam lesson.
	 *
	 * @param int   $user Student.
	 * @param array $c    Config.
	 * @param int   $slot 1 or 2.
	 * @return string
	 */
	private static function shortcode_body( $user, array $c, $slot ) {
		$r1       = self::result( $user, $c, 1 );
		$r2       = self::result( $user, $c, 2 );
		$continue = __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$arg = isset( $_GET[ self::QUERY_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::QUERY_ARG ] ) ) : '';

		if ( 'pass' === $r1 || 'pass' === $r2 ) {
			return self::notice( $c, 'already_passed', 'lesson', $continue, self::after_exam_url( $user, $c ) );
		}
		if ( 1 === $slot ) {
			if ( 'fail' === $r1 ) {
				return self::notice( $c, 'take_exam_2', 'next', __( 'Go to Final Exam 2', 'quiz-answers-extender-bulk-import-for-learndash' ), self::lesson_url( $c, 2 ) );
			}
			$notice = 'locked' === $arg ? self::notice( $c, 'exam_1_locked', 'locked' ) : '';
			return $notice . self::quiz_html( $user, $c, 1 );
		}

		// Slot 2.
		if ( 'fail' !== $r1 ) {
			return self::notice( $c, 'exam_1_first', 'info', __( 'Go to Final Exam 1', 'quiz-answers-extender-bulk-import-for-learndash' ), self::lesson_url( $c, 1 ) );
		}
		if ( self::slot2_locked( $user, $c ) ) {
			return self::notice( $c, 'exam_locked', 'locked', __( 'Back to the course', 'quiz-answers-extender-bulk-import-for-learndash' ), (string) get_permalink( $c['course'] ) );
		}
		$notice = '';
		if ( 'fail' === $r2 ) {
			$notice = self::notice( $c, 'slot2_fail', 'retry' );
		} elseif ( 'locked' === $arg ) {
			$notice = self::notice( $c, 'exam_2_first', 'locked' );
		}
		return $notice . self::quiz_html( $user, $c, 2 );
	}

	/**
	 * The assigned quiz of a slot, rendered with LearnDash's [ld_quiz] shortcode.
	 *
	 * @param int   $user Student.
	 * @param array $c    Config.
	 * @param int   $slot 1 or 2.
	 * @return string
	 */
	private static function quiz_html( $user, array $c, $slot ) {
		$quiz = self::ensure_assignment( $user, $c, $slot );
		if ( ! $quiz || 'publish' !== get_post_status( $quiz ) ) {
			return self::notice( $c, 'unavailable', 'locked' );
		}
		$shortcode = (string) apply_filters( 'ldae_random_final_exam_quiz_shortcode', '[ld_quiz quiz_id="' . $quiz . '"]', $quiz, $slot, $user );
		return '<section class="ldae-rfe__card"' . self::card_style() . ' aria-labelledby="ldae-rfe-title-' . (int) $slot . '">'
			. self::card_header( $user, $c, $slot )
			. '<div class="ldae-rfe__quiz" data-quiz="' . esc_attr( (string) $quiz ) . '">' . do_shortcode( $shortcode ) . '</div>'
			. '</section>';
	}

	/**
	 * Inline style of the exam card from its colours in the settings: text = heading,
	 * background = card, accent = top border, label and Start Quiz button. '' = built-in look.
	 *
	 * @return string
	 */
	private static function card_style() {
		$colors = LDAE_Settings::message_colors( 'rfe', 'card_title' );
		$css    = '';
		if ( ! empty( $colors['text'] ) ) {
			$css .= '--ldae-rfe-text:' . $colors['text'] . ';';
		}
		if ( ! empty( $colors['background'] ) ) {
			$css .= '--ldae-rfe-bg:' . $colors['background'] . ';';
		}
		if ( ! empty( $colors['accent'] ) ) {
			$css .= '--ldae-rfe-accent:' . $colors['accent'] . ';--ldae-rfe-accent-hover:' . $colors['accent'] . ';';
		}
		return '' !== $css ? ' style="' . esc_attr( $css ) . '"' : '';
	}

	/**
	 * Lesson name and heading above the quiz. Hidden by CSS once
	 * the quiz has started.
	 *
	 * @param int   $user Student.
	 * @param array $c    Config.
	 * @param int   $slot 1 or 2.
	 * @return string
	 */
	private static function card_header( $user, array $c, $slot ) {
		$title = self::message( 'card_title', $c );
		return '<div class="ldae-rfe__intro"><p class="ldae-rfe__eyebrow">' . esc_html( get_the_title( self::lesson_of_slot( $c, $slot ) ) ) . '</p>'
			. '<h2 class="ldae-rfe__title" id="ldae-rfe-title-' . (int) $slot . '">' . esc_html( $title ) . '</h2></div>';
	}

	/**
	 * What administrators see in an exam lesson (they are never assigned a quiz).
	 *
	 * @param array $c    Config.
	 * @param int   $slot 1 or 2.
	 * @return string
	 */
	private static function admin_preview( array $c, $slot ) {
		$items = '';
		foreach ( $c['quizzes'] as $quiz ) {
			$items .= '<li><a href="' . esc_url( (string) get_permalink( $quiz ) ) . '">' . esc_html( get_the_title( $quiz ) ) . '</a>' . ( 'publish' === get_post_status( $quiz ) ? '' : ' (' . esc_html__( 'not published', 'quiz-answers-extender-bulk-import-for-learndash' ) . ')' ) . '</li>';
		}
		$text = 1 === $slot
			? __( 'Students get one of these quizzes at random here. One attempt: a pass completes both exam lessons, a fail completes this lesson and sends them to Final Exam 2.', 'quiz-answers-extender-bulk-import-for-learndash' )
			: __( 'Students who failed Final Exam 1 get another of these quizzes at random here (never their Final Exam 1 quiz) and can retake it until they pass. Steps after this lesson stay locked until then.', 'quiz-answers-extender-bulk-import-for-learndash' );
		return '<div class="ldae-rfe-admin"><p><strong>' . esc_html__( 'Random final exam (administrator view)', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</strong></p><p>' . esc_html( $text ) . '</p><ul>' . $items . '</ul><p>' . esc_html__( 'To see the exam as a student, log in with a test student account.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p></div>';
	}

	// Attempts.

	/**
	 * LearnDash `learndash_quiz_completed` (and `learndash_quiz_submitted`): record the result of an
	 * exam attempt and the message and URL for the results screen. Lessons are completed at the
	 * end of the request (shutdown), after LearnDash has saved the attempt.
	 *
	 * @param array        $quiz_data LearnDash quiz data.
	 * @param WP_User|null $user      Student.
	 */
	public static function on_quiz_completed( $quiz_data, $user = null ) {
		if ( ! is_array( $quiz_data ) ) {
			return;
		}
		$quiz_id = LDAE_Progression::id_of( isset( $quiz_data['quiz'] ) ? $quiz_data['quiz'] : 0 );
		$configs = $quiz_id ? self::for_quiz( $quiz_id ) : array();
		if ( ! $configs ) {
			return;
		}
		$user_id = ( $user instanceof WP_User ) ? (int) $user->ID : get_current_user_id();
		if ( ! $user_id || LDAE_Progression::bypass_user( $user_id ) ) {
			return;
		}
		$ref = ! empty( $quiz_data['statistic_ref_id'] ) ? absint( $quiz_data['statistic_ref_id'] ) : 0;
		$at  = ! empty( $quiz_data['time'] ) ? absint( $quiz_data['time'] ) : time();
		$key = $user_id . ':' . $quiz_id . ':' . ( $ref ? 'r' . $ref : 't' . $at );
		if ( isset( self::$seen[ $key ] ) ) {
			return; // Already handled through the other hook.
		}
		self::$seen[ $key ] = true;

		$pass       = ! empty( $quiz_data['pass'] );
		$percentage = isset( $quiz_data['percentage'] ) && is_numeric( $quiz_data['percentage'] ) ? (float) $quiz_data['percentage'] : null;

		// An attempt made in another course that uses the same quiz never counts here.
		$course  = LDAE_Progression::id_of( isset( $quiz_data['course'] ) ? $quiz_data['course'] : 0 );
		$configs = self::exams_of_attempt( $configs, $quiz_id, $course );
		if ( ! $configs ) {
			return;
		}

		// Which exam and slot does this attempt belong to?
		$c    = null;
		$slot = 0;
		foreach ( $configs as $config ) {
			if ( $quiz_id === self::assigned( $user_id, $config, 1 ) && '' === self::result( $user_id, $config, 1 ) ) {
				$c    = $config;
				$slot = 1;
				break;
			}
			if ( $quiz_id === self::assigned( $user_id, $config, 2 ) && 'fail' === self::result( $user_id, $config, 1 ) && 'pass' !== self::result( $user_id, $config, 2 ) && ! self::slot2_locked( $user_id, $config ) ) {
				$c    = $config;
				$slot = 2;
				break;
			}
		}
		if ( ! $c ) {
			LDAE_Progression::log( $user_id, $configs[0]['course'], $quiz_id, 'rfe_attempt_ignored', $percentage );
			return; // Not the student's open exam: LearnDash records it as usual, nothing else happens.
		}
		$last = self::get( $user_id, $c, 'last' );
		if ( is_array( $last ) && isset( $last['attempt'] ) && $last['attempt'] === $key ) {
			return; // Duplicate submission.
		}

		if ( self::awaiting_grading( $quiz_data ) ) {
			self::save_last( $user_id, $c, $slot, $quiz_id, 'pending', '', $key );
			LDAE_Progression::log( $user_id, $c['course'], $quiz_id, 'rfe_attempt_pending', $percentage );
			return;
		}

		update_user_meta( $user_id, self::meta_key( $c, 'slot' . $slot . '_result' ), $pass ? 'pass' : 'fail' );
		if ( 2 === $slot ) {
			update_user_meta( $user_id, self::meta_key( $c, 'slot2_attempts' ), absint( self::get( $user_id, $c, 'slot2_attempts' ) ) + 1 );
		}
		$url     = $pass ? self::after_exam_url( $user_id, $c ) : self::lesson_url( $c, 2 );
		$outcome = 'slot' . $slot . '_' . ( $pass ? 'pass' : 'fail' );
		if ( 'slot2_fail' === $outcome && self::slot2_locked( $user_id, $c ) ) {
			$outcome = 'slot2_locked'; // Last allowed attempt failed.
			$url     = (string) get_permalink( $c['course'] );
		}
		self::save_last( $user_id, $c, $slot, $quiz_id, $outcome, $url, $key );
		LDAE_Progression::log( $user_id, $c['course'], $quiz_id, 'rfe_' . $outcome, $percentage );

		self::$queue[] = array(
			'user'    => $user_id,
			'config'  => $c,
			'outcome' => $outcome,
		);
		if ( 1 === count( self::$queue ) ) {
			add_action( 'shutdown', array( __CLASS__, 'process_queue' ) );
		}
	}

	/**
	 * The exams an attempt can belong to, best match first (1.0.42): the exam whose lesson the quiz
	 * was submitted from, then the exam of the attempt's course, then exams without a sign against
	 * them. Left out: every exam when the attempt was made in a published course that really contains
	 * the quiz and is not the exam's course.
	 *
	 * @param array[] $configs Exams with this quiz in their pool.
	 * @param int     $quiz_id Quiz.
	 * @param int     $course  Course LearnDash recorded for the attempt (0 = none).
	 * @return array[]
	 */
	private static function exams_of_attempt( array $configs, $quiz_id, $course ) {
		$path  = untrailingslashit( (string) wp_parse_url( (string) wp_get_raw_referer(), PHP_URL_PATH ) );
		$other = $course && 'publish' === get_post_status( $course ) && in_array( (int) $course, self::courses_of( $quiz_id ), true );
		$rank  = array(
			0 => array(),
			1 => array(),
			2 => array(),
		);
		foreach ( $configs as $c ) {
			$from_lesson = false;
			foreach ( array( 1, 2 ) as $slot ) {
				$lesson_path = untrailingslashit( (string) wp_parse_url( self::lesson_url( $c, $slot ), PHP_URL_PATH ) );
				$from_lesson = $from_lesson || ( '' !== $path && $path === $lesson_path );
			}
			if ( $from_lesson ) {
				$rank[0][] = $c;
			} elseif ( (int) $course === $c['course'] ) {
				$rank[1][] = $c;
			} elseif ( ! $other ) {
				$rank[2][] = $c;
			}
		}
		return array_merge( $rank[0], $rank[1], $rank[2] );
	}

	/**
	 * Whether an attempt has essay answers waiting to be graded.
	 *
	 * @param array $quiz_data LearnDash quiz data.
	 * @return bool
	 */
	private static function awaiting_grading( array $quiz_data ) {
		if ( empty( $quiz_data['has_graded'] ) || empty( $quiz_data['graded'] ) || ! is_array( $quiz_data['graded'] ) ) {
			return false;
		}
		foreach ( $quiz_data['graded'] as $graded ) {
			if ( is_array( $graded ) && isset( $graded['status'] ) && 'graded' !== $graded['status'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Save what the results screen shows for the latest attempt.
	 *
	 * @param int    $user_id Student.
	 * @param array  $c       Config.
	 * @param int    $slot    1 or 2.
	 * @param int    $quiz_id Quiz.
	 * @param string $outcome slot1_pass, slot1_fail, slot2_pass, slot2_fail or pending.
	 * @param string $url     Where to go next.
	 * @param string $attempt Attempt key.
	 */
	private static function save_last( $user_id, array $c, $slot, $quiz_id, $outcome, $url, $attempt ) {
		update_user_meta(
			(int) $user_id,
			self::meta_key( $c, 'last' ),
			array(
				'slot'    => (int) $slot,
				'quiz'    => (int) $quiz_id,
				'outcome' => (string) $outcome,
				'url'     => esc_url_raw( (string) $url ),
				'attempt' => (string) $attempt,
				'time'    => time(),
			)
		);
	}

	/**
	 * Complete the exam lessons for queued attempts (shutdown).
	 */
	public static function process_queue() {
		$queue       = self::$queue;
		self::$queue = array();
		foreach ( $queue as $item ) {
			$c = $item['config'];
			switch ( $item['outcome'] ) {
				case 'slot1_pass':
					self::complete_lesson( $item['user'], $c, $c['lesson_1'] );
					self::complete_lesson( $item['user'], $c, $c['lesson_2'] ); // Final Exam 2 is skipped.
					break;
				case 'slot1_fail':
					self::complete_lesson( $item['user'], $c, $c['lesson_1'] ); // Opens Final Exam 2 under Linear progression.
					break;
				case 'slot2_pass':
					self::complete_lesson( $item['user'], $c, $c['lesson_2'] );
					break;
			}
		}
	}

	/**
	 * Complete an exam lesson for a student (LearnDash's lesson completion, through
	 * LDAE_Progression::maybe_complete_lesson(), which falls back to the administrator progress
	 * update with the full course record when only a lesson timer or video rule blocks it).
	 *
	 * @param int   $user_id   Student.
	 * @param array $c         Config.
	 * @param int   $lesson_id Lesson.
	 * @return string Result of maybe_complete_lesson().
	 */
	public static function complete_lesson( $user_id, array $c, $lesson_id ) {
		self::$completing = true;
		$result           = LDAE_Progression::maybe_complete_lesson( (int) $user_id, $c['course'], (int) $lesson_id );
		self::$completing = false;
		$event            = in_array( $result, array( 'completed', 'completed_forced', 'already_complete' ), true ) ? 'rfe_lesson_completed' : 'rfe_lesson_not_completed';
		LDAE_Progression::log( (int) $user_id, $c['course'], (int) $lesson_id, $event, null );
		return $result;
	}

	// Results screen.

	/**
	 * AJAX: what to show on the results screen after the latest exam attempt. Answered from the
	 * values saved by on_quiz_completed(); used by assets/js/progression.js.
	 */
	public static function ajax_status() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'bad_nonce' ), 403 );
		}
		$none    = array( 'action' => 'none' );
		$user_id = get_current_user_id();
		$quiz_id = isset( $_POST['quiz_post_id'] ) ? absint( wp_unslash( $_POST['quiz_post_id'] ) ) : 0;
		$course  = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;
		$c       = $course ? self::for_course( $course ) : null;
		if ( ! $user_id || ! $c || ! in_array( $quiz_id, $c['quizzes'], true ) || LDAE_Progression::bypass_user() ) {
			wp_send_json_success( $none );
		}
		$last = self::get( $user_id, $c, 'last' );
		if ( ! is_array( $last ) || empty( $last['quiz'] ) || (int) $last['quiz'] !== $quiz_id || empty( $last['time'] ) || time() - (int) $last['time'] > LDAE_Progression::STATUS_WINDOW ) {
			wp_send_json_success( $none );
		}
		$url       = ! empty( $last['url'] ) ? (string) $last['url'] : '';
		$countdown = (int) apply_filters( 'ldae_random_final_exam_countdown', absint( LDAE_Settings::get( LDAE_Settings::RFE_COUNTDOWN ) ) ); // 0 = no automatic move (default).

		switch ( isset( $last['outcome'] ) ? $last['outcome'] : '' ) {
			case 'slot1_pass':
			case 'slot2_pass':
				$data = array(
					'action'       => 'lesson',
					'message'      => self::message( $last['outcome'], $c ),
					'label'        => __( 'Continue', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => $url,
					'continue_url' => $url,
					'countdown'    => $countdown,
					'no_restart'   => true,
				);
				break;
			case 'slot1_fail':
				$data = array(
					'action'       => 'next',
					'message'      => self::message( 'slot1_fail', $c ),
					'label'        => __( 'Go to Final Exam 2', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'          => $url,
					'continue_url' => $url,
					'countdown'    => $countdown,
					'no_restart'   => true,
				);
				break;
			case 'slot2_fail':
				$data = array(
					'action'     => 'retry',
					'message'    => self::message( 'slot2_fail', $c ),
					'label'      => __( 'Retake the exam', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'        => $url,
					'no_restart' => true,
				);
				break;
			case 'slot2_locked':
				$data = array(
					'action'     => 'locked',
					'message'    => self::message( 'exam_locked', $c ),
					'label'      => __( 'Back to the course', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'        => $url,
					'no_restart' => true,
				);
				break;
			case 'pending':
				$data = array(
					'action'     => 'locked',
					'message'    => self::message( 'pending', $c ),
					'no_restart' => true,
				);
				break;
			default:
				$data = $none;
		}
		wp_send_json_success( LDAE_Progression::with_message_colors( $data ) );
	}

	/**
	 * Front-end assets on the two exam lessons: notice styles, the results-screen script for the
	 * assigned quiz, and CSS that hides LearnDash's Mark Complete, Restart Quiz and Continue buttons.
	 */
	public static function enqueue() {
		if ( ! is_singular( 'sfwd-lessons' ) ) {
			return;
		}
		$found = self::for_lesson( get_queried_object_id() );
		if ( ! $found ) {
			return;
		}
		list( $c, $slot ) = $found;
		wp_enqueue_style( 'ldae-frontend', LDAE_URL . 'assets/css/frontend.css', array(), ldae_asset_version( 'assets/css/frontend.css' ) );
		wp_add_inline_style(
			'ldae-frontend',
			'.learndash_mark_complete_button,#learndash_mark_complete_button,form.sfwd-mark-complete,'
			. '.ldae-rfe input[name="restartQuiz"],.ldae-rfe #quiz_continue_link,.ldae-rfe .quiz_continue_link{display:none!important}'
			. '.ldae-rfe-admin{padding:12px 16px;border:1px dashed #98a2b3;border-radius:6px;background:#f9fafb}'
		);
		if ( ! is_user_logged_in() || LDAE_Progression::bypass_user() ) {
			return;
		}
		$user = get_current_user_id();
		$quiz = self::assigned( $user, $c, $slot );
		if ( ! $quiz ) {
			return;
		}
		wp_enqueue_script( 'ldae-progression', LDAE_URL . 'assets/js/progression.js', array( 'jquery' ), ldae_asset_version( 'assets/js/progression.js' ), true );
		wp_localize_script(
			'ldae-progression',
			'LDAE_Progress',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( self::NONCE ),
				'quizId'       => (int) $quiz,
				'courseId'     => (int) $c['course'],
				'statusAction' => self::STATUS_ACTION,
				'i18n'         => array(
					/* translators: %d: seconds */
					'countdown' => __( 'Moving on in %d seconds...', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'stopped'   => __( 'Automatic move stopped. Continue when you are ready.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
			)
		);
		self::enqueue_nav_lock( $c, $slot );
	}

	/**
	 * The script that disables LearnDash's "Previous Lesson" and "Next Lesson" buttons while the exam
	 * is being taken (1.0.43): from the click on "Start Quiz" until the results are shown. It only
	 * changes the page in the student's browser; what a student may open is still decided by gate().
	 *
	 * @param array $c    Config.
	 * @param int   $slot 1 or 2.
	 */
	private static function enqueue_nav_lock( array $c, $slot ) {
		if ( ! apply_filters( 'ldae_random_final_exam_lock_navigation', true, $c['course'], $slot ) ) {
			return;
		}
		// The lessons before and after this one, for themes with their own button markup.
		$urls    = array();
		$lessons = self::course_lessons( $c['course'] );
		$index   = array_search( (int) self::lesson_of_slot( $c, $slot ), $lessons, true );
		if ( false !== $index ) {
			foreach ( array( $index - 1, $index + 1 ) as $i ) {
				if ( isset( $lessons[ $i ] ) ) {
					$urls[] = (string) LDAE_Progression::step_url( $lessons[ $i ], $c['course'] );
				}
			}
		}
		// LearnDash 3.0 theme (page and Focus Mode header), then its newer "modern" templates.
		$selectors = array(
			'.ld-content-actions .ld-content-action a.ld-button',
			'.learndash-wrapper a.ld-button:has(.ld-icon-arrow-left)',
			'.learndash-wrapper a.ld-button:has(.ld-icon-arrow-right)',
			'a.ld-navigation__previous-link',
			'a.ld-navigation__next-link',
		);
		wp_enqueue_script( 'ldae-random-final-exam', LDAE_URL . 'assets/js/random-final-exam.js', array( 'jquery' ), ldae_asset_version( 'assets/js/random-final-exam.js' ), true );
		wp_localize_script(
			'ldae-random-final-exam',
			'LDAE_Exam_Nav',
			array(
				'selectors' => implode( ', ', $selectors ),
				'urls'      => array_values( array_filter( $urls ) ),
				'title'     => __( 'Finish your exam first.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			)
		);
	}

	// Access.

	/**
	 * template_redirect:
	 * - Exam lessons: choose the slot's quiz on the first visit; never cached.
	 * - Exam quiz pages: students are sent to their exam lesson (administrators are not). Not when
	 *   the quiz is opened in another course that uses it (1.0.42).
	 * - Until the final exam is passed, every lesson, topic and quiz after Final Exam 2 redirects to
	 *   the exam lesson the student belongs on (filter `ldae_random_final_exam_lock_following`).
	 */
	public static function gate() {
		if ( ! self::configs() || ! is_singular( array( 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz' ) ) ) {
			return;
		}
		if ( is_user_logged_in() && LDAE_Progression::bypass_user() ) {
			return; // Administrators are never redirected.
		}
		$step = (int) get_queried_object_id();
		$user = get_current_user_id();

		// Direct access to an exam quiz.
		$quiz_configs = 'sfwd-quiz' === get_post_type( $step ) ? self::for_quiz_page( $step ) : array();
		if ( $quiz_configs ) {
			$c = $quiz_configs[0];
			foreach ( $quiz_configs as $config ) {
				if ( $user && ( self::assigned( $user, $config, 1 ) === $step || self::assigned( $user, $config, 2 ) === $step ) ) {
					$c = $config;
					break;
				}
			}
			nocache_headers();
			wp_safe_redirect( self::lesson_url( $c, $user ? self::current_slot( $user, $c ) : 1 ) );
			exit;
		}

		if ( ! $user ) {
			return;
		}

		// An exam lesson.
		$found = self::for_lesson( $step );
		if ( $found ) {
			nocache_headers();
			if ( self::enrolled( $user, $found[0] ) ) {
				self::ensure_assignment( $user, $found[0], $found[1] ); // Saved now, so a refresh never changes it.
			}
			return;
		}

		// Steps after Final Exam 2.
		$c = self::for_course( self::current_course( $step ) );
		if ( ! $c || self::passed( $user, $c ) || ! self::enrolled( $user, $c ) || ! self::is_after_exam( $step, $c ) ) {
			return;
		}
		if ( ! apply_filters( 'ldae_random_final_exam_lock_following', true, $step, $user ) ) {
			return;
		}
		nocache_headers();
		wp_safe_redirect( add_query_arg( self::QUERY_ARG, 'locked', self::lesson_url( $c, self::current_slot( $user, $c ) ) ) );
		exit;
	}

	/**
	 * Exams a quiz page belongs to (1.0.42): the exam of the course the quiz is opened in; every exam
	 * with the quiz when it is opened as a standalone quiz (or through an unpublished course); none
	 * when it is opened in another course that really contains it.
	 *
	 * @param int $quiz_id Quiz.
	 * @return array[]
	 */
	private static function for_quiz_page( $quiz_id ) {
		$configs = self::for_quiz( $quiz_id );
		if ( ! $configs ) {
			return array();
		}
		$course = self::current_course( $quiz_id );
		foreach ( $configs as $c ) {
			if ( $c['course'] === $course ) {
				return array( $c );
			}
		}
		$other = $course && 'publish' === get_post_status( $course ) && in_array( $course, self::courses_of( $quiz_id ), true );
		return $other ? array() : $configs;
	}

	/**
	 * Whether a lesson, topic or quiz of the exam course comes after Final Exam 2 in course order.
	 *
	 * @param int   $step_id Step.
	 * @param array $c       Config.
	 * @return bool
	 */
	public static function is_after_exam( $step_id, array $c ) {
		$steps = array();
		if ( function_exists( 'learndash_course_get_linear_step_ids' ) ) {
			$steps = array_values( array_map( 'absint', (array) learndash_course_get_linear_step_ids( $c['course'], get_current_user_id() ) ) );
		} elseif ( function_exists( 'learndash_get_course_steps' ) ) {
			$steps = array_values( array_map( 'absint', (array) learndash_get_course_steps( $c['course'] ) ) );
		}
		$exam = array_search( $c['lesson_2'], $steps, true );
		if ( false === $exam ) {
			return false;
		}
		$index = array_search( (int) $step_id, $steps, true );
		if ( false !== $index ) {
			return $index > $exam;
		}
		// Not in the list (for example a quiz when only lessons and topics were listed): use its parent.
		if ( function_exists( 'learndash_course_get_single_parent_step' ) ) {
			$parent = absint( learndash_course_get_single_parent_step( $c['course'], (int) $step_id ) );
			if ( $parent && $parent !== (int) $step_id ) {
				$index = array_search( $parent, $steps, true );
				return false !== $index && $index > $exam;
			}
			// A quiz placed directly in the course comes after every lesson.
			return 'sfwd-quiz' === get_post_type( $step_id );
		}
		return false;
	}

	/**
	 * LearnDash `learndash_mark_complete` filter: no Mark Complete button on the exam lessons (the
	 * plugin completes them).
	 *
	 * @param string       $html Button HTML.
	 * @param WP_Post|null $post Step.
	 * @return string
	 */
	public static function hide_mark_complete( $html, $post = null ) {
		$post_id = ( $post instanceof WP_Post ) ? (int) $post->ID : (int) get_the_ID();
		return self::for_lesson( $post_id ) ? '' : $html;
	}

	/**
	 * LearnDash `learndash_process_mark_complete` filter: students can't complete an exam lesson
	 * themselves (for example with a hand-made Mark Complete form); only this class does.
	 *
	 * @param bool         $process Whether LearnDash may complete the step.
	 * @param WP_Post|null $post    Step.
	 * @param WP_User|null $user    Student.
	 * @return bool
	 */
	public static function block_mark_complete( $process, $post = null, $user = null ) {
		if ( ! $process || self::$completing || ! ( $post instanceof WP_Post ) ) {
			return $process;
		}
		// The course named in the form is the one LearnDash completes the lesson in, so check it too.
		// phpcs:ignore WordPress.Security.NonceVerification -- only compared with course IDs.
		$posted = isset( $_POST['course_id'] ) && is_scalar( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		if ( ! self::for_lesson( $post->ID ) && ! ( $posted && self::for_lesson( $post->ID, $posted ) ) ) {
			return $process;
		}
		if ( LDAE_Progression::is_internal() || LDAE_Progression::bypass_user() ) {
			return $process; // An administrator, or the plugin's own completion.
		}
		return false;
	}

	// Lesson box.

	/**
	 * Add the "Random final exam" box to the lesson edit screen.
	 */
	public static function add_lesson_box() {
		add_meta_box(
			'ldae-random-final-exam',
			__( 'Random final exam', 'quiz-answers-extender-bulk-import-for-learndash' ),
			array( __CLASS__, 'render_lesson_box' ),
			'sfwd-lessons',
			'side',
			'default'
		);
	}

	/**
	 * Admin notice on the LearnDash and Plugins screens: an exam is set up for an unpublished course
	 * while the published courses with the same lesson have no exam. Students of a published
	 * course would see no exam there.
	 */
	public static function unpublished_course_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ( 'plugins' !== $screen->id && 0 !== strpos( (string) $screen->post_type, 'sfwd-' ) ) || ! current_user_can( LDAE_Settings::capability() ) ) {
			return;
		}
		foreach ( self::configs() as $c ) {
			if ( 'lesson' !== $c['source'] || 'publish' === get_post_status( $c['course'] ) ) {
				continue;
			}
			$live = array();
			foreach ( self::courses_of( $c['lesson_1'] ) as $id ) {
				if ( 'publish' === get_post_status( $id ) ) {
					$live[] = $id;
				}
			}
			if ( array_intersect( $live, array_keys( self::setups( $c['lesson_1'] ) ) ) ) {
				continue; // Set up for a published course already: the others are off on purpose.
			}
			foreach ( $live as $id ) {
				if ( self::for_course( $id ) ) {
					continue;
				}
				echo '<div class="notice notice-warning"><p>' . esc_html(
					sprintf(
						/* translators: 1: lesson title, 2: unpublished course, 3: published course */
						__( 'Random final exam: "%1$s" has its exam set up for the unpublished course "%2$s", but the lesson is also in "%3$s", where no exam is set up.', 'quiz-answers-extender-bulk-import-for-learndash' ),
						get_the_title( $c['lesson_1'] ),
						get_the_title( $c['course'] ),
						get_the_title( $id )
					)
				) . ' <a href="' . esc_url( add_query_arg( 'course_id', $id, (string) get_edit_post_link( $c['lesson_1'], 'raw' ) ) ) . '">' . esc_html__( 'Set up the exam for this course', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</a></p></div>';
			}
		}
	}

	/**
	 * The course the lesson box is about: the course named in the edit screen's URL (LearnDash adds
	 * it when a lesson is opened from a course), else a course that already has an exam on this lesson,
	 * else the first published course with this lesson, else any course with it.
	 *
	 * @param int $lesson Lesson.
	 * @return int
	 */
	private static function box_course( $lesson ) {
		$courses = self::courses_of( $lesson );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses what is shown; saving checks the nonce.
		$asked = isset( $_GET['course_id'] ) && is_scalar( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0;
		if ( $asked && in_array( $asked, $courses, true ) ) {
			return $asked;
		}
		$live = array();
		foreach ( $courses as $id ) {
			if ( 'publish' === get_post_status( $id ) ) {
				$live[] = $id;
			}
		}
		$ordered = array_merge( $live, array_diff( $courses, $live ) );
		foreach ( $ordered as $id ) {
			$current = self::for_course( $id );
			if ( isset( self::setups( $lesson )[ $id ] ) || ( $current && $current['lesson_2'] === (int) $lesson ) ) {
				return $id;
			}
		}
		return $ordered ? (int) reset( $ordered ) : LDAE_Progression::primary_course( $lesson );
	}

	/**
	 * Name of a course for the lesson box, marked when it isn't published.
	 *
	 * @param int $course Course.
	 * @return string Plain text.
	 */
	private static function course_label( $course ) {
		return get_the_title( $course ) . ( 'publish' === get_post_status( $course ) ? '' : ' (' . __( 'not published', 'quiz-answers-extender-bulk-import-for-learndash' ) . ')' );
	}

	/**
	 * Top of the lesson box: the course these settings are for, and links to the settings of the
	 * other courses this lesson is in.
	 *
	 * @param int $lesson Lesson.
	 * @param int $course Course of the box.
	 */
	private static function render_box_course( $lesson, $course ) {
		echo '<p class="ldae-rfe-course"><strong>' . esc_html__( 'Course:', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</strong> ' . esc_html( self::course_label( $course ) ) . '<br /><span class="description">' . esc_html__( 'These settings are used only in this course.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span></p>';
		$others = array_diff( self::courses_of( $lesson ), array( (int) $course ) );
		if ( ! $others ) {
			return;
		}
		$setups = self::setups( $lesson );
		echo '<p class="ldae-chain-box__heading">' . esc_html__( 'This lesson is also in:', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p><ul class="ldae-chain-box__list">';
		foreach ( $others as $id ) {
			$c     = self::for_course( $id );
			$is_on = isset( $setups[ $id ] ) || ( $c && in_array( (int) $lesson, array( $c['lesson_1'], $c['lesson_2'] ), true ) );
			echo '<li><a href="' . esc_url( add_query_arg( 'course_id', (int) $id, (string) get_edit_post_link( $lesson, 'raw' ) ) ) . '">' . esc_html( self::course_label( $id ) ) . '</a>: '
				. ( $is_on ? esc_html__( 'exam on', 'quiz-answers-extender-bulk-import-for-learndash' ) : esc_html__( 'exam off', 'quiz-answers-extender-bulk-import-for-learndash' ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Render the lesson box. On a Final Exam 2 lesson it only shows where the exam is set up.
	 *
	 * @param WP_Post $post Lesson.
	 */
	public static function render_lesson_box( $post ) {
		$lesson = (int) $post->ID;
		$course = self::box_course( $lesson );

		// This lesson is the Final Exam 2 of another lesson's exam in this course.
		foreach ( self::indexed_lessons() as $other ) {
			$setups = self::setups( $other );
			if ( $other !== $lesson && $course && isset( $setups[ $course ] ) && $setups[ $course ]['lesson_2'] === $lesson ) {
				echo '<div class="ldae-chain-box">';
				self::render_box_course( $lesson, $course );
				echo '<p>' . wp_kses(
					sprintf(
						/* translators: %s: link to the Final Exam 1 lesson */
						__( 'This lesson is <strong>Final Exam 2</strong> of the random final exam set up in %s.', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'<a href="' . esc_url( add_query_arg( 'course_id', $course, (string) get_edit_post_link( $other, 'raw' ) ) ) . '">' . esc_html( get_the_title( $other ) ) . '</a>'
					),
					array(
						'strong' => array(),
						'a'      => array( 'href' => array() ),
					)
				) . '</p><p class="description">' . esc_html__( 'Change the exam there. Leave this lesson empty in the course builder; the exam appears in it on its own.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p></div>';
				return;
			}
		}

		wp_nonce_field( self::BOX_NONCE, self::BOX_NONCE );
		$setups  = self::setups( $lesson );
		$on      = $course && isset( $setups[ $course ] );
		$setup   = $on ? $setups[ $course ] : array();
		$lessons = $course ? self::course_lessons( $course ) : array();
		$pos     = array_search( $lesson, $lessons, true );
		$chosen2 = ! empty( $setup['lesson_2'] ) ? absint( $setup['lesson_2'] ) : ( false !== $pos && isset( $lessons[ $pos + 1 ] ) ? $lessons[ $pos + 1 ] : 0 );
		$picked  = isset( $setup['quizzes'] ) ? array_map( 'absint', (array) $setup['quizzes'] ) : array();

		echo '<div class="ldae-chain-box">';
		if ( $course ) {
			self::render_box_course( $lesson, $course );
		}
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '[course]" value="' . (int) $course . '" />';
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '[on]" value="0" />';
		echo '<label class="ldae-toggle">';
		echo '<input type="checkbox" class="ldae-toggle__input" id="ldae-rfe-on" name="' . esc_attr( self::FIELD ) . '[on]" value="1" role="switch"' . ( $on ? ' checked="checked"' : '' ) . ' />';
		echo '<span class="ldae-toggle__track" aria-hidden="true"><span class="ldae-toggle__thumb"></span></span>';
		echo '<span class="ldae-chain-box__label">' . esc_html__( 'This lesson is Final Exam 1 of a random final exam', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
		echo '</label>';
		echo '<p class="description">' . esc_html__( 'Students get one of the quizzes below at random, with one attempt. Pass: this lesson and Final Exam 2 are completed and they move on. Fail: they move to Final Exam 2 and get a different quiz, which they can retake until they pass; the steps after it stay locked until then.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';

		if ( ! $course ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'Add this lesson to a course in the course builder first.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p></div>';
			return;
		}

		// Final Exam 2 lesson.
		echo '<p class="ldae-chain-box__heading"><label for="ldae-rfe-lesson-2">' . esc_html__( 'Final Exam 2 lesson', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</label></p>';
		echo '<select id="ldae-rfe-lesson-2" name="' . esc_attr( self::FIELD ) . '[lesson_2]" style="width:100%">';
		echo '<option value="0">' . esc_html__( 'Choose a lesson', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</option>';
		foreach ( $lessons as $id ) {
			if ( $id !== $lesson ) {
				echo '<option value="' . (int) $id . '"' . selected( $chosen2, $id, false ) . '>' . esc_html( get_the_title( $id ) ) . '</option>';
			}
		}
		echo '</select>';

		// Exam quizzes.
		$quizzes = get_posts(
			array(
				'post_type'      => 'sfwd-quiz',
				'post_status'    => array( 'publish', 'draft', 'private', 'pending', 'future' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		echo '<p class="ldae-chain-box__heading">' . esc_html__( 'Exam quizzes (tick at least two)', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		if ( count( $quizzes ) > 8 ) {
			echo '<input type="search" class="ldae-rfe-filter" placeholder="' . esc_attr__( 'Filter quizzes', 'quiz-answers-extender-bulk-import-for-learndash' ) . '" style="width:100%;margin-bottom:6px" oninput="var t=this.value.toLowerCase();this.nextElementSibling.querySelectorAll(\'label\').forEach(function(l){l.style.display=l.textContent.toLowerCase().indexOf(t)>-1?\'\':\'none\';});" />';
		}
		echo '<div class="ldae-rfe-quizzes" style="max-height:220px;overflow:auto;border:1px solid #dcdcde;padding:6px 8px;background:#fff">';
		$in_course = array();
		foreach ( $quizzes as $quiz ) {
			$quiz     = (int) $quiz;
			$course_q = array_map( array( __CLASS__, 'course_label' ), self::courses_of( $quiz ) );
			if ( in_array( $quiz, $picked, true ) && $course_q ) {
				$in_course[] = $quiz;
			}
			$status = get_post_status( $quiz );
			echo '<label style="display:block;margin:3px 0"><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[quizzes][]" value="' . (int) $quiz . '"' . checked( in_array( $quiz, $picked, true ), true, false ) . ' /> ' . esc_html( get_the_title( $quiz ) )
				. ( 'publish' !== $status ? ' <em>(' . esc_html__( 'not published', 'quiz-answers-extender-bulk-import-for-learndash' ) . ')</em>' : '' )
				. ( $course_q ? ' <em>(' . esc_html__( 'in a course:', 'quiz-answers-extender-bulk-import-for-learndash' ) . ' ' . esc_html( implode( ', ', $course_q ) ) . ')</em>' : '' )
				. '</label>';
		}
		if ( ! $quizzes ) {
			echo '<p>' . esc_html__( 'No quizzes yet. Create the exam quizzes first (they don\'t need to be in the course builder).', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		echo '</div>';

		// Attempts allowed on Final Exam 2.
		$attempts_2 = isset( $setup['attempts_2'] ) ? absint( $setup['attempts_2'] ) : 0;
		echo '<p class="ldae-chain-box__heading"><label for="ldae-rfe-attempts-2">' . esc_html__( 'Attempts allowed on Final Exam 2', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</label></p>';
		echo '<input type="number" id="ldae-rfe-attempts-2" name="' . esc_attr( self::FIELD ) . '[attempts_2]" value="' . (int) $attempts_2 . '" min="0" max="100" step="1" class="small-text" />';
		echo '<p class="description">' . esc_html__( '0 = unlimited retakes until passed. 1 = one try only: if it is failed, the exam locks until you reset the student on their profile.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';

		// Checks.
		if ( $on ) {
			$notes = array();
			if ( 'publish' !== get_post_status( $course ) ) {
				$notes[] = __( 'This course is not published, so students can\'t take the exam in it.', 'quiz-answers-extender-bulk-import-for-learndash' );
			}
			if ( count( $picked ) < 2 ) {
				$notes[] = __( 'Tick at least two quizzes. The exam is not shown to students until then.', 'quiz-answers-extender-bulk-import-for-learndash' );
			}
			if ( ! $chosen2 || empty( $setup['lesson_2'] ) ) {
				$notes[] = __( 'Choose the Final Exam 2 lesson. The exam is not shown to students until then.', 'quiz-answers-extender-bulk-import-for-learndash' );
			}
			if ( $in_course ) {
				$notes[] = __( 'Some ticked quizzes are in a course. Exam quizzes should be standalone quizzes, not in the course builder.', 'quiz-answers-extender-bulk-import-for-learndash' );
			}
			foreach ( array( $lesson, (int) $chosen2 ) as $exam_lesson ) {
				if ( $exam_lesson && ( LDAE_Progression::lesson_children( $course, $exam_lesson, 'sfwd-quiz' ) || LDAE_Progression::lesson_children( $course, $exam_lesson, 'sfwd-topic' ) ) ) {
					/* translators: %s: lesson title */
					$notes[] = sprintf( __( '"%s" has quizzes or topics in the course builder. Keep both exam lessons empty there, or the plugin can\'t complete them.', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $exam_lesson ) );
				}
			}
			$current = self::for_course( $course );
			if ( $current && $current['lesson_1'] !== $lesson ) {
				/* translators: %s: lesson title */
				$notes[] = sprintf( __( 'This course already has a random final exam in "%s". Only one per course is used.', 'quiz-answers-extender-bulk-import-for-learndash' ), get_the_title( $current['lesson_1'] ) );
			}
			foreach ( $notes as $note ) {
				echo '<p class="ldae-field__note">' . esc_html( $note ) . '</p>';
			}
			if ( ! $notes ) {
				echo '<p class="description"><strong>' . esc_html__( 'Ready.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</strong> ' . esc_html__( 'The exam appears in this lesson and in Final Exam 2 on its own. Leave "Restrict quiz retakes" off on the exam quizzes.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
			}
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
		$input = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is sanitised below.

		// The course the box was shown for, never a guess: the lesson can be in several courses.
		$course = isset( $input['course'] ) && is_scalar( $input['course'] ) ? absint( $input['course'] ) : 0;
		if ( ! $course || ( ! in_array( $course, self::courses_of( $post_id ), true ) && LDAE_Progression::primary_course( $post_id ) !== $course ) ) {
			return;
		}
		self::$saved_course = $course;
		$setups             = self::setups( $post_id );

		if ( empty( $input['on'] ) ) {
			// Turned off for this course only: its setup goes; students' assigned quizzes and results are kept.
			if ( isset( $setups[ $course ] ) ) {
				unset( $setups[ $course ] );
				self::save_setups( $post_id, $setups );
			}
			return;
		}

		$lessons  = self::course_lessons( $course );
		$lesson_2 = isset( $input['lesson_2'] ) ? absint( $input['lesson_2'] ) : 0;
		if ( $lesson_2 === (int) $post_id || ( $lessons && ! in_array( $lesson_2, $lessons, true ) ) ) {
			$lesson_2 = 0;
		}
		$quizzes = array();
		foreach ( isset( $input['quizzes'] ) ? (array) $input['quizzes'] : array() as $quiz ) {
			$quiz = absint( $quiz );
			if ( $quiz && 'sfwd-quiz' === get_post_type( $quiz ) ) {
				$quizzes[] = $quiz;
			}
		}
		$setups[ $course ] = array(
			'lesson_2'   => $lesson_2,
			'quizzes'    => array_values( array_unique( $quizzes ) ),
			'attempts_2' => isset( $input['attempts_2'] ) ? min( 100, absint( $input['attempts_2'] ) ) : 0,
		);
		self::save_setups( $post_id, $setups );
	}

	/**
	 * WordPress `redirect_post_location` filter: after saving a lesson that is in several courses,
	 * come back to the box of the course that was just saved.
	 *
	 * @param string $location Redirect URL.
	 * @param int    $post_id  Post saved.
	 * @return string
	 */
	public static function keep_course_after_save( $location, $post_id = 0 ) {
		if ( ! self::$saved_course || 'sfwd-lessons' !== get_post_type( $post_id ) || count( self::courses_of( $post_id ) ) < 2 ) {
			return $location;
		}
		return add_query_arg( 'course_id', self::$saved_course, $location );
	}

	// Student profile.

	/**
	 * "Random final exam" on the user profile: assigned quizzes and results per course, and a
	 * reset box.
	 *
	 * @param WP_User $user User being edited.
	 */
	public static function render_profile( $user ) {
		if ( ! ( $user instanceof WP_User ) || ! current_user_can( LDAE_Settings::capability() ) ) {
			return;
		}
		$rows = '';
		foreach ( self::configs() as $c ) {
			$q1 = self::assigned( $user->ID, $c, 1 );
			$q2 = self::assigned( $user->ID, $c, 2 );
			if ( ! $q1 && ! $q2 ) {
				continue;
			}
			$attempts = self::slot2_attempts( $user->ID, $c );
			$locked   = self::slot2_locked( $user->ID, $c ) ? ' ' . __( '(locked: all attempts used)', 'quiz-answers-extender-bulk-import-for-learndash' ) : '';
			/* translators: %d: number of attempts */
			$tries = $attempts ? ' ' . sprintf( _n( '(%d attempt)', '(%d attempts)', $attempts, 'quiz-answers-extender-bulk-import-for-learndash' ), $attempts ) : '';
			$rows .= '<tr><td rowspan="2">' . esc_html( get_the_title( $c['course'] ) ) . '<br /><label><input type="checkbox" name="ldae_rfe_reset[]" value="' . (int) $c['course'] . '" /> ' . esc_html__( 'Reset', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</label></td>'
				. '<td>' . esc_html( get_the_title( $c['lesson_1'] ) ) . '</td><td>' . self::quiz_cell( $q1 ) . '</td><td>' . esc_html( self::result_label( self::result( $user->ID, $c, 1 ) ) ) . '</td></tr>'
				. '<tr><td>' . esc_html( get_the_title( $c['lesson_2'] ) ) . '</td><td>' . self::quiz_cell( $q2 ) . '</td><td>' . esc_html( self::result_label( self::result( $user->ID, $c, 2 ) ) . $tries . $locked ) . '</td></tr>';
		}
		if ( '' === $rows ) {
			return;
		}
		wp_nonce_field( 'ldae_rfe_reset_' . $user->ID, 'ldae_rfe_reset_nonce' );
		echo '<h2>' . esc_html__( 'Random final exam', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</h2>';
		echo '<table class="widefat striped" style="max-width:860px"><thead><tr><th>' . esc_html__( 'Course', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Exam lesson', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Assigned quiz', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Result', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th></tr></thead><tbody>';
		echo $rows; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Reset is applied when you update the profile: new quizzes are chosen at random next time. LearnDash progress is not changed, so also reset the student\'s progress for the two exam lessons in LearnDash if they should take the exam again from the start.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
	}

	/**
	 * Quiz cell of the profile table.
	 *
	 * @param int $quiz Quiz.
	 * @return string
	 */
	private static function quiz_cell( $quiz ) {
		return $quiz ? '<a href="' . esc_url( (string) get_edit_post_link( $quiz ) ) . '">' . esc_html( get_the_title( $quiz ) ) . '</a>' : esc_html__( 'Not chosen yet', 'quiz-answers-extender-bulk-import-for-learndash' );
	}

	/**
	 * Label of a result.
	 *
	 * @param string $result pass, fail or ''.
	 * @return string
	 */
	private static function result_label( $result ) {
		if ( 'pass' === $result ) {
			return __( 'Passed', 'quiz-answers-extender-bulk-import-for-learndash' );
		}
		return 'fail' === $result ? __( 'Failed', 'quiz-answers-extender-bulk-import-for-learndash' ) : __( 'Not taken yet', 'quiz-answers-extender-bulk-import-for-learndash' );
	}

	/**
	 * Apply the profile reset boxes.
	 *
	 * @param int $user_id User being saved.
	 */
	public static function save_profile( $user_id ) {
		$user_id = (int) $user_id;
		if ( empty( $_POST['ldae_rfe_reset'] ) || ! isset( $_POST['ldae_rfe_reset_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ldae_rfe_reset_nonce'] ) ), 'ldae_rfe_reset_' . $user_id ) ) {
			return;
		}
		if ( ! current_user_can( LDAE_Settings::capability() ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		foreach ( array_map( 'absint', (array) wp_unslash( $_POST['ldae_rfe_reset'] ) ) as $course ) {
			if ( $course ) {
				self::reset( $user_id, $course );
			}
		}
	}
}
