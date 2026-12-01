<?php
/**
 * Shared issuance eligibility check at enqueue and remote execution.
 *
 * @package CertPSU\TutorLMS
 */

declare(strict_types=1);

namespace CertPSU\TutorLMS\Issuance;

final class Eligibility {

	/**
	 * Read active enrollment using the native Tutor API. Clear the run-time
	 * cache first because administrators can change enrollment in one request.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id Learner ID.
	 * @return bool
	 * @phpstan-impure
	 */
	public static function enrolled( int $course_id, int $user_id ): bool {
		if ( $course_id < 1 || $user_id < 1 || ! function_exists( 'tutor_utils' ) ) {
			return false;
		}
		if ( class_exists( '\Tutor\Cache\TutorCache' ) ) {
			\Tutor\Cache\TutorCache::set( "tutor_is_enrolled_{$course_id}_{$user_id}_1", false );
		}
		if ( class_exists( '\Tutor\Models\EnrollmentModel' ) && is_callable( array( '\Tutor\Models\EnrollmentModel', 'is_enrolled' ) ) ) {
			return (bool) \Tutor\Models\EnrollmentModel::is_enrolled( $course_id, $user_id, true );
		}
		$utils = tutor_utils();
		return is_object( $utils ) && method_exists( $utils, 'is_enrolled' ) && (bool) $utils->is_enrolled( $course_id, $user_id );
	}

	/**
	 * Require a current native completion and honor optional course policy.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id Learner ID.
	 * @return bool
	 * @phpstan-impure
	 */
	public static function allows( int $course_id, int $user_id ): bool {
		if ( ! function_exists( 'tutor_utils' ) || ! self::enrolled( $course_id, $user_id ) ) {
			return false;
		}
		$utils = tutor_utils();
		if ( ! is_object( $utils ) || ! method_exists( $utils, 'is_completed_course' ) ) {
			return false;
		}
		$completed = $utils->is_completed_course( $course_id, $user_id, false );
		if ( ! $completed || is_wp_error( $completed ) ) {
			return false;
		}
		$allowed = apply_filters( 'tlcd_course_completion_allowed', true, $course_id, $user_id );
		return ! is_wp_error( $allowed ) && (bool) $allowed;
	}
}
