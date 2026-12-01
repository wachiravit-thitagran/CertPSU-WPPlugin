<?php
/**
 * Tutor LMS-specific certificate administration abilities.
 *
 * @package CertPSU\TutorLMS
 */

declare(strict_types=1);

namespace CertPSU\TutorLMS;

use CertPSU\Connector\Support\Database_Claim;
use CertPSU\TutorLMS\Issuance\Completion_Handler;
use CertPSU\TutorLMS\Issuance\Course_Class_Manager;
use CertPSU\TutorLMS\Issuance\Eligibility;
use CertPSU\TutorLMS\Issuance\Issuance_Queue;
use CertPSU\TutorLMS\Issuance\Learner_State_Repository;
use CertPSU\TutorLMS\Settings\Course_Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class MCP {

	/** Register independently of the connector's issuance-ID abilities. */
	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register_abilities' ) );
	}

	/** Register the category. */
	public static function register_category(): void {
		wp_register_ability_category(
			'certpsu-tutorlms',
			array(
				'label'       => 'CertPSU Tutor LMS',
				'description' => 'Inspect learner certificate checkpoints and administer pending issuance jobs.',
			)
		);
	}

	/** Register the abilities. */
	public static function register_abilities(): void {
		$id = array( 'type' => 'integer', 'minimum' => 1 );
		$learner = array( 'course_id' => $id, 'user_id' => $id );
		$remote = array( 'check_remote' => array( 'type' => 'boolean', 'default' => false ) );
		self::ability(
			'get-learner-certificate',
			'Get learner certificate',
			'Inspect local and optionally remote CertPSU status for a Tutor LMS learner, current completion eligibility and pending/running issuance IDs. No local checkpoint does not prove absence of a certificate.',
			array_merge( $learner, $remote ),
			array( 'course_id', 'user_id' ),
			'get_certificate'
		);
		self::ability(
			'list-learner-certificates',
			'List learner certificates',
			'Inspect certificate status for up to 50 explicitly selected learner IDs in one course. Remote checking is optional; unmatched or failed lookups remain unknown.',
			array_merge(
				array(
					'course_id' => $id,
					'user_ids'  => array( 'type' => 'array', 'items' => $id, 'minItems' => 1, 'maxItems' => 50, 'uniqueItems' => true ),
				),
				$remote
			),
			array( 'course_id', 'user_ids' ),
			'list_certificates'
		);
		self::ability(
			'cancel-pending-issuance',
			'Cancel pending learner issuance',
			'Dry-run by default. Cancel only pending jobs of a currently ineligible learner, never running jobs or remote certificates. Apply requires dry_run=false, exact expected_action_ids and a reason.',
			array_merge(
				$learner,
				array(
					'dry_run'             => array( 'type' => 'boolean', 'default' => true ),
					'expected_action_ids' => array( 'type' => 'array', 'items' => $id, 'uniqueItems' => true ),
					'reason'              => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 500 ),
				)
			),
			array( 'course_id', 'user_id' ),
			'cancel_pending',
			true
		);
	}

	/**
	 * Register one ability.
	 *
	 * @param string $name Ability name.
	 * @param string $label Label.
	 * @param string $description Description.
	 * @param array<string,mixed> $properties Input properties.
	 * @param array<int,string> $required Required properties.
	 * @param string $callback Callback method.
	 * @param bool $writes Whether mutation is possible.
	 * @return void
	 */
	private static function ability( string $name, string $label, string $description, array $properties, array $required, string $callback, bool $writes = false ): void {
		wp_register_ability(
			'certpsu-tutorlms/' . $name,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => 'certpsu-tutorlms',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $properties,
					'required'             => $required,
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object', 'additionalProperties' => true ),
				'permission_callback' => array( self::class, 'can_manage' ),
				'execute_callback'    => array( self::class, $callback ),
				'meta'                => array(
					'mcp'         => array( 'public' => true, 'type' => 'tool' ),
					'annotations' => array(
						'readonly'      => ! $writes,
						'destructive'   => $writes,
						'idempotent'    => ! $writes,
						'openWorldHint' => ! $writes,
					),
				),
			)
		);
	}

	/**
	 * Limit completion/certificate administration to site administrators.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return bool
	 */
	public static function can_manage( array $input ): bool {
		$course_id = (int) ( $input['course_id'] ?? 0 );
		return $course_id > 0 && is_user_logged_in() && current_user_can( 'manage_options' ) && current_user_can( 'edit_post', $course_id ) && 'courses' === get_post_type( $course_id );
	}

	/**
	 * Return a safe projection; never expose email, national ID, tokens or URL.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id Learner ID.
	 * @param bool $remote Whether to query the remote API.
	 * @return array<string,mixed>
	 */
	private static function snapshot( int $course_id, int $user_id, bool $remote ): array {
		$inspection = ( new Learner_State_Repository() )->inspect( $user_id, $course_id );
		$state = $inspection['state'];
		$class_id = ( new Course_Class_Manager() )->class_id( $course_id );
		$participant = (string) ( $state['participant_id'] ?? '' );
		$remote_status = 'not_requested';
		if ( $remote ) {
			$remote_status = 'mapping_unknown';
			if ( ! function_exists( 'certpsu' ) ) {
				$remote_status = 'connector_unavailable';
			} elseif ( '' !== $class_id && 'ambiguous' !== $inspection['source'] ) {
				$client = certpsu()->api();
				// A missing local checkpoint is not evidence of absence. Try
				// an exact traceability match in the known course's class.
				if ( '' === $participant && 'none' === $inspection['source'] ) {
					$list = $client->get_participants( $class_id );
					if ( $list->success && is_array( $list->data ) ) {
						$rows = $list->data['participants'] ?? $list->data;
						$matches = array();
						if ( is_array( $rows ) ) {
							foreach ( $rows as $row ) {
								$extra = is_array( $row ) ? ( $row['extra'] ?? null ) : null;
								if ( is_array( $extra ) && (int) ( $extra['tutorlms_course_id'] ?? 0 ) === $course_id && (int) ( $extra['tutorlms_user_id'] ?? 0 ) === $user_id && ! empty( $row['id'] ) ) {
									$matches[] = (string) $row['id'];
								}
							}
						}
						$matches = array_values( array_unique( $matches ) );
						if ( 1 === count( $matches ) ) {
							$participant = $matches[0];
						} elseif ( count( $matches ) > 1 ) {
							$remote_status = 'ambiguous_remote_mapping';
						}
					} else {
						$remote_status = 'lookup_failed';
					}
				}
				if ( '' !== $participant && ( 'none' === $inspection['source'] || $class_id === (string) ( $state['class_id'] ?? '' ) ) ) {
					$response = $client->get_participant_release( $class_id, $participant );
					$remote_status = ! $response->success ? 'lookup_failed' : ( ! empty( $response->data['certificate_url'] ) ? 'certificate_url_confirmed' : 'no_url_in_response' );
				}
			}
		}
		return array(
			'course_id'            => $course_id,
			'user_id'              => $user_id,
			'eligible_now'         => Eligibility::allows( $course_id, $user_id ),
			'issuance_enabled'     => ! empty( Course_Settings::for_course( $course_id )['enabled'] ),
			'checkpoint_source'    => $inspection['source'],
			'class_id'             => $class_id ?: null,
			'participant_id'       => $participant ?: null,
			'local_released'       => ! empty( $state['released'] ),
			'local_certificate_url_present' => ! empty( $state['certificate_url'] ),
			'remote_status'        => $remote_status,
			'queue'                => Issuance_Queue::inspect( $course_id, $user_id ),
		);
	}

	/**
	 * Inspect one learner.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function get_certificate( array $input ): array|WP_Error {
		if ( ! self::can_manage( $input ) ) {
			return new WP_Error( 'certpsu_forbidden', 'Course certificate administration requires an authorized administrator.' );
		}
		$user_id = (int) ( $input['user_id'] ?? 0 );
		if ( $user_id < 1 || ! get_userdata( $user_id ) ) {
			return new WP_Error( 'certpsu_learner_not_found', 'Learner not found.' );
		}
		try {
			return self::snapshot( (int) $input['course_id'], $user_id, ! empty( $input['check_remote'] ) );
		} catch ( \Throwable $error ) {
			return new WP_Error( 'certpsu_inspection_failed', 'Unable to inspect certificate state. Do not assume that no certificate exists.' );
		}
	}

	/**
	 * Inspect selected learners without exposing unrelated participants.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function list_certificates( array $input ): array|WP_Error {
		if ( ! self::can_manage( $input ) ) {
			return new WP_Error( 'certpsu_forbidden', 'Course certificate administration requires an authorized administrator.' );
		}
		$ids = $input['user_ids'] ?? array();
		if ( ! is_array( $ids ) || ! $ids || count( $ids ) > 50 ) {
			return new WP_Error( 'certpsu_invalid_learners', 'Supply between one and fifty learner IDs.' );
		}
		$rows = array();
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $user_id ) {
			$result = self::get_certificate( array_merge( $input, array( 'user_id' => $user_id ) ) );
			$rows[] = is_wp_error( $result ) ? array( 'user_id' => $user_id, 'error' => $result->get_error_code() ) : $result;
		}
		return array( 'course_id' => (int) $input['course_id'], 'learners' => $rows );
	}

	/**
	 * Read live scheduler status. Cancellation and other workers change it.
	 *
	 * @param int $id Scheduled action ID.
	 * @return string
	 * @phpstan-impure
	 */
	private static function action_status( int $id ): string {
		if ( ! class_exists( '\ActionScheduler' ) ) {
			return '';
		}
		return (string) \ActionScheduler::store()->get_status( $id );
	}

	/**
	 * Preview or cancel a learner's pending jobs, never remote issuance.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function cancel_pending( array $input ): array|WP_Error {
		$state = self::get_certificate( $input );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		if ( false !== ( $input['dry_run'] ?? true ) ) {
			return array( 'dry_run' => true, 'before' => $state );
		}
		$reason = sanitize_text_field( $input['reason'] ?? '' );
		$expected = $input['expected_action_ids'] ?? null;
		if ( '' === $reason || ! is_array( $expected ) || ! class_exists( Database_Claim::class ) || ! class_exists( '\ActionScheduler' ) || ! \ActionScheduler::is_initialized() ) {
			return new WP_Error( 'certpsu_confirmation_required', 'Supply a reason and exact action IDs from a fresh dry run; connector must be active.' );
		}
		$expected = array_map( 'intval', $expected );
		sort( $expected, SORT_NUMERIC );
		$course_id = (int) $state['course_id'];
		$user_id = (int) $state['user_id'];
		$scope = Completion_Handler::claim_scope( $course_id, $user_id );
		if ( ! Database_Claim::acquire( $scope ) ) {
			return new WP_Error( 'certpsu_issuance_busy', 'Issuance is running. No jobs cancelled.' );
		}
		try {
			$queue = Issuance_Queue::inspect( $course_id, $user_id );
			if ( ! $queue['available'] || $queue['running'] || $expected !== $queue['pending'] || Eligibility::allows( $course_id, $user_id ) ) {
				return new WP_Error( 'certpsu_queue_changed', 'Queue is unavailable, changed, running, or learner is eligible. Run a new dry run.' );
			}
			$cancelled = array();
			foreach ( $expected as $id ) {
				$store = \ActionScheduler::store();
				$action = $store->fetch_action( $id );
				$args = $action->get_args();
				$job = $args[0] ?? array();
				if ( Completion_Handler::HOOK !== $action->get_hook() || ! is_array( $job ) || (int) ( $job['course_id'] ?? 0 ) !== $course_id || (int) ( $job['user_id'] ?? 0 ) !== $user_id || 'pending' !== self::action_status( $id ) ) {
					return new WP_Error( 'certpsu_queue_changed', 'An action changed; inspect the audit log and queue before retrying.' );
				}
				$audit = array(
					'action_id' => $id,
					'user_id'   => $user_id,
					'actor_id'  => get_current_user_id(),
					'reason'    => $reason,
					'at'        => gmdate( 'c' ),
				);
				if ( ! add_post_meta( $course_id, '_certpsu_cancel_issuance_audit', $audit ) ) {
					return new WP_Error( 'certpsu_audit_failed', 'Could not save cancellation audit. Inspect the queue before retrying.' );
				}
				$store->cancel_action( $id );
				if ( 'canceled' !== self::action_status( $id ) ) {
					return new WP_Error( 'certpsu_queue_changed', 'Cancellation did not reach canceled status. Inspect the queue.' );
				}
				$cancelled[] = $id;
			}
			return array( 'dry_run' => false, 'cancelled_ids' => $cancelled, 'queue_after' => Issuance_Queue::inspect( $course_id, $user_id ) );
		} catch ( \Throwable $error ) {
			return new WP_Error( 'certpsu_cancel_failed', 'Cancellation could not be verified. Inspect the audit log and queue.' );
		} finally {
			Database_Claim::release( $scope );
		}
	}

	/**
	 * Veto TutorLMS-MCP reopen/reset while known issuance state or jobs exist.
	 * This local guard is not evidence of remote absence or revocation.
	 *
	 * @param mixed $allowed Previous integration decision.
	 * @param int $course_id Course ID.
	 * @param int $user_id Learner ID.
	 * @param string $action Requested mutation.
	 * @param array<string,mixed> $snapshot Tutor state.
	 * @return mixed
	 */
	public static function guard_completion_change( mixed $allowed, int $course_id, int $user_id, string $action, array $snapshot ): mixed {
		if ( is_wp_error( $allowed ) || ! $allowed ) {
			return $allowed;
		}
		try {
			$state = self::snapshot( $course_id, $user_id, false );
			$queue = $state['queue'];
			if ( 'none' !== $state['checkpoint_source'] || $queue['pending'] || $queue['running'] || ( ! $queue['available'] && ( $state['issuance_enabled'] || $state['class_id'] ) ) ) {
				return new WP_Error( 'certpsu_completion_change_blocked', 'Certificate checkpoint or issuance queue requires reconciliation before changing completion. External certificate status must be reviewed separately.' );
			}
		} catch ( \Throwable $error ) {
			return new WP_Error( 'certpsu_completion_change_blocked', 'Certificate state could not be verified.' );
		}
		return $allowed;
	}
}
