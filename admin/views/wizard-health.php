<?php
/**
 * Latest retained health evidence for wizard review; never a wizard completion flag.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="scalyn-wizard-health" aria-labelledby="scalyn-wizard-health-heading">
	<header>
		<h2 id="scalyn-wizard-health-heading"><?php esc_html_e( 'Health check', 'scalyn-mail-relay' ); ?></h2>
		<p><?php esc_html_e( 'Run diagnostics for the selected provider and sending domain. Checks contact DNS and, only for SMTP, the configured SMTP server. No test email is sent.', 'scalyn-mail-relay' ); ?></p>
	</header>
	<?php if ( current_user_can( \Scalyn\MailRelay\Core\Capabilities::RUN_DIAGNOSTICS ) ) : ?>
		<?php if ( ! empty( $diagnostic_scope['results'] ) ) : ?>
			<div class="scalyn-health-result-summary" role="status">
				<h3><?php esc_html_e( 'Latest recorded results', 'scalyn-mail-relay' ); ?></h3>
				<p><strong><?php esc_html_e( 'Configuration health: ', 'scalyn-mail-relay' ); ?></strong><?php echo esc_html( $wizard_health['label'] ); ?></p>
				<?php require SCALYN_MAIL_RELAY_PATH . 'admin/views/diagnostic-scope.php'; ?>
				<?php if ( ! empty( $diagnostic_scope['results'][0]['created_at'] ) ) : ?>
					<p><?php esc_html_e( 'Recorded: ', 'scalyn-mail-relay' ); ?><time><?php echo esc_html( $diagnostic_scope['results'][0]['created_at'] ); ?></time></p>
				<?php endif; ?>
				<p><?php esc_html_e( 'Review each finding below. A recorded run can include unknown, failed, or unavailable checks; it does not confirm inbox delivery.', 'scalyn-mail-relay' ); ?></p>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-diagnostics' ) ); ?>"><?php esc_html_e( 'Review all findings and recommendations', 'scalyn-mail-relay' ); ?></a>
			</div>
		<?php endif; ?>
		<?php require __DIR__ . '/wizard-health-checks.php'; ?>
		<div class="scalyn-health-run">
			<button type="button" class="button button-primary" id="scalyn-run-diagnostics" data-scalyn-action="run-diagnostics" data-endpoint="<?php echo esc_url( rest_url( 'scalyn-mail-relay/v1/diagnostics/run' ) ); ?>"><?php esc_html_e( 'Run health check', 'scalyn-mail-relay' ); ?></button>
			<span><?php esc_html_e( 'No check starts automatically', 'scalyn-mail-relay' ); ?></span>
		</div>
		<p class="scalyn-health-pending" role="status" hidden><?php esc_html_e( 'Running health checks. Previous results remain visible until the new run is recorded.', 'scalyn-mail-relay' ); ?></p>
		<noscript><p><?php esc_html_e( 'Enable JavaScript to run the health check. No check runs automatically.', 'scalyn-mail-relay' ); ?></p></noscript>
	<?php else : ?>
		<p><?php esc_html_e( 'You do not have permission to run diagnostics or view health results. Ask an administrator to complete the health check.', 'scalyn-mail-relay' ); ?></p>
	<?php endif; ?>
	<p class="scalyn-health-note"><?php esc_html_e( 'You may continue without running a check, but this does not mark email health as verified. Changing the provider or its configuration requires a fresh check; previous results remain historical.', 'scalyn-mail-relay' ); ?></p>
	<?php if ( current_user_can( \Scalyn\MailRelay\Core\Capabilities::RUN_DIAGNOSTICS ) ) : ?>
	<details class="scalyn-health-evidence">
		<summary><?php esc_html_e( 'Score breakdown and limitations', 'scalyn-mail-relay' ); ?></summary>
		<?php require SCALYN_MAIL_RELAY_PATH . 'admin/views/diagnostic-scope.php'; ?>
	<h3><?php esc_html_e( 'Latest recorded configuration health', 'scalyn-mail-relay' ); ?></h3>
	<p class="scalyn-score"><?php echo esc_html( $wizard_health['label'] ); ?></p>
		<?php if ( null === $wizard_health['created_at'] ) : ?>
		<p><?php esc_html_e( 'No health snapshot is recorded. Run a health check to generate one.', 'scalyn-mail-relay' ); ?></p>
	<?php else : ?>
		<p><?php echo esc_html( $wizard_freshness ); ?></p>
	<?php endif; ?>
		<?php \Scalyn\MailRelay\Admin\Components\HealthScoreBreakdown::render( $wizard_health['components'], $wizard_health['summary'] ); ?>
	<p><?php esc_html_e( 'This is a configuration-check score, not a delivery success rate. Unknown checks are excluded. Even 100/100 does not verify authentication on an actual message or inbox placement.', 'scalyn-mail-relay' ); ?></p>
	<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-diagnostics' ) ); ?>"><?php esc_html_e( 'Review all findings and recommendations', 'scalyn-mail-relay' ); ?></a></p>
	</details>
	<?php endif; ?>
</section>
