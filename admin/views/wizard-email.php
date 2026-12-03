<?php
/**
 * Explicit test-email submission and credential-free result.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="scalyn-test-email" aria-labelledby="scalyn-test-email-title">
	<header>
		<h2 id="scalyn-test-email-title"><?php esc_html_e( 'Send test email', 'scalyn-mail-relay' ); ?></h2>
		<p><?php esc_html_e( 'Send one real test email to an inbox you control. Provider acceptance is not proof of recipient delivery; check your inbox and provider activity.', 'scalyn-mail-relay' ); ?></p>
	</header>
	<form id="scalyn-test-email-form" method="post" action="<?php echo esc_url( $wizard_base_url ); ?>">
		<?php wp_nonce_field( 'scalyn_wizard_step5' ); ?>
		<?php \Scalyn\MailRelay\Admin\ConfigurationGuard::field( $settings ); ?>
		<input type="hidden" name="wizard_step" value="5" />
		<div class="scalyn-test-email-row">
			<div class="scalyn-test-email-field">
				<label for="test_recipient"><?php esc_html_e( 'Test recipient email', 'scalyn-mail-relay' ); ?> <span aria-hidden="true">*</span></label>
				<input type="email" id="test_recipient" name="test_recipient" value="" placeholder="you@yourdomain.com" required autocomplete="email" aria-describedby="scalyn-test-email-help" />
			</div>
			<button type="submit" class="button button-primary scalyn-test-email-send" data-sending-label="<?php esc_attr_e( 'Sending…', 'scalyn-mail-relay' ); ?>"><?php esc_html_e( 'Send test email', 'scalyn-mail-relay' ); ?></button>
		</div>
		<p id="scalyn-test-email-help"><?php esc_html_e( 'Enter an address you can check. The test email is sent to this address.', 'scalyn-mail-relay' ); ?></p>
	</form>
	<div class="scalyn-test-email-warning">
		<strong><?php esc_html_e( 'This sends a real email', 'scalyn-mail-relay' ); ?></strong>
		<p><?php esc_html_e( 'After sending, check Inbox and Spam or Junk. If the provider accepts the message but it doesn’t arrive, check provider activity or a bounce report.', 'scalyn-mail-relay' ); ?></p>
	</div>
	<div class="scalyn-test-email-pending" role="status" hidden><?php esc_html_e( 'Sending test email. Waiting for the provider’s response…', 'scalyn-mail-relay' ); ?></div>
	<?php if ( is_array( $email_result ) ) : ?>
		<div class="scalyn-test-email-result scalyn-test-email-result--<?php echo $email_result['success'] ? 'accepted' : 'failed'; ?>" role="status">
			<strong><?php echo esc_html( $email_result['success'] ? __( 'Accepted by provider', 'scalyn-mail-relay' ) : __( 'Test email needs attention', 'scalyn-mail-relay' ) ); ?></strong>
			<p><?php echo esc_html( $email_result['message'] ); ?></p>
			<?php if ( ! $email_result['success'] ) : ?>
				<p><?php esc_html_e( 'Review the message above and your provider settings, then use Send test email to try again.', 'scalyn-mail-relay' ); ?></p>
			<?php endif; ?>
		</div>
	<?php elseif ( $settings->has_accepted_test_email() ) : ?>
		<div class="scalyn-test-email-result scalyn-test-email-result--accepted" role="status">
			<strong><?php esc_html_e( 'Previous test email accepted by provider', 'scalyn-mail-relay' ); ?></strong>
			<p><?php esc_html_e( 'Acceptance is recorded for this configuration. The previous response is no longer available here. Check the receiving inbox and provider activity; acceptance does not confirm delivery.', 'scalyn-mail-relay' ); ?></p>
		</div>
	<?php else : ?>
		<div class="scalyn-test-email-result scalyn-test-email-result--empty" role="status">
			<strong><?php esc_html_e( 'No test email acceptance recorded', 'scalyn-mail-relay' ); ?></strong>
			<p><?php esc_html_e( 'The provider’s response appears here once you send.', 'scalyn-mail-relay' ); ?></p>
		</div>
	<?php endif; ?>
</section>
