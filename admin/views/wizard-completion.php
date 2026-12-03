<?php
/**
 * Recorded setup state and permission-aware next steps.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;

$completion_connection       = $connection_evidence['status'] ?? 'unknown';
$completion_connection_label = match ( $completion_connection ) {
	'passed' => __( 'Passed', 'scalyn-mail-relay' ),
	'failed' => __( 'Failed', 'scalyn-mail-relay' ),
	'stale' => __( 'Stale — run a new connection test', 'scalyn-mail-relay' ),
	default => __( 'No current verification', 'scalyn-mail-relay' ),
};
$completion_accepted     = $settings->has_accepted_test_email();
$completion_can_diagnose = current_user_can( \Scalyn\MailRelay\Core\Capabilities::RUN_DIAGNOSTICS );
$completion_health_label = __( 'Restricted', 'scalyn-mail-relay' );
$completion_health_tone  = 'neutral';
if ( $completion_can_diagnose ) {
	$completion_health_rows  = $diagnostic_scope['results'] ?? array();
	$completion_health_label = __( 'Not run for this configuration', 'scalyn-mail-relay' );
	if ( ! empty( $completion_health_rows ) ) {
		$completion_statuses    = array_column( $completion_health_rows, 'status' );
		$completion_health_tone = 'warning';
		if ( in_array( 'fail', $completion_statuses, true ) ) {
			$completion_health_label = __( 'Recorded with failed checks', 'scalyn-mail-relay' );
		} elseif ( in_array( 'error', $completion_statuses, true ) ) {
			$completion_health_label = __( 'Recorded with unavailable checks', 'scalyn-mail-relay' );
		} elseif ( count( $completion_statuses ) !== count( $completion_health_rows ) || array_diff( $completion_statuses, array( 'pass', 'warn' ) ) ) {
			$completion_health_label = __( 'Recorded with unknown checks', 'scalyn-mail-relay' );
		} elseif ( in_array( 'warn', $completion_statuses, true ) ) {
			$completion_health_label = __( 'Recorded with warnings', 'scalyn-mail-relay' );
		} else {
			$completion_health_label = __( 'Recorded checks passed', 'scalyn-mail-relay' );
			$completion_health_tone  = 'passed';
		}
	}
}
?>
<section class="scalyn-completion" aria-labelledby="scalyn-completion-title">
	<header>
		<span class="scalyn-completion-flag" aria-hidden="true"></span>
		<h2 id="scalyn-completion-title"><?php echo esc_html( '' !== $active_provider_id ? __( 'Provider configuration complete', 'scalyn-mail-relay' ) : __( 'Provider configuration incomplete', 'scalyn-mail-relay' ) ); ?></h2>
		<p><?php esc_html_e( 'Review the recorded state before relying on site email. Reaching this step does not confirm that a test email arrived.', 'scalyn-mail-relay' ); ?></p>
	</header>
	<div>
		<h3><?php esc_html_e( 'Recorded state', 'scalyn-mail-relay' ); ?></h3>
		<dl class="scalyn-completion-state">
			<div><dt><?php esc_html_e( 'Selected provider', 'scalyn-mail-relay' ); ?></dt><dd><?php echo esc_html( $registered_providers[ $active_provider_id ] ?? __( 'Unknown', 'scalyn-mail-relay' ) ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Connection test', 'scalyn-mail-relay' ); ?></dt><dd><span class="scalyn-completion-badge scalyn-completion-badge--<?php echo 'passed' === $completion_connection ? 'passed' : 'neutral'; ?>"><?php echo esc_html( $completion_connection_label ); ?></span></dd></div>
			<div><dt><?php esc_html_e( 'Test email', 'scalyn-mail-relay' ); ?></dt><dd><span class="scalyn-completion-badge scalyn-completion-badge--<?php echo $completion_accepted ? 'passed' : 'neutral'; ?>"><?php echo esc_html( $completion_accepted ? __( 'Accepted by provider', 'scalyn-mail-relay' ) : __( 'No acceptance recorded', 'scalyn-mail-relay' ) ); ?></span></dd></div>
			<div><dt><?php esc_html_e( 'Health check', 'scalyn-mail-relay' ); ?></dt><dd><span class="scalyn-completion-badge scalyn-completion-badge--<?php echo esc_attr( $completion_health_tone ); ?>"><?php echo esc_html( $completion_health_label ); ?></span></dd></div>
		</dl>
	</div>
	<div>
		<h3><?php esc_html_e( 'Recommended next steps', 'scalyn-mail-relay' ); ?></h3>
		<ul class="scalyn-completion-actions">
			<?php if ( $completion_can_diagnose ) : ?>
				<li><a class="scalyn-completion-action scalyn-completion-action--diagnostics" href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-diagnostics' ) ); ?>"><span><strong><?php esc_html_e( 'Review diagnostics', 'scalyn-mail-relay' ); ?></strong><small><?php esc_html_e( 'SPF, DKIM, DMARC and MX findings with remediation guidance', 'scalyn-mail-relay' ); ?></small></span></a></li>
			<?php endif; ?>
			<li><details class="scalyn-completion-inbox"><summary class="scalyn-completion-action scalyn-completion-action--inbox"><span><strong><?php esc_html_e( 'Check the receiving inbox', 'scalyn-mail-relay' ); ?></strong><small><?php esc_html_e( 'Confirm the test email arrived, including Spam or Junk', 'scalyn-mail-relay' ); ?></small></span></summary><p><?php esc_html_e( 'Open the mailbox you used for the test email. Check Inbox and Spam or Junk. If it is missing, review provider activity or a bounce report. Provider acceptance does not confirm receipt.', 'scalyn-mail-relay' ); ?></p><a href="<?php echo esc_url( add_query_arg( 'step', 5, $wizard_base_url ) ); ?>"><?php esc_html_e( 'Return to test email', 'scalyn-mail-relay' ); ?></a></details></li>
			<?php if ( current_user_can( \Scalyn\MailRelay\Core\Capabilities::VIEW_LOGS ) ) : ?>
				<li><a class="scalyn-completion-action scalyn-completion-action--logs" href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-logs' ) ); ?>"><span><strong><?php esc_html_e( 'Open email logs', 'scalyn-mail-relay' ); ?></strong><small><?php esc_html_e( 'Investigate missing or failed messages', 'scalyn-mail-relay' ); ?></small></span></a></li>
			<?php endif; ?>
		</ul>
	</div>
	<div class="scalyn-completion-note">
		<strong><?php esc_html_e( 'Manage your configuration', 'scalyn-mail-relay' ); ?></strong>
		<p><?php esc_html_e( 'Saved settings remain available after leaving setup. To change your provider, credentials or sender, visit Mail Relay → Providers. You can return to the setup wizard when needed.', 'scalyn-mail-relay' ); ?></p>
		<?php if ( current_user_can( \Scalyn\MailRelay\Core\Capabilities::MANAGE_MAIL ) ) : ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-providers' ) ); ?>"><?php esc_html_e( 'Manage provider', 'scalyn-mail-relay' ); ?></a>
		<?php endif; ?>
	</div>
</section>
