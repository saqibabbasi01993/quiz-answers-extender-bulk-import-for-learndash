<?php
/**
 * Per-quiz settings: the "Answer explanations" box on the quiz edit screen.
 *
 * Also shows read-only "Conditional progression" information (chains are set on the lesson).
 *
 * Each quiz can keep the site defaults or choose its own feedback ("LearnDash default",
 * "At the end of the quiz", "After each question", or both) and which answers get an
 * explanation. Choices are stored in quiz post meta (LDAE_Settings::QUIZ_META); only the
 * choices that differ from "Use site default" are stored. The fields themselves come from
 * LDAE_Settings::quiz_fields(), so new per-quiz settings need no changes here.
 *
 * @package LDAE
 */

defined( 'ABSPATH' ) || exit;

/**
 * Quiz edit screen box.
 */
final class LDAE_Quiz_Settings {

	const NONCE_ACTION = 'ldae_save_quiz_settings';
	const NONCE_FIELD  = 'ldae_quiz_settings_nonce';
	const FIELD        = 'ldae_quiz_settings';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes_sfwd-quiz', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_sfwd-quiz', array( __CLASS__, 'save' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Add the box to the quiz edit screen sidebar.
	 */
	public static function add_meta_box() {
		add_meta_box(
			'ldae-quiz-settings',
			__( 'Answer explanations', 'quiz-answers-extender-bulk-import-for-learndash' ),
			array( __CLASS__, 'render_meta_box' ),
			'sfwd-quiz',
			'side',
			'default'
		);
	}

	/**
	 * Styles for the box (quiz edit screens only).
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function enqueue( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && 'sfwd-quiz' === $screen->post_type ) {
			wp_enqueue_style( 'ldae-admin', LDAE_URL . 'assets/css/admin.css', array(), ldae_asset_version( 'assets/css/admin.css' ) );
		}
	}

	/**
	 * Render the box.
	 *
	 * @param WP_Post $post Quiz post.
	 */
	public static function render_meta_box( $post ) {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		$saved = LDAE_Settings::quiz_overrides( $post->ID );

		echo '<div class="ldae-quiz-settings">';
		foreach ( LDAE_Settings::quiz_fields() as $key => $quiz_field ) {
			$quiz_field = (array) $quiz_field;
			$options    = isset( $quiz_field['options'] ) ? (array) $quiz_field['options'] : array();
			if ( ! $options ) {
				continue;
			}
			$id      = 'ldae-quiz-' . sanitize_html_class( str_replace( '_', '-', $key ) );
			$current = LDAE_Settings::quiz_field_current( $quiz_field );
			$value   = isset( $saved[ $key ] ) ? $saved[ $key ] : '';
			$default = isset( $options[ $current ] ) ? $options[ $current ] : '';

			echo '<div class="ldae-quiz-settings__field">';
			echo '<label for="' . esc_attr( $id ) . '">' . esc_html( isset( $quiz_field['label'] ) ? $quiz_field['label'] : $key ) . '</label>';
			printf(
				'<select id="%1$s" name="%2$s[%3$s]"%4$s>',
				esc_attr( $id ),
				esc_attr( self::FIELD ),
				esc_attr( $key ),
				! empty( $quiz_field['description'] ) ? ' aria-describedby="' . esc_attr( $id . '-description' ) . '"' : ''
			);
			printf(
				'<option value=""%1$s>%2$s</option>',
				selected( $value, '', false ),
				esc_html(
					'' !== $default
						/* translators: %s: the site-wide choice, e.g. "At the end of the quiz" */
						? sprintf( __( 'Use site default (%s)', 'quiz-answers-extender-bulk-import-for-learndash' ), $default )
						: __( 'Use site default', 'quiz-answers-extender-bulk-import-for-learndash' )
				)
			);
			foreach ( $options as $option => $label ) {
				printf(
					'<option value="%1$s"%2$s>%3$s</option>',
					esc_attr( (string) $option ),
					selected( $value, (string) $option, false ),
					esc_html( $label )
				);
			}
			echo '</select>';
			if ( ! empty( $quiz_field['description'] ) ) {
				echo '<p class="description" id="' . esc_attr( $id . '-description' ) . '">' . esc_html( $quiz_field['description'] ) . '</p>';
			}
			echo '</div>';
		}

		LDAE_Progression::render_quiz_info( $post ); // Read-only: chains are set on the lesson.
		LDAE_Topic_Progression::render_quiz_info( $post ); // Topic quizzes only.
		LDAE_Cross_Progression::render_quiz_info( $post ); // Quizzes of lessons in a cross-lesson chain only.

		if ( current_user_can( LDAE_Settings::capability() ) ) {
			echo '<p class="ldae-quiz-settings__link"><a href="' . esc_url( LDAE_Settings::url() ) . '">' . esc_html__( 'Change site defaults', 'quiz-answers-extender-bulk-import-for-learndash' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Save the box (classic editor, and the block editor's meta box request).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function save( $post_id, $post ) {
		if ( ! ( $post instanceof WP_Post ) || 'sfwd-quiz' !== $post->post_type ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return; // Not saved from this box (e.g. REST, import, quick edit): keep the stored choices.
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$raw   = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_text_field' ) : array();
		$clean = LDAE_Settings::clean_overrides( $raw ); // Only known fields and choices; "Use site default" is not stored.

		if ( $clean ) {
			update_post_meta( $post_id, LDAE_Settings::QUIZ_META, $clean );
		} else {
			delete_post_meta( $post_id, LDAE_Settings::QUIZ_META );
		}
		LDAE_Settings::flush();
	}
}
