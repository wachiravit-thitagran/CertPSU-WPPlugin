<?php
/**
 * Non-secret configuration and class-creation diagnostics.
 *
 * @package CertPSU\TutorLMS
 */

declare(strict_types=1);

namespace CertPSU\TutorLMS\Issuance;

use CertPSU\Connector\Support\Settings;
use CertPSU\TutorLMS\Settings\Course_Settings;

final class Readiness {

	/**
	 * Inspect configuration without making remote requests or writing data.
	 *
	 * @param int $course_id Course ID.
	 * @return array<string,mixed>
	 * @phpstan-impure
	 */
	public static function inspect( int $course_id ): array {
		$settings = Course_Settings::for_course( $course_id );
		$connector = function_exists( 'certpsu' ) && class_exists( Settings::class );
		$has_key = $connector && '' !== trim( ( new Settings() )->api_key() );
		$has_template = '' !== trim( (string) ( $settings['template_id'] ?? '' ) );
		$enabled = ! empty( $settings['enabled'] );
		$missing = array();
		if ( ! $connector ) {
			$missing[] = 'connector_inactive';
		} elseif ( ! $has_key ) {
			$missing[] = 'api_key_missing';
		}
		if ( ! $has_template ) {
			$missing[] = 'certificate_template_missing';
		}
		$configuration = ! $connector ? 'connector_inactive' : ( $missing ? 'configuration_incomplete' : 'configuration_present' );

		$class_id = ( new Course_Class_Manager() )->class_id( $course_id );
		$journal = get_option( 'certpsu_class_checkpoint_' . $course_id, array() );
		$journal_id = is_array( $journal ) ? (string) ( $journal['class_id'] ?? '' ) : '';
		if ( '' !== $class_id && '' !== $journal_id && $class_id !== $journal_id ) {
			$class_status = 'class_mapping_conflict';
		} elseif ( '' !== $class_id ) {
			$class_status = 'class_linked';
		} elseif ( '' !== $journal_id ) {
			$class_status = 'class_id_saved_pending_link';
		} elseif ( ! empty( $journal ) ) {
			$class_status = 'class_creation_not_confirmed';
		} else {
			$class_status = 'no_local_class_record';
		}

		$blocking = $missing;
		if ( ! $enabled ) {
			$blocking[] = 'course_issuance_disabled';
		}
		if ( in_array( $class_status, array( 'class_mapping_conflict', 'class_creation_not_confirmed' ), true ) ) {
			$blocking[] = $class_status;
		}
		$messages = array(
			'connector_inactive'            => 'Activate the CertPSU Connector.',
			'api_key_missing'               => 'Configure the CertPSU API key.',
			'certificate_template_missing'  => 'Select a certificate template in the effective course settings.',
			'course_issuance_disabled'      => 'Enable certificate issuance for this course.',
			'class_mapping_conflict'        => 'Stored class IDs disagree; reconcile against CertPSU before issuing.',
			'class_creation_not_confirmed' => 'A previous class creation started without a recorded ID. Check CertPSU and reconcile the class checkpoint before creating another class.',
		);
		$actions = array();
		foreach ( $blocking as $code ) {
			$actions[] = array( 'code' => $code, 'action' => $messages[ $code ] );
		}
		return array(
			'course_id'            => $course_id,
			'configuration_status' => $configuration,
			'api_key_present'      => $has_key,
			'template_selected'    => $has_template,
			'issuance_enabled'     => $enabled,
			'auto_release'         => ! empty( $settings['auto_release'] ),
			'duplicate_participants_allowed' => 'allowed' === ( $settings['allow_duplicate_participant'] ?? 'not_allowed' ),
			'class_status'         => $class_status,
			'class_id'             => $class_id ?: null,
			'checkpoint_class_id'  => $journal_id ?: null,
			'ready_to_enqueue'     => ! $blocking,
			'blocking_reasons'     => $blocking,
			'next_actions'         => $actions,
			'connection_verified'  => false,
			'evidence_scope'       => 'local_configuration_and_class_checkpoint',
		);
	}

	/**
	 * Shared enqueue/worker gate. A populated key does not prove API access.
	 *
	 * @param int $course_id Course ID.
	 * @return bool
	 * @phpstan-impure
	 */
	public static function allows( int $course_id ): bool {
		return (bool) self::inspect( $course_id )['ready_to_enqueue'];
	}
}
