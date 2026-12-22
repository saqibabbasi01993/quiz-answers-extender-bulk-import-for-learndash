<?php
/**
 * Plugin settings: one option (ldae_settings) registered through the WordPress Settings API,
 * and the settings screen (LearnDash LMS > Quiz Answers Extender).
 *
 * Adding a setting
 * ----------------
 * Add one entry to fields() (or use the `ldae_settings_fields` filter from an add-on):
 *
 *     'my_new_setting' => array(
 *         'section'     => 'quiz_feedback',  // Key from sections().
 *         'type'        => 'toggle',         // Key from field_types().
 *         'label'       => __( 'My new setting', 'quiz-answers-extender-bulk-import-for-learndash' ),
 *         'description' => __( 'What it does.', 'quiz-answers-extender-bulk-import-for-learndash' ),
 *         'default'     => false,
 *     ),
 *
 * Then read it anywhere with LDAE_Settings::get( 'my_new_setting' ) or
 * LDAE_Settings::is_enabled( 'my_new_setting' ). Defaults, saving, sanitising and rendering
 * all come from that entry. New sections go in sections(); new field types (select, number,
 * text...) go in field_types() with a sanitize and a render callback.
 *
 * Optional keys:
 *  - 'per_quiz' => true   Each quiz gets a "Use site default / ..." dropdown for this setting
 *                         (quiz_label / quiz_options / quiz_description customise it).
 *  - 'depends_on'         Toggle keys; the setting is dimmed while all of them are off
 *                         ('depends_note' explains why).
 *
 * Per quiz: LDAE_Settings::for_quiz( $quiz_post_id ) returns the effective settings of a quiz
 * (site defaults with that quiz's own choices applied). Frontend code should use it.
 *
 * @package LDAE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings registry and settings page.
 */
final class LDAE_Settings {

	/** Option holding every setting as array( key => value ). */
	const OPTION = 'ldae_settings';

	/** Settings API option group. */
	const GROUP = 'ldae_settings';

	/** Admin page slug. */
	const PAGE_SLUG = 'ldae-settings';

	/** Setting: show explanations on the results "View Questions" review. */
	const END_OF_QUIZ = 'show_explanations_end_of_quiz';

	/** Setting: show explanations after the student clicks "Check". */
	const AFTER_CHECK = 'show_explanations_after_check';

	/** Setting: which answer options get an explanation ("all" or "selected"). */
	const EXPLANATION_SCOPE = 'explanation_display';

	/** Setting: conditional progression for paired quizzes. */
	const PROGRESSION = 'conditional_progression';

	/** Setting: topic-based conditional progression (topic quiz chains in lessons). */
	const TOPIC_PROGRESSION = 'topic_conditional_progression';

	/** Setting: cross-lesson conditional progression (topic quizzes across lessons). */
	const CROSS_PROGRESSION = 'cross_lesson_conditional_progression';

	/** Setting: maximum rounds of a lesson quiz chain (0 = unlimited). */
	const LESSON_MAX_CYCLES = 'lesson_chain_max_cycles';

	/** Setting: maximum rounds of a topic quiz chain (0 = unlimited). */
	const TOPIC_MAX_CYCLES = 'topic_chain_max_cycles';

	/** Setting: maximum rounds of a cross-lesson quiz chain (0 = unlimited). */
	const CROSS_MAX_CYCLES = 'cross_chain_max_cycles';

	/** Setting: custom pass / fail messages of lesson quiz chains (array; '' entries = default message). */
	const LESSON_MESSAGES = 'lesson_chain_messages';

	/** Setting: custom pass / fail messages of topic quiz chains (array; '' entries = default message). */
	const TOPIC_MESSAGES = 'topic_chain_messages';

	/** Setting: custom pass / fail messages of cross-lesson quiz chains (array; '' entries = default message). */
	const CROSS_MESSAGES = 'cross_chain_messages';

	/** Setting (1.0.29): colours of lesson quiz chain messages and notices (array; '' entries = built-in colour). */
	const LESSON_COLORS = 'lesson_chain_message_colors';

	/** Setting (1.0.29): colours of topic quiz chain messages and notices (array; '' entries = built-in colour). */
	const TOPIC_COLORS = 'topic_chain_message_colors';

	/** Setting (1.0.29): colours of cross-lesson quiz chain messages and notices (array; '' entries = built-in colour). */
	const CROSS_COLORS = 'cross_chain_message_colors';

	/** Colour parts each message can set (1.0.29). */
	const COLOR_PARTS = array( 'text', 'background', 'accent' );

	/** Setting: custom message shown to students when a quiz chain locks ('' = default message). */
	const LOCKED_MESSAGE = 'chain_locked_message';

	/** Setting: custom message when a passed cross-lesson chain has no rounds left for retakes ('' = default). */
	const RETAKES_CLOSED_MESSAGE = 'chain_retakes_closed_message';

	/** Setting (1.0.30): exam versions, a random version per student and a different one after a fail. */
	const EXAM_ROTATION = 'exam_rotation';

	/** Setting (1.0.30): attempts allowed per exam with versions. */
	const EXAM_ATTEMPTS = 'exam_rotation_attempts';

	/** Setting (1.0.34): hours a student must wait after a failed exam attempt before the next one (0 = no wait). */
	const EXAM_WAIT = 'exam_rotation_wait_hours';

	/** Setting (1.0.36): carry-forward quizzes (correct answers carried forward until the student passes). */
	const CARRY_FORWARD = 'carry_forward';

	/** Setting (1.0.36): custom carry-forward messages (array; '' entries = built-in message). */
	const CARRY_MESSAGES = 'carry_forward_messages';

	/** Setting (1.0.36): colours of carry-forward messages (array; '' entries = built-in colour). */
	const CARRY_COLORS = 'carry_forward_message_colors';

	/** Setting (1.0.32): custom exam version messages (array; '' entries = built-in message). */
	const EXAM_MESSAGES = 'exam_rotation_messages';

	/** Setting (1.0.32): colours of exam version messages (array; '' entries = built-in colour). */
	const EXAM_COLORS = 'exam_rotation_message_colors';

	/** Setting (1.0.41): seconds before the random final exam results screen moves on (0 = never). */
	const RFE_COUNTDOWN = 'random_final_exam_countdown';

	/** Setting (1.0.41): custom random final exam messages (array; '' entries = built-in message). */
	const RFE_MESSAGES = 'random_final_exam_messages';

	/** Setting (1.0.41): colours of random final exam messages and the exam card (array; '' entries = built-in colour). */
	const RFE_COLORS = 'random_final_exam_message_colors';

	/** Setting: remove all plugin data when the plugin is deleted (read by uninstall.php). */
	const DELETE_DATA = 'delete_data_on_uninstall';

	/** Quiz post meta holding that quiz's own choices: array( quiz_field_key => option ). */
	const QUIZ_META = '_ldae_quiz_settings';

	/** Transient: whether any quiz turns on feedback through its own settings ("yes"/"no"). */
	const OVERRIDES_TRANSIENT = 'ldae_quiz_overrides';

	/**
	 * Admin page hook suffix.
	 *
	 * @var string
	 */
	private static $hook_suffix = '';

	/**
	 * Parent menu the page was registered under.
	 *
	 * @var string
	 */
	private static $parent = '';

	/**
	 * Request cache of all().
	 *
	 * @var array|null
	 */
	private static $values = null;

	/**
	 * Request cache of for_quiz(), per quiz post ID.
	 *
	 * @var array
	 */
	private static $quiz_values = array();

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 1002 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( __CLASS__, 'capability' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LDAE_FILE ), array( __CLASS__, 'action_links' ), 20 );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'flush' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'flush' ) );
	}

	/**
	 * Capability required to change settings.
	 *
	 * @return string
	 */
	public static function capability() {
		return (string) apply_filters( 'ldae_settings_capability', 'manage_options' );
	}

	// Registry.

	/**
	 * Setting sections, in display order.
	 *
	 * @return array<string,array> section_key => array( 'title' => string, 'description' => string )
	 */
	public static function sections() {
		$sections = array(
			'quiz_feedback' => array(
				'title'       => __( 'Default quiz feedback', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'These defaults apply to every quiz, unless a quiz has its own choice in the "Answer explanations" box on its edit screen. Turn both switches off to keep LearnDash\'s standard behavior. LearnDash grading, results and course progress work the same either way.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			'progression'   => array(
				'title'       => __( 'Conditional quiz progression', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Quiz chains decide where a student goes after passing or failing a quiz. There are three types, one for each way a course can be built: pick the one that matches where your quizzes are placed (see "How this chain works" under each switch). Each type has its own switch here and is then turned on per lesson in the lesson\'s edit screen. A lesson uses only one type: lesson and topic chains take priority over cross-lesson chains. Pass or fail always comes from LearnDash; real attempts and scores are never changed. Administrators are never restricted: they can open every lesson, topic and quiz, and their own attempts don\'t move any chain (test chains with a student account).', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			'exam_versions' => array(
				'title'       => __( 'Exam versions (random rotation)', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'For courses that must rotate several versions of an exam. Give every version (a separate quiz in the course) the same name in the "Exam versions" box on its edit screen. Each student gets one version at random; after a fail, their next attempt is a version they have not had yet, also chosen at random. When all attempts are used without passing, the exam locks until an administrator resets it in the student\'s profile. Passing completes the other versions for the student, so the course can be completed. Pass or fail always comes from LearnDash; real attempts and scores are never changed. Administrators are not restricted (test with a student account).', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			'carry_forward' => array(
				'title'       => __( 'Carry-forward quizzes', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'For quizzes that require every question of a subset to be answered correctly (for example a 100% rule), without retaking the whole quiz. Turn it on here, then tick "Carry correct answers forward" in the box on each quiz\'s edit screen. The quiz\'s "Display subset of questions" number is the number of correct answers required, and all its questions are the bank. Correct answers are carried forward until the student passes; after a fail the student gets only as many questions as they still need, never one they have already had while unseen questions are left. Pass or fail always comes from LearnDash; real attempts and scores are never changed. Administrators are not restricted (test with a student account).', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			'random_final_exam' => array(
				'title'       => __( 'Random final exam', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Messages and colors of the random final exam. The exam itself is set up in the "Random final exam" box on the Final Exam 1 lesson\'s edit screen (turn it on, choose the Final Exam 2 lesson and tick the exam quizzes).', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			'data'          => array(
				'title'       => __( 'Plugin data', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'By default everything you set up is kept when the plugin is deleted, so deleting and re-installing (for example to update it) changes nothing: these settings, each quiz\'s own choices, lesson quiz chains, exam versions, random final exams, answer explanations and students\' chain and exam progress.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
		);
		return (array) apply_filters( 'ldae_settings_sections', $sections );
	}

	/**
	 * Setting definitions, in display order.
	 *
	 * @return array<string,array> setting_key => definition (see the file header).
	 */
	public static function fields() {
		$fields = array(
			self::END_OF_QUIZ => array(
				'section'     => 'quiz_feedback',
				'type'        => 'toggle',
				'label'       => __( 'Show answers and explanations at the end of the quiz', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'After the final submission, students click "View Questions" on the results screen and see the explanation under every answer option.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'     => true, // Behavior of every version before 1.0.5.
			),
			self::AFTER_CHECK => array(
				'section'     => 'quiz_feedback',
				'type'        => 'toggle',
				'label'       => __( 'Show answers and explanations after each question', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'When a student clicks "Check", the explanation appears under every answer option of that question. Works on quizzes with the LearnDash option "Display results after each submitted answer" turned on, which adds the Check button.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'     => false, // New feature: off until an administrator turns it on.
			),
			self::EXPLANATION_SCOPE => array(
				'section'     => 'quiz_feedback',
				'type'        => 'radio',
				'label'       => __( 'Explanations to show', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Applies to both the feedback after "Check" and the end-of-quiz review.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'options'     => array(
					'selected' => array(
						'label'       => __( 'Show explanation for the selected option only', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'description' => __( 'Only the answer the student chose gets an explanation.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
					'all'      => array(
						'label'       => __( 'Show explanations for all options', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'description' => __( 'Every answer option gets its explanation, correct and incorrect.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
				),
				'default'     => 'all', // Behavior of every earlier build.
				'per_quiz'     => true,
				'quiz_options' => array(
					'selected' => __( 'Selected option only', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'all'      => __( 'All answer options', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'depends_on'   => array( self::END_OF_QUIZ, self::AFTER_CHECK ),
				'depends_note' => __( 'Both feedback switches are off, so this only applies to quizzes that turn feedback on in their own settings.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			self::PROGRESSION       => array(
				'section'     => 'progression',
				'type'        => 'toggle',
				'label'       => __( 'Use quiz chains in lessons', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Only lessons with their quiz chain switched on are affected. Works with Linear course progression; logged-in students only.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'     => false, // New feature: off until an administrator turns it on.
				'structure'   => 'lesson', // Diagram of the course structure this chain type uses.
			),
			self::LESSON_MAX_CYCLES => array(
				'section'      => 'progression',
				'type'         => 'number',
				'label'        => __( 'Maximum rounds per lesson quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description'  => __( 'How many rounds a student gets: a round ends when they fail the last quiz of the chain. When they fail the last quiz of their final round, the chain locks: its quizzes can\'t be taken and nothing after it opens until an administrator resets the chain in the student\'s profile (Quiz chain activity). 0 = unlimited. Each lesson\'s chain box can override this with its own "Maximum rounds".', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'      => 0,
				'min'          => 0,
				'max'          => 100,
				'depends_on'   => array( self::PROGRESSION ),
				'depends_note' => __( 'Turn on the setting above to use this limit.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			self::LESSON_MESSAGES   => self::chain_messages_field( 'lesson', self::PROGRESSION ),
			self::TOPIC_PROGRESSION => array(
				'section'     => 'progression',
				'type'        => 'toggle',
				'label'       => __( 'Enable Topic-Based Conditional Quiz Progression', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Allow students to progress through topics and their associated quizzes within a lesson based on quiz results. If a student fails a quiz, they move to the next available topic. If they pass a quiz, the remaining topics and quizzes in that lesson are automatically marked as completed. Only lessons with "Treat this lesson\'s topic quizzes as a chain" switched on in their "Topic quiz chain" box are affected; logged-in students only.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'     => false, // New feature: off until an administrator turns it on.
				'structure'   => 'topic', // Diagram of the course structure this chain type uses.
			),
			self::TOPIC_MAX_CYCLES => array(
				'section'      => 'progression',
				'type'         => 'number',
				'label'        => __( 'Maximum rounds per topic quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description'  => __( 'How many rounds a student gets: a round ends when they fail the last quiz of the chain (its last topic). When they fail the last quiz of their final round, the chain locks: its quizzes can\'t be taken and nothing after it opens until an administrator resets the chain in the student\'s profile (Quiz chain activity). 0 = unlimited. Each lesson\'s chain box can override this with its own "Maximum rounds".', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'      => 0,
				'min'          => 0,
				'max'          => 100,
				'depends_on'   => array( self::TOPIC_PROGRESSION ),
				'depends_note' => __( 'Turn on the setting above to use this limit.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			self::TOPIC_MESSAGES    => self::chain_messages_field( 'topic', self::TOPIC_PROGRESSION ),
			self::CROSS_PROGRESSION => array(
				'section'     => 'progression',
				'type'        => 'toggle',
				'label'       => __( 'Enable Cross-Lesson Conditional Quiz Progression', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Allow students to progress between lessons based on the results of quizzes assigned to their topics. Students who fail a quiz move to the next lesson in the sequence. After the last lesson, the progression loops back to the first lesson. Passing any quiz completes the remaining lessons, topics, and associated quizzes in the progression chain. A chain is a run of consecutive lessons with "Include this lesson in a cross-lesson quiz chain" switched on in their "Cross-lesson quiz chain" box; lessons using a lesson quiz chain or a topic quiz chain are never part of one. Logged-in students only.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'     => false, // New feature: off until an administrator turns it on.
				'structure'   => 'cross', // Diagram of the course structure this chain type uses.
			),
			self::CROSS_MAX_CYCLES => array(
				'section'      => 'progression',
				'type'         => 'number',
				'label'        => __( 'Maximum rounds per cross-lesson quiz chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description'  => __( 'How many rounds a student gets: a round ends when they fail the last quiz of the chain (its last lesson). When they fail the last quiz of their final round, the chain locks: its quizzes can\'t be taken and nothing after it opens until an administrator resets the chain in the student\'s profile (Quiz chain activity). Passing also uses a round: after passing, the chain\'s quizzes can be retaken only while rounds are left, and each retake uses one; with 1 round they close as soon as the chain is passed. 0 = unlimited. Each lesson\'s chain box can override this with its own "Maximum rounds".', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'      => 0,
				'min'          => 0,
				'max'          => 100,
				'depends_on'   => array( self::CROSS_PROGRESSION ),
				'depends_note' => __( 'Turn on the setting above to use this limit.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			self::CROSS_MESSAGES    => self::chain_messages_field( 'cross', self::CROSS_PROGRESSION ),
			self::LOCKED_MESSAGE    => array(
				'section'      => 'progression',
				'type'         => 'textarea',
				'label'        => __( 'Locked quiz chain message (all rounds failed)', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description'  => __( 'Shown to students when a lesson, topic or cross-lesson quiz chain locks because they failed all their rounds: on the quiz results screen and on the lesson they are sent to. Not used after a student passes (see the next setting). Use {rounds} for the number of rounds. Plain text; line breaks are kept. Leave empty to show the default message (shown greyed out in the box).', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'      => '', // Empty = the built-in message.
				'placeholder'  => __( 'You have used all {rounds} rounds for this quiz sequence without passing, so its quizzes are locked. Please contact your instructor to unlock it.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'rows'         => 4,
				'maxlength'    => 1000,
				'depends_on'   => array( self::PROGRESSION, self::TOPIC_PROGRESSION, self::CROSS_PROGRESSION ),
				'depends_note' => __( 'Turn on a quiz chain setting above to use this message.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			self::RETAKES_CLOSED_MESSAGE => array(
				'section'      => 'progression',
				'type'         => 'textarea',
				'label'        => __( 'Retakes closed message (passed, no rounds left)', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description'  => __( 'Shown to students who already passed a cross-lesson quiz chain and have no rounds left, when they try to open or retake one of its quizzes: on the lesson they are sent to and on the quiz results screen. Plain text; line breaks are kept. Leave empty to show the default message (shown greyed out in the box).', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'      => '', // Empty = the built-in message.
				'placeholder'  => __( 'You have already passed this lesson sequence and have no rounds left, so its quizzes can\'t be retaken.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'rows'         => 3,
				'maxlength'    => 1000,
				'depends_on'   => array( self::CROSS_PROGRESSION ),
				'depends_note' => __( 'Turn on cross-lesson conditional quiz progression to use this message.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			// Colours of the chain messages (1.0.29). No section: they are rendered inside the
			// matching "... quiz chain messages" panel, next to each message box.
			self::LESSON_COLORS     => self::chain_colors_field( 'lesson' ),
			self::TOPIC_COLORS      => self::chain_colors_field( 'topic' ),
			self::CROSS_COLORS      => self::chain_colors_field( 'cross' ),
			self::EXAM_ROTATION     => array(
				'section'     => 'exam_versions',
				'type'        => 'toggle',
				'label'       => __( 'Rotate exam versions', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Only quizzes with an exam group in their "Exam versions" box are affected (at least two in the same course); logged-in students only. Works with Linear and Free form course progression. Quizzes that are part of a quiz chain are never used as exam versions.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'     => false, // New feature: off until an administrator turns it on.
				'structure'   => 'exam', // "How exam versions work" guide (1.0.35).
			),
			self::EXAM_ATTEMPTS     => array(
				'section'      => 'exam_versions',
				'type'         => 'number',
				'label'        => __( 'Attempts allowed per exam', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description'  => __( 'How many times a student may take the exam, each time on a different version. After the last failed attempt the exam locks until an administrator resets it in the student\'s profile (Exam versions). When there are more attempts than versions, a used version can come back, but never the one just failed.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'      => 2,
				'min'          => 1,
				'max'          => 20,
				'depends_on'   => array( self::EXAM_ROTATION ),
				'depends_note' => __( 'Turn on the setting above to use this limit.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			self::EXAM_WAIT         => array(
				'section'      => 'exam_versions',
				'type'         => 'number',
				'label'        => __( 'Wait before the next attempt', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description'  => __( 'After a failed attempt with attempts left, the student must wait this many hours before taking the next attempt (for example 24). Meanwhile every version\'s quiz sends them to the course page, or to the lesson of their next version when it has its own lesson, with a notice telling them when the next attempt opens (site time zone). Lesson and topic pages stay readable. 0 = no wait. An administrator can end a student\'s wait early in the student\'s profile (Exam versions). Changing this value applies to students who are already waiting.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'      => 0, // New in 1.0.34: no wait, exactly as before.
				'min'          => 0,
				'max'          => 720,
				'unit'         => __( 'hours', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'depends_on'   => array( self::EXAM_ROTATION ),
				'depends_note' => __( 'Turn on the setting above to use this waiting period.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			self::EXAM_MESSAGES     => self::exam_messages_field(),
			self::CARRY_FORWARD     => array(
				'section'     => 'carry_forward',
				'type'        => 'toggle',
				'label'       => __( 'Carry correct answers forward', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Only quizzes with "Carry correct answers forward" ticked in their box are affected; logged-in students only. Each quiz needs LearnDash\'s "Display subset of questions" on (Custom Question Ordering, Random Order), a passing score of 100% and "Statistics" on; the quiz box checks these for you. Quizzes in a quiz chain or used as exam versions are left to those features.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'     => false, // New feature: off until an administrator turns it on.
				'structure'   => 'carry', // "How carry-forward works" guide.
			),
			self::CARRY_MESSAGES    => self::carry_messages_field(),
			self::CARRY_COLORS      => self::chain_colors_field( 'carry' ),
			self::EXAM_COLORS       => self::chain_colors_field( 'exam' ),
			self::RFE_COUNTDOWN     => array(
				'section'     => 'random_final_exam',
				'type'        => 'number',
				'label'       => __( 'Move on automatically after the result', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Seconds before the quiz results screen sends the student on by itself (to Final Exam 2 after a failed Final Exam 1, or to the next lesson after a pass). 0 = never: the student reads the message and clicks its button when ready.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'     => 0, // No automatic move.
				'min'         => 0,
				'max'         => 60,
				'unit'        => __( 'seconds', 'quiz-answers-extender-bulk-import-for-learndash' ),
			),
			self::RFE_MESSAGES      => self::rfe_messages_field(), // 1.0.41.
			self::RFE_COLORS        => self::chain_colors_field( 'rfe' ),
			self::DELETE_DATA       => array(
				'section'     => 'data',
				'type'        => 'toggle',
				'label'       => __( 'Delete all plugin data when the plugin is deleted', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( 'Only turn this on if you want to remove the plugin for good. When it is on, deleting the plugin from the Plugins screen permanently removes all of the data listed above, including answer explanations. LearnDash quizzes, questions, attempts and scores are never touched.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'default'     => false, // Keep everything unless an administrator explicitly opts in.
			),
		);
		return (array) apply_filters( 'ldae_settings_fields', $fields );
	}

	/**
	 * Field types: how each type is sanitised and rendered.
	 *
	 * Sanitize callback: function( $value, array $field, string $key ) returns the stored value.
	 * Render callback:   function( string $key, array $field, mixed $value ) prints the control.
	 * label_for:         false for grouped controls (the group has its own legend).
	 *
	 * @return array<string,array>
	 */
	public static function field_types() {
		$types = array(
			'toggle' => array(
				'sanitize' => array( __CLASS__, 'sanitize_toggle' ),
				'render'   => array( __CLASS__, 'render_toggle' ),
			),
			'radio'  => array(
				'sanitize'  => array( __CLASS__, 'sanitize_radio' ),
				'render'    => array( __CLASS__, 'render_radio' ),
				'label_for' => false,
			),
			'number' => array(
				'sanitize' => array( __CLASS__, 'sanitize_number' ),
				'render'   => array( __CLASS__, 'render_number' ),
			),
			'textarea' => array(
				'sanitize' => array( __CLASS__, 'sanitize_textarea' ),
				'render'   => array( __CLASS__, 'render_textarea' ),
			),
			'messages' => array(
				'sanitize'  => array( __CLASS__, 'sanitize_messages' ),
				'render'    => array( __CLASS__, 'render_messages' ),
				'label_for' => false,
			),
			'message_colors' => array(
				'sanitize'  => array( __CLASS__, 'sanitize_message_colors' ),
				'render'    => '__return_null', // Rendered by render_messages() of the matching messages setting.
				'label_for' => false,
			),
		);
		return (array) apply_filters( 'ldae_settings_field_types', $types );
	}

	/**
	 * Definition of a chain type's "pass and fail messages" setting (field type 'messages').
	 *
	 * Each entry is one results-screen message. The placeholder shows the built-in message (with
	 * its placeholders), which is used while the box is empty. Read the stored messages with
	 * LDAE_Progression::chain_message().
	 *
	 * @param string $type       'lesson', 'topic' or 'cross'.
	 * @param string $depends_on Toggle key of the chain type.
	 * @return array
	 */
	private static function chain_messages_field( $type, $depends_on ) {
		$hint_pass = __( 'Placeholders: {quiz} (the quiz just taken), {lesson} (its lesson).', 'quiz-answers-extender-bulk-import-for-learndash' );
		$hint_next = __( 'Placeholders: {quiz} (the quiz just taken), {next} (where the student goes next), {lesson} (the quiz\'s lesson).', 'quiz-answers-extender-bulk-import-for-learndash' );
		$hint_last = __( 'Placeholders: {quiz}, {next} (where the new round starts), {lesson}, {rounds_left} ("You have 2 rounds left.", empty without a round limit). Without {rounds_left}, that sentence is added at the end when a round limit is set.', 'quiz-answers-extender-bulk-import-for-learndash' );

		// Built-in messages, shown greyed out in the empty boxes. Keep {quiz}, {next}, {lesson} untranslated.
		switch ( $type ) {
			case 'topic':
				$label   = __( 'Topic quiz chain messages', 'quiz-answers-extender-bulk-import-for-learndash' );
				$pass    = __( 'You passed! The remaining topics and quizzes of this lesson have been completed for you, and the lesson is complete.', 'quiz-answers-extender-bulk-import-for-learndash' );
				$partial = __( 'You passed, and the topics and topic quizzes of this lesson have been completed for you. Finish the rest of the lesson to continue.', 'quiz-answers-extender-bulk-import-for-learndash' );
				$next    = __( 'You didn\'t pass this quiz. Continue with the topic "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' );
				$last    = __( 'You didn\'t pass this quiz. A new round starts with the topic "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' );
				$step    = __( 'Fail message (not the last topic: moves to the next topic)', 'quiz-answers-extender-bulk-import-for-learndash' );
				$restart = __( 'Fail message (last topic: a new round starts with the first topic)', 'quiz-answers-extender-bulk-import-for-learndash' );
				break;
			case 'cross':
				$label   = __( 'Cross-lesson quiz chain messages', 'quiz-answers-extender-bulk-import-for-learndash' );
				$pass    = __( 'You passed! The remaining lessons, topics and quizzes of this sequence have been completed for you.', 'quiz-answers-extender-bulk-import-for-learndash' );
				$partial = __( 'You passed, and the lessons of this sequence have been completed for you as far as possible. Finish the remaining steps to continue.', 'quiz-answers-extender-bulk-import-for-learndash' );
				$next    = __( 'You didn\'t pass this quiz. Continue with the lesson "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' );
				$last    = __( 'You didn\'t pass this quiz. A new round starts with the lesson "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' );
				$step    = __( 'Fail message (not the last lesson: moves to the next lesson)', 'quiz-answers-extender-bulk-import-for-learndash' );
				$restart = __( 'Fail message (last lesson: a new round starts with the first lesson)', 'quiz-answers-extender-bulk-import-for-learndash' );
				break;
			default:
				$label   = __( 'Lesson quiz chain messages', 'quiz-answers-extender-bulk-import-for-learndash' );
				$pass    = __( 'You passed! This lesson is complete.', 'quiz-answers-extender-bulk-import-for-learndash' );
				$partial = __( 'You passed, and the other quizzes in this lesson have been completed for you. Finish the rest of the lesson to continue.', 'quiz-answers-extender-bulk-import-for-learndash' );
				$next    = __( 'You didn\'t pass this quiz. Continue to "{next}". You can\'t return to this quiz in this round.', 'quiz-answers-extender-bulk-import-for-learndash' );
				$last    = __( 'You didn\'t pass this quiz. Review the lesson, then start again with "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' );
				$step    = __( 'Fail message (not the last quiz: moves to the next quiz)', 'quiz-answers-extender-bulk-import-for-learndash' );
				$restart = __( 'Fail message (last quiz: back to the lesson for a new round)', 'quiz-answers-extender-bulk-import-for-learndash' );
		}

		$messages_field = array(
			'section'      => 'progression',
			'type'         => 'messages',
			'label'        => $label,
			'description'  => __( 'The messages students see on the quiz results screen after passing or failing a quiz of this chain type, and the notices shown at the top of lesson, topic and quiz pages of the chain. Plain text; line breaks are kept. Leave a box empty to show the default message (shown greyed out in the box). Buttons and links are not changed.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'summary'      => __( 'Edit pass and fail messages and page notices', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'default'      => array(),
			'maxlength'    => 1000,
			'chain_type'   => $type,
			'colors'       => self::colors_key( $type ),
			'messages'     => array(
				'pass'         => array(
					'heading'     => __( 'Quiz results screen', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'label'       => __( 'Pass message', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => $pass,
					'hint'        => $hint_pass,
				),
				'pass_partial' => array(
					'label'       => __( 'Pass message (the lesson still has unfinished steps, e.g. an assignment)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => $partial,
					'hint'        => $hint_pass,
				),
				'fail_next'    => array(
					'label'       => $step,
					'placeholder' => $next,
					'hint'        => $hint_next,
				),
				'fail_last'    => array(
					'label'       => $restart,
					'placeholder' => $last,
					'hint'        => $hint_last,
				),
			) + self::chain_notice_messages( $type ),
			'depends_on'   => array( $depends_on ),
			'depends_note' => __( 'Turn on the setting above to use these messages.', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);

		// Notice style each message is shown with (for the colour preview's built-in colours).
		foreach ( $messages_field['messages'] as $message_key => $def ) {
			$messages_field['messages'][ $message_key ]['kind'] = self::message_kind( $type, $message_key );
		}
		return $messages_field;
	}

	/**
	 * Notice style of each exam version message (1.0.32): the built-in colours and icon.
	 *
	 * @return array<string,string> message key => kind.
	 */
	private static function exam_message_kinds() {
		return array(
			'pass'           => 'lesson',
			'fail_next'      => 'next',
			'locked_results' => 'locked',
			'wrong_version'  => 'locked',
			'order'          => 'info',
			'attempt'        => 'info',
			'locked'         => 'locked',
			'passed_closed'  => 'skip',
			'fail_wait'      => 'next',   // 1.0.34.
			'wait'           => 'locked', // 1.0.34.
		);
	}

	/**
	 * Notice style of each random final exam message (1.0.41). 'card' is the exam card
	 * (heading, border and Start Quiz button).
	 *
	 * @return array<string,string> message key => kind.
	 */
	private static function rfe_message_kinds() {
		return array(
			'slot1_pass'     => 'lesson',
			'slot1_fail'     => 'next',
			'slot2_pass'     => 'lesson',
			'slot2_fail'     => 'retry',
			'exam_locked'    => 'locked',
			'pending'        => 'locked',
			'card_title'     => 'card',
			'already_passed' => 'lesson',
			'take_exam_2'    => 'next',
			'exam_1_first'   => 'info',
			'exam_1_locked'  => 'locked',
			'exam_2_first'   => 'locked',
			'unavailable'    => 'locked',
			'login'          => 'info',
			'enroll'         => 'info',
		);
	}

	/**
	 * Definition of the random final exam messages setting (1.0.41), like the exam messages.
	 * Read with LDAE_Random_Final_Exam::message().
	 *
	 * @return array
	 */
	private static function rfe_messages_field() {
		$hint  = __( 'Placeholders: {course}, {exam1} (Final Exam 1 lesson), {exam2} (Final Exam 2 lesson), {attempts} (attempts allowed on Final Exam 2).', 'quiz-answers-extender-bulk-import-for-learndash' );
		$defs  = array(
			'slot1_pass'     => array( __( 'Quiz results screen', 'quiz-answers-extender-bulk-import-for-learndash' ), __( 'Final Exam 1 passed', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'slot1_fail'     => array( '', __( 'Final Exam 1 failed (moves to Final Exam 2)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'slot2_pass'     => array( '', __( 'Final Exam 2 passed', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'slot2_fail'     => array( '', __( 'Final Exam 2 failed (retake allowed; also shown above the quiz when the student comes back)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'exam_locked'    => array( '', __( 'Final Exam 2 failed on the last allowed attempt: exam locked (also shown in the lesson)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'pending'        => array( '', __( 'Attempt with essay answers waiting to be graded', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'card_title'     => array( __( 'Exam card in the lesson', 'quiz-answers-extender-bulk-import-for-learndash' ), __( 'Heading above the Start Quiz button (colors: text = heading, background = card, accent = top border, label and button)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'already_passed' => array( __( 'Notices in the exam lessons', 'quiz-answers-extender-bulk-import-for-learndash' ), __( 'Student already passed the final exam', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'take_exam_2'    => array( '', __( 'Final Exam 1 lesson after a fail (points to Final Exam 2)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'exam_1_first'   => array( '', __( 'Final Exam 2 opened before Final Exam 1 was taken', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'exam_1_locked'  => array( '', __( 'Sent back to Final Exam 1 from a later step', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'exam_2_first'   => array( '', __( 'Sent back to Final Exam 2 from a later step (before trying it)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'unavailable'    => array( '', __( 'No exam quiz available (for example all exam quizzes unpublished)', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'login'          => array( '', __( 'Visitor not logged in', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
			'enroll'         => array( '', __( 'Student not enrolled in the course', 'quiz-answers-extender-bulk-import-for-learndash' ) ),
		);
		$messages = array();
		foreach ( $defs as $message_key => $def ) {
			$messages[ $message_key ] = array(
				'label'       => $def[1],
				'placeholder' => class_exists( 'LDAE_Random_Final_Exam' ) ? LDAE_Random_Final_Exam::default_message( $message_key ) : '',
				'hint'        => $hint,
				'kind'        => self::message_kind( 'rfe', $message_key ),
			);
			if ( '' !== $def[0] ) {
				$messages[ $message_key ]['heading'] = $def[0];
			}
		}
		return array(
			'section'     => 'random_final_exam',
			'type'        => 'messages',
			'label'       => __( 'Random final exam messages', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'description' => __( 'The messages students see on the quiz results screen and in the two exam lessons, and the exam card heading. Plain text; line breaks are kept. Leave a box empty to show the default message (shown greyed out in the box). Use the color pickers under each message to change its text, background and accent (border, icon and button) colors. Buttons and links are not changed.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'summary'     => __( 'Edit messages, notices and colors', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'default'     => array(),
			'maxlength'   => 1000,
			'chain_type'  => 'rfe',
			'colors'      => self::RFE_COLORS,
			'messages'    => $messages,
		);
	}

	/**
	 * Notice style of each carry-forward message (1.0.36).
	 *
	 * @return array<string,string> message key => kind.
	 */
	private static function carry_message_kinds() {
		return array(
			'pass'  => 'lesson',
			'next'  => 'next',
			'stale' => 'locked',
			'retake'        => 'skip', // 1.0.37.
			'round' => 'info',
			'passed_closed' => 'skip', // 1.0.37.
		);
	}

	/**
	 * Definition of the carry-forward messages setting (1.0.36), like the exam messages.
	 *
	 * @return array
	 */
	private static function carry_messages_field() {
		$common = __( '{quiz}, {target} (correct answers required), {correct} (correct answers so far), {needed} (questions in the next round)', 'quiz-answers-extender-bulk-import-for-learndash' );
		$field  = array(
			'section'      => 'carry_forward',
			'type'         => 'messages',
			'label'        => __( 'Carry-forward messages', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'description'  => __( 'The messages students see on the quiz results screen after each round, and the notice at the top of the quiz from the second round on. Plain text; line breaks are kept. Leave a box empty to show the default message (shown greyed out in the box). Buttons are not changed.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'summary'      => __( 'Edit round messages and the quiz notice', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'default'      => array(),
			'maxlength'    => 1000,
			'chain_type'   => 'carry',
			'colors'       => self::CARRY_COLORS,
			'messages'     => array(
				'pass'  => array(
					'heading'     => __( 'Quiz results screen', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'label'       => __( 'Pass message (all required correct answers reached)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You now have all {target} correct answers you need. You passed!', 'quiz-answers-extender-bulk-import-for-learndash' ),
					/* translators: %s: list of placeholders */
					'hint'        => sprintf( __( 'Placeholders: %s.', 'quiz-answers-extender-bulk-import-for-learndash' ), $common ),
				),
				'next'  => array(
					'label'       => __( 'Round not passed (the next round has only the questions still needed)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You answered {round_correct} of {round_total} correctly. You now have {correct} of the {target} correct answers you need. Your next round has {needed} new questions.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					/* translators: %s: list of placeholders */
					'hint'        => sprintf( __( 'Placeholders: %s, {round_correct} and {round_total} (this round), {reused} (questions answered incorrectly before that come back, once every question has been seen).', 'quiz-answers-extender-bulk-import-for-learndash' ), $common ),
				),
				'stale' => array(
					'label'       => __( 'Attempt on an earlier set of questions (it doesn\'t count)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'This attempt was on an earlier set of questions, so it doesn\'t count. Please take your current round.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					/* translators: %s: list of placeholders */
					'hint'        => sprintf( __( 'Placeholders: %s.', 'quiz-answers-extender-bulk-import-for-learndash' ), $common ),
				),
				'retake' => array(
					'label'       => __( 'Retake after passing (allowed; it doesn\'t change the result)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You have already passed this quiz, so you don\'t need to take it again. This attempt doesn\'t change your result.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					/* translators: %s: list of placeholders */
					'hint'        => sprintf( __( 'Placeholders: %s.', 'quiz-answers-extender-bulk-import-for-learndash' ), $common ),
				),
				'round' => array(
					'heading'     => __( 'Notices on the quiz page', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'label'       => __( 'Notice from the second round on', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'Round {round}: you have {correct} of the {target} correct answers you need. Answer the {needed} questions below correctly to pass.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					/* translators: %s: list of placeholders */
					'hint'        => sprintf( __( 'Placeholders: %s, {round} (this round number).', 'quiz-answers-extender-bulk-import-for-learndash' ), $common ),
				),
				'passed_closed' => array(
					'label'       => __( 'Notice when a student who passed opens the quiz again', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You have already passed this quiz, so you don\'t need to take it again. You can still retake it for practice; it won\'t change your result.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					/* translators: %s: list of placeholders */
					'hint'        => sprintf( __( 'Placeholders: %s.', 'quiz-answers-extender-bulk-import-for-learndash' ), $common ),
				),
			),
			'depends_on'   => array( self::CARRY_FORWARD ),
			'depends_note' => __( 'Turn on the setting above to use these messages.', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);
		foreach ( $field['messages'] as $message_key => $def ) {
			$field['messages'][ $message_key ]['kind'] = self::message_kind( 'carry', $message_key );
		}
		return $field;
	}

	/**
	 * Definition of the exam version messages setting (1.0.32, field type 'messages'), with
	 * colours like the quiz chain messages. The placeholders show the built-in messages, used
	 * while a box is empty. Read with LDAE_Exam_Rotation::message().
	 *
	 * @return array
	 */
	private static function exam_messages_field() {
		$field = array(
			'section'      => 'exam_versions',
			'type'         => 'messages',
			'label'        => __( 'Exam messages', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'description'  => __( 'The messages students see on the quiz results screen after an exam attempt, and the notices shown at the top of exam pages and of the page they are sent to. Plain text; line breaks are kept. Leave a box empty to show the default message (shown greyed out in the box). Buttons and links are not changed.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'summary'      => __( 'Edit pass and fail messages and page notices', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'default'      => array(),
			'maxlength'    => 1000,
			'chain_type'   => 'exam',
			'colors'       => self::EXAM_COLORS,
			'messages'     => array(
				'pass'           => array(
					'heading'     => __( 'Quiz results screen', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'label'       => __( 'Pass message', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You passed the exam!', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Placeholders: {exam} (the exam group name), {quiz} (the version just taken), {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'fail_next'      => array(
					'label'       => __( 'Fail message (attempts left: the next attempt is a different version)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You didn\'t pass this exam. You have {attempts_left} attempts left, each with a different version of the exam.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Placeholders: {exam}, {quiz} (the version just taken), {next} (the next version), {attempts_left}, {attempts} (attempts allowed), {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'fail_wait'      => array(
					'label'       => __( 'Fail message (attempts left, with a waiting period before the next attempt)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You didn\'t pass this exam. You have {attempts_left} attempts left, each with a different version of the exam. Your next attempt opens on {available} (in about {time_left}).', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Used instead of the message above when "Wait before the next attempt" is set. Placeholders: {exam}, {quiz} (the version just taken), {next} (the next version), {attempts_left}, {attempts} (attempts allowed), {wait} (the waiting period), {available} (date and time the next attempt opens), {time_left}, {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'locked_results' => array(
					'label'       => __( 'Fail message (last attempt: the exam locks)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You have used all {attempts} attempts for this exam without passing, so it is locked. Please contact your instructor.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Placeholders: {exam}, {quiz} (the version just taken), {attempts} (attempts allowed), {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'wrong_version'  => array(
					'label'       => __( 'Message after an attempt on a version that is not the student\'s (it doesn\'t count)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'This is not your version of the exam, so this attempt doesn\'t count. Please take your own version.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Placeholders: {exam}, {quiz} (the version taken), {next} (the student\'s own version), {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'attempt'        => array(
					'heading'     => __( 'Notices on exam and course pages', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'label'       => __( 'Notice on the student\'s version for their second or later attempt', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'This is attempt {attempt} of {attempts} for this exam. It is a different version from the one you took before.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Placeholders: {exam}, {quiz} (this version), {attempt} (this attempt number), {attempts} (attempts allowed), {attempts_left}, {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'order'          => array(
					'label'       => __( 'Notice on the student\'s version when they tried to open another version', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'This is your version of the exam. The other versions are not available to you.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Placeholders: {exam}, {quiz} (this version), {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'locked'         => array(
					'label'       => __( 'Notice on the course page when the exam is locked (all attempts used)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You have used all {attempts} attempts for this exam without passing, so it is locked. Please contact your instructor.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Placeholders: {exam}, {attempts} (attempts allowed), {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'passed_closed'  => array(
					'label'       => __( 'Notice when a student who passed tries to open the exam again', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'You have already passed this exam, so it can\'t be taken again.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Placeholders: {exam}, {passed} (the version passed), {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'wait'           => array(
					'label'       => __( 'Notice while the student waits for their next attempt (on the page they are sent to)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'placeholder' => __( 'Your next attempt at this exam opens on {available} (in about {time_left}). There is a waiting period of {wait} after a failed attempt.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'hint'        => __( 'Placeholders: {exam}, {next} (the next version), {wait} (the waiting period), {available} (date and time the next attempt opens), {time_left}, {attempt} (the next attempt number), {attempts} (attempts allowed), {attempts_left}, {course}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
			),
			'depends_on'   => array( self::EXAM_ROTATION ),
			'depends_note' => __( 'Turn on the setting above to use these messages.', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);
		foreach ( $field['messages'] as $message_key => $def ) {
			$field['messages'][ $message_key ]['kind'] = self::message_kind( 'exam', $message_key );
		}
		return $field;
	}

	/**
	 * Setting key of a chain type's message colours (1.0.29).
	 *
	 * @param string $type 'lesson', 'topic' or 'cross'.
	 * @return string
	 */
	public static function colors_key( $type ) {
		switch ( $type ) {
			case 'topic':
				return self::TOPIC_COLORS;
			case 'cross':
				return self::CROSS_COLORS;
			case 'exam':
				return self::EXAM_COLORS; // 1.0.32.
			case 'carry':
				return self::CARRY_COLORS; // 1.0.36.
			case 'rfe':
				return self::RFE_COLORS; // 1.0.41.
			default:
				return self::LESSON_COLORS;
		}
	}

	/**
	 * Definition of a chain type's message colours setting (1.0.29): one text, background and
	 * accent colour per message of the chain type's 'messages' setting. Empty = built-in colour.
	 *
	 * @param string $type 'lesson', 'topic' or 'cross'.
	 * @return array
	 */
	private static function chain_colors_field( $type ) {
		return array(
			'type'       => 'message_colors',
			'label'      => __( 'Message colors', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'default'    => array(),
			'chain_type' => $type,
		);
	}

	/**
	 * Notice style (CSS modifier) a chain message is normally shown with. Used for the built-in
	 * colours in the settings preview; the frontend always uses the real style of the notice.
	 *
	 * @param string $type        'lesson', 'topic' or 'cross'.
	 * @param string $message_key Message key.
	 * @return string next|retry|lesson|skip|locked|info
	 */
	public static function message_kind( $type, $message_key ) {
		if ( 'exam' === $type ) {
			$exam = self::exam_message_kinds(); // 1.0.32.
			return isset( $exam[ $message_key ] ) ? $exam[ $message_key ] : 'info';
		}
		if ( 'carry' === $type ) {
			$carry = self::carry_message_kinds(); // 1.0.36.
			return isset( $carry[ $message_key ] ) ? $carry[ $message_key ] : 'info';
		}
		if ( 'rfe' === $type ) {
			$rfe = self::rfe_message_kinds(); // 1.0.41.
			return isset( $rfe[ $message_key ] ) ? $rfe[ $message_key ] : 'info';
		}
		$kinds = array(
			'pass'           => 'lesson',
			'pass_partial'   => 'skip',
			'fail_next'      => 'next',
			'fail_last'      => 'retry',
			'notice_next'    => 'lesson' === $type ? 'retry' : 'info',
			'notice_retry'   => 'retry',
			'notice_order'   => 'info',
			'notice_blocked' => 'locked',
			'notice_skipped' => 'skip',
		);
		return isset( $kinds[ $message_key ] ) ? $kinds[ $message_key ] : 'info';
	}

	/**
	 * Built-in colours of a notice style, as in assets/css/frontend.css (1.0.29).
	 *
	 * @param string $kind next|retry|lesson|skip|locked|info.
	 * @return array{text:string,background:string,accent:string}
	 */
	public static function kind_colors( $kind ) {
		switch ( $kind ) {
			case 'next':
			case 'retry':
				return array( 'text' => '#912018', 'background' => '#fef3f2', 'accent' => '#d92d20' );
			case 'lesson':
			case 'skip':
				return array( 'text' => '#085d3a', 'background' => '#ecfdf3', 'accent' => '#079455' );
			case 'locked':
				return array( 'text' => '#93370d', 'background' => '#fffaeb', 'accent' => '#dc6803' );
			case 'info':
				return array( 'text' => '#1849a9', 'background' => '#eff8ff', 'accent' => '#1570ef' );
			case 'card':
				return array( 'text' => '#101828', 'background' => '#ffffff', 'accent' => '#1570ef' ); // Random final exam card (1.0.41).
		}
		return array( 'text' => '#101828', 'background' => '#f8fafc', 'accent' => '#475467' );
	}

	/**
	 * Custom colours of one chain message (1.0.29): only the parts the administrator set.
	 *
	 * @param string $type        'lesson', 'topic' or 'cross'.
	 * @param string $message_key Message key ('pass', 'fail_next', 'notice_order'...).
	 * @return array<string,string> part (text|background|accent) => '#rrggbb'.
	 */
	public static function message_colors( $type, $message_key ) {
		$stored = self::get( self::colors_key( $type ) );
		$colors = ( is_array( $stored ) && isset( $stored[ $message_key ] ) && is_array( $stored[ $message_key ] ) ) ? $stored[ $message_key ] : array();
		$clean  = array();
		foreach ( self::COLOR_PARTS as $part ) {
			$hex = isset( $colors[ $part ] ) ? self::sanitize_color( $colors[ $part ] ) : '';
			if ( '' !== $hex ) {
				$clean[ $part ] = $hex;
			}
		}
		return (array) apply_filters( 'ldae_chain_message_colors', $clean, $type, $message_key );
	}

	/**
	 * Page notices of a chain type (1.0.28): the notices shown at the top of a lesson, topic or
	 * quiz page after a fail, while a round is running, and on a quiz completed by passing another
	 * one. Part of the chain type's 'messages' setting; read with LDAE_Progression::chain_message().
	 *
	 * @param string $type 'lesson', 'topic' or 'cross'.
	 * @return array<string,array>
	 */
	private static function chain_notice_messages( $type ) {
		$heading = __( 'Notices on lesson, topic and quiz pages', 'quiz-answers-extender-bulk-import-for-learndash' );
		$skipped = array(
			'label'       => __( 'Notice on a quiz completed by passing another quiz of the chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'placeholder' => __( 'You have already completed this quiz by passing "{passed}". You don\'t need to take it.', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'hint'        => __( 'Placeholders: {passed} (the quiz the student passed), {quiz} (this quiz), {lesson}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);

		// Keep {quiz}, {next}, {topic}, {lesson} and {passed} untranslated.
		switch ( $type ) {
			case 'topic':
				$notices = array(
					'notice_next'  => array(
						'label'       => __( 'Notice on the next topic after a fail', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'placeholder' => __( 'You didn\'t pass "{quiz}". Study this topic, then take "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'hint'        => __( 'Placeholders: {quiz} (the quiz that was failed), {topic} (this topic), {next} (this topic\'s quiz), {lesson}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
					'notice_retry' => array(
						'label'       => __( 'Notice on the first topic when a new round starts', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'placeholder' => __( 'You didn\'t pass "{quiz}". A new round starts here: study this topic again, then take "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'hint'        => __( 'Placeholders: {quiz} (the quiz that was failed), {topic} (this topic), {next} (this topic\'s quiz), {lesson}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
					'notice_order' => array(
						'label'       => __( 'Notice on the current topic when the student tries to open another topic quiz', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'placeholder' => __( 'This is your current topic in this lesson. Take "{next}" to continue; the other topic quizzes are locked until you finish it.', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'hint'        => __( 'Placeholders: {topic} (this topic), {next} (this topic\'s quiz), {lesson}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
				);
				break;
			case 'cross':
				$hint    = __( 'Placeholders: {lesson} (this lesson), {topic} (the topic holding its quiz; empty when the quiz is placed directly in the lesson), {next} (the quiz to take).', 'quiz-answers-extender-bulk-import-for-learndash' );
				$notices = array(
					'notice_next'    => array(
						'label'       => __( 'Notice on the next lesson after a fail', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'placeholder' => __( 'You didn\'t pass "{quiz}". Continue with this lesson: study "{topic}", then take "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'hint'        => __( 'Placeholders: {quiz} (the quiz that was failed), {lesson} (this lesson), {topic} (the topic holding its quiz; empty when the quiz is placed directly in the lesson), {next} (the quiz to take).', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
					'notice_retry'   => array(
						'label'       => __( 'Notice on the first lesson when a new round starts', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'placeholder' => __( 'You didn\'t pass "{quiz}". A new round starts here: study "{topic}", then take "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'hint'        => __( 'Placeholders: {quiz} (the quiz that was failed), {lesson} (this lesson), {topic} (the topic holding its quiz; empty when the quiz is placed directly in the lesson), {next} (the quiz to take).', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
					'notice_order'   => array(
						'label'       => __( 'Notice on the current lesson when the student tries to open another quiz of the chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'placeholder' => __( 'This is your current lesson. Take "{next}" to continue; the quizzes of the other lessons in this sequence are locked until you finish it.', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'hint'        => $hint,
					),
					'notice_blocked' => array(
						'label'       => __( 'Notice on the current lesson when the student tries to open a lesson after the chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'placeholder' => __( 'You need to pass a quiz of this lesson sequence before you can go further. Your current lesson is this one: study "{topic}", then take "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'hint'        => $hint,
					),
				);
				break;
			default:
				$notices = array(
					'notice_retry' => array(
						'label'       => __( 'Notice on the lesson after failing the last quiz', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'placeholder' => __( 'You didn\'t pass "{quiz}". Review this lesson, then start again with "{next}".', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'hint'        => __( 'Placeholders: {quiz} (the last quiz, which was failed), {next} (the first quiz), {lesson}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
					'notice_order' => array(
						'label'       => __( 'Notice on the current quiz when the student tries to open another quiz of the chain', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'placeholder' => __( 'This is your current quiz in this lesson. The other quizzes are locked until you finish it.', 'quiz-answers-extender-bulk-import-for-learndash' ),
						'hint'        => __( 'Placeholders: {quiz} (this quiz), {lesson}.', 'quiz-answers-extender-bulk-import-for-learndash' ),
					),
				);
		}
		$notices['notice_skipped'] = $skipped;

		$first                         = key( $notices );
		$notices[ $first ]['heading'] = $heading;
		return $notices;
	}

	// Reading.

	/**
	 * Default value of every setting.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		$defaults = array();
		foreach ( self::fields() as $key => $field ) {
			$defaults[ $key ] = self::sanitize_value( $key, (array) $field, isset( $field['default'] ) ? $field['default'] : null );
		}
		return $defaults;
	}

	/**
	 * All settings: stored values, with defaults for anything never saved.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		if ( null === self::$values ) {
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();
			$values = $stored; // Keys this version does not know about are kept as they are.
			foreach ( self::fields() as $key => $field ) {
				$values[ $key ] = self::current_value( $key, (array) $field, $stored );
			}
			self::$values = $values;
		}
		return self::$values;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed Null for unknown keys.
	 */
	public static function get( $key ) {
		$all   = self::all();
		$value = array_key_exists( $key, $all ) ? $all[ $key ] : null;
		return apply_filters( 'ldae_get_setting', $value, $key );
	}

	/**
	 * Whether a toggle setting is on.
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public static function is_enabled( $key ) {
		return (bool) self::get( $key );
	}

	/**
	 * Clear the request cache (after the option changes).
	 */
	public static function flush() {
		self::$values      = null;
		self::$quiz_values = array();
		delete_transient( self::OVERRIDES_TRANSIENT );
	}

	// Per quiz.

	/**
	 * Settings a quiz can set for itself, in display order. Each is a dropdown whose first
	 * choice ("Use site default") keeps the site-wide setting.
	 *
	 * Definition: 'label', 'description', 'options' (value => label), and either
	 * 'setting' (the site setting it overrides one to one) or 'apply' + 'current' callbacks
	 * (for a choice that sets several site settings at once, like "Feedback").
	 *
	 * @return array<string,array>
	 */
	public static function quiz_fields() {
		$quiz_fields = array(
			'feedback_mode' => array(
				'label'       => __( 'Feedback', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'description' => __( '"After each question" needs the LearnDash quiz option "Display results after each submitted answer", which adds the Check button.', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'options'     => array(
					'off'   => __( 'LearnDash default (no explanations)', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'end'   => __( 'At the end of the quiz', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'check' => __( 'After each question', 'quiz-answers-extender-bulk-import-for-learndash' ),
					'both'  => __( 'After each question and at the end', 'quiz-answers-extender-bulk-import-for-learndash' ),
				),
				'apply'       => array( __CLASS__, 'apply_feedback_mode' ),
				'current'     => array( __CLASS__, 'current_feedback_mode' ),
			),
		);

		foreach ( self::fields() as $key => $field ) {
			$field = (array) $field;
			if ( empty( $field['per_quiz'] ) || isset( $quiz_fields[ $key ] ) ) {
				continue;
			}
			$quiz_fields[ $key ] = array(
				'label'       => isset( $field['quiz_label'] ) ? $field['quiz_label'] : ( isset( $field['label'] ) ? $field['label'] : $key ),
				'description' => isset( $field['quiz_description'] ) ? $field['quiz_description'] : '',
				'options'     => self::quiz_options_for( $field ),
				'setting'     => $key,
			);
		}
		return (array) apply_filters( 'ldae_quiz_fields', $quiz_fields );
	}

	/**
	 * Dropdown choices of a per-quiz copy of a site setting.
	 *
	 * @param array $field Site setting definition.
	 * @return array<string,string>
	 */
	private static function quiz_options_for( array $field ) {
		if ( ! empty( $field['quiz_options'] ) ) {
			$source = (array) $field['quiz_options'];
		} elseif ( isset( $field['type'] ) && 'toggle' === $field['type'] ) {
			$source = array(
				'1' => __( 'On', 'quiz-answers-extender-bulk-import-for-learndash' ),
				'0' => __( 'Off', 'quiz-answers-extender-bulk-import-for-learndash' ),
			);
		} else {
			$source = isset( $field['options'] ) ? (array) $field['options'] : array();
		}
		$options = array();
		foreach ( $source as $value => $label ) {
			$options[ (string) $value ] = is_array( $label ) ? ( isset( $label['label'] ) ? (string) $label['label'] : (string) $value ) : (string) $label;
		}
		return $options;
	}

	/**
	 * "Feedback" choice: sets both feedback toggles.
	 *
	 * @param array  $values Settings.
	 * @param string $choice off|end|check|both.
	 * @return array
	 */
	public static function apply_feedback_mode( array $values, $choice ) {
		$values[ self::END_OF_QUIZ ] = in_array( $choice, array( 'end', 'both' ), true ) ? 1 : 0;
		$values[ self::AFTER_CHECK ] = in_array( $choice, array( 'check', 'both' ), true ) ? 1 : 0;
		return $values;
	}

	/**
	 * "Feedback" choice matching given settings.
	 *
	 * @param array $values Settings.
	 * @return string
	 */
	public static function current_feedback_mode( array $values ) {
		$end   = ! empty( $values[ self::END_OF_QUIZ ] );
		$check = ! empty( $values[ self::AFTER_CHECK ] );
		if ( $end && $check ) {
			return 'both';
		}
		return $end ? 'end' : ( $check ? 'check' : 'off' );
	}

	/**
	 * Choice of a quiz field that matches given settings (used for "Use site default (...)").
	 *
	 * @param array $quiz_field Quiz field definition.
	 * @param array|null $values     Settings (site defaults when null).
	 * @return string
	 */
	public static function quiz_field_current( array $quiz_field, $values = null ) {
		$values = is_array( $values ) ? $values : self::all();
		if ( isset( $quiz_field['current'] ) && is_callable( $quiz_field['current'] ) ) {
			return (string) call_user_func( $quiz_field['current'], $values );
		}
		if ( isset( $quiz_field['setting'] ) && array_key_exists( $quiz_field['setting'], $values ) ) {
			return (string) $values[ $quiz_field['setting'] ];
		}
		return '';
	}

	/**
	 * A quiz's own choices, validated (unknown fields and choices are dropped).
	 *
	 * @param int $quiz_post_id Quiz post ID.
	 * @return array<string,string>
	 */
	public static function quiz_overrides( $quiz_post_id ) {
		$quiz_post_id = absint( $quiz_post_id );
		return $quiz_post_id ? self::clean_overrides( get_post_meta( $quiz_post_id, self::QUIZ_META, true ) ) : array();
	}

	/**
	 * Keep only valid quiz choices.
	 *
	 * @param mixed $raw Raw choices.
	 * @return array<string,string>
	 */
	public static function clean_overrides( $raw ) {
		$clean = array();
		if ( ! is_array( $raw ) ) {
			return $clean;
		}
		foreach ( self::quiz_fields() as $key => $quiz_field ) {
			if ( ! isset( $raw[ $key ] ) || ! is_scalar( $raw[ $key ] ) ) {
				continue;
			}
			$choice  = (string) $raw[ $key ];
			$options = isset( $quiz_field['options'] ) ? array_map( 'strval', array_keys( (array) $quiz_field['options'] ) ) : array();
			if ( '' !== $choice && in_array( $choice, $options, true ) ) {
				$clean[ $key ] = $choice;
			}
		}
		return $clean;
	}

	/**
	 * Apply quiz choices to settings.
	 *
	 * @param array $values    Settings (site defaults).
	 * @param array $overrides Valid quiz choices.
	 * @return array
	 */
	public static function resolve( array $values, array $overrides ) {
		$fields = self::fields();
		foreach ( self::quiz_fields() as $key => $quiz_field ) {
			if ( ! isset( $overrides[ $key ] ) ) {
				continue;
			}
			$choice = (string) $overrides[ $key ];
			if ( isset( $quiz_field['apply'] ) && is_callable( $quiz_field['apply'] ) ) {
				$values = (array) call_user_func( $quiz_field['apply'], $values, $choice );
			} elseif ( isset( $quiz_field['setting'], $fields[ $quiz_field['setting'] ] ) ) {
				$values[ $quiz_field['setting'] ] = self::sanitize_value( $quiz_field['setting'], (array) $fields[ $quiz_field['setting'] ], $choice );
			}
		}
		return $values;
	}

	/**
	 * Effective settings of a quiz: site defaults with the quiz's own choices applied.
	 *
	 * @param int $quiz_post_id Quiz post ID (0 = site defaults).
	 * @return array<string,mixed>
	 */
	public static function for_quiz( $quiz_post_id ) {
		$quiz_post_id = absint( $quiz_post_id );
		if ( ! isset( self::$quiz_values[ $quiz_post_id ] ) ) {
			$values = self::all();
			if ( $quiz_post_id ) {
				$values = self::resolve( $values, self::quiz_overrides( $quiz_post_id ) );
			}
			self::$quiz_values[ $quiz_post_id ] = (array) apply_filters( 'ldae_quiz_settings', $values, $quiz_post_id );
		}
		return self::$quiz_values[ $quiz_post_id ];
	}

	/**
	 * Whether a setting is on for a quiz.
	 *
	 * @param int    $quiz_post_id Quiz post ID.
	 * @param string $key          Setting key.
	 * @return bool
	 */
	public static function quiz_enabled( $quiz_post_id, $key ) {
		$values = self::for_quiz( $quiz_post_id );
		return ! empty( $values[ $key ] );
	}

	/**
	 * Whether any quiz turns on feedback through its own settings. Lets the frontend stay
	 * completely unloaded when feedback is off site-wide and no quiz turns it on.
	 * Cached for a day; reset whenever site or quiz settings are saved.
	 *
	 * @return bool
	 */
	public static function quiz_overrides_enable_feedback() {
		global $wpdb;
		$flag = get_transient( self::OVERRIDES_TRANSIENT );
		if ( false === $flag ) {
			$flag = 'no';
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", self::QUIZ_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$base = self::all();
			foreach ( (array) $rows as $row ) {
				$values = self::resolve( $base, self::clean_overrides( maybe_unserialize( $row ) ) );
				if ( ! empty( $values[ self::END_OF_QUIZ ] ) || ! empty( $values[ self::AFTER_CHECK ] ) ) {
					$flag = 'yes';
					break;
				}
			}
			set_transient( self::OVERRIDES_TRANSIENT, $flag, DAY_IN_SECONDS );
		}
		return 'yes' === $flag;
	}

	// Saving.

	/**
	 * Register the option, sections and fields with the Settings API.
	 */
	public static function register_settings() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);

		$sections = self::sections();
		$types    = self::field_types();
		foreach ( $sections as $section_key => $section ) {
			add_settings_section(
				self::section_id( $section_key ),
				isset( $section['title'] ) ? (string) $section['title'] : '',
				array( __CLASS__, 'render_section' ),
				self::PAGE_SLUG,
				array(
					'before_section' => '<div class="ldae-settings-card">',
					'after_section'  => '</div>',
				)
			);
		}

		foreach ( self::fields() as $key => $field ) {
			$field = (array) $field;
			if ( empty( $field['section'] ) || ! isset( $sections[ $field['section'] ] ) ) {
				continue;
			}
			$type = isset( $field['type'] ) ? (string) $field['type'] : 'text';
			$args = array(
				'class' => 'ldae-settings-row ldae-settings-row--' . sanitize_html_class( $type ),
				'key'   => $key,
				'field' => $field,
			);
			if ( ! isset( $types[ $type ]['label_for'] ) || false !== $types[ $type ]['label_for'] ) {
				$args['label_for'] = self::field_id( $key );
			}
			add_settings_field(
				$key,
				isset( $field['label'] ) ? esc_html( $field['label'] ) : esc_html( $key ),
				array( __CLASS__, 'render_field' ),
				self::PAGE_SLUG,
				self::section_id( $field['section'] ),
				$args
			);
		}
	}

	/**
	 * Sanitise a submitted settings array.
	 *
	 * Only registered settings are accepted. A setting missing from the submission keeps its
	 * current value, so a screen (or a future tab) that shows only some settings never resets
	 * the others. Rendered toggles always submit "0" or "1", so switching one off is saved.
	 *
	 * @param mixed $input Submitted value.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input  = is_array( $input ) ? $input : array();
		$stored = get_option( self::OPTION, array() );
		$clean  = is_array( $stored ) ? $stored : array();

		foreach ( self::fields() as $key => $field ) {
			$field = (array) $field;
			if ( array_key_exists( $key, $input ) ) {
				$clean[ $key ] = self::sanitize_value( $key, $field, $input[ $key ] );
			} else {
				$clean[ $key ] = self::current_value( $key, $field, $clean );
			}
		}
		return $clean;
	}

	/**
	 * Sanitise one value with its field type.
	 *
	 * @param string $key   Setting key.
	 * @param array  $field Definition.
	 * @param mixed  $value Raw value.
	 * @return mixed
	 */
	private static function sanitize_value( $key, array $field, $value ) {
		$types = self::field_types();
		$type  = isset( $field['type'] ) ? (string) $field['type'] : '';
		if ( isset( $types[ $type ]['sanitize'] ) && is_callable( $types[ $type ]['sanitize'] ) ) {
			return call_user_func( $types[ $type ]['sanitize'], $value, $field, $key );
		}
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	/**
	 * Stored value of a setting, or its default.
	 *
	 * @param string $key    Setting key.
	 * @param array  $field  Definition.
	 * @param array  $stored Stored option.
	 * @return mixed
	 */
	private static function current_value( $key, array $field, array $stored ) {
		$raw = array_key_exists( $key, $stored ) ? $stored[ $key ] : ( isset( $field['default'] ) ? $field['default'] : null );
		return self::sanitize_value( $key, $field, $raw );
	}

	/**
	 * Toggle: stored as 1 or 0.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function sanitize_toggle( $value ) {
		if ( is_string( $value ) ) {
			$value = strtolower( trim( $value ) );
		}
		return in_array( $value, array( true, 1, '1', 'on', 'yes', 'true' ), true ) ? 1 : 0;
	}

	/**
	 * Radio: one of the field's option keys; anything else falls back to the default.
	 *
	 * @param mixed $value Raw value.
	 * @param array $field Definition (needs 'options').
	 * @return string
	 */
	public static function sanitize_radio( $value, array $field = array() ) {
		$options = isset( $field['options'] ) ? array_map( 'strval', array_keys( (array) $field['options'] ) ) : array();
		if ( is_scalar( $value ) && in_array( (string) $value, $options, true ) ) {
			return (string) $value;
		}
		$default = isset( $field['default'] ) && is_scalar( $field['default'] ) ? (string) $field['default'] : '';
		if ( in_array( $default, $options, true ) ) {
			return $default;
		}
		return $options ? $options[0] : '';
	}

	/**
	 * Number: a whole number within the field's 'min' / 'max' (default when not a number).
	 *
	 * @param mixed $value Raw value.
	 * @param array $field Definition ('min', 'max', 'default').
	 * @return int
	 */
	public static function sanitize_number( $value, array $field = array() ) {
		$default = isset( $field['default'] ) ? (int) $field['default'] : 0;
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}
		if ( ! is_numeric( $value ) ) {
			return $default;
		}
		$value = (int) floor( (float) $value );
		if ( isset( $field['min'] ) && $value < (int) $field['min'] ) {
			$value = (int) $field['min'];
		}
		if ( isset( $field['max'] ) && $value > (int) $field['max'] ) {
			$value = (int) $field['max'];
		}
		return $value;
	}

	/**
	 * Textarea: plain text (tags stripped, line breaks kept), trimmed and cut to the field's
	 * 'maxlength'. Anything that is not text becomes ''.
	 *
	 * @param mixed $value Raw value.
	 * @param array $field Definition ('maxlength').
	 * @return string
	 */
	public static function sanitize_textarea( $value, array $field = array() ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( sanitize_textarea_field( (string) $value ) );
		$max   = isset( $field['maxlength'] ) ? (int) $field['maxlength'] : 0;
		if ( $max > 0 ) {
			$value = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
		}
		return $value;
	}

	/**
	 * Messages: one plain-text message per entry of the field's 'messages' (each cleaned like a
	 * textarea). Unknown entries are dropped; missing ones become '' (= the default message).
	 *
	 * @param mixed $value Raw value.
	 * @param array $field Definition ('messages', 'maxlength').
	 * @return array<string,string>
	 */
	public static function sanitize_messages( $value, array $field = array() ) {
		$value = is_array( $value ) ? $value : array();
		$defs  = isset( $field['messages'] ) ? (array) $field['messages'] : array();
		$args  = array( 'maxlength' => isset( $field['maxlength'] ) ? (int) $field['maxlength'] : 1000 );
		$clean = array();
		foreach ( array_keys( $defs ) as $message_key ) {
			$clean[ (string) $message_key ] = self::sanitize_textarea( isset( $value[ $message_key ] ) ? $value[ $message_key ] : '', $args );
		}
		return $clean;
	}

	/**
	 * One colour: '#rrggbb' (or '#rgb'), or '' when empty or not a colour.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_color( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = strtolower( trim( (string) $value ) );
		if ( '' !== $value && '#' !== $value[0] ) {
			$value = '#' . $value;
		}
		return preg_match( '/^#([0-9a-f]{3}){1,2}$/', $value ) ? $value : '';
	}

	/**
	 * A colour as '#rrggbb' (expands '#rgb'), for comparing colours.
	 *
	 * @param string $hex Valid colour.
	 * @return string
	 */
	private static function full_hex( $hex ) {
		$hex = strtolower( ltrim( (string) $hex, '#' ) );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return '#' . $hex;
	}

	/**
	 * Message colours: array( message key => array( text|background|accent => colour ) ), for
	 * the message keys of the chain type's 'messages' setting. Empty colours are dropped.
	 *
	 * @param mixed $value Raw value.
	 * @param array $field Definition ('chain_type').
	 * @return array<string,array<string,string>>
	 */
	public static function sanitize_message_colors( $value, array $field = array() ) {
		$value    = is_array( $value ) ? $value : array();
		$type     = isset( $field['chain_type'] ) ? (string) $field['chain_type'] : 'lesson';
		$messages = self::chain_message_keys( $type );
		$clean    = array();
		foreach ( $messages as $message_key ) {
			if ( ! isset( $value[ $message_key ] ) || ! is_array( $value[ $message_key ] ) ) {
				continue;
			}
			$builtin = self::kind_colors( self::message_kind( $type, $message_key ) );
			foreach ( self::COLOR_PARTS as $part ) {
				$hex = isset( $value[ $message_key ][ $part ] ) ? self::sanitize_color( $value[ $message_key ][ $part ] ) : '';
				// The pickers start on the built-in colour (1.0.29); saving it unchanged stores
				// nothing, so the notice keeps its exact built-in look.
				if ( '' !== $hex && self::full_hex( $hex ) !== self::full_hex( $builtin[ $part ] ) ) {
					$clean[ $message_key ][ $part ] = $hex;
				}
			}
		}
		return $clean;
	}

	/**
	 * Message keys of a chain type (results screen and page notices).
	 *
	 * @param string $type 'lesson', 'topic' or 'cross'.
	 * @return string[]
	 */
	private static function chain_message_keys( $type ) {
		if ( 'exam' === $type ) {
			return array_keys( self::exam_message_kinds() ); // 1.0.32.
		}
		if ( 'carry' === $type ) {
			return array_keys( self::carry_message_kinds() ); // 1.0.36.
		}
		if ( 'rfe' === $type ) {
			return array_keys( self::rfe_message_kinds() ); // 1.0.41.
		}
		$keys = array( 'pass', 'pass_partial', 'fail_next', 'fail_last' );
		return array_merge( $keys, array_map( 'strval', array_keys( self::chain_notice_messages( $type ) ) ) );
	}

	// Screen.

	/**
	 * Register the settings page under LearnDash LMS (Settings menu as a fallback).
	 */
	public static function register_page() {
		global $admin_page_hooks;
		self::$parent = isset( $admin_page_hooks['learndash-lms'] ) ? 'learndash-lms' : 'options-general.php';

		self::$hook_suffix = (string) add_submenu_page(
			self::$parent,
			__( 'Quiz Answers Extender Settings', 'quiz-answers-extender-bulk-import-for-learndash' ),
			__( 'Quiz Answers Extender', 'quiz-answers-extender-bulk-import-for-learndash' ),
			self::capability(),
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Styles for the settings screen only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( '' !== self::$hook_suffix && self::$hook_suffix === $hook ) {
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_style( 'ldae-admin', LDAE_URL . 'assets/css/admin.css', array( 'wp-color-picker' ), ldae_asset_version( 'assets/css/admin.css' ) );
			wp_enqueue_script( 'ldae-admin-settings', LDAE_URL . 'assets/js/admin-settings.js', array( 'jquery', 'wp-color-picker' ), ldae_asset_version( 'assets/js/admin-settings.js' ), true );
		}
	}

	/**
	 * Settings URL.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		if ( current_user_can( self::capability() ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Render the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'quiz-answers-extender-bulk-import-for-learndash' ) );
		}
		$import_url = menu_page_url( 'ldae-csv-import', false );
		?>
		<div class="wrap ldae-settings">
			<div class="ldae-settings__header">
				<h1><?php esc_html_e( 'Quiz Answers Extender Settings', 'quiz-answers-extender-bulk-import-for-learndash' ); ?></h1>
				<span class="ldae-settings__version">
					<?php
					/* translators: %s: plugin version */
					echo esc_html( sprintf( __( 'Version %s', 'quiz-answers-extender-bulk-import-for-learndash' ), LDAE_VERSION ) );
					?>
				</span>
			</div>
			<p class="ldae-settings__intro">
				<?php esc_html_e( 'Set how answer explanations work on LearnDash quizzes. Each quiz can also choose its own feedback in the "Answer explanations" box on its edit screen. Explanations themselves are written per answer in the question editor or imported from CSV.', 'quiz-answers-extender-bulk-import-for-learndash' ); ?>
				<?php if ( $import_url ) : ?>
					<a href="<?php echo esc_url( $import_url ); ?>"><?php esc_html_e( 'Import questions from CSV', 'quiz-answers-extender-bulk-import-for-learndash' ); ?></a>
				<?php endif; ?>
			</p>
			<hr class="wp-header-end" />
			<?php
			// WordPress prints these itself on pages under Settings; elsewhere print them here.
			if ( 'options-general.php' !== self::$parent ) {
				settings_errors();
			}
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" class="ldae-settings__form">
				<?php
				settings_fields( self::GROUP );
				do_settings_sections( self::PAGE_SLUG );
				submit_button( __( 'Save settings', 'quiz-answers-extender-bulk-import-for-learndash' ) );
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Section intro text.
	 *
	 * @param array $args Section args from the Settings API (id, title, callback).
	 */
	public static function render_section( $args ) {
		$sections = self::sections();
		$key      = substr( (string) $args['id'], strlen( self::section_id( '' ) ) );
		if ( ! empty( $sections[ $key ]['description'] ) ) {
			echo '<p class="ldae-settings__section-description">' . esc_html( $sections[ $key ]['description'] ) . '</p>';
		}
	}

	/**
	 * Render one field with its type's renderer.
	 *
	 * @param array $args Field args (key, field).
	 */
	public static function render_field( $args ) {
		$key   = (string) $args['key'];
		$field = (array) $args['field'];
		$types = self::field_types();
		$type  = isset( $field['type'] ) ? (string) $field['type'] : '';
		if ( ! isset( $types[ $type ]['render'] ) || ! is_callable( $types[ $type ]['render'] ) ) {
			return;
		}
		$depends = ! empty( $field['depends_on'] ) ? array_map( array( __CLASS__, 'field_id' ), (array) $field['depends_on'] ) : array();
		if ( $depends ) {
			// admin-settings.js dims the row while every listed toggle is off.
			echo '<div class="ldae-field" data-ldae-depends="' . esc_attr( implode( ',', $depends ) ) . '">';
		}
		call_user_func( $types[ $type ]['render'], $key, $field, self::get( $key ) );
		if ( ! empty( $field['structure'] ) && method_exists( 'LDAE_Progression', 'structure_html' ) ) {
			// Diagram of the course structure the setting works with. Escaped inside structure_html().
			echo LDAE_Progression::structure_html( (string) $field['structure'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( $depends ) {
			if ( ! empty( $field['depends_note'] ) ) {
				echo '<p class="ldae-field__note" hidden>' . esc_html( $field['depends_note'] ) . '</p>';
			}
			echo '</div>';
		}
	}

	/**
	 * Toggle switch: a real checkbox (keyboard and screen-reader friendly) styled as a switch.
	 * The hidden input sends "0" when the box is unchecked.
	 *
	 * @param string $key   Setting key.
	 * @param array  $field Definition.
	 * @param mixed  $value Current value.
	 */
	public static function render_toggle( $key, array $field, $value ) {
		$id          = self::field_id( $key );
		$name        = self::OPTION . '[' . $key . ']';
		$description = isset( $field['description'] ) ? (string) $field['description'] : '';

		printf( '<input type="hidden" name="%s" value="0" />', esc_attr( $name ) );
		echo '<label class="ldae-toggle">';
		printf(
			'<input type="checkbox" class="ldae-toggle__input" id="%1$s" name="%2$s" value="1" role="switch"%3$s%4$s />',
			esc_attr( $id ),
			esc_attr( $name ),
			checked( (bool) $value, true, false ) ? ' checked="checked"' : '',
			'' !== $description ? ' aria-describedby="' . esc_attr( $id . '-description' ) . '"' : ''
		);
		echo '<span class="ldae-toggle__track" aria-hidden="true"><span class="ldae-toggle__thumb"></span></span>';
		echo '<span class="ldae-toggle__state ldae-toggle__state--on" aria-hidden="true">' . esc_html__( 'On', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
		echo '<span class="ldae-toggle__state ldae-toggle__state--off" aria-hidden="true">' . esc_html__( 'Off', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span>';
		echo '</label>';
		if ( '' !== $description ) {
			printf( '<p class="description" id="%1$s">%2$s</p>', esc_attr( $id . '-description' ), esc_html( $description ) );
		}
	}

	/**
	 * Radio group: one choice per option, each with an optional hint.
	 *
	 * @param string $key   Setting key.
	 * @param array  $field Definition ('options' => key => label string or array( 'label', 'description' )).
	 * @param mixed  $value Current value.
	 */
	public static function render_radio( $key, array $field, $value ) {
		$id          = self::field_id( $key );
		$name        = self::OPTION . '[' . $key . ']';
		$description = isset( $field['description'] ) ? (string) $field['description'] : '';
		$options     = isset( $field['options'] ) ? (array) $field['options'] : array();

		printf(
			'<fieldset class="ldae-choice" id="%1$s"%2$s><legend class="screen-reader-text">%3$s</legend>',
			esc_attr( $id ),
			'' !== $description ? ' aria-describedby="' . esc_attr( $id . '-description' ) . '"' : '',
			esc_html( isset( $field['label'] ) ? $field['label'] : $key )
		);
		foreach ( $options as $option => $option_def ) {
			$option     = (string) $option;
			$option_def = is_array( $option_def ) ? $option_def : array( 'label' => (string) $option_def );
			$option_id  = $id . '-' . sanitize_html_class( $option );
			echo '<label class="ldae-choice__option" for="' . esc_attr( $option_id ) . '">';
			printf(
				'<input type="radio" id="%1$s" name="%2$s" value="%3$s"%4$s />',
				esc_attr( $option_id ),
				esc_attr( $name ),
				esc_attr( $option ),
				checked( (string) $value, $option, false ) ? ' checked="checked"' : ''
			);
			echo '<span class="ldae-choice__text"><span class="ldae-choice__label">' . esc_html( isset( $option_def['label'] ) ? $option_def['label'] : $option ) . '</span>';
			if ( ! empty( $option_def['description'] ) ) {
				echo ' <span class="ldae-choice__hint">' . esc_html( $option_def['description'] ) . '</span>'; // Leading space keeps the text apart without styles.
			}
			echo '</span></label>';
		}
		echo '</fieldset>';
		if ( '' !== $description ) {
			printf( '<p class="description" id="%1$s">%2$s</p>', esc_attr( $id . '-description' ), esc_html( $description ) );
		}
	}

	/**
	 * Number input.
	 *
	 * @param string $key   Setting key.
	 * @param array  $field Definition ('min', 'max', optional 'unit' shown after the box, 1.0.34).
	 * @param mixed  $value Current value.
	 */
	public static function render_number( $key, array $field, $value ) {
		$id          = self::field_id( $key );
		$description = isset( $field['description'] ) ? (string) $field['description'] : '';
		$unit        = isset( $field['unit'] ) ? (string) $field['unit'] : '';
		printf(
			'<input type="number" class="small-text" id="%1$s" name="%2$s" value="%3$d" step="1"%4$s%5$s%6$s />',
			esc_attr( $id ),
			esc_attr( self::OPTION . '[' . $key . ']' ),
			(int) $value,
			isset( $field['min'] ) ? ' min="' . (int) $field['min'] . '"' : '',
			isset( $field['max'] ) ? ' max="' . (int) $field['max'] . '"' : '',
			'' !== $description ? ' aria-describedby="' . esc_attr( $id . '-description' ) . '"' : ''
		);
		if ( '' !== $unit ) {
			printf( ' <label for="%1$s">%2$s</label>', esc_attr( $id ), esc_html( $unit ) );
		}
		if ( '' !== $description ) {
			printf( '<p class="description" id="%1$s">%2$s</p>', esc_attr( $id . '-description' ), esc_html( $description ) );
		}
	}

	/**
	 * Textarea.
	 *
	 * @param string $key   Setting key.
	 * @param array  $field Definition ('rows', 'maxlength', 'placeholder').
	 * @param mixed  $value Current value.
	 */
	public static function render_textarea( $key, array $field, $value ) {
		$id          = self::field_id( $key );
		$description = isset( $field['description'] ) ? (string) $field['description'] : '';
		printf(
			'<textarea class="large-text" id="%1$s" name="%2$s" rows="%3$s"%4$s%5$s%6$s>%7$s</textarea>',
			esc_attr( $id ),
			esc_attr( self::OPTION . '[' . $key . ']' ),
			esc_attr( (string) ( isset( $field['rows'] ) ? max( 2, (int) $field['rows'] ) : 4 ) ),
			! empty( $field['maxlength'] ) ? ' maxlength="' . (int) $field['maxlength'] . '"' : '',
			! empty( $field['placeholder'] ) ? ' placeholder="' . esc_attr( (string) $field['placeholder'] ) . '"' : '',
			'' !== $description ? ' aria-describedby="' . esc_attr( $id . '-description' ) . '"' : '',
			esc_textarea( is_scalar( $value ) ? (string) $value : '' )
		);
		if ( '' !== $description ) {
			printf( '<p class="description" id="%1$s">%2$s</p>', esc_attr( $id . '-description' ), esc_html( $description ) );
		}
	}

	/**
	 * Messages: a collapsible group of textareas, one per message (opened while any has text).
	 *
	 * @param string $key   Setting key.
	 * @param array  $field Definition ('messages' => key => array( 'label', 'placeholder', 'hint' ), 'summary', 'maxlength').
	 * @param mixed  $value Current value (message key => text).
	 */
	public static function render_messages( $key, array $field, $value ) {
		$id          = self::field_id( $key );
		$value       = is_array( $value ) ? $value : array();
		$defs        = isset( $field['messages'] ) ? (array) $field['messages'] : array();
		$description = isset( $field['description'] ) ? (string) $field['description'] : '';
		$has_custom  = '' !== trim( implode( '', array_map( 'strval', array_filter( $value, 'is_scalar' ) ) ) );
		$colors_key  = isset( $field['colors'] ) ? (string) $field['colors'] : '';
		$colors      = '' !== $colors_key ? self::get( $colors_key ) : array();
		$colors      = is_array( $colors ) ? $colors : array();
		$has_custom  = $has_custom || ! empty( $colors );

		printf( '<details class="ldae-messages" id="%1$s"%2$s>', esc_attr( $id ), $has_custom ? ' open' : '' );
		echo '<summary class="ldae-messages__summary">' . esc_html( isset( $field['summary'] ) ? $field['summary'] : ( isset( $field['label'] ) ? $field['label'] : $key ) ) . '</summary>';
		echo '<div class="ldae-messages__body">';
		foreach ( $defs as $message_key => $def ) {
			$def      = (array) $def;
			$input_id = $id . '-' . sanitize_html_class( str_replace( '_', '-', (string) $message_key ) );
			$text     = isset( $value[ $message_key ] ) && is_scalar( $value[ $message_key ] ) ? (string) $value[ $message_key ] : '';
			if ( ! empty( $def['heading'] ) ) {
				echo '<h4 class="ldae-messages__heading">' . esc_html( $def['heading'] ) . '</h4>';
			}
			echo '<div class="ldae-messages__item">';
			echo '<label class="ldae-messages__label" for="' . esc_attr( $input_id ) . '">' . esc_html( isset( $def['label'] ) ? $def['label'] : $message_key ) . '</label>';
			printf(
				'<textarea class="large-text" id="%1$s" name="%2$s" rows="3"%3$s%4$s%5$s>%6$s</textarea>',
				esc_attr( $input_id ),
				esc_attr( self::OPTION . '[' . $key . '][' . $message_key . ']' ),
				! empty( $field['maxlength'] ) ? ' maxlength="' . (int) $field['maxlength'] . '"' : '',
				! empty( $def['placeholder'] ) ? ' placeholder="' . esc_attr( (string) $def['placeholder'] ) . '"' : '',
				! empty( $def['hint'] ) ? ' aria-describedby="' . esc_attr( $input_id . '-hint' ) . '"' : '',
				esc_textarea( $text )
			);
			if ( ! empty( $def['hint'] ) ) {
				echo '<p class="description ldae-messages__hint" id="' . esc_attr( $input_id . '-hint' ) . '">' . esc_html( $def['hint'] ) . '</p>';
			}
			if ( '' !== $colors_key ) {
				self::render_message_colors( $colors_key, (string) $message_key, $input_id, $def, isset( $colors[ $message_key ] ) ? (array) $colors[ $message_key ] : array() );
			}
			echo '</div>';
		}
		echo '</div></details>';
		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
	}

	/**
	 * Colour pickers of one message (text, background, accent) and a preview (1.0.29).
	 * Empty pickers keep the built-in colours of the notice.
	 *
	 * @param string $colors_key  Colours setting key.
	 * @param string $message_key Message key.
	 * @param string $input_id    HTML ID of the message's textarea.
	 * @param array  $def         Message definition ('kind', 'placeholder').
	 * @param array  $current     Stored colours of the message (part => colour).
	 */
	private static function render_message_colors( $colors_key, $message_key, $input_id, array $def, array $current ) {
		$kind     = isset( $def['kind'] ) ? (string) $def['kind'] : 'info';
		$defaults = self::kind_colors( $kind );
		$labels   = array(
			'text'       => __( 'Text color', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'background' => __( 'Background color', 'quiz-answers-extender-bulk-import-for-learndash' ),
			'accent'     => __( 'Accent color (border, icon and button)', 'quiz-answers-extender-bulk-import-for-learndash' ),
		);

		printf(
			'<div class="ldae-message-colors" data-ldae-preview-for="%1$s" data-default-text="%2$s" data-default-background="%3$s" data-default-accent="%4$s">',
			esc_attr( $input_id ),
			esc_attr( $defaults['text'] ),
			esc_attr( $defaults['background'] ),
			esc_attr( $defaults['accent'] )
		);
		echo '<div class="ldae-message-colors__pickers">';
		foreach ( self::COLOR_PARTS as $part ) {
			$picker_id = $input_id . '-color-' . $part;
			$hex       = isset( $current[ $part ] ) ? self::sanitize_color( $current[ $part ] ) : '';
			$hex       = '' !== $hex ? $hex : $defaults[ $part ]; // Show the built-in colour as selected.
			echo '<div class="ldae-message-colors__picker">';
			echo '<label class="ldae-message-colors__label" for="' . esc_attr( $picker_id ) . '">' . esc_html( $labels[ $part ] ) . '</label>';
			printf(
				'<input type="text" class="ldae-color-field" id="%1$s" name="%2$s" value="%3$s" data-ldae-part="%4$s" data-default-color="%5$s" maxlength="7" placeholder="%5$s" />',
				esc_attr( $picker_id ),
				esc_attr( self::OPTION . '[' . $colors_key . '][' . $message_key . '][' . $part . ']' ),
				esc_attr( $hex ),
				esc_attr( $part ),
				esc_attr( $defaults[ $part ] )
			);
			echo '</div>';
		}
		echo '</div>';
		echo '<div class="ldae-message-colors__preview" aria-hidden="true"><span class="ldae-message-colors__preview-text"></span><span class="ldae-message-colors__preview-button">' . esc_html__( 'Button', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</span></div>';
		echo '<p class="description ldae-message-colors__hint">' . esc_html__( 'Preview. Each picker starts on the built-in color; click "Default" to go back to it. Choose colors with enough contrast so the message stays easy to read.', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Settings API section ID.
	 *
	 * @param string $section_key Section key.
	 * @return string
	 */
	private static function section_id( $section_key ) {
		return 'ldae_section_' . $section_key;
	}

	/**
	 * HTML ID of a field.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	private static function field_id( $key ) {
		return 'ldae-setting-' . sanitize_html_class( str_replace( '_', '-', $key ) );
	}
}
