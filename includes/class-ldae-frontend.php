<?php
/**
 * Frontend: shows explanations under each answer in the results "View Questions" review.
 *
 * Explanations are NOT printed into the quiz markup (that would let students read them
 * in the page source before answering). They are fetched over AJAX:
 *  - end of quiz (setting "show_explanations_end_of_quiz"): when "View Questions" is clicked,
 *    returned only once the user has completed the quiz;
 *  - after each question (setting "show_explanations_after_check"): when "Check" has been
 *    graded, returned only for questions LearnDash has already been asked to grade.
 *
 * Every decision uses the quiz's effective settings (LDAE_Settings::for_quiz(): site defaults
 * plus the quiz's own choices). A feature that is off for a quiz is refused by the server and
 * nothing is added to that quiz, so LearnDash's own behavior stays as it is.
 *
 * @package LDAE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Frontend: explanations on the quiz results review.
 */
final class LDAE_Frontend {

	const NONCE          = 'ldae_front';
	const COMPLETED_META = '_ldae_completed_quizzes';

	/** Transient prefix: questions a user sent to LearnDash for grading, per ProQuiz quiz. */
	const CHECKED_PREFIX = 'ldae_chk_';

	/** How long a graded question stays unlocked for per-question explanations (6 hours). */
	const CHECKED_TTL = 21600;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_ldae_get_quiz_explanations', array( __CLASS__, 'ajax_get_quiz_explanations' ) );
		add_action( 'wp_ajax_nopriv_ldae_get_quiz_explanations', array( __CLASS__, 'ajax_get_quiz_explanations' ) );
		add_action( 'learndash_quiz_completed', array( __CLASS__, 'mark_completed' ), 10, 2 );

		// After each question ("Check").
		add_action( 'wp_ajax_ldae_get_question_explanations', array( __CLASS__, 'ajax_get_question_explanations' ) );
		add_action( 'wp_ajax_nopriv_ldae_get_question_explanations', array( __CLASS__, 'ajax_get_question_explanations' ) );
		// Runs before LearnDash's own handler; reads the request only, never responds.
		add_action( 'wp_ajax_ld_adv_quiz_pro_ajax', array( __CLASS__, 'record_checked_answers' ), 1 );
	}

	/**
	 * Enqueue frontend assets on pages that can render a quiz.
	 */
	public static function enqueue() {
		$end_of_quiz = LDAE_Settings::is_enabled( LDAE_Settings::END_OF_QUIZ );
		$after_check = LDAE_Settings::is_enabled( LDAE_Settings::AFTER_CHECK );
		$overrides   = LDAE_Settings::quiz_overrides_enable_feedback();
		if ( ( ! $end_of_quiz && ! $after_check && ! $overrides ) || ! self::should_enqueue() ) {
			return; // Off site-wide and on no quiz: load nothing.
		}
		wp_enqueue_style( 'ldae-frontend', LDAE_URL . 'assets/css/frontend.css', array(), ldae_asset_version( 'assets/css/frontend.css' ) );
		wp_enqueue_script( 'ldae-frontend', LDAE_URL . 'assets/js/frontend.js', array( 'jquery' ), ldae_asset_version( 'assets/js/frontend.js' ), true );
		wp_localize_script(
			'ldae-frontend',
			'LDAE_Front',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::NONCE ),
				// Site defaults.
				'features'  => array(
					'endOfQuiz'   => $end_of_quiz,
					'perQuestion' => $after_check,
					'scope'       => (string) LDAE_Settings::get( LDAE_Settings::EXPLANATION_SCOPE ), // "all" or "selected".
				),
				// Effective settings of the quizzes this page shows (keyed by quiz post ID).
				'quizzes'   => (object) self::page_quiz_settings(),
				// Some quiz turns feedback on itself: quizzes the page could not identify are
				// asked about (the server answers "disabled" where it is off).
				'overrides' => $overrides,
				'i18n'     => array(
					'label'   => __( 'Explanation', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'loading' => __( 'Loading...', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'states'  => array(
						'correct'   => __( 'Why this is correct', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'incorrect' => __( 'Why your answer is incorrect', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'neutral'   => __( 'Explanation', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
				),
			)
		);
	}

	/**
	 * Settings of one quiz in the shape the script uses.
	 *
	 * @param int $quiz_post_id Quiz post ID.
	 * @return array
	 */
	private static function js_quiz_settings( $quiz_post_id ) {
		$values = LDAE_Settings::for_quiz( $quiz_post_id );
		return array(
			'proId'       => LDAE_Helpers::get_quiz_pro_id( $quiz_post_id ),
			'endOfQuiz'   => ! empty( $values[ LDAE_Settings::END_OF_QUIZ ] ),
			'perQuestion' => ! empty( $values[ LDAE_Settings::AFTER_CHECK ] ),
			'scope'       => isset( $values[ LDAE_Settings::EXPLANATION_SCOPE ] ) ? (string) $values[ LDAE_Settings::EXPLANATION_SCOPE ] : 'all',
		);
	}

	/**
	 * Effective settings of the quizzes shown on the current page: the quiz itself, and quizzes
	 * placed with the [ld_quiz] shortcode or the LearnDash quiz block.
	 *
	 * @return array<int,array>
	 */
	private static function page_quiz_settings() {
		$post = is_singular() ? get_queried_object() : null;
		if ( ! ( $post instanceof WP_Post ) ) {
			return array();
		}
		$ids = array();
		if ( 'sfwd-quiz' === $post->post_type ) {
			$ids[] = (int) $post->ID;
		}
		$content = (string) $post->post_content;
		if ( false !== strpos( $content, '[ld_quiz' ) && preg_match_all( '/' . get_shortcode_regex( array( 'ld_quiz' ) ) . '/', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$atts = shortcode_parse_atts( $match[3] );
				if ( is_array( $atts ) && ! empty( $atts['quiz_id'] ) ) {
					$ids[] = absint( $atts['quiz_id'] );
				}
			}
		}
		if ( function_exists( 'has_block' ) && has_block( 'learndash/ld-quiz', $post ) ) {
			$ids = array_merge( $ids, self::quiz_block_ids( parse_blocks( $content ) ) );
		}

		$out = array();
		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			if ( 'sfwd-quiz' === get_post_type( $id ) ) {
				$out[ $id ] = self::js_quiz_settings( $id );
			}
		}
		return $out;
	}

	/**
	 * Quiz IDs of LearnDash quiz blocks (nested blocks included).
	 *
	 * @param array $blocks Parsed blocks.
	 * @return int[]
	 */
	private static function quiz_block_ids( array $blocks ) {
		$ids = array();
		foreach ( $blocks as $block ) {
			if ( isset( $block['blockName'] ) && 'learndash/ld-quiz' === $block['blockName'] && ! empty( $block['attrs']['quiz_id'] ) ) {
				$ids[] = absint( $block['attrs']['quiz_id'] );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$ids = array_merge( $ids, self::quiz_block_ids( $block['innerBlocks'] ) );
			}
		}
		return $ids;
	}

	/**
	 * Only load assets where a quiz can be rendered.
	 *
	 * @return bool
	 */
	private static function should_enqueue() {
		$enqueue = false;
		if ( is_singular() ) {
			$post = get_queried_object();
			if ( $post instanceof WP_Post ) {
				$ld_types = array( 'sfwd-quiz', 'sfwd-courses', 'sfwd-lessons', 'sfwd-topic' );
				$enqueue  = in_array( $post->post_type, $ld_types, true )
					|| has_shortcode( $post->post_content, 'ld_quiz' )
					|| ( function_exists( 'has_block' ) && has_block( 'learndash/ld-quiz', $post ) );
			}
		}
		return (bool) apply_filters( 'ldae_enqueue_frontend', $enqueue );
	}

	/**
	 * Remember that a logged-in user completed a quiz (LearnDash fires this after saving results).
	 *
	 * @param array        $quizdata Quiz result data.
	 * @param WP_User|null $user     User.
	 */
	public static function mark_completed( $quizdata, $user = null ) {
		$user_id = ( $user instanceof WP_User ) ? (int) $user->ID : get_current_user_id();
		if ( ! $user_id || ! is_array( $quizdata ) || empty( $quizdata['quiz'] ) ) {
			return;
		}
		$quiz    = $quizdata['quiz'];
		$quiz_id = ( $quiz instanceof WP_Post ) ? (int) $quiz->ID : absint( $quiz );
		if ( ! $quiz_id ) {
			return;
		}
		$done = get_user_meta( $user_id, self::COMPLETED_META, true );
		$done = is_array( $done ) ? $done : array();

		$done[ $quiz_id ] = time();
		update_user_meta( $user_id, self::COMPLETED_META, $done );
	}

	/**
	 * AJAX: explanations for every supported question in a quiz.
	 */
	public static function ajax_get_quiz_explanations() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'bad_nonce' ), 403 );
		}

		$quiz_post_id    = isset( $_POST['quiz_post_id'] ) ? absint( wp_unslash( $_POST['quiz_post_id'] ) ) : 0;
		$quiz_pro_id_raw = isset( $_POST['quiz_pro_id'] ) ? absint( wp_unslash( $_POST['quiz_pro_id'] ) ) : 0;

		if ( ! $quiz_post_id && $quiz_pro_id_raw ) {
			$quiz_post_id = LDAE_Helpers::get_quiz_post_id_by_pro_id( $quiz_pro_id_raw );
		}
		if ( ! $quiz_post_id || 'sfwd-quiz' !== get_post_type( $quiz_post_id ) ) {
			wp_send_json_error( array( 'code' => 'invalid_quiz' ), 400 );
		}
		if ( 'publish' !== get_post_status( $quiz_post_id ) && ! current_user_can( 'edit_post', $quiz_post_id ) ) {
			wp_send_json_error( array( 'code' => 'invalid_quiz' ), 400 );
		}
		if ( ! LDAE_Settings::quiz_enabled( $quiz_post_id, LDAE_Settings::END_OF_QUIZ ) ) {
			wp_send_json_error( array( 'code' => 'disabled' ), 200 ); // Off for this quiz (site default or its own choice). An expected answer, not an HTTP error, so browsers don't log it; frontend.js handles success:false the same way.
		}
		if ( ! self::can_view( $quiz_post_id ) ) {
			// JS retries a few times: LearnDash may still be saving the attempt.
			wp_send_json_error( array( 'code' => 'not_completed' ), 200 ); // Expected while LearnDash saves the attempt (frontend.js retries); not logged as a browser error.
		}

		$supported = LDAE_Helpers::supported_types();
		$allowed   = LDAE_Helpers::allowed_html();
		$questions = array();

		foreach ( LDAE_Helpers::get_quiz_question_ids( $quiz_post_id ) as $question_id ) {
			$explanations = LDAE_Helpers::get_explanations_by_pro( LDAE_Helpers::get_question_pro_id( $question_id ), $question_id );
			if ( empty( $explanations ) ) {
				continue;
			}
			if ( ! in_array( LDAE_Helpers::get_answer_type( $question_id ), $supported, true ) ) {
				continue;
			}
			$rendered = array();
			foreach ( $explanations as $index => $text ) {
				if ( '' !== $text ) {
					$rendered[ (string) $index ] = wp_kses( $text, $allowed ); // Escape late.
				}
			}
			if ( $rendered ) {
				$questions[] = array(
					'question_post_id' => (int) $question_id,
					'question_pro_id'  => LDAE_Helpers::get_question_pro_id( $question_id ),
					'explanations'     => $rendered,
				);
			}
		}

		// ProQuiz questions without an sfwd-question post (e.g. created in the legacy editor).
		$quiz_pro_id = LDAE_Helpers::get_quiz_pro_id( $quiz_post_id );
		$quiz_pro_id = $quiz_pro_id ? $quiz_pro_id : $quiz_pro_id_raw;
		$linked      = array_flip( array_filter( array_map( 'absint', LDAE_Helpers::get_quiz_question_map( $quiz_post_id ) ) ) );
		foreach ( $questions as $q ) {
			$linked[ $q['question_pro_id'] ] = true;
		}
		$unlinked = array();
		foreach ( LDAE_Helpers::get_pro_question_ids( $quiz_pro_id ) as $pro_id ) {
			if ( ! isset( $linked[ $pro_id ] ) ) {
				$unlinked[ $pro_id ] = LDAE_Helpers::pro_option_name( $pro_id );
			}
		}
		if ( $unlinked && function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( array_values( $unlinked ) ); // One query instead of one per question.
		}
		foreach ( array_keys( $unlinked ) as $pro_id ) {
			$explanations = LDAE_Helpers::get_unlinked_explanations( $pro_id ); // Also recovers after an ID change.
			if ( ! $explanations ) {
				continue;
			}
			$question = LDAE_Helpers::get_pro_question( $pro_id );
			if ( ! $question || ! in_array( (string) $question->getAnswerType(), $supported, true ) ) {
				continue;
			}
			$rendered = array();
			foreach ( $explanations as $index => $text ) {
				if ( '' !== $text ) {
					$rendered[ (string) $index ] = wp_kses( $text, $allowed );
				}
			}
			if ( $rendered ) {
				$questions[] = array(
					'question_post_id' => 0,
					'question_pro_id'  => (int) $pro_id,
					'explanations'     => $rendered,
				);
			}
		}

		wp_send_json_success(
			array(
				'questions' => $questions,
				'scope'     => self::quiz_scope( $quiz_post_id ),
			)
		);
	}

	/**
	 * Whether the current visitor may see the explanations of a quiz.
	 *
	 * @param int $quiz_post_id Quiz post ID.
	 * @return bool
	 */
	private static function can_view( $quiz_post_id ) {
		$user_id = get_current_user_id();

		if ( current_user_can( 'edit_post', $quiz_post_id ) ) {
			$allowed = true;
		} elseif ( $user_id ) {
			$allowed = self::user_completed_quiz( $user_id, $quiz_post_id );
		} else {
			$allowed = self::guest_allowed( $quiz_post_id );
		}

		return (bool) apply_filters( 'ldae_user_can_view_explanations', $allowed, $quiz_post_id, $user_id );
	}

	/**
	 * Whether a user has completed a quiz at least once.
	 *
	 * @param int $user_id      User ID.
	 * @param int $quiz_post_id Quiz post ID.
	 * @return bool
	 */
	private static function user_completed_quiz( $user_id, $quiz_post_id ) {
		$done = get_user_meta( $user_id, self::COMPLETED_META, true );
		if ( is_array( $done ) && isset( $done[ $quiz_post_id ] ) ) {
			return true;
		}
		// LearnDash's own attempt history.
		$attempts = get_user_meta( $user_id, '_sfwd-quizzes', true );
		if ( is_array( $attempts ) ) {
			foreach ( $attempts as $attempt ) {
				if ( is_array( $attempt ) && isset( $attempt['quiz'] ) && is_scalar( $attempt['quiz'] ) && (int) $attempt['quiz'] === (int) $quiz_post_id ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * LearnDash does not store guest attempts, so guests are allowed only for quizzes
	 * that are not in a course, or in an "open" course. Filterable.
	 *
	 * @param int $quiz_post_id Quiz post ID.
	 * @return bool
	 */
	private static function guest_allowed( $quiz_post_id ) {
		$allowed = true;
		if ( function_exists( 'learndash_get_course_id' ) ) {
			$course_id = (int) learndash_get_course_id( $quiz_post_id );
			if ( $course_id && function_exists( 'learndash_get_setting' ) ) {
				$allowed = ( 'open' === learndash_get_setting( $course_id, 'course_price_type' ) );
			}
		}
		return (bool) apply_filters( 'ldae_allow_guest_explanations', $allowed, $quiz_post_id );
	}

	// After each question ("Check").

	/**
	 * Note which questions a logged-in user sent to LearnDash for grading.
	 *
	 * LearnDash grades answers on the server: the Check button posts
	 * action=ld_adv_quiz_pro_ajax, func=checkAnswers, data[quizId], data[responses] (JSON keyed
	 * by ProQuiz question ID). This runs before LearnDash's handler, only reads the request and
	 * never outputs anything, so LearnDash's grading is unaffected. Explanations for a question
	 * are then served only after LearnDash has been asked to grade it, which reveals nothing the
	 * student could not already learn from LearnDash's own Check result.
	 */
	public static function record_checked_answers() {
		$user_id = get_current_user_id();
		if ( ! $user_id || ( ! LDAE_Settings::is_enabled( LDAE_Settings::AFTER_CHECK ) && ! LDAE_Settings::quiz_overrides_enable_feedback() ) ) {
			return; // Off site-wide and no quiz turns feedback on.
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- LearnDash verifies its own request; only IDs are read here.
		$func = isset( $_POST['func'] ) && is_scalar( $_POST['func'] ) ? sanitize_text_field( wp_unslash( $_POST['func'] ) ) : '';
		if ( 'checkAnswers' !== $func || empty( $_POST['data'] ) || ! is_array( $_POST['data'] ) ) {
			return;
		}
		$data = wp_unslash( $_POST['data'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only absint() values are used.
		// phpcs:enable

		// Only record for quizzes where "after each question" is on.
		$quiz_post_id = isset( $data['quiz'] ) && is_scalar( $data['quiz'] ) ? absint( $data['quiz'] ) : 0;
		if ( ! $quiz_post_id && isset( $data['quizId'] ) && is_scalar( $data['quizId'] ) ) {
			$quiz_post_id = LDAE_Helpers::get_quiz_post_id_by_pro_id( absint( $data['quizId'] ) );
		}
		$enabled = $quiz_post_id
			? LDAE_Settings::quiz_enabled( $quiz_post_id, LDAE_Settings::AFTER_CHECK )
			: LDAE_Settings::is_enabled( LDAE_Settings::AFTER_CHECK );
		if ( ! $enabled ) {
			return;
		}

		$quiz_ids = array();
		if ( isset( $data['quizId'] ) && is_scalar( $data['quizId'] ) ) {
			$quiz_ids[] = absint( $data['quizId'] );
		}
		if ( isset( $data['quiz'] ) && is_scalar( $data['quiz'] ) && absint( $data['quiz'] ) ) {
			$quiz_ids[] = LDAE_Helpers::get_quiz_pro_id( absint( $data['quiz'] ) );
		}
		$quiz_ids = array_unique( array_filter( $quiz_ids ) );

		$responses = isset( $data['responses'] ) ? $data['responses'] : array();
		if ( is_string( $responses ) ) {
			$responses = json_decode( $responses, true );
		}
		if ( ! $quiz_ids || ! is_array( $responses ) || ! $responses ) {
			return;
		}

		$question_ids = array_filter( array_map( 'absint', array_slice( array_keys( $responses ), 0, 500 ) ) );
		if ( ! $question_ids ) {
			return;
		}
		foreach ( $quiz_ids as $quiz_pro_id ) {
			$key     = self::checked_key( $user_id, $quiz_pro_id );
			$checked = get_transient( $key );
			$checked = is_array( $checked ) ? $checked : array();
			foreach ( $question_ids as $question_id ) {
				$checked[ $question_id ] = time();
			}
			set_transient( $key, $checked, self::CHECKED_TTL );
		}
	}

	/**
	 * AJAX: explanations of one question, after the student clicked "Check".
	 */
	public static function ajax_get_question_explanations() {
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'code' => 'bad_nonce' ), 403 );
		}

		$quiz_post_id    = isset( $_POST['quiz_post_id'] ) ? absint( wp_unslash( $_POST['quiz_post_id'] ) ) : 0;
		$quiz_pro_id_raw = isset( $_POST['quiz_pro_id'] ) ? absint( wp_unslash( $_POST['quiz_pro_id'] ) ) : 0;
		$question_pro_id = isset( $_POST['question_pro_id'] ) ? absint( wp_unslash( $_POST['question_pro_id'] ) ) : 0;

		if ( ! $quiz_post_id && $quiz_pro_id_raw ) {
			$quiz_post_id = LDAE_Helpers::get_quiz_post_id_by_pro_id( $quiz_pro_id_raw );
		}
		if ( ! $quiz_post_id || 'sfwd-quiz' !== get_post_type( $quiz_post_id ) ) {
			wp_send_json_error( array( 'code' => 'invalid_quiz' ), 400 );
		}
		if ( 'publish' !== get_post_status( $quiz_post_id ) && ! current_user_can( 'edit_post', $quiz_post_id ) ) {
			wp_send_json_error( array( 'code' => 'invalid_quiz' ), 400 );
		}

		if ( ! LDAE_Settings::quiz_enabled( $quiz_post_id, LDAE_Settings::AFTER_CHECK ) ) {
			wp_send_json_error( array( 'code' => 'disabled' ), 200 ); // Off for this quiz (site default or its own choice). An expected answer, not an HTTP error, so browsers don't log it; frontend.js handles success:false the same way.
		}

		$quiz_pro_id = LDAE_Helpers::get_quiz_pro_id( $quiz_post_id );
		$quiz_pro_id = $quiz_pro_id ? $quiz_pro_id : $quiz_pro_id_raw;
		$question    = LDAE_Helpers::get_pro_question( $question_pro_id );
		if ( ! $question || ! self::question_in_quiz( $question, $quiz_post_id, $quiz_pro_id ) ) {
			wp_send_json_error( array( 'code' => 'invalid_question' ), 400 );
		}
		if ( ! self::can_view_question( $quiz_post_id, $quiz_pro_id, $question_pro_id ) ) {
			// JS retries a few times: LearnDash may still be grading the answer.
			wp_send_json_error( array( 'code' => 'not_checked' ), 200 ); // Expected while LearnDash grades the answer (frontend.js retries); not logged as a browser error.
		}

		$rendered = array();
		if ( in_array( (string) $question->getAnswerType(), LDAE_Helpers::supported_types(), true ) ) {
			$post_id = LDAE_Helpers::get_question_post_id_by_pro_id( $question_pro_id );
			$allowed = LDAE_Helpers::allowed_html();
			foreach ( LDAE_Helpers::get_explanations_by_pro( $question_pro_id, $post_id ) as $index => $text ) {
				if ( '' !== $text ) {
					$rendered[ (string) $index ] = wp_kses( $text, $allowed ); // Escape late.
				}
			}
		}

		wp_send_json_success(
			array(
				'question_pro_id' => (int) $question_pro_id,
				'explanations'    => (object) $rendered,
				'scope'           => self::quiz_scope( $quiz_post_id ),
			)
		);
	}

	/**
	 * Whether a ProQuiz question belongs to a quiz (its own quiz, or shared through the Quiz Builder).
	 *
	 * @param WpProQuiz_Model_Question $question     Question.
	 * @param int                      $quiz_post_id Quiz post ID.
	 * @param int                      $quiz_pro_id  ProQuiz quiz ID.
	 * @return bool
	 */
	private static function question_in_quiz( $question, $quiz_post_id, $quiz_pro_id ) {
		if ( $quiz_pro_id && absint( $question->getQuizId() ) === (int) $quiz_pro_id ) {
			return true;
		}
		return in_array( (int) $question->getId(), array_values( LDAE_Helpers::get_quiz_question_map( $quiz_post_id ) ), true );
	}

	/**
	 * Whether the current visitor may see one question's explanations after "Check".
	 *
	 * Editors: always. Logged-in users: once LearnDash has been asked to grade the question
	 * (or the quiz is completed, as for the end-of-quiz review). Guests: same rule as the
	 * end-of-quiz review, because LearnDash keeps no guest records.
	 *
	 * @param int $quiz_post_id    Quiz post ID.
	 * @param int $quiz_pro_id     ProQuiz quiz ID.
	 * @param int $question_pro_id ProQuiz question ID.
	 * @return bool
	 */
	private static function can_view_question( $quiz_post_id, $quiz_pro_id, $question_pro_id ) {
		$user_id = get_current_user_id();

		if ( current_user_can( 'edit_post', $quiz_post_id ) ) {
			$allowed = true;
		} elseif ( $user_id ) {
			$checked = get_transient( self::checked_key( $user_id, $quiz_pro_id ) );
			$allowed = ( is_array( $checked ) && isset( $checked[ $question_pro_id ] ) ) || self::user_completed_quiz( $user_id, $quiz_post_id );
		} else {
			$allowed = self::guest_allowed( $quiz_post_id );
		}

		return (bool) apply_filters( 'ldae_user_can_view_question_explanations', $allowed, $quiz_post_id, $question_pro_id, $user_id );
	}

	/**
	 * "Explanations to show" of a quiz: "all" or "selected".
	 *
	 * @param int $quiz_post_id Quiz post ID.
	 * @return string
	 */
	private static function quiz_scope( $quiz_post_id ) {
		$values = LDAE_Settings::for_quiz( $quiz_post_id );
		return isset( $values[ LDAE_Settings::EXPLANATION_SCOPE ] ) ? (string) $values[ LDAE_Settings::EXPLANATION_SCOPE ] : 'all';
	}

	/**
	 * Transient key of the graded questions of a user in a quiz.
	 *
	 * @param int $user_id     User ID.
	 * @param int $quiz_pro_id ProQuiz quiz ID.
	 * @return string
	 */
	private static function checked_key( $user_id, $quiz_pro_id ) {
		return self::CHECKED_PREFIX . absint( $user_id ) . '_' . absint( $quiz_pro_id );
	}
}
