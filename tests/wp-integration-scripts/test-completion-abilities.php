<?php
/**
 * Real WordPress/Action Scheduler regression for completion administration.
 * CI disposable environment only. Never releases a certificate.
 */
use CertPSU\TutorLMS\MCP;
use CertPSU\TutorLMS\Issuance\Completion_Handler;
use CertPSU\TutorLMS\Issuance\Learner_State_Repository;

function certpsu_ability_check( $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
	echo "PASS: $message\n";
}
wp_set_current_user( 1 );
$course = wp_insert_post( array( 'post_type' => 'courses', 'post_status' => 'publish', 'post_title' => 'CertPSU ability fixture', 'post_author' => 1 ), true );
$user = wp_create_user( 'certpsu-ability-fixture', wp_generate_password(), 'certpsu-ability@example.test' );
certpsu_ability_check( ! is_wp_error( $course ) && ! is_wp_error( $user ), 'fixture created' );
update_post_meta( $course, '_certpsu_course_settings', array( 'enabled' => true ) );
$input = array( 'course_id' => $course, 'user_id' => $user );
$state = MCP::get_certificate( $input );
certpsu_ability_check( ! is_wp_error( $state ) && ! $state['eligible_now'] && 'none' === $state['checkpoint_source'] && $state['queue']['available'], 'unknown local state and empty queue distinguished from verified absence' );
$readiness = MCP::get_course_status( array( 'course_id' => $course ) );
certpsu_ability_check( ! is_wp_error( $readiness ) && in_array( 'certificate_template_missing', $readiness['blocking_reasons'], true ) && ! $readiness['ready_to_enqueue'], 'missing template is an explicit blocker' );
update_option( 'certpsu_class_checkpoint_' . $course, array( 'outcome' => 'unknown' ), false );
$readiness = MCP::get_course_status( array( 'course_id' => $course ) );
certpsu_ability_check( 'class_creation_not_confirmed' === $readiness['class_status'], 'interrupted class creation has explicit status' );
$preview = MCP::reconcile_class_checkpoint( array( 'course_id' => $course ) );
certpsu_ability_check( $preview['dry_run'] && get_option( 'certpsu_class_checkpoint_' . $course ), 'class reconciliation preview retains checkpoint' );
certpsu_ability_check( is_wp_error( MCP::reconcile_class_checkpoint( array( 'course_id' => $course, 'dry_run' => false, 'reason' => 'CI fixture' ) ) ), 'class reconciliation requires explicit external review' );
$resolved = MCP::reconcile_class_checkpoint( array( 'course_id' => $course, 'dry_run' => false, 'confirm_no_remote_class' => true, 'reason' => 'CI synthetic checkpoint, no external request' ) );
certpsu_ability_check( ! is_wp_error( $resolved ) && 'no_local_class_record' === $resolved['after']['class_status'] && count( get_post_meta( $course, '_certpsu_class_reconciliation_audit', false ) ) === 1, 'class marker archived only after explicit review' );
$job = array( array( 'course_id' => $course, 'user_id' => $user, 'attempt' => 2 ) );
$id = as_enqueue_async_action( Completion_Handler::HOOK, $job, Completion_Handler::GROUP );
$unrelated = as_enqueue_async_action( Completion_Handler::HOOK, array( array( 'course_id' => $course, 'user_id' => $user + 100, 'attempt' => 1 ) ), Completion_Handler::GROUP );
certpsu_ability_check( $id > 0 && $unrelated > 0, 'pending jobs seeded' );
$preview = MCP::cancel_pending( $input );
certpsu_ability_check( $preview['dry_run'] && array( $id ) === $preview['before']['queue']['pending'], 'preview scopes pending jobs to learner' );
certpsu_ability_check( is_wp_error( MCP::guard_completion_change( true, $course, $user, 'reopen', array() ) ), 'pending issuance blocks reopen' );
$apply = $input + array( 'dry_run' => false, 'reason' => 'CI ineligible completion fixture' );
certpsu_ability_check( is_wp_error( MCP::cancel_pending( $apply + array( 'expected_action_ids' => array( $unrelated ) ) ) ), 'stale or unrelated IDs rejected' );
$result = MCP::cancel_pending( $apply + array( 'expected_action_ids' => array( $id ) ) );
certpsu_ability_check( ! is_wp_error( $result ) && array( $id ) === $result['cancelled_ids'], 'only selected job cancelled' );
certpsu_ability_check( 'pending' === ActionScheduler::store()->get_status( $unrelated ), 'unrelated job preserved' );
ActionScheduler::store()->cancel_action( $unrelated );
certpsu_ability_check( true === MCP::guard_completion_change( true, $course, $user, 'reopen', array() ), 'empty inspected queue with no checkpoint permits local change; remote review still required by TutorLMS-MCP' );
certpsu_ability_check( count( get_post_meta( $course, '_certpsu_cancel_issuance_audit', false ) ) === 1, 'cancellation audit saved' );
// Native completion + enrollment; configure a non-routable fixture only.
$enrollment = wp_insert_post( array( 'post_type' => 'tutor_enrolled', 'post_status' => 'completed', 'post_parent' => $course, 'post_author' => $user ), true );
$record = wp_insert_comment( array( 'comment_post_ID' => $course, 'user_id' => $user, 'comment_type' => 'course_completed', 'comment_agent' => 'TutorLMSPlugin', 'comment_author' => (string) $user, 'comment_content' => 'fixture-hash', 'comment_approved' => 'approved' ) );
certpsu_ability_check( ! is_wp_error( $enrollment ) && $enrollment > 0 && $record > 0, 'retroactive learner is enrolled and has native completion' );
$input_batch = array( 'course_id' => $course, 'user_ids' => array( $user ) );
$blocked = MCP::queue_retroactive( $input_batch );
certpsu_ability_check( ! is_wp_error( $blocked ) && ! $blocked['ready_user_ids'], 'unconfigured course is not queued even with native completion' );
update_option( 'certpsu_connector_settings', array( 'api_key' => 'fixture-only', 'api_base_url' => 'https://certpsu-ci.invalid' ), false );
update_post_meta( $course, '_certpsu_course_settings', array( 'enabled' => true, 'template_id' => 'fixture-template' ) );
add_filter( 'tlcd_course_completion_allowed', '__return_false' );
$blocked = MCP::queue_retroactive( $input_batch );
certpsu_ability_check( ! is_wp_error( $blocked ) && ! $blocked['ready_user_ids'] && 'not_eligible' === $blocked['learners'][0]['issuance_status'], 'existing Content Drip policy blocks retrospective issuance' );
remove_filter( 'tlcd_course_completion_allowed', '__return_false' );
$listing = MCP::list_retroactive( array( 'course_id' => $course ) );
certpsu_ability_check( ! is_wp_error( $listing ) && array( $user ) === $listing['ready_user_ids'], 'native completion appears in retroactive candidates: ' . wp_json_encode( is_wp_error( $listing ) ? $listing->get_error_code() : array( 'ready' => $listing['ready_user_ids'], 'status' => $listing['learners'][0]['issuance_status'] ?? null, 'enrolled' => $listing['learners'][0]['enrolled'] ?? null, 'blockers' => $listing['course_readiness']['blocking_reasons'] ) ) );
$preview = MCP::queue_retroactive( $input_batch );
certpsu_ability_check( $preview['dry_run'] && array( $user ) === $preview['ready_user_ids'] && ! $preview['learners'][0]['queue']['pending'], 'retroactive preview has no queue side effect' );
$apply = $input_batch + array( 'dry_run' => false, 'reason' => 'CI retroactive issuance' );
certpsu_ability_check( is_wp_error( MCP::queue_retroactive( $apply + array( 'expected_ready_user_ids' => array() ) ) ), 'changed ready set rejected' );
$queued = MCP::queue_retroactive( $apply + array( 'expected_ready_user_ids' => array( $user ) ) );
certpsu_ability_check( ! is_wp_error( $queued ) && 1 === $queued['queued_count'], 'one real scheduler job queued' );
$repeat = MCP::queue_retroactive( $input_batch );
certpsu_ability_check( ! $repeat['ready_user_ids'] && 'issuance_queued' === $repeat['learners'][0]['issuance_status'], 'repeat preview rejects duplicate job' );
ActionScheduler::store()->cancel_action( $queued['results'][0]['action_id'] );
certpsu_ability_check( 'course_completed' === get_comment( $record )->comment_type, 'retroactive issuance preserves completion' );
update_option( 'certpsu_learner_' . $user . '_' . $course, array( 'class_id' => 'fixture-class', 'participant_id' => 'fixture-participant', 'released' => true ), false );
certpsu_ability_check( is_wp_error( MCP::guard_completion_change( true, $course, $user, 'reopen', array() ) ), 'issued checkpoint blocks reopening' );
$batch = MCP::list_certificates( array( 'course_id' => $course, 'user_ids' => array( $user ) ) );
certpsu_ability_check( ! is_wp_error( $batch ) && $batch['learners'][0]['local_released'], 'batch exposes local release state' );
if ( function_exists( 'wp_get_ability' ) ) {
	foreach ( array( 'get-learner-certificate', 'list-learner-certificates', 'cancel-pending-issuance', 'get-course-issuance-status', 'list-retroactive-candidates', 'queue-retroactive-issuance', 'reconcile-class-checkpoint' ) as $ability ) {
		certpsu_ability_check( (bool) wp_get_ability( 'certpsu-tutorlms/' . $ability ), 'ability registered: ' . $ability );
	}
}
wp_set_current_user( $user );
certpsu_ability_check( is_wp_error( MCP::get_certificate( $input ) ) && is_wp_error( MCP::cancel_pending( $input ) ), 'learner cannot inspect or mutate certificate administration' );
wp_set_current_user( 1 );
