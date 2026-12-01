<?php
// 1. Create a test student
$user_id = wp_insert_user([
    'user_login' => 'teststudent',
    'user_email' => 'test@example.com',
    'user_pass'  => 'password',
    'role'       => 'subscriber'
]);
if (is_wp_error($user_id)) {
    echo "Error creating user: " . $user_id->get_error_message() . "\n";
    exit(1);
}
echo "Created User ID: $user_id\n";

// 2. Create a test course
$course_id = wp_insert_post([
    'post_type'   => 'courses',
    'post_title'  => 'Test Course',
    'post_status' => 'publish'
]);
if (is_wp_error($course_id)) {
    echo "Error creating course: " . $course_id->get_error_message() . "\n";
    exit(1);
}
echo "Created Course ID: $course_id\n";

// 3. Enable CertPSU for this course
update_option('certpsu_connector_settings', ['api_key' => 'fixture-only', 'api_base_url' => 'https://certpsu-ci.invalid'], false);
update_post_meta($course_id, '_certpsu_course_settings', ['enabled' => true, 'template_id' => 'fixture-template']);

// Native active enrollment is also required by the issuance guard.
$enrollment_id = wp_insert_post( array(
	'post_type' => 'tutor_enrolled',
	'post_status' => 'completed',
	'post_parent' => $course_id,
	'post_author' => $user_id,
	'post_title' => 'CI learner enrollment',
), true );
if ( is_wp_error( $enrollment_id ) || ! $enrollment_id ) {
	throw new RuntimeException( 'Could not seed active enrollment.' );
}

// Use the native Tutor completion storage shape, not a synthetic hook alone.
$completion_id = wp_insert_comment( array(
	'comment_post_ID' => $course_id,
	'user_id'         => $user_id,
	'comment_author'  => (string) $user_id,
	'comment_type'    => 'course_completed',
	'comment_agent'   => 'TutorLMSPlugin',
	'comment_approved'=> 'approved',
	'comment_content' => wp_generate_password( 16, false ),
) );
if ( ! $completion_id ) {
	throw new RuntimeException( 'Could not seed native Tutor completion.' );
}

// 4. Trigger the course completion hook
do_action('tutor_course_complete_after', $course_id, $user_id);

// 5. Verify the issuance job was queued in Action Scheduler
if ( ! as_has_scheduled_action('certpsu_tutorlms_issue') ) {
    echo "Error: Certificate issuance job (certpsu_tutorlms_issue) was NOT queued!\n";
    exit(1);
} else {
    echo "Success: Certificate issuance job was queued successfully.\n";
}
