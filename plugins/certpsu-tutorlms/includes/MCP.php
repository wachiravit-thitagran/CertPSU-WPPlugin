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
use CertPSU\TutorLMS\Issuance\Readiness;
use CertPSU\TutorLMS\Support\Learner;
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
			'get-course-issuance-status',
			'Get course certificate readiness',
			'Inspect effective configuration, class mapping, blockers and next actions without exposing credentials or making remote requests.',
			array( 'course_id' => $id ),
			array( 'course_id' ),
			'get_course_status'
		);
		self::ability(
			'list-retroactive-candidates',
			'List retroactive certificate candidates',
			'List recorded native course completions in pages of up to 50, with current eligibility, enrollment, certificate status and queue readiness. Does not issue certificates.',
			array_merge(
				array(
					'course_id' => $id,
					'page'      => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
					'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 50 ),
				),
				$remote
			),
			array( 'course_id' ),
			'list_retroactive'
		);
		self::ability(
			'queue-retroactive-issuance',
			'Queue retroactive certificate issuance',
			'Preview or queue certificates for explicitly selected, currently eligible and enrolled learners. Dry run by default. Apply requires the same exact ready IDs and reason. Existing certificates and jobs are skipped; no completion records are created or changed.',
			array(
				'course_id'               => $id,
				'user_ids'                => array( 'type' => 'array', 'items' => $id, 'minItems' => 1, 'maxItems' => 50, 'uniqueItems' => true ),
				'dry_run'                 => array( 'type' => 'boolean', 'default' => true ),
				'expected_ready_user_ids' => array( 'type' => 'array', 'items' => $id, 'uniqueItems' => true ),
				'reason'                  => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 500 ),
			),
			array( 'course_id', 'user_ids' ),
			'queue_retroactive',
			true
		);
		self::ability(
			'reconcile-class-checkpoint',
			'Reconcile interrupted class creation',
			'Preview an unresolved class creation checkpoint. Only after independently verifying no class was created, an administrator may archive the exact unresolved checkpoint and permit a future create. Never deletes or changes a remote class.',
			array(
				'course_id'              => $id,
				'dry_run'                => array( 'type' => 'boolean', 'default' => true ),
				'confirm_no_remote_class'=> array( 'type' => 'boolean', 'default' => false ),
				'reason'                 => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 500 ),
			),
			array( 'course_id' ),
			'reconcile_class_checkpoint',
			true
		);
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
			'Inspect certificate status for up to 50 explicitly selected learner IDs in one course. Remote checking is optional; results identify the exact reason remote confirmation is unavailable.',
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
		$readiness = Readiness::inspect( $course_id );
		$class_id = (string) ( $readiness['class_id'] ?? '' );
		$participant = (string) ( $state['participant_id'] ?? '' );
		$remote_status = 'remote_check_not_requested';
		if ( $remote ) {
			$remote_status = 'participant_not_matched_in_response';
			if ( ! function_exists( 'certpsu' ) ) {
				$remote_status = 'connector_inactive';
			} elseif ( ! $readiness['api_key_present'] ) {
				$remote_status = 'api_key_missing';
			} elseif ( '' === $class_id ) {
				$remote_status = $readiness['class_status'];
			} elseif ( 'ambiguous' === $inspection['source'] ) {
				$remote_status = 'learner_checkpoint_conflict';
			} elseif ( 'class_mapping_conflict' === $readiness['class_status'] || ( '' !== $participant && $class_id !== (string) ( $state['class_id'] ?? '' ) ) ) {
				$remote_status = 'class_mapping_conflict';
			} else {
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
							$remote_status = 'multiple_matching_participants';
						}
					} else {
						$remote_status = 'remote_request_failed';
					}
				}
				if ( '' !== $participant && ( 'none' === $inspection['source'] || $class_id === (string) ( $state['class_id'] ?? '' ) ) ) {
					$response = $client->get_participant_release( $class_id, $participant );
					$remote_status = ! $response->success ? 'remote_request_failed' : ( ! empty( $response->data['certificate_url'] ) ? 'certificate_url_confirmed' : 'participant_release_response_has_no_certificate_link' );
				}
			}
		}
		$queue = Issuance_Queue::inspect( $course_id, $user_id );
		$eligible = Eligibility::allows( $course_id, $user_id );
		$enrolled = self::enrolled( $course_id, $user_id );
		$status = 'ready_to_queue';
		$next = 'Preview and queue this learner for retroactive issuance.';
		if ( 'certificate_url_confirmed' === $remote_status ) {
			$status = 'certificate_link_verified_remote';
			$next = 'Do not issue again.';
		} elseif ( ! empty( $state['certificate_url'] ) ) {
			$status = 'certificate_link_stored';
			$next = 'Do not issue again; use remote check to verify current status.';
		} elseif ( ! empty( $state['released'] ) ) {
			$status = 'release_recorded_link_pending';
			$next = 'Wait for release synchronization or check the remote participant.';
		} elseif ( 'ambiguous' === $inspection['source'] || ( '' !== $participant && 'none' !== $inspection['source'] && $class_id !== (string) ( $state['class_id'] ?? '' ) ) ) {
			$status = 'learner_mapping_conflict';
			$next = 'Reconcile the learner checkpoint and class ownership before issuing.';
		} elseif ( $queue['running'] ) {
			$status = 'issuance_running';
			$next = 'Allow the existing job to finish.';
		} elseif ( $queue['pending'] ) {
			$status = 'issuance_queued';
			$next = 'Do not enqueue a duplicate job.';
		} elseif ( ! $enrolled || ! $eligible ) {
			$status = 'not_eligible';
			$next = 'Learner must have active enrollment and a valid current course completion.';
		} elseif ( ! $readiness['ready_to_enqueue'] ) {
			$status = 'course_setup_blocked';
			$next = 'Resolve the explicit course readiness blockers before queuing.';
		} elseif ( ! $queue['available'] ) {
			$status = 'queue_inspection_unavailable';
			$next = 'Restore Action Scheduler inspection before queuing.';
		} elseif ( 'none' !== $inspection['source'] && '' === $participant ) {
			$status = 'learner_checkpoint_incomplete';
			$next = 'Reconcile the incomplete learner checkpoint before issuing.';
		} elseif ( '' !== $participant && ! $readiness['auto_release'] ) {
			$status = 'participant_registered_manual_release';
			$next = 'Release through CertPSU or enable auto-release according to course policy.';
		} elseif ( $readiness['duplicate_participants_allowed'] && '' === $participant ) {
			$status = 'duplicate_participant_risk';
			$next = 'Set duplicate participants to not allowed or reconcile the remote learner first.';
		} elseif ( null === ( new Learner() )->participant( $user_id, $course_id, Course_Settings::for_course( $course_id ) ) ) {
			$status = 'learner_contact_invalid';
			$next = 'Correct the learner contact details before issuing.';
		}
		return array(
			'course_id'            => $course_id,
			'user_id'              => $user_id,
			'issuance_status'      => $status,
			'next_action'          => $next,
			'can_queue_retroactive'=> 'ready_to_queue' === $status,
			'enrolled'             => $enrolled,
			'course_readiness'     => $readiness,
			'eligible_now'         => $eligible,
			'issuance_enabled'     => ! empty( Course_Settings::for_course( $course_id )['enabled'] ),
			'checkpoint_source'    => $inspection['source'],
			'class_id'             => $class_id ?: null,
			'participant_id'       => $participant ?: null,
			'local_released'       => ! empty( $state['released'] ),
			'local_certificate_url_present' => ! empty( $state['certificate_url'] ),
			'remote_status'        => $remote_status,
			'queue'                => $queue,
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
	 * Confirm active enrollment using Tutor's own API.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id Learner ID.
	 * @return bool
	 */
	private static function enrolled( int $course_id, int $user_id ): bool {
		if ( is_callable( array( '\Tutor\Models\EnrollmentModel', 'is_enrolled' ) ) ) {
			return (bool) \Tutor\Models\EnrollmentModel::is_enrolled( $course_id, $user_id, true );
		}
		$utils = function_exists( 'tutor_utils' ) ? tutor_utils() : null;
		return is_object( $utils ) && method_exists( $utils, 'is_enrolled' ) && (bool) $utils->is_enrolled( $course_id, $user_id );
	}

	/**
	 * Inspect course readiness.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function get_course_status( array $input ): array|WP_Error {
		if ( ! self::can_manage( $input ) ) {
			return new WP_Error( 'certpsu_forbidden', 'Course certificate administration requires an authorized administrator.' );
		}
		return Readiness::inspect( (int) $input['course_id'] );
	}

	/**
	 * Paginate raw native completion records, including policy-ineligible ones.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function list_retroactive( array $input ): array|WP_Error {
		if ( ! self::can_manage( $input ) ) {
			return new WP_Error( 'certpsu_forbidden', 'Course certificate administration requires an authorized administrator.' );
		}
		global $wpdb;
		$course_id = (int) $input['course_id'];
		$page = max( 1, (int) ( $input['page'] ?? 1 ) );
		$limit = max( 1, min( 50, (int) ( $input['per_page'] ?? 50 ) ) );
		$ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_agent = %s AND comment_type = %s AND user_id > 0 ORDER BY user_id ASC LIMIT %d OFFSET %d", $course_id, 'TutorLMSPlugin', 'course_completed', $limit + 1, ( $page - 1 ) * $limit )
		);
		if ( $wpdb->last_error ) {
			return new WP_Error( 'certpsu_completion_query_failed', 'Could not inspect native course completions.' );
		}
		$rows = array();
		$ready = array();
		foreach ( array_slice( $ids, 0, $limit ) as $id ) {
			$row = self::get_certificate( array( 'course_id' => $course_id, 'user_id' => (int) $id, 'check_remote' => ! empty( $input['check_remote'] ) ) );
			if ( is_wp_error( $row ) ) {
				$rows[] = array( 'user_id' => (int) $id, 'error' => $row->get_error_code(), 'can_queue_retroactive' => false );
				continue;
			}
			$rows[] = $row;
			if ( $row['can_queue_retroactive'] ) {
				$ready[] = (int) $id;
			}
		}
		return array(
			'course_id'         => $course_id,
			'page'              => $page,
			'per_page'          => $limit,
			'has_more'          => count( $ids ) > $limit,
			'course_readiness'  => Readiness::inspect( $course_id ),
			'learners'          => $rows,
			'ready_user_ids'    => $ready,
		);
	}

	/**
	 * Preview and enqueue selected past completions. Never synthesizes a
	 * Tutor completion event (which would trigger unrelated integrations).
	 *
	 * @param array<string,mixed> $input Input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function queue_retroactive( array $input ): array|WP_Error {
		if ( ! self::can_manage( $input ) ) {
			return new WP_Error( 'certpsu_forbidden', 'Course certificate administration requires an authorized administrator.' );
		}
		$list = self::list_certificates( $input );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		$ready = array();
		foreach ( $list['learners'] as $row ) {
			if ( ! empty( $row['can_queue_retroactive'] ) ) {
				$ready[] = (int) $row['user_id'];
			}
		}
		sort( $ready, SORT_NUMERIC );
		$course_id = (int) $input['course_id'];
		if ( false !== ( $input['dry_run'] ?? true ) ) {
			return array( 'dry_run' => true, 'course_readiness' => Readiness::inspect( $course_id ), 'ready_user_ids' => $ready, 'learners' => $list['learners'] );
		}
		$expected = $input['expected_ready_user_ids'] ?? null;
		$reason = trim( sanitize_text_field( $input['reason'] ?? '' ) );
		if ( ! is_array( $expected ) || '' === $reason || ! class_exists( Database_Claim::class ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return new WP_Error( 'certpsu_retroactive_confirmation_required', 'Provide the exact ready IDs and a reason from a fresh dry run.' );
		}
		$expected = array_map( 'intval', $expected );
		sort( $expected, SORT_NUMERIC );
		if ( $expected !== $ready ) {
			return new WP_Error( 'certpsu_retroactive_preview_changed', 'Eligible/ready learners changed; run a new preview. No jobs were enqueued.' );
		}
		$results = array();
		foreach ( $ready as $user_id ) {
			$scope = Completion_Handler::claim_scope( $course_id, $user_id );
			if ( ! Database_Claim::acquire( $scope ) ) {
				$results[] = array( 'user_id' => $user_id, 'status' => 'learner_issuance_locked' );
				continue;
			}
			try {
				$state = self::get_certificate( array( 'course_id' => $course_id, 'user_id' => $user_id ) );
				if ( is_wp_error( $state ) || empty( $state['can_queue_retroactive'] ) ) {
					$results[] = array( 'user_id' => $user_id, 'status' => 'readiness_changed' );
					continue;
				}
				$audit = array( 'user_id' => $user_id, 'actor_id' => get_current_user_id(), 'reason' => $reason, 'at' => gmdate( 'c' ) );
				if ( ! add_post_meta( $course_id, '_certpsu_retroactive_issuance_audit', $audit ) ) {
					$results[] = array( 'user_id' => $user_id, 'status' => 'audit_write_failed' );
					continue;
				}
				$id = as_enqueue_async_action(
					Completion_Handler::HOOK,
					array( array( 'course_id' => $course_id, 'user_id' => $user_id, 'attempt' => 1 ) ),
					Completion_Handler::GROUP,
					true
				);
				$results[] = array( 'user_id' => $user_id, 'status' => $id > 0 ? 'queued' : 'enqueue_failed_or_duplicate', 'action_id' => (int) $id );
			} catch ( \Throwable $error ) {
				$results[] = array( 'user_id' => $user_id, 'status' => 'enqueue_verification_failed' );
			} finally {
				Database_Claim::release( $scope );
			}
		}
		$count = count( array_filter( $results, static fn( array $row ): bool => 'queued' === $row['status'] ) );
		return array( 'dry_run' => false, 'queued_count' => $count, 'results' => $results, 'preview' => $list['learners'] );
	}

	/**
	 * Resolve only a class-creation marker after an explicit remote review.
	 * No remote deletion, creation or implicit assumption of absence.
	 *
	 * @param array<string,mixed> $input Input.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function reconcile_class_checkpoint( array $input ): array|WP_Error {
		$before = self::get_course_status( $input );
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		if ( false !== ( $input['dry_run'] ?? true ) ) {
			return array( 'dry_run' => true, 'before' => $before, 'requires_remote_no_class_confirmation' => true );
		}
		$reason = trim( sanitize_text_field( $input['reason'] ?? '' ) );
		if ( true !== ( $input['confirm_no_remote_class'] ?? false ) || '' === $reason || ! class_exists( Database_Claim::class ) ) {
			return new WP_Error( 'certpsu_class_review_required', 'Independently verify that no remote class was created and provide a reason.' );
		}
		$course_id = (int) $input['course_id'];
		$scope = 'course-class:' . $course_id;
		if ( ! Database_Claim::acquire( $scope ) ) {
			return new WP_Error( 'certpsu_class_busy', 'Class creation or reconciliation is currently locked.' );
		}
		try {
			$key = 'certpsu_class_checkpoint_' . $course_id;
			wp_cache_delete( $course_id, 'post_meta' );
			wp_cache_delete( $key, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$journal = get_option( $key, array() );
			if ( '' !== ( new Course_Class_Manager() )->class_id( $course_id ) || array( 'outcome' => 'unknown' ) !== $journal ) {
				return new WP_Error( 'certpsu_class_checkpoint_changed', 'Only an exact unresolved creation marker without a linked class may be reconciled this way.' );
			}
			$audit = array( 'previous_checkpoint' => $journal, 'actor_id' => get_current_user_id(), 'reason' => $reason, 'at' => gmdate( 'c' ), 'remote_absence_confirmed_by_admin' => true );
			if ( ! add_post_meta( $course_id, '_certpsu_class_reconciliation_audit', $audit ) || ! delete_option( $key ) ) {
				return new WP_Error( 'certpsu_class_reconciliation_failed', 'Could not archive and remove the marker. Inspect state before retry.' );
			}
			return array( 'dry_run' => false, 'resolution' => 'unconfirmed_creation_marker_archived', 'before' => $before, 'after' => Readiness::inspect( $course_id ) );
		} finally {
			Database_Claim::release( $scope );
		}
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
