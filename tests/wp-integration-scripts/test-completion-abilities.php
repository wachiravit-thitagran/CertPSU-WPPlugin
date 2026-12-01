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
update_option( 'certpsu_learner_' . $user . '_' . $course, array( 'class_id' => 'fixture-class', 'participant_id' => 'fixture-participant', 'released' => true ), false );
certpsu_ability_check( is_wp_error( MCP::guard_completion_change( true, $course, $user, 'reopen', array() ) ), 'issued checkpoint blocks reopening' );
$batch = MCP::list_certificates( array( 'course_id' => $course, 'user_ids' => array( $user ) ) );
certpsu_ability_check( ! is_wp_error( $batch ) && $batch['learners'][0]['local_released'], 'batch exposes local release state' );
if ( function_exists( 'wp_get_ability' ) ) {
	foreach ( array( 'get-learner-certificate', 'list-learner-certificates', 'cancel-pending-issuance' ) as $ability ) {
		certpsu_ability_check( (bool) wp_get_ability( 'certpsu-tutorlms/' . $ability ), 'ability registered: ' . $ability );
	}
}
wp_set_current_user( $user );
certpsu_ability_check( is_wp_error( MCP::get_certificate( $input ) ) && is_wp_error( MCP::cancel_pending( $input ) ), 'learner cannot inspect or mutate certificate administration' );
wp_set_current_user( 1 );
