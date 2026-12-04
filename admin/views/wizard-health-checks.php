<?php
/**
 * Selected check statuses from the current-configuration read model.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;

$health_checks = array(
	'spf_record'   => __( 'SPF record', 'scalyn-mail-relay' ),
	'dkim_record'  => __( 'DKIM signature record', 'scalyn-mail-relay' ),
	'dmarc_policy' => __( 'DMARC policy', 'scalyn-mail-relay' ),
	'mx_record'    => __( 'MX records', 'scalyn-mail-relay' ),
);
if ( 'smtp' === $active_provider_id ) {
	$health_checks['smtp_tls'] = __( 'SMTP server connection', 'scalyn-mail-relay' );
}
$health_statuses = array(
	'pass'    => __( 'Passed', 'scalyn-mail-relay' ),
	'warn'    => __( 'Warning', 'scalyn-mail-relay' ),
	'fail'    => __( 'Failed', 'scalyn-mail-relay' ),
	'error'   => __( 'Unavailable', 'scalyn-mail-relay' ),
	'unknown' => __( 'Unknown', 'scalyn-mail-relay' ),
	'not_run' => __( 'Not run', 'scalyn-mail-relay' ),
);
$health_rows     = $diagnostic_scope['results'] ?? array();
$health_by_name  = array_column( $health_rows, null, 'check_name' );
?>
<div>
	<h3 class="scalyn-health-checks-title"><?php esc_html_e( 'What’s checked', 'scalyn-mail-relay' ); ?></h3>
	<ul class="scalyn-health-checks">
		<?php foreach ( $health_checks as $check_id => $check_label ) : ?>
			<?php
			$check_result = $health_by_name[ $check_id ] ?? array();
			$check_status = $check_result['status'] ?? ( empty( $health_rows ) ? 'not_run' : 'unknown' );
			$check_status = isset( $health_statuses[ $check_status ] ) ? $check_status : 'unknown';
			?>
			<li class="scalyn-health-check scalyn-health-check--<?php echo esc_attr( $check_status ); ?>" data-check="<?php echo esc_attr( $check_id ); ?>">
				<details class="scalyn-health-check-disclosure">
					<summary>
				<span class="scalyn-health-check-name"><?php echo esc_html( $check_label ); ?></span>
				<span class="scalyn-health-check-category"><?php echo esc_html( 'smtp_tls' === $check_id ? __( 'Server', 'scalyn-mail-relay' ) : __( 'DNS', 'scalyn-mail-relay' ) ); ?></span>
				<span class="scalyn-health-check-status scalyn-health-check-status--<?php echo esc_attr( $check_status ); ?>"><?php echo esc_html( $health_statuses[ $check_status ] ); ?></span>
					</summary>
				<?php if ( ! empty( $health_rows ) ) : ?>
					<div class="scalyn-health-check-detail">
						<p><?php echo esc_html( ! empty( $check_result['result_message'] ) ? $check_result['result_message'] : __( 'No explanation was recorded for this check. Review Diagnostics or run the health check again for current evidence.', 'scalyn-mail-relay' ) ); ?></p>
						<?php if ( ! empty( $check_result['recommended_action'] ) ) : ?>
							<p><strong><?php esc_html_e( 'Next action: ', 'scalyn-mail-relay' ); ?></strong><?php echo esc_html( $check_result['recommended_action'] ); ?></p>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<div class="scalyn-health-check-detail"><p><?php esc_html_e( 'Run the health check to see the result and recommended next action.', 'scalyn-mail-relay' ); ?></p></div>
				<?php endif; ?>
				</details>
			</li>
		<?php endforeach; ?>
	</ul>
</div>
