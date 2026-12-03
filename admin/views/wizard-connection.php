<?php
/**
 * Step 4 connection verification and normalized result states.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="scalyn-verification" aria-labelledby="scalyn-verification-title">
	<h2 id="scalyn-verification-title"><?php esc_html_e( 'Verify connection', 'scalyn-mail-relay' ); ?></h2>
	<p class="scalyn-verification-intro"><?php echo esc_html( $connection['description'] ); ?></p>
	<dl class="scalyn-connection-facts">
		<dt><?php esc_html_e( 'Provider', 'scalyn-mail-relay' ); ?></dt>
		<dd><?php echo esc_html( $connection['provider'] ); ?></dd>
		<?php if ( $connection['is_smtp'] ) : ?>
			<dt><?php esc_html_e( 'Sending domain', 'scalyn-mail-relay' ); ?></dt>
			<dd><?php echo esc_html( '' !== $connection['domain'] ? $connection['domain'] : __( 'Not configured', 'scalyn-mail-relay' ) ); ?></dd>
		<?php endif; ?>
		<dt><?php echo esc_html( $connection['credential_label'] ); ?></dt>
		<dd><?php echo esc_html( $connection['credential'] ); ?></dd>
		<dt><?php echo esc_html( 'passed' === $connection['status'] ? __( 'Last verified', 'scalyn-mail-relay' ) : __( 'Last check', 'scalyn-mail-relay' ) ); ?></dt>
		<dd>
			<span class="scalyn-connection-badge scalyn-connection-badge--<?php echo esc_attr( $connection['status'] ); ?>"><?php echo esc_html( $connection['title'] ); ?></span>
			<?php if ( $connection['timestamp'] ) : ?>
				<span class="scalyn-connection-time"><?php echo esc_html( $connection['timestamp'] ); ?></span>
			<?php endif; ?>
		</dd>
	</dl>
	<?php if ( $connection['checks'] ) : ?>
		<div class="scalyn-connection-scope">
			<div>
				<h3><?php esc_html_e( 'What this test checks', 'scalyn-mail-relay' ); ?></h3>
				<ul class="scalyn-connection-checks">
					<?php foreach ( $connection['checks'] as $check ) : ?>
						<li><?php echo esc_html( $check ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<div>
				<h3><?php esc_html_e( 'What it does not verify', 'scalyn-mail-relay' ); ?></h3>
				<ul class="scalyn-connection-limits">
					<?php foreach ( $connection['limits'] as $limit ) : ?>
						<li><?php echo esc_html( $limit ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
	<?php endif; ?>
	<?php if ( $connection['callout'] ) : ?>
		<div class="scalyn-connection-callout">
			<strong><?php echo esc_html( $connection['callout'][0] ); ?></strong>
			<p><?php echo esc_html( $connection['callout'][1] ); ?></p>
		</div>
	<?php endif; ?>
	<form id="scalyn-connection-test" method="post" action="<?php echo esc_url( $wizard_base_url ); ?>">
		<?php wp_nonce_field( 'scalyn_wizard_step4' ); ?>
		<?php \Scalyn\MailRelay\Admin\ConfigurationGuard::field( $settings ); ?>
		<input type="hidden" name="wizard_step" value="4" />
		<button type="submit" class="button <?php echo 'passed' === $connection['status'] ? '' : 'button-primary'; ?>" data-testing-label="<?php esc_attr_e( 'Testing connection…', 'scalyn-mail-relay' ); ?>">
			<span class="scalyn-connection-test-icon" aria-hidden="true"></span>
			<span data-connection-button-label><?php echo esc_html( $connection['retry'] ? __( 'Run test again', 'scalyn-mail-relay' ) : __( 'Run connection test', 'scalyn-mail-relay' ) ); ?></span>
		</button>
		<span><?php esc_html_e( 'Uses the saved settings. No email is sent.', 'scalyn-mail-relay' ); ?></span>
	</form>
	<p class="scalyn-connection-pending" role="status" hidden><?php esc_html_e( 'Testing the saved connection. Please wait for the result.', 'scalyn-mail-relay' ); ?></p>
	<?php if ( '' !== $connection['feedback'] ) : ?>
		<div class="notice notice-info inline" role="status">
			<p><strong><?php esc_html_e( 'Previous test request', 'scalyn-mail-relay' ); ?></strong></p>
			<p><?php esc_html_e( 'This feedback may refer to earlier settings or an older test. The current configuration status is shown separately below.', 'scalyn-mail-relay' ); ?></p>
			<p><?php echo esc_html( $connection['feedback'] ); ?></p>
		</div>
	<?php endif; ?>
	<div class="scalyn-connection-result scalyn-connection-result--<?php echo esc_attr( $connection['status'] ); ?>" role="status">
		<span class="scalyn-connection-result-icon" aria-hidden="true"></span>
		<div>
			<h3><?php echo esc_html( $connection['title'] ); ?></h3>
			<p><?php echo esc_html( $connection['message'] ); ?></p>
			<?php if ( $connection['timestamp'] ) : ?>
				<p class="scalyn-connection-time"><?php echo esc_html( $connection['timestamp'] ); ?></p>
			<?php endif; ?>
			<?php if ( 'failed' === $connection['status'] ) : ?>
				<h4><?php esc_html_e( 'What to check', 'scalyn-mail-relay' ); ?></h4>
				<p><?php echo esc_html( $connection['is_smtp'] ? __( 'Compare the saved host, port, encryption and login with your mail provider settings. Enter both username and password in step 3 to replace a saved login.', 'scalyn-mail-relay' ) : __( 'Review the credential type, permissions and account restrictions listed above. Update the saved configuration if your provider credentials have changed.', 'scalyn-mail-relay' ) ); ?></p>
				<a class="button" href="<?php echo esc_url( add_query_arg( 'step', 3, $wizard_base_url ) ); ?>"><?php echo esc_html( $connection['is_smtp'] ? __( 'Edit SMTP settings', 'scalyn-mail-relay' ) : __( 'Edit provider settings', 'scalyn-mail-relay' ) ); ?></a>
			<?php endif; ?>
		</div>
	</div>
</section>
