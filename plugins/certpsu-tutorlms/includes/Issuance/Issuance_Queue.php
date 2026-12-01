<?php
/**
 * Scoped Action Scheduler inspection for Tutor LMS certificate jobs.
 *
 * @package CertPSU\TutorLMS
 */

declare(strict_types=1);

namespace CertPSU\TutorLMS\Issuance;

final class Issuance_Queue {

	/**
	 * Inspect only known issuance jobs, including retries with any attempt number.
	 * A partial scan is never treated as an empty queue.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id Learner ID.
	 * @return array{available:bool,pending:array<int,int>,running:array<int,int>}
	 */
	public static function inspect( int $course_id, int $user_id ): array {
		$result = array( 'available' => false, 'pending' => array(), 'running' => array() );
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( '\ActionScheduler' ) || ! \ActionScheduler::is_initialized() ) {
			return $result;
		}
		try {
			foreach ( array( 'pending' => 'pending', 'running' => 'in-progress' ) as $key => $status ) {
				for ( $offset = 0; $offset < 10000; $offset += 100 ) {
					$ids = as_get_scheduled_actions(
						array(
							'hook'     => Completion_Handler::HOOK,
							'group'    => Completion_Handler::GROUP,
							'status'   => $status,
							'per_page' => 100,
							'offset'   => $offset,
							'orderby'  => 'action_id',
							'order'    => 'ASC',
						),
						'ids'
					);
					if ( ! is_array( $ids ) ) {
						return $result;
					}
					foreach ( $ids as $id ) {
						$action = \ActionScheduler::store()->fetch_action( (int) $id );
						$args = $action->get_args();
						$job = $args[0] ?? array();
						if ( is_array( $job ) && (int) ( $job['course_id'] ?? 0 ) === $course_id && (int) ( $job['user_id'] ?? 0 ) === $user_id ) {
							$result[ $key ][] = (int) $id;
						}
					}
					if ( count( $ids ) < 100 ) {
						break;
					}
					if ( 9900 === $offset ) {
						return $result;
					}
				}
				$result[ $key ] = array_values( array_unique( $result[ $key ] ) );
				sort( $result[ $key ], SORT_NUMERIC );
			}
		} catch ( \Throwable $error ) {
			return $result;
		}
		$result['available'] = true;
		return $result;
	}
}
