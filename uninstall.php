<?php
/**
 * Uninstall (runs when the plugin is deleted from the Plugins screen).
 *
 * Everything the administrator set up is KEPT by default, so deleting and re-installing the
 * plugin (for example to update it) changes nothing: plugin settings, each quiz's own choices,
 * lesson, topic and cross-lesson quiz chains, exam versions, carry-forward quizzes, the random final exam, answer explanations and students' chain
 * and exam progress.
 *
 * Only short-lived temporary data is always cleared (import reports, graded-question records,
 * caches); it is rebuilt automatically.
 *
 * Everything is removed only when "Delete all plugin data when the plugin is deleted" is
 * switched on in LearnDash LMS > Quiz Answers Extender. LearnDash's own quizzes, questions,
 * attempts and scores are never touched.
 *
 * Older option kept for compatibility: defining LDAE_DELETE_EXPLANATIONS_ON_UNINSTALL as true in
 * wp-config.php also removes answer explanations (only them).
 *
 * @package LDAE
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Always: short-lived transients (import reports 15 minutes, graded questions 6 hours) and caches.
foreach ( array( 'ldae_import_', 'ldae_chk_' ) as $ldae_prefix ) {
	$ldae_like = $wpdb->esc_like( '_transient_' . $ldae_prefix ) . '%';
	$ldae_keys = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $ldae_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( $ldae_keys as $ldae_key ) {
		delete_transient( substr( $ldae_key, strlen( '_transient_' ) ) );
	}
}
delete_transient( 'ldae_quiz_overrides' );

$ldae_settings   = get_option( 'ldae_settings', array() );
$ldae_delete_all = is_array( $ldae_settings ) && ! empty( $ldae_settings['delete_data_on_uninstall'] );

if ( $ldae_delete_all ) {
	// The administrator chose to remove everything.
	delete_option( 'ldae_settings' );
	delete_option( 'ldae_progression_version' );
	delete_post_meta_by_key( '_ldae_quiz_settings' ); // Per-quiz feedback choices.
	delete_post_meta_by_key( '_ldae_quiz_chain' );    // Lesson quiz chains.
	delete_post_meta_by_key( '_ldae_topic_chain' );   // Lesson topic quiz chains (1.0.18).
	delete_post_meta_by_key( '_ldae_cross_chain' );   // Cross-lesson quiz chains (1.0.18).
	delete_post_meta_by_key( '_ldae_quiz_chain_max_cycles' );  // Per-lesson round limits (1.0.20).
	delete_post_meta_by_key( '_ldae_topic_chain_max_cycles' );
	delete_post_meta_by_key( '_ldae_cross_chain_max_cycles' );
	delete_post_meta_by_key( '_ldae_pair_target' );   // 1.0.8 quiz pairs.
	delete_post_meta_by_key( '_ldae_exam_group' );    // Exam versions (1.0.30).
	delete_post_meta_by_key( '_ldae_carry_forward' ); // Carry-forward quizzes (1.0.36).
	delete_metadata( 'user', 0, '_ldae_completed_quizzes', '', true );
	delete_metadata( 'user', 0, '_ldae_progression', '', true );
	delete_metadata( 'user', 0, '_ldae_progression_log', '', true );
	delete_metadata( 'user', 0, '_ldae_exam_rotation', '', true ); // Exam versions (1.0.30).
	delete_metadata( 'user', 0, '_ldae_carry', '', true );         // Carry-forward quizzes (1.0.36).

	// Random final exam (1.0.41): lesson setup and user meta _ldae_rfe_{course}_{name}.
	delete_post_meta_by_key( '_ldae_rfe_setup' );
	delete_option( 'ldae_rfe_lessons' );
	delete_option( 'ldae_rfe_version' ); // 1.0.42.
	$ldae_rfe_keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_ldae_rfe_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( $ldae_rfe_keys as $ldae_rfe_key ) {
		delete_metadata( 'user', 0, $ldae_rfe_key, '', true );
	}
}

if ( $ldae_delete_all || ( defined( 'LDAE_DELETE_EXPLANATIONS_ON_UNINSTALL' ) && LDAE_DELETE_EXPLANATIONS_ON_UNINSTALL ) ) {
	delete_metadata( 'post', 0, '_ldae_answer_explanations', '', true );

	// Explanations of ProQuiz questions without a question post.
	$ldae_names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ldae_pro_explanations_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( $ldae_names as $ldae_name ) {
		delete_option( $ldae_name );
	}
}
