<?php
/**
 * Shared wizard presentation for API provider forms.
 *
 * The provider view supplies fixed labels and guidance. Config contains public
 * sender fields and credential presence only. Existing handlers own all writes.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;

$api_form_id            = 'scalyn-wizard-' . $api_id . '-form';
$api_configuration_name = $api_name;
foreach ( $this->settings->get_configurations() as $api_configuration ) {
	if ( $api_configuration['active'] ) {
		$api_configuration_name = $api_configuration['name'];
		break;
	}
}
?>
<section class="scalyn-wizard-provider-form scalyn-api-config" aria-labelledby="scalyn-api-heading">
	<h2 id="scalyn-api-heading"><?php echo esc_html( $api_heading ); ?></h2>
	<p><?php echo esc_html( $api_description ); ?></p>
	<?php if ( $notice ) : ?>
		<div class="notice <?php echo $saved ? 'notice-success' : 'notice-error'; ?> inline" role="status"><p><?php echo esc_html( $notice ); ?></p></div>
	<?php endif; ?>
	<div class="scalyn-api-selected">
		<span class="scalyn-api-mark" aria-hidden="true"><?php echo esc_html( $api_mark ); ?></span>
		<span><?php esc_html_e( 'Selected configuration', 'scalyn-mail-relay' ); ?></span>
		<strong><?php echo esc_html( $api_configuration_name ); ?></strong>
		<span class="scalyn-wizard-badge"><?php esc_html_e( 'HTTPS API', 'scalyn-mail-relay' ); ?></span>
	</div>
	<?php if ( ! $encryption_available ) : ?>
		<div class="notice notice-error inline"><p><?php esc_html_e( 'Server encryption is unavailable. To save credentials, restore the matching key or check private file permissions and PHP OpenSSL support.', 'scalyn-mail-relay' ); ?></p></div>
	<?php endif; ?>
	<?php if ( $can_manage ) : ?>
		<form id="<?php echo esc_attr( $api_form_id ); ?>" class="scalyn-api-form" method="post" autocomplete="off" action="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-wizard&step=3' ) ); ?>">
			<?php wp_nonce_field( 'scalyn_' . $api_id . '_settings' ); ?>
			<?php \Scalyn\MailRelay\Admin\ConfigurationGuard::field( $this->settings ); ?>
			<input type="hidden" name="<?php echo esc_attr( 'scalyn_' . $api_id . '_settings' ); ?>" value="1" />
			<p class="scalyn-api-unsaved" data-api-unsaved hidden tabindex="-1"><?php esc_html_e( 'Save your changes before continuing. Verification uses the saved configuration.', 'scalyn-mail-relay' ); ?></p>
			<section class="scalyn-api-section" aria-labelledby="scalyn-api-sender-heading">
				<h3 id="scalyn-api-sender-heading"><?php esc_html_e( 'Sender', 'scalyn-mail-relay' ); ?></h3>
				<p><?php echo esc_html( $api_sender_help ); ?></p>
				<div class="scalyn-api-sender-row">
					<div class="scalyn-api-field">
						<label for="<?php echo esc_attr( $api_prefix ); ?>-from-email"><?php esc_html_e( 'Sender email', 'scalyn-mail-relay' ); ?> <span class="scalyn-api-required" aria-hidden="true">*</span></label>
						<input id="<?php echo esc_attr( $api_prefix ); ?>-from-email" name="from_email" type="email" maxlength="254" required value="<?php echo esc_attr( $config['from_email'] ); ?>" placeholder="noreply@yourdomain.com" />
					</div>
					<div class="scalyn-api-field">
						<label for="<?php echo esc_attr( $api_prefix ); ?>-from-name"><?php esc_html_e( 'Sender name', 'scalyn-mail-relay' ); ?> <span class="scalyn-api-optional"><?php esc_html_e( 'Optional', 'scalyn-mail-relay' ); ?></span></label>
						<input id="<?php echo esc_attr( $api_prefix ); ?>-from-name" name="from_name" type="text" maxlength="200" value="<?php echo esc_attr( $config['from_name'] ); ?>" placeholder="<?php esc_attr_e( 'Your site name', 'scalyn-mail-relay' ); ?>" />
					</div>
				</div>
				<p class="scalyn-api-sender-note"><?php echo esc_html( $api_sender_note ); ?></p>
			</section>
			<section class="scalyn-api-section" aria-labelledby="scalyn-api-key-heading">
				<h3 id="scalyn-api-key-heading"><?php echo esc_html( $api_key_label ); ?></h3>
				<p><?php esc_html_e( 'The saved credential is never displayed.', 'scalyn-mail-relay' ); ?></p>
				<div class="scalyn-api-key-status">
					<?php if ( $config['has_key'] ) : ?>
						<strong class="scalyn-smtp-saved"><span aria-hidden="true">&#10003;</span> <?php echo esc_html( $api_saved_label ); ?></strong>
						<p><?php esc_html_e( 'An encrypted credential is stored. This does not confirm readability, authentication or delivery.', 'scalyn-mail-relay' ); ?></p>
					<?php else : ?>
						<?php echo esc_html( $api_empty_label ); ?>
					<?php endif; ?>
				</div>
				<div class="scalyn-api-field">
					<label for="<?php echo esc_attr( $api_prefix ); ?>-key-action"><?php echo esc_html( $api_action_label ); ?></label>
					<select id="<?php echo esc_attr( $api_prefix ); ?>-key-action" name="key_action" data-api-key-action>
						<option value="keep" <?php selected( $config['has_key'], true ); ?>><?php esc_html_e( 'Keep saved key', 'scalyn-mail-relay' ); ?></option>
						<option value="replace" <?php selected( $config['has_key'], false ); ?>><?php esc_html_e( 'Add or replace key', 'scalyn-mail-relay' ); ?></option>
						<option value="remove"><?php esc_html_e( 'Remove saved key', 'scalyn-mail-relay' ); ?></option>
					</select>
				</div>
				<div class="scalyn-api-field" data-api-key-replacement>
					<label for="<?php echo esc_attr( $api_prefix ); ?>-api-key"><?php echo esc_html( $api_new_label ); ?></label>
					<div class="scalyn-api-password">
						<input id="<?php echo esc_attr( $api_prefix ); ?>-api-key" name="api_key" type="password" maxlength="512" autocomplete="new-password" value="" placeholder="<?php echo esc_attr( $api_placeholder ); ?>" aria-describedby="<?php echo esc_attr( $api_prefix ); ?>-key-help" />
						<button type="button" class="scalyn-smtp-reveal" aria-controls="<?php echo esc_attr( $api_prefix ); ?>-api-key" aria-pressed="false" aria-label="<?php esc_attr_e( 'Show credential', 'scalyn-mail-relay' ); ?>"></button>
					</div>
				</div>
				<p id="<?php echo esc_attr( $api_prefix ); ?>-key-help" class="scalyn-api-key-help"><?php echo esc_html( $api_key_help ); ?></p>
				<p class="scalyn-api-remove" data-api-key-removal><label><input type="checkbox" name="confirm_remove" value="1" /> <?php echo esc_html( $api_remove_help ); ?></label></p>
			</section>
		</form>
	<?php else : ?>
		<p><?php esc_html_e( 'You do not have permission to configure mail providers. Ask an administrator to save these settings.', 'scalyn-mail-relay' ); ?></p>
	<?php endif; ?>
</section>
<?php
if ( ! $defer_actions ) {
	require __DIR__ . '/wizard-api-storage.php';
	require __DIR__ . '/wizard-api-actions.php';
}
