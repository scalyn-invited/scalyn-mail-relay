<?php
/**
 * Postmark configuration only; credentials never populate markup.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;

if ( $in_wizard ) {
	$api_id           = 'postmark';
	$api_name         = 'Postmark';
	$api_prefix       = 'pm';
	$api_mark         = 'P';
	$api_heading      = __( 'Configure Postmark', 'scalyn-mail-relay' );
	$api_description  = __( 'Save your sender and Server API token here, then continue to connection verification. Saving changes the Postmark configuration used by this site.', 'scalyn-mail-relay' );
	$api_sender_help  = __( 'Use a sender address authorized in Postmark.', 'scalyn-mail-relay' );
	$api_sender_note  = __( 'Sender verification and domain authentication are configured in Postmark.', 'scalyn-mail-relay' );
	$api_key_label    = __( 'Server API token', 'scalyn-mail-relay' );
	$api_saved_label  = __( 'Server API token saved', 'scalyn-mail-relay' );
	$api_empty_label  = __( 'No Server API token is stored yet.', 'scalyn-mail-relay' );
	$api_action_label = __( 'Server API token action', 'scalyn-mail-relay' );
	$api_new_label    = __( 'New Server API token', 'scalyn-mail-relay' );
	$api_key_help     = __( 'Use a Live Server API token, not an Account API token or POSTMARK_API_TEST. This adapter uses only the default outbound transactional stream. The saved key is never displayed. Leave this blank when keeping or removing a key. Sender verification and domain authentication are configured in Postmark.', 'scalyn-mail-relay' );
	$api_remove_help  = __( 'I confirm removal of the saved Server API token. This does not revoke the key at Postmark.', 'scalyn-mail-relay' );
	$api_save_label   = __( 'Save Postmark configuration', 'scalyn-mail-relay' );
	$api_placeholder  = __( 'Paste your Postmark Server API token', 'scalyn-mail-relay' );
	require __DIR__ . '/wizard-api-provider.php';
	return;
}
?>
<section class="<?php echo $in_wizard ? 'scalyn-wizard-provider-form' : 'scalyn-card'; ?>" aria-labelledby="scalyn-postmark-heading">
	<h2 id="scalyn-postmark-heading"><?php echo esc_html( $in_wizard ? __( 'Configure Postmark', 'scalyn-mail-relay' ) : __( 'Postmark settings', 'scalyn-mail-relay' ) ); ?></h2>
	<p><?php echo esc_html( $in_wizard ? __( 'Save your sender and Server API token here, then continue to connection verification. Saving changes the Postmark configuration used by this site.', 'scalyn-mail-relay' ) : __( 'Save your sender and Server API token, then use the Setup Wizard to select Postmark and verify the connection.', 'scalyn-mail-relay' ) ); ?></p>
	<?php if ( ! $encryption_available ) : ?>
		<div class="notice notice-error inline"><p><?php esc_html_e( 'Server encryption is unavailable. To save credentials, restore the matching key or check private file permissions and PHP OpenSSL support. An advanced externally managed SCALYN_MAIL_RELAY_ENCRYPTION_KEY is optional; plaintext storage is never used.', 'scalyn-mail-relay' ); ?></p></div>
	<?php endif; ?>
	<p><?php esc_html_e( 'API keys are protected automatically using a private local key file outside the database when the filesystem is secure and writable. Back up WordPress files and database together. Restores require the matching key. SCALYN_MAIL_RELAY_ENCRYPTION_KEY is an advanced, optional externally managed key. Credentials are never stored as plaintext.', 'scalyn-mail-relay' ); ?></p>
	<p><?php echo esc_html( $config['has_key'] ? __( 'An encrypted credential is stored. This does not confirm readability, authentication or delivery.', 'scalyn-mail-relay' ) : __( 'No Server API token is stored.', 'scalyn-mail-relay' ) ); ?></p>
	<?php if ( $notice ) : ?>
		<div class="notice <?php echo $saved ? 'notice-success' : 'notice-error'; ?> inline" role="status"><p><?php echo esc_html( $notice ); ?></p></div>
	<?php endif; ?>
	<?php if ( $config['has_key'] && '' !== $config['from_email'] ) : ?>
		<p><strong><?php esc_html_e( 'Sender and encrypted Server API token are saved.', 'scalyn-mail-relay' ); ?></strong></p>
		<?php if ( ! $in_wizard ) : ?>
			<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-wizard&step=' . $wizard_step ) ); ?>"><?php esc_html_e( 'Continue in Setup Wizard', 'scalyn-mail-relay' ); ?></a></p>
		<?php endif; ?>
	<?php endif; ?>
	<?php if ( $can_manage ) : ?>
		<form method="post" autocomplete="off"
		<?php
		if ( $in_wizard ) :
			?>
			action="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-wizard&step=3' ) ); ?>"<?php endif; ?>>
			<?php wp_nonce_field( 'scalyn_postmark_settings' ); ?>
			<?php \Scalyn\MailRelay\Admin\ConfigurationGuard::field( $this->settings ); ?>
			<input type="hidden" name="scalyn_postmark_settings" value="1" />
			<p><label for="pm-from-email"><?php esc_html_e( 'Sender email', 'scalyn-mail-relay' ); ?></label><br />
			<input id="pm-from-email" name="from_email" type="email" maxlength="254" required value="<?php echo esc_attr( $config['from_email'] ); ?>" /></p>
			<p><label for="pm-from-name"><?php esc_html_e( 'Sender name', 'scalyn-mail-relay' ); ?></label><br />
			<input id="pm-from-name" name="from_name" type="text" maxlength="200" value="<?php echo esc_attr( $config['from_name'] ); ?>" /></p>
			<p><label for="pm-key-action"><?php esc_html_e( 'Server API token action', 'scalyn-mail-relay' ); ?></label><br />
			<select id="pm-key-action" name="key_action">
				<option value="keep" <?php selected( $config['has_key'], true ); ?>><?php esc_html_e( 'Keep saved key', 'scalyn-mail-relay' ); ?></option>
				<option value="replace" <?php selected( $config['has_key'], false ); ?>><?php esc_html_e( 'Add or replace key', 'scalyn-mail-relay' ); ?></option>
				<option value="remove"><?php esc_html_e( 'Remove saved key', 'scalyn-mail-relay' ); ?></option>
			</select></p>
			<p><label for="pm-api-key"><?php esc_html_e( 'New Server API token', 'scalyn-mail-relay' ); ?></label><br />
			<input id="pm-api-key" name="api_key" type="password" maxlength="512" autocomplete="new-password" value="" aria-describedby="pm-key-help" /></p>
			<p id="pm-key-help"><?php esc_html_e( 'Use a Live Server API token, not an Account API token or POSTMARK_API_TEST. This adapter uses only the default outbound transactional stream. The saved key is never displayed. Leave this blank when keeping or removing a key. Sender verification and domain authentication are configured in Postmark.', 'scalyn-mail-relay' ); ?></p>
			<p><label><input type="checkbox" name="confirm_remove" value="1" /> <?php esc_html_e( 'I confirm removal of the saved Server API token. This does not revoke the key at Postmark.', 'scalyn-mail-relay' ); ?></label></p>
			<?php submit_button( __( 'Save Postmark configuration', 'scalyn-mail-relay' ) ); ?>
		</form>
	<?php else : ?>
		<p><?php esc_html_e( 'You do not have permission to configure mail providers. Ask an administrator to save these settings.', 'scalyn-mail-relay' ); ?></p>
	<?php endif; ?>
</section>
<?php if ( $in_wizard && $config['has_key'] && '' !== $config['from_email'] ) : ?>
	<p><?php esc_html_e( 'Save any changes above before continuing. Verification uses the saved configuration.', 'scalyn-mail-relay' ); ?></p>
	<p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-wizard&step=' . $wizard_step ) ); ?>"><?php esc_html_e( 'Continue to verification', 'scalyn-mail-relay' ); ?></a></p>
<?php endif; ?>
