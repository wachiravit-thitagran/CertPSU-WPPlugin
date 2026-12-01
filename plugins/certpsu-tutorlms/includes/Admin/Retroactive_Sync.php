<?php
/**
 * Administrator preview and apply for retroactive issuance.
 *
 * @package CertPSU\TutorLMS
 */

declare(strict_types=1);

namespace CertPSU\TutorLMS\Admin;

use CertPSU\TutorLMS\MCP;

final class Retroactive_Sync {

	public const ACTION = 'certpsu_tutorlms_sync_retroactive';

	/** Register admin action. */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/** GET is preview only; POST applies the exact selected ready learners. */
	public function handle(): void {
		$posted = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' );
		$source = $posted ? $_POST : $_GET;
		$course_id = absint( $source['course_id'] ?? 0 );
		if ( ! MCP::can_manage( array( 'course_id' => $course_id ) ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'certpsu-tutorlms' ) );
		}
		check_admin_referer( self::ACTION );
		if ( $posted ) {
			$ids = isset( $_POST['user_ids'] ) && is_array( $_POST['user_ids'] ) ? array_map( 'absint', wp_unslash( $_POST['user_ids'] ) ) : array();
			$result = MCP::queue_retroactive(
				array(
					'course_id'               => $course_id,
					'user_ids'                => $ids,
					'expected_ready_user_ids' => $ids,
					'dry_run'                 => false,
					'reason'                  => 'Administrator confirmed retroactive issuance in the course preview.',
				)
			);
			if ( is_wp_error( $result ) ) {
				wp_die( esc_html( $result->get_error_message() ) );
			}
			wp_safe_redirect( add_query_arg( array( 'post' => $course_id, 'action' => 'edit', 'certpsu_retroactive_queued' => (int) $result['queued_count'] ), admin_url( 'post.php' ) ) );
			exit;
		}
		$page = max( 1, absint( $_GET['page_number'] ?? 1 ) );
		$result = MCP::list_retroactive( array( 'course_id' => $course_id, 'page' => $page, 'per_page' => 50 ) );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}
		$ready = $result['ready_user_ids'];
		$settings = $result['course_readiness'];
		$back = get_edit_post_link( $course_id, 'raw' );
		nocache_headers();
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo( 'charset' ); ?>">
		<meta name="viewport" content="width=device-width, initial-scale=1">
		<title><?php esc_html_e( 'Preview retroactive certificates', 'certpsu-tutorlms' ); ?></title>
		<link rel="stylesheet" href="<?php echo esc_url( includes_url( 'css/dashicons.min.css' ) ); ?>">
		<style>body{font:15px/1.6 system-ui,sans-serif;max-width:1000px;margin:32px auto;padding:0 20px;color:#1d2327}table{width:100%;border-collapse:collapse}td,th{padding:9px;text-align:left;border-bottom:1px solid #ddd}button{padding:8px 15px;cursor:pointer}code{overflow-wrap:anywhere}</style>
		</head><body>
		<p><a href="<?php echo esc_url( (string) $back ); ?>"><?php esc_html_e( 'Back to course', 'certpsu-tutorlms' ); ?></a></p>
		<h1><?php esc_html_e( 'Preview retroactive certificates', 'certpsu-tutorlms' ); ?></h1>
		<h2><?php echo esc_html( get_the_title( $course_id ) ); ?></h2>
		<p><?php esc_html_e( 'This preview does not issue certificates. Only currently eligible, enrolled learners without a blocking certificate state or existing job can be queued.', 'certpsu-tutorlms' ); ?></p>
		<?php foreach ( $settings['next_actions'] as $item ) : ?>
			<p><strong><?php echo esc_html( $item['code'] ); ?></strong>: <?php echo esc_html( $item['action'] ); ?></p>
		<?php endforeach; ?>
		<p><?php echo esc_html( sprintf( __( '%d ready on this page.', 'certpsu-tutorlms' ), count( $ready ) ) ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( self::ACTION ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="course_id" value="<?php echo esc_attr( (string) $course_id ); ?>">
			<table><thead><tr><th><?php esc_html_e( 'Select', 'certpsu-tutorlms' ); ?></th><th><?php esc_html_e( 'Learner ID', 'certpsu-tutorlms' ); ?></th><th><?php esc_html_e( 'Status / next action', 'certpsu-tutorlms' ); ?></th></tr></thead><tbody>
			<?php foreach ( $result['learners'] as $row ) : ?>
				<tr><td><?php if ( ! empty( $row['can_queue_retroactive'] ) ) : ?><input type="checkbox" name="user_ids[]" checked value="<?php echo esc_attr( (string) $row['user_id'] ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Select learner %d', 'certpsu-tutorlms' ), $row['user_id'] ) ); ?>"><?php endif; ?></td>
				<td><?php echo esc_html( (string) $row['user_id'] ); ?></td>
				<td><strong><?php echo esc_html( $row['issuance_status'] ?? $row['error'] ?? 'inspection_failed' ); ?></strong><br><?php echo esc_html( $row['next_action'] ?? '' ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
			<?php if ( $ready ) : ?><p><button type="submit"><?php esc_html_e( 'Confirm and queue selected learners', 'certpsu-tutorlms' ); ?></button></p><?php endif; ?>
		</form>
		<nav>
		<?php foreach ( array( $page > 1 ? $page - 1 : 0, $result['has_more'] ? $page + 1 : 0 ) as $next ) : if ( $next > 0 ) : ?>
			<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => self::ACTION, 'course_id' => $course_id, 'page_number' => $next ), admin_url( 'admin-post.php' ) ), self::ACTION ) ); ?>"><?php echo esc_html( sprintf( __( 'Page %d', 'certpsu-tutorlms' ), $next ) ); ?></a>
		<?php endif; endforeach; ?>
		</nav></body></html>
		<?php
		exit;
	}
}
