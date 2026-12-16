<?php
/**
 * Carry-forward quizzes (1.0.36): correct answers are carried forward until the student has the
 * required number of correct answers (for example the Texas 100% rule).
 *
 * A quiz with "Carry correct answers forward" on in its sidebar box uses LearnDash's "Display
 * subset of questions" number as the target (for example 10) and all its questions as the bank
 * (for example 20). For each student:
 *
 *  - Round 1: the target number of questions, chosen at random from the bank.
 *  - Every later round: only as many questions as the student still needs (target minus the
 *    correct answers carried forward), chosen at random from the questions they have not been
 *    given yet. A question is never given twice while unseen questions are left. When the unseen
 *    questions run out, questions the student answered incorrectly come back, the ones given
 *    longest ago first. Questions answered correctly never come back.
 *  - Correct answers are carried forward until the student passes (no expiry).
 *  - Pass: the quiz is marked complete for the student (LearnDash normally does this itself; if
 *    it didn't, the plugin completes it the way an administrator does, and the lesson it sits in
 *    when every step of that lesson is done). The student can still open and retake the quiz
 *    (LearnDash's normal quiz), with a notice that they have already passed it; retakes don't
 *    change anything. A student who completed the quiz before carry-forward was turned on
 *    counts as passed too (1.0.37).
 *
 * Pass or fail always comes from LearnDash. With the quiz's passing score at 100%, LearnDash passes
 * a round exactly when every question of it is answered correctly, which is when the carried
 * total reaches the target, so LearnDash completes the quiz in the course the normal way. Real
 * attempts and scores are never changed: each round is its own LearnDash attempt.
 *
 * How the round is shown: LearnDash's `learndash_fetch_quiz_questions` filter (LearnDash 2.6+),
 * when LearnDash loads the quiz's subset (its `$max` argument > 0). The round's questions are
 * saved when first chosen and returned unchanged until the round is submitted, so reloading the
 * page or LearnDash loading the questions again gives the same set.
 *
 * How the round is graded (1.0.38): LearnDash 5.3.3+ matches a submitted attempt to the quiz's
 * full question list and pads it with unanswered questions up to the "Display subset" number
 * (`LearnDash\Core\Modules\Quiz\Submitted_Results::match_quiz()`), so a 1-question round would
 * be graded as 1 out of 5. In the student's own quiz requests (submit and load, see
 * full_list_actions()) the full list LearnDash loads is the student's round, so LearnDash grades,
 * scores and records exactly the questions the student was given: a perfect round is 100%,
 * LearnDash passes and completes the quiz itself, and its statistics hold only those questions.
 * Answers to questions outside the round are still dropped by LearnDash.
 *
 * Which questions were answered correctly: LearnDash's quiz statistics of the attempt (the quiz
 * needs "Statistics" on); without statistics, the results LearnDash posts with the attempt.
 *
 * Only logged-in students; administrators bypass it (`ldae_progression_bypass_user`). A quiz in an
 * active quiz chain or used as an exam version is left to those features. Essay questions are
 * never put in the bank (they can't be graded automatically).
 *
 * Storage: quiz post meta `_ldae_carry_forward` (1 = on); user meta `_ldae_carry` (state per
 * quiz post ID); events in the shared chain activity log.
 *
 * @package LDAE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Carry-forward quizzes.
 */
final class LDAE_Carry_Forward {

	/** Quiz post meta: 1 = carry correct answers forward. */
	const QUIZ_META = '_ldae_carry_forward';

	/** User meta: state per quiz post ID. */
	const STATE_META = '_ldae_carry';

	/** Quiz box nonce. */
	const BOX_NONCE = 'ldae_carry_forward_nonce';

	/** Quiz box field. */
	const FIELD = 'ldae_carry_forward';

	/** AJAX nonce action. */
	const NONCE = 'ldae_carry_forward';

	/** AJAX action of the results-screen status request. */
	const STATUS_ACTION = 'ldae_carry_forward_status';

	/** Processed attempt keys kept per quiz (duplicate protection). */
	const PROCESSED_MAX = 30;

	/** Admin page of the per-student report (1.0.38). */
	const REPORT_PAGE = 'ldae-carry-report';

	/** Priority of the `learndash_fetch_quiz_questions` filter (1.0.40; 20 before). */
	const FILTER_PRIORITY = 9999;

	/**
	 * Quizzes whose served round was recorded in this request (1.0.40).
	 *
	 * @var array
	 */
	private static $served = array();

	/** Rounds kept in the history per quiz. */
	const HISTORY_MAX = 30;

	/**
	 * Attempts waiting for shutdown processing.
	 *
	 * @var array
	 */
	private static $queue = array();

	/**
	 * Request cache of bank(): quiz post ID => int[] (ProQuiz question IDs).
	 *
	 * @var array
	 */
	private static $banks = array();

	/**
	 * Request cache of ProQuiz question models: ProQuiz question ID => model|null.
	 *
	 * @var array
	 */
	private static $models = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		// Late priority (1.0.40): the student's round must be what LearnDash finally uses, even when
		// another add-on also changes this list.
		add_filter( 'learndash_fetch_quiz_questions', array( __CLASS__, 'filter_questions' ), self::FILTER_PRIORITY, 4 );
		add_action( 'learndash_quiz_submitted', array( __CLASS__, 'on_quiz_submitted' ), 20, 2 );
		add_action( 'template_redirect', array( __CLASS__, 'no_cache' ) );
		add_filter( 'the_content', array( __CLASS__, 'notices' ), 5 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_' . self::STATUS_ACTION, array( __CLASS__, 'ajax_status' ) );
		add_action( 'add_meta_boxes_sfwd-quiz', array( __CLASS__, 'add_quiz_box' ) );
		add_action( 'save_post_sfwd-quiz', array( __CLASS__, 'save_quiz_box' ), 10, 2 );
		add_action( 'show_user_profile', array( __CLASS__, 'render_user_quizzes' ), 12 );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_user_quizzes' ), 12 );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_resets' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_resets' ) );
		add_action( 'admin_menu', array( __CLASS__, 'register_report_page' ) );
	}

	/**
	 * Whether the feature is on (site setting).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return LDAE_Settings::is_enabled( LDAE_Settings::CARRY_FORWARD );
	}

	/**
	 * Whether a quiz has "Carry correct answers forward" on in its box.
	 *
	 * @param int $quiz_id Quiz post.
	 * @return bool
	 */
	public static function quiz_on( $quiz_id ) {
		return '1' === (string) get_post_meta( (int) $quiz_id, self::QUIZ_META, true );
	}

	/**
	 * Why a quiz with the box on is left to another feature ('' = it is not): 'chain' (part of an
	 * active quiz chain) or 'exam' (an exam version). Those features take priority.
	 *
	 * @param int $quiz_id   Quiz post.
	 * @param int $course_id Course (0 = the quiz's course).
	 * @return string
	 */
	public static function conflict( $quiz_id, $course_id = 0 ) {
		$course_id = $course_id ? (int) $course_id : LDAE_Progression::primary_course( $quiz_id );
		if ( ! $course_id ) {
			return '';
		}
		if ( LDAE_Exam_Rotation::in_chain( $quiz_id, $course_id ) ) {
			return 'chain';
		}
		if ( LDAE_Exam_Rotation::enabled() && LDAE_Exam_Rotation::context( $quiz_id, $course_id ) ) {
			return 'exam';
		}
		return '';
	}

	/**
	 * Whether carry-forward applies to a quiz for the current request's student.
	 *
	 * @param int $quiz_id Quiz post.
	 * @param int $user_id Student (0 = current user).
	 * @return bool
	 */
	public static function applies( $quiz_id, $user_id = 0 ) {
		$user_id = $user_id ? (int) $user_id : get_current_user_id();
		if ( ! $quiz_id || ! $user_id || ! self::enabled() || ! self::quiz_on( $quiz_id ) || LDAE_Progression::bypass_user( $user_id ) ) {
			return false;
		}
		return '' === self::conflict( $quiz_id );
	}

	// Bank.

	/**
	 * A ProQuiz question model (request cache).
	 *
	 * @param int $pro_id ProQuiz question ID.
	 * @return WpProQuiz_Model_Question|null
	 */
	private static function model( $pro_id ) {
		$pro_id = (int) $pro_id;
		if ( ! array_key_exists( $pro_id, self::$models ) ) {
			self::$models[ $pro_id ] = LDAE_Helpers::get_pro_question( $pro_id );
		}
		return self::$models[ $pro_id ];
	}

	/**
	 * The quiz's question bank: ProQuiz question IDs in quiz order, essay questions left out.
	 *
	 * @param int $quiz_id Quiz post.
	 * @return int[]
	 */
	public static function bank( $quiz_id ) {
		$quiz_id = (int) $quiz_id;
		if ( ! isset( self::$banks[ $quiz_id ] ) ) {
			$ids = array_values( LDAE_Helpers::get_quiz_question_map( $quiz_id ) );
			if ( ! $ids ) {
				$ids = LDAE_Helpers::get_pro_question_ids( LDAE_Helpers::get_quiz_pro_id( $quiz_id ) );
			}
			$bank = array();
			foreach ( array_unique( array_filter( array_map( 'absint', $ids ) ) ) as $pro_id ) {
				$model = self::model( $pro_id );
				if ( $model && 'essay' !== (string) $model->getAnswerType() ) {
					$bank[] = (int) $pro_id;
				}
			}
			self::$banks[ $quiz_id ] = (array) apply_filters( 'ldae_carry_forward_bank', $bank, $quiz_id );
		}
		return self::$banks[ $quiz_id ];
	}

	/**
	 * LearnDash's quiz settings that carry-forward relies on, as far as they can be read.
	 *
	 * @param int $quiz_id Quiz post.
	 * @return array( 'subset' => bool|null, 'target' => int, 'percent' => bool, 'statistics' => bool|null, 'passing' => float|null )
	 */
	public static function ld_settings( $quiz_id ) {
		$out = array(
			'subset'     => null,
			'target'     => 0,
			'percent'    => false,
			'statistics' => null,
			'passing'    => null,
		);
		$pro = LDAE_Helpers::get_quiz_pro_id( $quiz_id );
		if ( $pro && class_exists( 'WpProQuiz_Model_QuizMapper' ) ) {
			$mapper = new WpProQuiz_Model_QuizMapper();
			$quiz   = method_exists( $mapper, 'fetch' ) ? $mapper->fetch( $pro ) : null;
			if ( is_object( $quiz ) ) {
				if ( method_exists( $quiz, 'isShowMaxQuestion' ) ) {
					$out['subset'] = (bool) $quiz->isShowMaxQuestion();
				}
				if ( method_exists( $quiz, 'getShowMaxQuestionValue' ) ) {
					$out['target'] = (int) $quiz->getShowMaxQuestionValue();
				}
				if ( method_exists( $quiz, 'isShowMaxQuestionPercent' ) ) {
					$out['percent'] = (bool) $quiz->isShowMaxQuestionPercent();
				}
				if ( method_exists( $quiz, 'isStatisticsOn' ) ) {
					$out['statistics'] = (bool) $quiz->isStatisticsOn();
				}
			}
		}
		if ( function_exists( 'learndash_get_setting' ) ) {
			$passing = learndash_get_setting( (int) $quiz_id, 'passingpercentage' );
			if ( is_numeric( $passing ) ) {
				$out['passing'] = (float) $passing;
			}
		}
		if ( $out['percent'] && $out['target'] > 0 ) {
			$out['target'] = (int) ceil( count( self::bank( $quiz_id ) ) * $out['target'] / 100 );
		}
		return $out;
	}

	// State.

	/**
	 * All carry-forward states of a student, read fresh from the database.
	 *
	 * @param int $user_id Student.
	 * @return array quiz post ID => state.
	 */
	public static function get_states( $user_id ) {
		$states = get_user_meta( (int) $user_id, self::STATE_META, true );
		return is_array( $states ) ? $states : array();
	}

	/**
	 * State of one quiz for a student.
	 *
	 * @param int $user_id Student.
	 * @param int $quiz_id Quiz post.
	 * @return array
	 */
	public static function state( $user_id, $quiz_id ) {
		$states = self::get_states( $user_id );
		return isset( $states[ (int) $quiz_id ] ) && is_array( $states[ (int) $quiz_id ] ) ? $states[ (int) $quiz_id ] : array();
	}

	/**
	 * Save one quiz state (states re-read just before writing).
	 *
	 * @param int   $user_id Student.
	 * @param int   $quiz_id Quiz post.
	 * @param array $state   State.
	 */
	public static function save_state( $user_id, $quiz_id, array $state ) {
		wp_cache_delete( (int) $user_id, 'user_meta' );
		$states                   = self::get_states( $user_id );
		$states[ (int) $quiz_id ] = $state;
		update_user_meta( (int) $user_id, self::STATE_META, $states );
	}

	/**
	 * A list field of a state as integers.
	 *
	 * @param array  $state State.
	 * @param string $key   Field.
	 * @return int[]
	 */
	private static function ids( array $state, $key ) {
		return isset( $state[ $key ] ) ? array_values( array_map( 'intval', (array) $state[ $key ] ) ) : array();
	}

	/**
	 * Correct answers still needed: target minus the correct answers carried forward that are
	 * still in the bank.
	 *
	 * @param array $state State.
	 * @param int[] $bank  Bank.
	 * @return int
	 */
	public static function needed( array $state, array $bank ) {
		$target  = isset( $state['target'] ) ? (int) $state['target'] : 0;
		$correct = array_intersect( self::ids( $state, 'correct' ), $bank );
		return max( 0, $target - count( $correct ) );
	}

	/**
	 * Whether a student has passed a carry-forward quiz (1.0.37). A student LearnDash already
	 * shows as having completed the quiz (for example before carry-forward was turned on) is
	 * recorded as passed now, so no rounds are started for them.
	 *
	 * @param int $user_id Student.
	 * @param int $quiz_id Quiz post.
	 * @return bool
	 */
	public static function is_passed( $user_id, $quiz_id ) {
		$state = self::state( $user_id, $quiz_id );
		if ( ! empty( $state['passed'] ) ) {
			return true;
		}
		$course = LDAE_Progression::primary_course( $quiz_id );
		if ( $course && empty( $state['current'] ) && empty( $state['reset'] ) && LDAE_Progression::quiz_complete( $user_id, $quiz_id, $course ) ) {
			$state['passed']    = true;
			$state['passed_at'] = time();
			$state['passed_by'] = 'learndash';
			self::save_state( $user_id, $quiz_id, $state );
			LDAE_Progression::log( $user_id, $course, $quiz_id, 'carry_already_complete', null );
			return true;
		}
		return false;
	}

	/**
	 * Choose the questions of the next round (pure logic, used by round()).
	 *
	 * Unseen questions first, at random. When there are not enough, questions answered
	 * incorrectly before are added, the ones given longest ago first. Questions answered
	 * correctly are never chosen.
	 *
	 * @param int[] $bank    Bank.
	 * @param int[] $correct Questions answered correctly.
	 * @param int[] $given   Questions given so far, oldest first.
	 * @param int   $needed  How many questions.
	 * @return array( 'set' => int[], 'reused' => int[] )
	 */
	public static function choose( array $bank, array $correct, array $given, $needed ) {
		$needed = max( 0, (int) $needed );
		$unseen = array_values( array_diff( $bank, $given, $correct ) );
		$set    = array();
		while ( count( $set ) < $needed && $unseen ) {
			$i     = random_int( 0, count( $unseen ) - 1 );
			$set[] = $unseen[ $i ];
			array_splice( $unseen, $i, 1 );
		}
		$reused = array();
		if ( count( $set ) < $needed ) {
			foreach ( $given as $pro_id ) {
				if ( count( $set ) >= $needed ) {
					break;
				}
				if ( in_array( $pro_id, $bank, true ) && ! in_array( $pro_id, $correct, true ) && ! in_array( $pro_id, $set, true ) ) {
					$set[]    = $pro_id;
					$reused[] = $pro_id;
				}
			}
		}
		return array(
			'set'    => array_values( $set ),
			'reused' => $reused,
		);
	}

	/**
	 * The student's current round: the saved set, or a new one chosen now and saved.
	 *
	 * @param int $user_id    Student.
	 * @param int $quiz_id    Quiz post.
	 * @param int $ld_target  LearnDash's subset number (used as the target on the first round).
	 * @return int[] ProQuiz question IDs (empty = leave LearnDash's own subset).
	 */
	public static function round( $user_id, $quiz_id, $ld_target ) {
		if ( self::is_passed( $user_id, $quiz_id ) ) {
			return array(); // Passed: a retake is LearnDash's normal quiz (1.0.37).
		}
		$state = self::state( $user_id, $quiz_id );
		$bank  = self::bank( $quiz_id );
		if ( ! $bank ) {
			return array();
		}
		$current = array_values( array_intersect( self::ids( $state, 'current' ), $bank ) );
		if ( $current ) {
			// A saved round never holds more than the student still needs, nor a question already
			// answered correctly (1.0.40): a round saved before its previous round was counted, or
			// by an earlier version, is trimmed to the questions still needed.
			$healed = array_values( array_diff( $current, self::ids( $state, 'correct' ) ) );
			$limit  = self::needed( $state, $bank );
			if ( $limit > 0 && count( $healed ) > $limit ) {
				$healed = array_slice( $healed, 0, $limit );
			} elseif ( $healed && $healed !== $current && count( $healed ) < $limit ) {
				// A question already answered correctly was dropped: top the round up again.
				$extra  = self::choose( $bank, array_merge( self::ids( $state, 'correct' ), $healed ), array_values( array_diff( self::ids( $state, 'given' ), $healed ) ), $limit - count( $healed ) );
				$healed = array_merge( $healed, $extra['set'] );
				if ( $extra['set'] ) {
					$state['given'] = array_merge( array_values( array_diff( self::ids( $state, 'given' ), $extra['set'] ) ), $extra['set'] );
				}
			}
			if ( $healed && $healed !== $current ) {
				$state['current'] = $healed;
				self::save_state( $user_id, $quiz_id, $state );
				LDAE_Progression::log( $user_id, LDAE_Progression::primary_course( $quiz_id ), $quiz_id, 'carry_round_trimmed', null );
				return $healed;
			}
			if ( $healed ) {
				return $current;
			}
			$state['current'] = array(); // Every saved question already answered correctly: choose again below.
		}
		if ( empty( $state['target'] ) ) {
			$state['target'] = (int) apply_filters( 'ldae_carry_forward_target', max( 1, (int) $ld_target ), $quiz_id, $user_id );
		}
		$needed = self::needed( $state, $bank );
		$needed = (int) apply_filters( 'ldae_carry_forward_round_size', $needed, $quiz_id, $user_id, $state );
		if ( $needed <= 0 ) {
			return array();
		}
		$correct = self::ids( $state, 'correct' );
		$given   = self::ids( $state, 'given' );
		$choice  = self::choose( $bank, $correct, $given, $needed );
		if ( ! $choice['set'] ) {
			return array();
		}
		// Given order: oldest first; questions given again move to the end.
		$given            = array_values( array_diff( $given, $choice['set'] ) );
		$state['given']   = array_merge( $given, $choice['set'] );
		$state['current'] = $choice['set'];
		$state['round']   = ( isset( $state['round'] ) ? (int) $state['round'] : 0 ) + 1;
		self::save_state( $user_id, $quiz_id, $state );
		LDAE_Progression::log( $user_id, LDAE_Progression::primary_course( $quiz_id ), $quiz_id, $choice['reused'] ? 'carry_round_reused' : 'carry_round_started', null );
		return $choice['set'];
	}

	// Showing the round.

	/**
	 * Quiz post of a ProQuiz quiz ID passed to LearnDash's question filter: the quiz page being
	 * viewed when it uses that ProQuiz quiz, else LearnDash's mapping.
	 *
	 * @param int $pro_quiz_id ProQuiz quiz ID.
	 * @return int
	 */
	private static function quiz_post_of( $pro_quiz_id ) {
		$pro_quiz_id = (int) $pro_quiz_id;
		$candidates  = array();
		if ( did_action( 'parse_query' ) && is_singular( 'sfwd-quiz' ) ) {
			$candidates[] = (int) get_queried_object_id();
		}
		$requested = LDAE_Progression::request_quiz_id();
		if ( $requested ) {
			$candidates[] = (int) $requested;
		}
		foreach ( $candidates as $quiz_id ) {
			if ( $quiz_id && LDAE_Helpers::get_quiz_pro_id( $quiz_id ) === $pro_quiz_id ) {
				return $quiz_id;
			}
		}
		return LDAE_Helpers::get_quiz_post_id_by_pro_id( $pro_quiz_id );
	}

	/**
	 * LearnDash `learndash_fetch_quiz_questions` filter: when LearnDash loads a quiz's subset
	 * (`$max` > 0) for a student of a carry-forward quiz, give it the student's round instead.
	 * Every other call (the full list LearnDash uses for grading, admin screens, other quizzes)
	 * is returned unchanged.
	 *
	 * @param array $questions   ProQuiz question models (or IDs) LearnDash chose.
	 * @param int   $pro_quiz_id ProQuiz quiz ID.
	 * @param bool  $random      Random order.
	 * @param int   $max         Subset size (0 = all questions).
	 * @return array
	 */
	public static function filter_questions( $questions, $pro_quiz_id = 0, $random = false, $max = 0 ) {
		if ( ! is_array( $questions ) || ! is_user_logged_in() || ! self::enabled() ) {
			return $questions;
		}
		$full   = (int) $max <= 0;
		$create = ! $full; // Whether a new round may be chosen in this call.
		if ( $full ) {
			$action = self::request_action();
			if ( wp_doing_ajax() ) {
				// The full list in the student's own quiz requests (submit, load), so LearnDash grades the round (1.0.38).
				if ( ! in_array( $action, self::full_list_actions(), true ) ) {
					return $questions;
				}
				// Loading the quiz may start the next round; submitting never does (1.0.39).
				$create = 'wp_pro_quiz_completed_quiz' !== $action;
			} elseif ( self::page_request() ) {
				// The quiz page itself (1.0.39): LearnDash 5.1.6+ rebuilds a resumed attempt from this
				// full list and tops it up to the "Display subset" number
				// (WpProQuiz_Helper_QuestionOrder::get_resume_question_set()), which put extra
				// questions into a shorter round. With the round as the full list, it can't.
				$create = true;
			} else {
				return $questions;
			}
		} elseif ( is_admin() && ! wp_doing_ajax() ) {
			return $questions;
		}
		$quiz_id = self::quiz_post_of( $pro_quiz_id );
		$user_id = get_current_user_id();
		if ( ! $quiz_id || ! self::applies( $quiz_id, $user_id ) ) {
			return $questions;
		}
		if ( $create ) {
			$ld_target = (int) $max;
			if ( $full ) {
				$ld = self::ld_settings( $quiz_id );
				if ( false === $ld['subset'] || $ld['target'] <= 0 ) {
					return $questions; // "Display subset" off: carry-forward doesn't run (as before).
				}
				$ld_target = (int) $ld['target'];
			}
			$set = self::round( $user_id, $quiz_id, $ld_target );
		} else {
			$set = self::current_round( $user_id, $quiz_id );
		}
		if ( ! $set ) {
			return $questions;
		}
		if ( $random && ! $full ) {
			shuffle( $set );
		}
		// Same shape as LearnDash gave: models (usual) or IDs.
		$as_ids = false;
		foreach ( $questions as $question ) {
			$as_ids = ! is_object( $question );
			break;
		}
		$out = array();
		foreach ( $set as $pro_id ) {
			if ( $as_ids ) {
				$out[] = (int) $pro_id;
				continue;
			}
			$model = self::model( $pro_id );
			if ( $model ) {
				$out[] = $model;
			}
		}
		if ( $out ) {
			self::record_served( $user_id, $quiz_id, count( $out ) );
		}
		return $out ? $out : $questions;
	}

	/**
	 * Remember, once per request, that LearnDash loaded the student's round and how many
	 * questions it got (1.0.40). Shown in the profile table, so an administrator can see whether
	 * LearnDash really asked the plugin for the questions.
	 *
	 * @param int $user_id Student.
	 * @param int $quiz_id Quiz post.
	 * @param int $count   Questions returned.
	 */
	private static function record_served( $user_id, $quiz_id, $count ) {
		$where = wp_doing_ajax() ? self::request_action() : 'page';
		$key   = $quiz_id . '|' . $where;
		if ( isset( self::$served[ $key ] ) ) {
			return;
		}
		self::$served[ $key ] = true;
		$state                = self::state( $user_id, $quiz_id );
		$state['served']      = array(
			'count' => (int) $count,
			'where' => $where,
			'time'  => time(),
		);
		self::save_state( $user_id, $quiz_id, $state );
	}

	/**
	 * Why LearnDash may not ask the plugin for a quiz's questions (1.0.40): LearnDash only runs
	 * `learndash_fetch_quiz_questions` when the Quiz Builder is on and its question data upgrade
	 * is done; otherwise it reads the questions straight from its table. Also lists other code
	 * that changes the list after the plugin.
	 *
	 * @return string[] Warnings for administrators (empty = none).
	 */
	public static function ld_warnings() {
		$lines = array();
		if ( class_exists( 'LearnDash_Settings_Section' ) && 'yes' !== LearnDash_Settings_Section::get_section_setting( 'LearnDash_Settings_Quizzes_Builder', 'enabled' ) ) {
			$lines[] = __( 'The LearnDash Quiz Builder is turned off (LearnDash LMS > Settings > Quizzes > Quiz Builder). LearnDash then loads quiz questions without asking the plugin, so students get LearnDash\'s normal random subset instead of their round. Turn the Quiz Builder on.', 'quiz-answers-extender-bulk-import-for-learndash' );
		} elseif ( function_exists( 'learndash_is_data_upgrade_quiz_questions_updated' ) && true !== learndash_is_data_upgrade_quiz_questions_updated() ) {
			$lines[] = __( 'LearnDash\'s quiz questions data upgrade has not been run (LearnDash LMS > Settings > Data Upgrades). Until it is, LearnDash loads quiz questions without asking the plugin, so students get LearnDash\'s normal random subset instead of their round.', 'quiz-answers-extender-bulk-import-for-learndash' );
		}
		$others = self::later_filters();
		if ( $others ) {
			$lines[] = sprintf(
				/* translators: %s: list of callbacks */
				__( 'Other code changes LearnDash\'s quiz question list after this plugin and may replace the student\'s round: %s.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				implode( ', ', $others )
			);
		}
		return $lines;
	}

	/**
	 * Callbacks on `learndash_fetch_quiz_questions` that run after the plugin's (1.0.40).
	 *
	 * @return string[]
	 */
	private static function later_filters() {
		global $wp_filter;
		$out = array();
		if ( empty( $wp_filter['learndash_fetch_quiz_questions'] ) || ! is_object( $wp_filter['learndash_fetch_quiz_questions'] ) ) {
			return $out;
		}
		foreach ( (array) $wp_filter['learndash_fetch_quiz_questions']->callbacks as $priority => $callbacks ) {
			if ( (int) $priority < self::FILTER_PRIORITY ) {
				continue;
			}
			foreach ( (array) $callbacks as $callback ) {
				$fn = isset( $callback['function'] ) ? $callback['function'] : null;
				if ( is_array( $fn ) && isset( $fn[0], $fn[1] ) ) {
					$name = ( is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0] ) . '::' . $fn[1];
				} elseif ( is_string( $fn ) ) {
					$name = $fn;
				} else {
					$name = __( 'an anonymous function', 'quiz-answers-extender-bulk-import-for-learndash' );
				}
				if ( __CLASS__ . '::filter_questions' !== $name ) {
					$out[] = $name . ' (' . (int) $priority . ')';
				}
			}
		}
		return $out;
	}

	/**
	 * The student's saved round, without choosing a new one (1.0.38).
	 *
	 * @param int $user_id Student.
	 * @param int $quiz_id Quiz post.
	 * @return int[]
	 */
	public static function current_round( $user_id, $quiz_id ) {
		if ( self::is_passed( $user_id, $quiz_id ) ) {
			return array();
		}
		return array_values( array_intersect( self::ids( self::state( $user_id, $quiz_id ), 'current' ), self::bank( $quiz_id ) ) );
	}

	/**
	 * Whether this is a front-end page request in which LearnDash may render a quiz (1.0.39): not
	 * admin, AJAX, REST, cron or a feed.
	 *
	 * @return bool
	 */
	private static function page_request() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		return ! ( did_action( 'parse_query' ) && is_feed() );
	}

	/**
	 * AJAX action of this request ('' when none).
	 *
	 * @return string
	 */
	private static function request_action() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the action name only; LearnDash verifies its own request.
		return isset( $_REQUEST['action'] ) && is_scalar( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
	}

	/**
	 * LearnDash quiz AJAX actions in which the quiz's full question list is the student's round
	 * (1.0.38): submitting the quiz (grading and recording) and loading its questions.
	 *
	 * @return string[]
	 */
	public static function full_list_actions() {
		return (array) apply_filters( 'ldae_carry_forward_full_list_actions', array( 'wp_pro_quiz_completed_quiz', 'wp_pro_quiz_load_quiz_data', 'wp_pro_quiz_admin_ajax_load_data' ) );
	}

	/**
	 * No-cache headers on carry-forward quiz pages for students, so every round is fresh.
	 */
	public static function no_cache() {
		if ( is_user_logged_in() && is_singular( 'sfwd-quiz' ) && self::applies( (int) get_queried_object_id() ) ) {
			nocache_headers();
		}
	}

	// Results.

	/**
	 * A quiz was submitted: queue the carry-forward logic for the end of the request.
	 *
	 * @param array        $quiz_data LearnDash quiz data.
	 * @param WP_User|null $user      Student.
	 */
	public static function on_quiz_submitted( $quiz_data, $user = null ) {
		if ( LDAE_Progression::is_internal() || ! is_array( $quiz_data ) || ! self::enabled() ) {
			return;
		}
		$user_id = ( $user instanceof WP_User ) ? (int) $user->ID : get_current_user_id();
		$quiz_id = LDAE_Progression::id_of( isset( $quiz_data['quiz'] ) ? $quiz_data['quiz'] : 0 );
		$course  = LDAE_Progression::id_of( isset( $quiz_data['course'] ) ? $quiz_data['course'] : 0 );
		if ( ! $quiz_id || ! self::applies( $quiz_id, $user_id ) ) {
			return;
		}
		$ref = ! empty( $quiz_data['statistic_ref_id'] ) ? absint( $quiz_data['statistic_ref_id'] ) : 0;
		$at  = ! empty( $quiz_data['time'] ) ? absint( $quiz_data['time'] ) : ( ! empty( $quiz_data['completed'] ) ? absint( $quiz_data['completed'] ) : time() );

		self::$queue[] = array(
			'user'       => $user_id,
			'course'     => $course,
			'quiz'       => $quiz_id,
			'pass'       => ! empty( $quiz_data['pass'] ),
			'percentage' => isset( $quiz_data['percentage'] ) && is_numeric( $quiz_data['percentage'] ) ? (float) $quiz_data['percentage'] : null,
			'ref'        => $ref,
			'posted'     => self::posted_results(),
			'attempt'    => $quiz_id . ':' . ( $ref ? 'r' . $ref : 't' . $at ),
		);
		if ( 1 === count( self::$queue ) ) {
			add_action( 'shutdown', array( __CLASS__, 'process_queue' ) );
		}
	}

	/**
	 * Per-question results LearnDash posted with the attempt (fallback when quiz statistics are
	 * off): ProQuiz question ID => correct.
	 *
	 * @return array<int,bool>
	 */
	private static function posted_results() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- LearnDash verifies its own request; only IDs and flags are read.
		$raw = isset( $_POST['results'] ) ? wp_unslash( $_POST['results'] ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only absint() keys and booleans are used.
		// phpcs:enable
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		$out = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $pro_id => $result ) {
				if ( absint( $pro_id ) && is_array( $result ) && array_key_exists( 'correct', $result ) ) {
					$out[ absint( $pro_id ) ] = filter_var( $result['correct'], FILTER_VALIDATE_BOOLEAN );
				}
			}
		}
		return $out;
	}

	/**
	 * Process queued attempts (shutdown).
	 */
	public static function process_queue() {
		$queue       = self::$queue;
		self::$queue = array();
		foreach ( $queue as $item ) {
			$rows            = self::statistic_rows( $item['ref'] );
			$item['results'] = array();
			$item['answered'] = array();
			foreach ( $rows as $pro_id => $row ) {
				$item['results'][ $pro_id ] = $row['correct'];
				if ( $row['answered'] ) {
					$item['answered'][] = (int) $pro_id;
				}
			}
			$item['source'] = $item['results'] ? 'statistics' : 'posted';
			if ( ! $item['results'] ) {
				$item['results'] = $item['posted'];
			}
			self::process( $item );
		}
	}

	/**
	 * Apply the carry-forward rules to one attempt. Safe to call twice for the same attempt.
	 *
	 * @param array $item Queued attempt with 'results' (ProQuiz question ID => correct).
	 * @return string Outcome: 'passed', 'next', 'stale', 'none', 'duplicate'.
	 */
	public static function process( array $item ) {
		$user  = (int) $item['user'];
		$quiz  = (int) $item['quiz'];
		$state = self::state( $user, $quiz );
		$done  = isset( $state['processed'] ) ? (array) $state['processed'] : array();
		if ( in_array( $item['attempt'], $done, true ) ) {
			return 'duplicate';
		}
		$course  = ! empty( $item['course'] ) ? (int) $item['course'] : LDAE_Progression::primary_course( $quiz );
		$bank    = self::bank( $quiz );
		$results = isset( $item['results'] ) ? (array) $item['results'] : array();
		$current = self::ids( $state, 'current' );
		$correct = self::ids( $state, 'correct' );
		$given   = self::ids( $state, 'given' );

		if ( ! empty( $state['passed'] ) ) {
			LDAE_Progression::log( $user, $course, $quiz, 'carry_attempt_after_pass', $item['percentage'] );
			$outcome = 'none';
			$round   = array();
		} else {
			// The questions of this attempt that belong to the student's current round (or, before
			// any round was saved, to the bank).
			$answered = array_map( 'intval', array_keys( $results ) );
			$round    = array_values( array_intersect( $answered, $current ? $current : $bank ) );
			if ( $round && 'statistics' === ( isset( $item['source'] ) ? $item['source'] : '' ) && isset( $item['answered'] ) && ! array_intersect( $round, (array) $item['answered'] ) ) {
				// No question of the round answered (for example an attempt from an old tab, which
				// LearnDash matched to the round as unanswered): the round is kept (1.0.38).
				$round = array();
			}
			if ( ! $round && ! ( empty( $results ) && $current ) ) {
				// An attempt on an earlier set (for example an old tab): LearnDash keeps it; it doesn't count.
				LDAE_Progression::log( $user, $course, $quiz, 'carry_attempt_stale', $item['percentage'] );
				$outcome = 'stale';
			} else {
				if ( ! $round ) {
					// No per-question results at all (statistics off and nothing posted): the round is
					// used up and nothing is carried forward.
					$round = $current;
					LDAE_Progression::log( $user, $course, $quiz, 'carry_no_results', $item['percentage'] );
				}
				if ( empty( $state['target'] ) ) {
					$state['target'] = max( 1, (int) self::ld_settings( $quiz )['target'] );
				}
				$right = array();
				foreach ( $round as $pro_id ) {
					if ( ! empty( $results[ $pro_id ] ) ) {
						$right[] = $pro_id;
					}
				}
				$correct          = array_values( array_unique( array_merge( $correct, $right ) ) );
				$given            = array_values( array_merge( array_diff( $given, $round ), $round ) );
				$state['correct'] = $correct;
				$state['given']   = $given;
				$state['current'] = array();
				if ( empty( $state['round'] ) ) {
					$state['round'] = 1;
				}
				$state['history'][] = array(
					'round'      => (int) $state['round'],
					'given'      => count( $round ),
					'correct'    => count( $right ),
					'total'      => count( array_intersect( $correct, $bank ) ),
					'percentage' => $item['percentage'],
					'pass'       => (bool) $item['pass'],
					'source'     => isset( $item['source'] ) ? (string) $item['source'] : '',
					'ref'        => isset( $item['ref'] ) ? (int) $item['ref'] : 0, // LearnDash statistics of the round (report, 1.0.38).
					'questions'  => $round,
					'time'       => time(),
				);
				$state['history'] = array_slice( $state['history'], -self::HISTORY_MAX );
				if ( $item['pass'] || 0 === self::needed( $state, $bank ) ) {
					$state['passed']    = true;
					$state['passed_at'] = time();
					LDAE_Progression::log( $user, $course, $quiz, 'carry_passed', $item['percentage'] );
					if ( $item['pass'] ) {
						self::complete( $user, $course, $quiz ); // Only when LearnDash itself passed the round (1.0.38).
					}
					$outcome = 'passed';
				} else {
					LDAE_Progression::log( $user, $course, $quiz, 'carry_round_failed', $item['percentage'] );
					$outcome = 'next';
				}
				$state['last_round'] = array(
					'given'   => count( $round ),
					'correct' => count( $right ),
				);
			}
		}

		$done[]             = $item['attempt'];
		$state['processed'] = array_slice( $done, -self::PROCESSED_MAX );
		$state['last']      = array(
			'outcome' => $outcome,
			'time'    => time(),
		);
		self::save_state( $user, $quiz, $state );
		return $outcome;
	}

	/**
	 * Mark a passed carry-forward quiz complete for the student (1.0.37). LearnDash normally
	 * completes it itself when the round passes; when it hasn't (for example the passing score is
	 * below what the round scored), the quiz is completed the way an administrator marks it
	 * complete, then the lesson it is placed in directly when every step of the lesson is done.
	 * Attempts and scores are not changed.
	 *
	 * @param int $user   Student.
	 * @param int $course Course (0 = not in a course: nothing to complete).
	 * @param int $quiz   Quiz post.
	 * @return string 'completed', 'already_complete', 'not_completed' or 'no_course'.
	 */
	public static function complete( $user, $course, $quiz ) {
		if ( ! $course ) {
			return 'no_course';
		}
		$result = LDAE_Progression::complete_quiz( $user, $course, $quiz );
		if ( 'completed' === $result ) {
			LDAE_Progression::log( $user, $course, $quiz, 'carry_quiz_completed', null );
			$lesson = LDAE_Progression::lesson_of( $quiz, $course );
			if ( $lesson && in_array( (int) $quiz, LDAE_Progression::lesson_children( $course, $lesson, 'sfwd-quiz' ), true ) ) {
				LDAE_Progression::log( $user, $course, $lesson, 'lesson_' . LDAE_Progression::maybe_complete_lesson( $user, $course, $lesson ), null );
			}
		} elseif ( 'not_completed' === $result ) {
			LDAE_Progression::log( $user, $course, $quiz, 'carry_quiz_not_completed', null );
		}
		return $result;
	}

	// Messages.

	/**
	 * A message shown to students: the administrator's own text from Settings > "Carry-forward
	 * messages" when set (placeholders filled in), otherwise the built-in message. Passed through
	 * `ldae_chain_message` (type 'carry') and `ldae_carry_forward_message`.
	 *
	 * @param string $which   'pass', 'next', 'stale' or 'round'.
	 * @param string $default Built-in message (translated, filled in).
	 * @param int    $quiz_id Quiz post.
	 * @param array  $vars    Placeholder values.
	 * @return string
	 */
	public static function message( $which, $default, $quiz_id, array $vars = array() ) {
		$vars    += array( 'quiz' => get_the_title( $quiz_id ) );
		$message  = LDAE_Progression::chain_message( 'carry', $which, $default, $vars );
		$filtered = (string) apply_filters( 'ldae_carry_forward_message', $message, $which, $quiz_id, $vars );
		if ( $filtered !== $message ) {
			LDAE_Progression::remember_message( $filtered, 'carry', $which );
		}
		return $filtered;
	}

	/**
	 * Placeholder values of a student's progress.
	 *
	 * @param array $state   State.
	 * @param int   $quiz_id Quiz post.
	 * @return array
	 */
	private static function progress_vars( array $state, $quiz_id ) {
		$bank    = self::bank( $quiz_id );
		$correct = self::ids( $state, 'correct' );
		$given   = self::ids( $state, 'given' );
		$needed  = self::needed( $state, $bank );
		$unseen  = count( array_diff( $bank, $given, $correct ) );
		$last    = isset( $state['last_round'] ) ? (array) $state['last_round'] : array();
		return array(
			'target'        => (string) ( isset( $state['target'] ) ? (int) $state['target'] : 0 ),
			'correct'       => (string) count( array_intersect( $correct, $bank ) ),
			'needed'        => (string) $needed,
			'round'         => (string) ( isset( $state['round'] ) ? (int) $state['round'] : 1 ),
			'round_correct' => (string) ( isset( $last['correct'] ) ? (int) $last['correct'] : 0 ),
			'round_total'   => (string) ( isset( $last['given'] ) ? (int) $last['given'] : 0 ),
			'reused'        => (string) max( 0, $needed - $unseen ),
		);
	}

	/**
	 * URL of the quiz for the next round (a fresh URL so no cached copy is shown).
	 *
	 * @param int $quiz_id Quiz post.
	 * @param int $course  Course (0 = none).
	 * @param int $round   Round number.
	 * @return string
	 */
	private static function quiz_url( $quiz_id, $course, $round ) {
		$url = $course ? LDAE_Progression::step_url( $quiz_id, $course ) : (string) get_permalink( $quiz_id );
		return add_query_arg( 'ldae_cround', (int) $round, $url );
	}

	/**
	 * Notice at the top of a carry-forward quiz page from the second round on.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function notices( $content ) {
		if ( ! is_singular( 'sfwd-quiz' ) || ! in_the_loop() || ! is_main_query() || ! is_user_logged_in() ) {
			return $content;
		}
		$quiz_id = (int) get_the_ID();
		if ( ! self::applies( $quiz_id ) ) {
			return $content;
		}
		if ( self::is_passed( get_current_user_id(), $quiz_id ) ) {
			// Passed (1.0.37): the quiz can still be taken, with this notice.
			$message = self::message( 'passed_closed', __( 'You have already passed this quiz, so you don\'t need to take it again. You can still retake it for practice; it won\'t change your result.', 'quiz-answers-extender-bulk-import-for-learndash' ), $quiz_id, self::progress_vars( self::state( get_current_user_id(), $quiz_id ), $quiz_id ) );
			return LDAE_Progression::notice_html( $message, '', '', 'skip' ) . $content;
		}
		$state = self::state( get_current_user_id(), $quiz_id );
		if ( empty( $state['history'] ) ) {
			return $content;
		}
		$vars          = self::progress_vars( $state, $quiz_id );
		$vars['round'] = (string) ( count( (array) $state['history'] ) + 1 );
		$message       = self::message(
			'round',
			sprintf(
				/* translators: 1: round number, 2: correct answers so far, 3: correct answers required, 4: questions in this round */
				_n( 'Round %1$d: you have %2$d of the %3$d correct answers you need. Answer the %4$d question below correctly to pass.', 'Round %1$d: you have %2$d of the %3$d correct answers you need. Answer the %4$d questions below correctly to pass.', (int) $vars['needed'], 'quiz-answers-extender-bulk-import-for-learndash' ),
				(int) $vars['round'],
				(int) $vars['correct'],
				(int) $vars['target'],
				(int) $vars['needed']
			),
			$quiz_id,
			$vars
		);
		return LDAE_Progression::notice_html( $message, '', '', 'info' ) . $content;
	}

	// Results screen.

	/**
	 * Load the results-screen script (shared with quiz chains) and notice styles on carry-forward
	 * quiz pages.
	 */
	public static function enqueue() {
		if ( ! is_user_logged_in() || ! is_singular( 'sfwd-quiz' ) ) {
			return;
		}
		$quiz_id = (int) get_queried_object_id();
		if ( ! self::applies( $quiz_id ) ) {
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
				'quizId'       => $quiz_id,
				'courseId'     => LDAE_Progression::primary_course( $quiz_id ),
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
	 * AJAX: what to show on the results screen after the latest attempt.
	 */
	public static function ajax_status() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'bad_nonce' ), 403 );
		}
		$none    = array( 'action' => 'none' );
		$user_id = get_current_user_id();
		$quiz_id = isset( $_POST['quiz_post_id'] ) ? absint( wp_unslash( $_POST['quiz_post_id'] ) ) : 0;
		$course  = isset( $_POST['course_id'] ) ? absint( wp_unslash( $_POST['course_id'] ) ) : 0;
		if ( ! $quiz_id || ! self::applies( $quiz_id, $user_id ) ) {
			wp_send_json_success( $none );
		}
		$state = self::state( $user_id, $quiz_id );
		$last  = isset( $state['last'] ) ? (array) $state['last'] : array();
		if ( empty( $last['time'] ) || time() - (int) $last['time'] > LDAE_Progression::STATUS_WINDOW ) {
			wp_send_json_success( $none );
		}
		$vars = self::progress_vars( $state, $quiz_id );
		switch ( isset( $last['outcome'] ) ? $last['outcome'] : '' ) {
			case 'passed':
				$data = array(
					'action'     => 'lesson',
					'message'    => self::message(
						'pass',
						sprintf(
							/* translators: %d: correct answers required */
							__( 'You now have all %d correct answers you need. You passed!', 'quiz-answers-extender-bulk-import-for-learndash' ),
							(int) $vars['target']
						),
						$quiz_id,
						$vars
					),
				);
				break;
			case 'none':
				// A retake after passing (1.0.37): allowed, changes nothing.
				$data = array(
					'action'  => 'skip',
					'message' => self::message( 'retake', __( 'You have already passed this quiz, so you don\'t need to take it again. This attempt doesn\'t change your result.', 'quiz-answers-extender-bulk-import-for-learndash' ), $quiz_id, $vars ),
				);
				break;
			case 'next':
				$round = (int) $vars['round'] + 1;
				if ( (int) $vars['reused'] > 0 ) {
					$default = sprintf(
						/* translators: 1: correct in this round, 2: questions in this round, 3: correct answers so far, 4: correct answers required, 5: questions in the next round */
						_n( 'You answered %1$d of %2$d correctly. You now have %3$d of the %4$d correct answers you need. Your next round has %5$d question. You have now seen every question, so questions you answered incorrectly before can come back.', 'You answered %1$d of %2$d correctly. You now have %3$d of the %4$d correct answers you need. Your next round has %5$d questions. You have now seen every question, so questions you answered incorrectly before can come back.', (int) $vars['needed'], 'quiz-answers-extender-bulk-import-for-learndash' ),
						(int) $vars['round_correct'],
						(int) $vars['round_total'],
						(int) $vars['correct'],
						(int) $vars['target'],
						(int) $vars['needed']
					);
				} else {
					$default = sprintf(
						/* translators: 1: correct in this round, 2: questions in this round, 3: correct answers so far, 4: correct answers required, 5: questions in the next round */
						_n( 'You answered %1$d of %2$d correctly. You now have %3$d of the %4$d correct answers you need. Your next round has %5$d new question.', 'You answered %1$d of %2$d correctly. You now have %3$d of the %4$d correct answers you need. Your next round has %5$d new questions.', (int) $vars['needed'], 'quiz-answers-extender-bulk-import-for-learndash' ),
						(int) $vars['round_correct'],
						(int) $vars['round_total'],
						(int) $vars['correct'],
						(int) $vars['target'],
						(int) $vars['needed']
					);
				}
				$url  = self::quiz_url( $quiz_id, $course, $round );
				$data = array(
					'action'     => 'next',
					'message'    => self::message( 'next', $default, $quiz_id, $vars ),
					'label'      => __( 'Start the next round', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'        => $url,
					'no_restart' => true,
				);
				break;
			case 'stale':
				$url  = self::quiz_url( $quiz_id, $course, (int) $vars['round'] );
				$data = array(
					'action'     => 'locked',
					'message'    => self::message( 'stale', __( 'This attempt was on an earlier set of questions, so it doesn\'t count. Please take your current round.', 'quiz-answers-extender-bulk-import-for-learndash' ), $quiz_id, $vars ),
					'label'      => __( 'Go to your current round', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'url'        => $url,
					'no_restart' => true,
				);
				break;
			default:
				$data = $none;
		}
		wp_send_json_success( LDAE_Progression::with_message_colors( $data ) );
	}

	// Quiz box.

	/**
	 * Register the "Carry correct answers forward" box on quizzes.
	 */
	public static function add_quiz_box() {
		add_meta_box(
			'ldae-carry-forward',
			__( 'Carry correct answers forward', 'quiz-answers-extender-bulk-import-for-learndash' ),
			array( __CLASS__, 'render_quiz_box' ),
			'sfwd-quiz',
			'side',
			'default'
		);
	}

	/**
	 * Render the box, with checks of the LearnDash settings carry-forward relies on.
	 *
	 * @param WP_Post $post Quiz.
	 */
	public static function render_quiz_box( $post ) {
		wp_nonce_field( self::BOX_NONCE, self::BOX_NONCE );
		$on = self::quiz_on( $post->ID );
		echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD ) . '" value="1"' . checked( $on, true, false ) . ' /> ' . esc_html__( 'Carry correct answers forward', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'Correct answers count toward the "Display subset of questions" number. After a fail, the student gets only as many new questions as they still need, never one they have already had (while unseen questions are left). Correct answers are kept until the student passes.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';

		if ( ! self::enabled() ) {
			echo '<p class="ldae-field__note">' . esc_html__( 'Carry-forward quizzes are turned off in the plugin settings, so this has no effect yet.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		if ( ! $on ) {
			return;
		}
		$ld    = self::ld_settings( $post->ID );
		$bank  = count( self::bank( $post->ID ) );
		$lines = array();
		if ( false === $ld['subset'] || $ld['target'] <= 0 ) {
			$lines[] = __( 'Turn on "Display subset of questions" in the quiz settings (Custom Question Ordering, Random Order). Its number is the number of correct answers required.', 'quiz-answers-extender-bulk-import-for-learndash' );
		} else {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: correct answers required, 2: questions in the bank */
					__( 'Correct answers required: %1$d. Question bank: %2$d questions.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					$ld['target'],
					$bank
				)
			) . '</p>';
			if ( $bank < $ld['target'] ) {
				$lines[] = __( 'The bank has fewer questions than the number required, so students can never pass. Add questions or lower the subset number.', 'quiz-answers-extender-bulk-import-for-learndash' );
			} elseif ( $bank < 3 * $ld['target'] ) {
				$lines[] = sprintf(
					/* translators: %d: suggested number of questions */
					__( 'Small bank: students who need several rounds will see questions they answered incorrectly again. At least %d questions are suggested.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					3 * $ld['target']
				);
			}
		}
		if ( null !== $ld['passing'] && $ld['passing'] < 100 ) {
			$lines[] = __( 'Set the passing score to 100%, so LearnDash passes the quiz exactly when the required number of correct answers is reached.', 'quiz-answers-extender-bulk-import-for-learndash' );
		}
		if ( false === $ld['statistics'] ) {
			$lines[] = __( 'Turn on "Statistics" in the quiz settings: the correct answers of each round are read from them.', 'quiz-answers-extender-bulk-import-for-learndash' );
		}
		$conflict = self::conflict( $post->ID );
		if ( 'chain' === $conflict ) {
			$lines[] = __( 'This quiz is part of a quiz chain, so carry-forward is not used for it.', 'quiz-answers-extender-bulk-import-for-learndash' );
		} elseif ( 'exam' === $conflict ) {
			$lines[] = __( 'This quiz is an exam version, so carry-forward is not used for it.', 'quiz-answers-extender-bulk-import-for-learndash' );
		}
		$lines = array_merge( $lines, self::ld_warnings() );
		foreach ( $lines as $line ) {
			echo '<p class="ldae-field__note">' . esc_html( $line ) . '</p>';
		}
	}

	/**
	 * Save the box.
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
		if ( ! empty( $_POST[ self::FIELD ] ) ) {
			update_post_meta( $post_id, self::QUIZ_META, '1' );
		} else {
			delete_post_meta( $post_id, self::QUIZ_META );
		}
	}

	// Student profile.

	/**
	 * "Carry-forward quizzes" on a student's profile: progress per quiz and a reset.
	 *
	 * @param WP_User $user Profile user.
	 */
	public static function render_user_quizzes( $user ) {
		if ( ! ( $user instanceof WP_User ) || ! current_user_can( LDAE_Settings::capability() ) ) {
			return;
		}
		$states = self::get_states( $user->ID );
		if ( ! $states ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Carry-forward quizzes', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</h2>';
		wp_nonce_field( 'ldae_reset_carry_' . $user->ID, 'ldae_reset_carry_nonce' );
		echo '<table class="widefat striped" style="max-width:900px;margin-bottom:16px"><thead><tr><th>' . esc_html__( 'Quiz', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Progress', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Status', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Reset', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th></tr></thead><tbody>';
		foreach ( $states as $quiz_id => $state ) {
			if ( ! is_array( $state ) || ! absint( $quiz_id ) ) {
				continue;
			}
			$quiz_id = absint( $quiz_id );
			$bank    = self::bank( $quiz_id );
			$lines   = array(
				sprintf(
					/* translators: 1: correct answers so far, 2: correct answers required */
					__( 'Correct answers: %1$d of %2$d', 'quiz-answers-extender-bulk-import-for-learndash' ),
					count( array_intersect( self::ids( $state, 'correct' ), $bank ) ),
					isset( $state['target'] ) ? (int) $state['target'] : 0
				),
				sprintf(
					/* translators: 1: questions given, 2: questions in the bank */
					__( 'Questions given: %1$d of %2$d in the bank', 'quiz-answers-extender-bulk-import-for-learndash' ),
					count( array_intersect( self::ids( $state, 'given' ), $bank ) ),
					count( $bank )
				),
			);
			$current = array_intersect( self::ids( $state, 'current' ), $bank );
			if ( $current && empty( $state['passed'] ) ) {
				$lines[] = sprintf(
					/* translators: 1: questions in the current round, 2: correct answers still needed */
					__( 'Current round: %1$d questions (%2$d correct answers still needed)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					count( $current ),
					self::needed( $state, $bank )
				);
			}
			if ( ! empty( $state['served'] ) && is_array( $state['served'] ) ) {
				$served  = $state['served'];
				$lines[] = sprintf(
					/* translators: 1: number of questions, 2: request, 3: date and time */
					__( 'Last loaded by LearnDash: %1$d questions (%2$s, %3$s)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					isset( $served['count'] ) ? (int) $served['count'] : 0,
					'page' === ( isset( $served['where'] ) ? $served['where'] : '' ) ? __( 'quiz page', 'quiz-answers-extender-bulk-import-for-learndash' ) : __( 'quiz data request', 'quiz-answers-extender-bulk-import-for-learndash' ),
					isset( $served['time'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $served['time'] ) : ''
				);
			} elseif ( empty( $state['passed'] ) ) {
				$lines[] = __( 'LearnDash has not loaded this student\'s round through the plugin yet (since 1.0.40).', 'quiz-answers-extender-bulk-import-for-learndash' );
			}
			foreach ( isset( $state['history'] ) ? (array) $state['history'] : array() as $entry ) {
				$lines[] = sprintf(
					/* translators: 1: round number, 2: correct, 3: questions, 4: total correct so far */
					__( 'Round %1$d: %2$d of %3$d correct (total %4$d)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					isset( $entry['round'] ) ? (int) $entry['round'] : 0,
					isset( $entry['correct'] ) ? (int) $entry['correct'] : 0,
					isset( $entry['given'] ) ? (int) $entry['given'] : 0,
					isset( $entry['total'] ) ? (int) $entry['total'] : 0
				);
			}
			$status = ! empty( $state['passed'] ) ? __( 'Passed', 'quiz-answers-extender-bulk-import-for-learndash' ) : __( 'In progress', 'quiz-answers-extender-bulk-import-for-learndash' );
			$report = add_query_arg(
				array(
					'page' => self::REPORT_PAGE,
					'user' => $user->ID,
					'quiz' => $quiz_id,
				),
				admin_url( 'admin.php' )
			);
			echo '<tr><td>' . esc_html( get_the_title( $quiz_id ) ) . '<br /><a href="' . esc_url( $report ) . '">' . esc_html__( 'View report', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</a></td><td>';
			echo implode( '<br />', array_map( 'esc_html', $lines ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each line escaped.
			echo '</td><td>' . esc_html( $status ) . '</td>';
			echo '<td><label><input type="checkbox" name="ldae_reset_carry[]" value="' . esc_attr( (string) $quiz_id ) . '" /> ' . esc_html__( 'Reset', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</label></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( '"Reset" clears the student\'s carried-forward correct answers and the questions they have been given for that quiz: the next time they open it, they start again with a full first round, even if LearnDash still shows the quiz as complete. Then update the profile. LearnDash attempts, scores and progress are not changed.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
	}

	/**
	 * Profile save: reset the quizzes ticked in the "Carry-forward quizzes" table.
	 *
	 * @param int $user_id Student whose profile is saved.
	 */
	public static function save_user_resets( $user_id ) {
		$user_id = (int) $user_id;
		if ( empty( $_POST['ldae_reset_carry'] ) || ! isset( $_POST['ldae_reset_carry_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['ldae_reset_carry_nonce'] ) ), 'ldae_reset_carry_' . $user_id ) ) {
			return;
		}
		if ( ! current_user_can( LDAE_Settings::capability() ) || ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		$ids     = array_map( 'absint', (array) wp_unslash( $_POST['ldae_reset_carry'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint.
		$states  = self::get_states( $user_id );
		$changed = false;
		foreach ( $ids as $quiz_id ) {
			if ( ! $quiz_id || ! isset( $states[ $quiz_id ] ) ) {
				continue;
			}
			$old                = is_array( $states[ $quiz_id ] ) ? $states[ $quiz_id ] : array();
			$states[ $quiz_id ] = array(
				'processed' => isset( $old['processed'] ) ? (array) $old['processed'] : array(),
				'reset'     => time(), // Start again with rounds even though LearnDash shows the quiz complete (1.0.37).
			);
			LDAE_Progression::log( $user_id, LDAE_Progression::primary_course( $quiz_id ), $quiz_id, 'carry_reset_by_admin', null );
			$changed = true;
		}
		if ( $changed ) {
			update_user_meta( $user_id, self::STATE_META, $states );
		}
	}

	// Report (1.0.38).

	/**
	 * Register the report page (not shown in the menu; opened from the student's profile).
	 */
	public static function register_report_page() {
		add_submenu_page(
			'options.php',
			__( 'Carry-forward report', 'quiz-answers-extender-bulk-import-for-learndash' ),
			__( 'Carry-forward report', 'quiz-answers-extender-bulk-import-for-learndash' ),
			LDAE_Settings::capability(),
			self::REPORT_PAGE,
			array( __CLASS__, 'render_report' )
		);
	}

	/**
	 * One round's questions from LearnDash's statistics: ProQuiz question ID => row
	 * ( correct, answered, response ).
	 *
	 * @param int $ref Statistic reference ID.
	 * @return array<int,array>
	 */
	private static function statistic_rows( $ref ) {
		global $wpdb;
		$ref = absint( $ref );
		if ( ! $ref ) {
			return array();
		}
		$table = class_exists( 'LDLMS_DB' ) && method_exists( 'LDLMS_DB', 'get_table_name' ) ? (string) LDLMS_DB::get_table_name( 'quiz_statistic' ) : '';
		$table = esc_sql( '' !== $table ? $table : $wpdb->prefix . 'learndash_pro_quiz_statistic' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT question_id, correct_count, incorrect_count, answer_data FROM `{$table}` WHERE statistic_ref_id = %d", $ref ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$response = null !== $row['answer_data'] ? json_decode( (string) $row['answer_data'], true ) : null;
			$out[ absint( $row['question_id'] ) ] = array(
				'correct'  => (int) $row['correct_count'] > 0 && 0 === (int) $row['incorrect_count'],
				'answered' => (int) $row['correct_count'] > 0 || (int) $row['incorrect_count'] > 0,
				'response' => $response,
			);
		}
		return $out;
	}

	/**
	 * Plain text of an answer option.
	 *
	 * @param object $answer WpProQuiz_Model_AnswerTypes.
	 * @return string
	 */
	private static function answer_text( $answer ) {
		$text = method_exists( $answer, 'getAnswer' ) ? (string) $answer->getAnswer() : '';
		return trim( wp_strip_all_tags( do_shortcode( $text ) ) );
	}

	/**
	 * The student's answer and the correct answer of a question, as text.
	 *
	 * @param WpProQuiz_Model_Question $model    Question.
	 * @param mixed                    $response Saved response (LearnDash statistics).
	 * @return array( 'given' => string, 'correct' => string )
	 */
	private static function answer_summary( $model, $response ) {
		$type    = (string) $model->getAnswerType();
		$options = (array) $model->getAnswerData();
		$given   = array();
		$correct = array();
		if ( in_array( $type, array( 'single', 'multiple' ), true ) ) {
			foreach ( array_values( $options ) as $i => $option ) {
				if ( is_array( $response ) && ! empty( $response[ $i ] ) ) {
					$given[] = self::answer_text( $option );
				}
				if ( method_exists( $option, 'isCorrect' ) && $option->isCorrect() ) {
					$correct[] = self::answer_text( $option );
				}
			}
		} elseif ( 'free_answer' === $type ) {
			if ( is_array( $response ) && isset( $response[0] ) && is_scalar( $response[0] ) ) {
				$given[] = trim( (string) $response[0] );
			}
			foreach ( $options as $option ) {
				$correct[] = str_replace( array( "\r\n", "\n" ), ' / ', self::answer_text( $option ) );
			}
		} else {
			if ( is_array( $response ) ) {
				array_walk_recursive(
					$response,
					static function ( $value ) use ( &$given ) {
						if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
							$given[] = trim( (string) $value );
						}
					}
				);
			}
			$correct[] = __( '(see the question)', 'quiz-answers-extender-bulk-import-for-learndash' );
		}
		return array(
			'given'   => implode( '; ', $given ),
			'correct' => implode( '; ', $correct ),
		);
	}

	/**
	 * The report: every round of one student on one carry-forward quiz, each question asked
	 * with the student's answer, the correct answer and the result. Printable (Save as PDF).
	 */
	public static function render_report() {
		if ( ! current_user_can( LDAE_Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view this report.', 'quiz-answers-extender-bulk-import-for-learndash' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only, IDs read with absint().
		$user_id = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0;
		$quiz_id = isset( $_GET['quiz'] ) ? absint( $_GET['quiz'] ) : 0;
		// phpcs:enable
		$user  = $user_id ? get_userdata( $user_id ) : false;
		$state = ( $user && $quiz_id ) ? self::state( $user_id, $quiz_id ) : array();
		echo '<div class="wrap ldae-carry-report">';
		echo '<style>.ldae-carry-report table{max-width:1000px;margin:8px 0 24px}.ldae-carry-report .ldae-ok{color:#067647;font-weight:600}.ldae-carry-report .ldae-bad{color:#b42318;font-weight:600}.ldae-carry-report .ldae-muted{color:#646970}@media print{#adminmenumain,#wpadminbar,#wpfooter,.ldae-no-print,.notice,.update-nag{display:none!important}#wpcontent,#wpbody-content{margin:0!important;padding:0!important}.ldae-carry-report table{max-width:none;width:100%}.ldae-carry-report h2{break-after:avoid}.ldae-carry-report tr{break-inside:avoid}}</style>';
		echo '<h1>' . esc_html__( 'Carry-forward report', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</h1>';
		if ( ! $user || ! $state ) {
			echo '<p>' . esc_html__( 'No carry-forward progress was found for this student and quiz.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p></div>';
			return;
		}
		$bank    = self::bank( $quiz_id );
		$course  = LDAE_Progression::primary_course( $quiz_id );
		$format  = trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		$correct = count( array_intersect( self::ids( $state, 'correct' ), $bank ) );
		$target  = isset( $state['target'] ) ? (int) $state['target'] : 0;

		echo '<p class="ldae-no-print"><button type="button" class="button button-primary" onclick="window.print()">' . esc_html__( 'Print / Save as PDF', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</button> <a class="button" href="' . esc_url( get_edit_user_link( $user_id ) ) . '">' . esc_html__( 'Back to the profile', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</a></p>';
		echo '<table class="widefat striped"><tbody>';
		$rows = array(
			__( 'Student', 'quiz-answers-extender-bulk-import-for-learndash' ) => $user->display_name . ' (' . $user->user_email . ')',
			__( 'Quiz', 'quiz-answers-extender-bulk-import-for-learndash' )    => get_the_title( $quiz_id ),
		);
		if ( $course ) {
			$rows[ __( 'Course', 'quiz-answers-extender-bulk-import-for-learndash' ) ] = get_the_title( $course );
		}
		/* translators: 1: correct answers, 2: correct answers required */
		$rows[ __( 'Correct answers', 'quiz-answers-extender-bulk-import-for-learndash' ) ] = sprintf( __( '%1$d of %2$d required', 'quiz-answers-extender-bulk-import-for-learndash' ), $correct, $target );
		$rows[ __( 'Status', 'quiz-answers-extender-bulk-import-for-learndash' ) ]          = ! empty( $state['passed'] )
			/* translators: %s: date and time */
			? ( ! empty( $state['passed_at'] ) ? sprintf( __( 'Passed on %s', 'quiz-answers-extender-bulk-import-for-learndash' ), wp_date( $format, (int) $state['passed_at'] ) ) : __( 'Passed', 'quiz-answers-extender-bulk-import-for-learndash' ) )
			: __( 'In progress', 'quiz-answers-extender-bulk-import-for-learndash' );
		/* translators: %s: date and time */
		$rows[ __( 'Report created', 'quiz-answers-extender-bulk-import-for-learndash' ) ] = wp_date( $format );
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row" style="width:200px">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$history = isset( $state['history'] ) ? (array) $state['history'] : array();
		if ( ! $history ) {
			echo '<p>' . esc_html__( 'No rounds have been submitted yet.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		}
		foreach ( $history as $entry ) {
			$entry = (array) $entry;
			echo '<h2>' . esc_html(
				sprintf(
					/* translators: 1: round number, 2: date and time, 3: correct, 4: questions, 5: total correct so far */
					__( 'Round %1$d, %2$s: %3$d of %4$d correct (total %5$d)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					isset( $entry['round'] ) ? (int) $entry['round'] : 0,
					! empty( $entry['time'] ) ? wp_date( $format, (int) $entry['time'] ) : '',
					isset( $entry['correct'] ) ? (int) $entry['correct'] : 0,
					isset( $entry['given'] ) ? (int) $entry['given'] : 0,
					isset( $entry['total'] ) ? (int) $entry['total'] : 0
				)
			) . '</h2>';
			$stats     = self::statistic_rows( isset( $entry['ref'] ) ? (int) $entry['ref'] : 0 );
			$questions = ! empty( $entry['questions'] ) ? array_map( 'intval', (array) $entry['questions'] ) : array_keys( $stats );
			if ( ! $questions || ! $stats ) {
				echo '<p class="ldae-muted">' . esc_html__( 'Question details are not available for this round (it was taken before version 1.0.38, or the quiz\'s Statistics were off).', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
				continue;
			}
			echo '<table class="widefat striped"><thead><tr><th style="width:30px">#</th><th>' . esc_html__( 'Question', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Student\'s answer', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th>' . esc_html__( 'Correct answer', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th><th style="width:110px">' . esc_html__( 'Result', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</th></tr></thead><tbody>';
			$n = 0;
			foreach ( $questions as $pro_id ) {
				$model = self::model( $pro_id );
				if ( ! $model ) {
					continue;
				}
				$row     = isset( $stats[ $pro_id ] ) ? $stats[ $pro_id ] : array(
					'correct'  => false,
					'answered' => false,
					'response' => null,
				);
				$summary = self::answer_summary( $model, $row['response'] );
				$text    = trim( wp_strip_all_tags( do_shortcode( (string) $model->getQuestion() ) ) );
				$title   = trim( (string) $model->getTitle() );
				if ( $row['correct'] ) {
					$result = '<span class="ldae-ok">' . esc_html__( 'Correct', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
				} elseif ( $row['answered'] || '' !== $summary['given'] ) {
					$result = '<span class="ldae-bad">' . esc_html__( 'Incorrect', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
				} else {
					$result = '<span class="ldae-bad">' . esc_html__( 'Not answered', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
				}
				echo '<tr><td>' . (int) ( ++$n ) . '</td><td>' . ( '' !== $title && $title !== $text ? '<strong>' . esc_html( $title ) . '</strong><br />' : '' ) . esc_html( $text ) . '</td><td>' . esc_html( '' !== $summary['given'] ? $summary['given'] : '-' ) . '</td><td>' . esc_html( $summary['correct'] ) . '</td><td>' . $result . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $result is built from escaped parts.
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
