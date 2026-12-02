<?php
/**
 * Setup Wizard view.
 *
 * Variables injected by WizardPage::render():
 *   int                   $current_step           Current step number (1–7).
 *   int                   $total_steps            Total number of wizard steps.
 *   array<int,string>     $step_labels            Step labels keyed by step number.
 *   array<string,string>  $registered_providers   Provider id => display label.
 *   string                $active_provider_id     Currently active provider ID.
 *   array<string,mixed>   $smtp_config            Safe SMTP fields (no password).
 *   bool                  $smtp_has_password      Whether a stored password exists (never the value).
 *   array                 $sendgrid_settings      Public sender and key presence only.
 *   array|null            $step3_errors           Field-name keys with validation errors, or null.
 *   array|null            $conn_result            Connection test result ['success'=>bool,'message'=>string], or null.
 *   array|null            $email_result           Test email result ['success'=>bool,'message'=>string], or null.
 *
 * @security Never render the SMTP password. The $smtp_config array intentionally
 *           excludes the 'password' key. All dynamic output must be escaped.
 *
 * @package ScalynMailRelay
 */

defined( 'ABSPATH' ) || exit;

$wizard_base_url = admin_url( 'admin.php?page=scalyn-mail-relay-wizard' );
?>
<div class="wrap scalyn-mail-relay scalyn-wizard">

	<h1><?php esc_html_e( 'Setup Wizard', 'scalyn-mail-relay' ); ?></h1>
	<a class="scalyn-wizard-exit" href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay' ) ); ?>"><?php esc_html_e( 'Exit to dashboard', 'scalyn-mail-relay' ); ?></a>
	<p class="scalyn-lead"><?php esc_html_e( 'Configure your mail provider in a few simple steps.', 'scalyn-mail-relay' ); ?></p>
	<div class="scalyn-wizard-layout">
	<div class="scalyn-wizard-panel">
	<div class="scalyn-wizard-rail">
	<?php $percent = (int) round( 100 * ( $current_step - 1 ) / max( 1, $total_steps - 1 ) ); ?>
	<p class="scalyn-wizard-progress">
		<?php
		/* translators: 1: current step, 2: total steps. */
		echo esc_html( sprintf( __( 'Step %1$d of %2$d', 'scalyn-mail-relay' ), $current_step, $total_steps ) );
		?>
		<span><?php /* translators: %d: percentage complete. */ echo esc_html( sprintf( __( '%d%% done', 'scalyn-mail-relay' ), $percent ) ); ?></span>
	</p>

	<progress value="<?php echo esc_attr( (string) $percent ); ?>" max="100" aria-label="<?php esc_attr_e( 'Setup progress', 'scalyn-mail-relay' ); ?>"></progress>
	<nav class="scalyn-wizard-nav" aria-label="<?php esc_attr_e( 'Setup Wizard steps', 'scalyn-mail-relay' ); ?>">
		<ol class="scalyn-wizard-steps">
			<?php foreach ( $step_labels as $num => $label ) : ?>
				<?php
				if ( $num < $current_step ) {
					$step_class  = 'scalyn-wizard-step scalyn-wizard-step--complete';
					$aria_status = __( 'Completed', 'scalyn-mail-relay' );
				} elseif ( $num === $current_step ) {
					$step_class  = 'scalyn-wizard-step scalyn-wizard-step--active';
					$aria_status = __( 'In progress', 'scalyn-mail-relay' );
				} else {
					$step_class  = 'scalyn-wizard-step scalyn-wizard-step--pending';
					$aria_status = __( 'not yet started', 'scalyn-mail-relay' );
				}
				?>
				<li class="<?php echo esc_attr( $step_class ); ?>"<?php echo $num === $current_step ? ' aria-current="step"' : ''; ?>>
					<span class="scalyn-wizard-step__number" aria-hidden="true"><?php echo esc_html( $num < $current_step ? '✓' : (string) $num ); ?></span>
					<span class="scalyn-wizard-step__label"><?php echo esc_html( $label ); ?>
					<span class="<?php echo $num > $current_step ? 'screen-reader-text' : 'scalyn-wizard-step__status'; ?>"><?php echo esc_html( $aria_status ); ?></span></span>
				</li>
			<?php endforeach; ?>
		</ol>
	</nav>
	</div>

	<div class="scalyn-wizard-body scalyn-card">
		<?php
		switch ( $current_step ) {
			// -----------------------------------------------------------------
			case 1:
				?>
				<h2><?php esc_html_e( 'Welcome to Scalyn Mail Relay', 'scalyn-mail-relay' ); ?></h2>
				<p><?php esc_html_e( 'Connect your mail provider, verify the connection, send a test email, and run an email health check. Finish with a configuration summary and recommended next steps.', 'scalyn-mail-relay' ); ?></p>
				<h3><?php esc_html_e( 'What you will do', 'scalyn-mail-relay' ); ?></h3>
				<ol class="scalyn-wizard-checklist">
					<li><?php esc_html_e( 'Choose a mail provider', 'scalyn-mail-relay' ); ?></li>
					<li><?php esc_html_e( 'Enter provider credentials', 'scalyn-mail-relay' ); ?></li>
					<li><?php esc_html_e( 'Verify the connection', 'scalyn-mail-relay' ); ?></li>
					<li><?php esc_html_e( 'Send a test email', 'scalyn-mail-relay' ); ?></li>
					<li><?php esc_html_e( 'Run a health check and review next steps', 'scalyn-mail-relay' ); ?></li>
						</ol>
				<p class="description"><?php esc_html_e( 'Provider acceptance does not guarantee inbox delivery. Scalyn Mail Relay will help you identify and resolve deliverability issues.', 'scalyn-mail-relay' ); ?></p>
				<?php
				break;

			// -----------------------------------------------------------------
			case 2:
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only hint validated against registered IDs below.
				$hint                 = isset( $_GET['preselect_provider'] ) && is_string( $_GET['preselect_provider'] ) ? wp_unslash( $_GET['preselect_provider'] ) : '';
				$selected_provider_id = isset( $registered_providers[ $hint ] ) ? $hint : $active_provider_id;
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation between step 2 views.
				if ( isset( $_GET['view'] ) && 'configurations' === $_GET['view'] ) {
					( new \Scalyn\MailRelay\Admin\Components\ConfigurationList( $settings ) )->render( true );
					break;
				}
				if ( \Scalyn\MailRelay\Agency\ManagedAccess::is_locked( 'providers' ) ) {
					echo '<p role="status">' . esc_html__( 'Provider selection is managed by your administrator or agency manager.', 'scalyn-mail-relay' ) . '</p>';
					break;
				}
				?>
				<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-wizard&step=2&view=configurations' ) ); ?>"><?php esc_html_e( 'Saved configurations', 'scalyn-mail-relay' ); ?></a></p>
				<h2><?php esc_html_e( 'Choose a Mail Provider', 'scalyn-mail-relay' ); ?></h2>
				<p><?php esc_html_e( 'Select the mail provider you want to use with this site.', 'scalyn-mail-relay' ); ?></p>

				<?php if ( empty( $registered_providers ) ) : ?>
					<div class="scalyn-empty-state">
						<p class="scalyn-empty-state__message"><?php esc_html_e( 'No mail providers are registered yet. Provider modules will appear here once they are activated.', 'scalyn-mail-relay' ); ?></p>
					</div>
				<?php else : ?>
					<?php $show_provider_submit = true; ?>
					<form id="scalyn-wizard-provider-form" method="post" action="<?php echo esc_url( $wizard_base_url ); ?>">
						<?php wp_nonce_field( 'scalyn_wizard_step2' ); ?>
						<?php \Scalyn\MailRelay\Admin\ConfigurationGuard::field( $settings ); ?>
						<input type="hidden" name="wizard_step" value="2" />

						<fieldset class="scalyn-wizard-providers">
							<legend class="screen-reader-text"><?php esc_html_e( 'Available mail providers', 'scalyn-mail-relay' ); ?></legend>
							<?php foreach ( $registered_providers as $provider_key => $provider_label ) : ?>
								<label class="scalyn-provider-option">
									<input
										type="radio"
										name="provider_id"
										value="<?php echo esc_attr( $provider_key ); ?>"
										<?php checked( $selected_provider_id, $provider_key ); ?>
									/>
									<span>
										<strong><?php echo esc_html( $provider_label ); ?></strong>
										<?php if ( in_array( $provider_key, array( 'smtp', 'brevo', 'sendgrid', 'postmark', 'smtp2go' ), true ) ) : ?>
											<span class="scalyn-wizard-badge"><?php echo esc_html( 'smtp' === $provider_key ? __( 'SMTP server', 'scalyn-mail-relay' ) : __( 'HTTPS API', 'scalyn-mail-relay' ) ); ?></span>
										<?php endif; ?>
										<?php if ( $provider_key === $active_provider_id ) : ?>
											<span class="scalyn-wizard-badge scalyn-wizard-badge--active"><?php esc_html_e( 'Active', 'scalyn-mail-relay' ); ?></span>
										<?php endif; ?>
										<span class="scalyn-provider-option__description">
											<?php
											echo esc_html(
												match ( $provider_key ) {
													'smtp' => __( 'Use an existing mail server with a host, port and login supplied by your provider.', 'scalyn-mail-relay' ),
													'brevo' => __( 'Send transactional email through the Brevo HTTPS API using an API key and an authorized sender.', 'scalyn-mail-relay' ),
													'smtp2go' => __( 'Send through the SMTP2GO HTTPS API using an API key and an authorized sender.', 'scalyn-mail-relay' ),
													'sendgrid' => __( 'Send through the SendGrid API using a Mail Send key and a verified sender.', 'scalyn-mail-relay' ),
													'postmark' => __( 'Send transactional email through Postmark using a Live Server API token and a verified sender.', 'scalyn-mail-relay' ),
													default => __( 'Use this registered mail provider for your site.', 'scalyn-mail-relay' ),
												}
											);
											?>
										</span>
									</span>
								</label>
							<?php endforeach; ?>
						</fieldset>
						<p class="scalyn-provider-warning">
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<span><?php esc_html_e( 'Saving changes the active provider immediately. Configure its credentials in the next step; email cannot be sent through an unconfigured provider.', 'scalyn-mail-relay' ); ?></span>
						</p>
					</form>
				<?php endif; ?>
				<?php
				break;

			// -----------------------------------------------------------------
			case 3:
				foreach ( $settings->get_configurations() as $saved_configuration ) {
					if ( $saved_configuration['active'] && ! in_array( $active_provider_id, array( 'brevo', 'smtp2go', 'sendgrid', 'postmark' ), true ) ) {
						echo '<p><strong>' . esc_html__( 'Selected configuration:', 'scalyn-mail-relay' ) . '</strong> ' . esc_html( $saved_configuration['name'] ) . '</p>';
					}
				}
				if ( \Scalyn\MailRelay\Agency\ManagedAccess::is_locked( 'smtp' === $active_provider_id ? 'smtp' : 'providers' ) ) {
					echo '<p role="status">' . esc_html__( 'Provider configuration is managed by your administrator or agency manager.', 'scalyn-mail-relay' ) . '</p>';
					break;
				}
				if ( 'brevo' === $active_provider_id ) {
					$wizard_api_id = 'brevo';
					$brevo_form->render( true, true );
					$api_webhook_form->render( true );
					break;
				}
				if ( 'smtp2go' === $active_provider_id ) {
					$wizard_api_id = 'smtp2go';
					$smtp2go_form->render( true, true );
					$api_webhook_form->render( true );
					break;
				}
				if ( 'postmark' === $active_provider_id ) {
					if ( is_array( $step3_errors ) && in_array( 'postmark', $step3_errors, true ) ) {
						echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Postmark settings are incomplete or the stored token cannot be read. Check the sender and replace the token below.', 'scalyn-mail-relay' ) . '</p></div>';
					}
					$wizard_api_id = 'postmark';
					$postmark_form->render( true, true );
					if ( isset( $postmark_webhook_form ) ) {
						$postmark_webhook_form->render( true );
					}
					break;
				}
				if ( 'sendgrid' === $active_provider_id ) :
					?>
					<?php if ( is_array( $step3_errors ) && in_array( 'sendgrid', $step3_errors, true ) ) : ?>
						<div class="notice notice-error inline"><p><?php esc_html_e( 'SendGrid settings are incomplete or the stored key cannot be read. Check the sender and replace the key below.', 'scalyn-mail-relay' ); ?></p></div>
					<?php endif; ?>
					<?php
					$wizard_api_id = 'sendgrid';
					$sendgrid_form->render( true, true );
					?>
					<?php
					break;
				endif;
				$has_error = static function ( string $field ) use ( $step3_errors ): bool {
					return is_array( $step3_errors ) && in_array( $field, $step3_errors, true );
				};
				?>
				<h2><?php esc_html_e( 'Configure SMTP', 'scalyn-mail-relay' ); ?></h2>
				<p><?php esc_html_e( 'Use the connection details supplied by your mail provider. Saving updates the SMTP settings used by this site.', 'scalyn-mail-relay' ); ?></p>

				<?php if ( is_array( $step3_errors ) && ! empty( $step3_errors ) ) : ?>
					<div class="notice notice-error inline">
						<p><?php esc_html_e( 'Please correct the highlighted fields and try again.', 'scalyn-mail-relay' ); ?></p>
					</div>
				<?php endif; ?>

				<div class="scalyn-smtp-selected"><?php esc_html_e( 'Selected configuration', 'scalyn-mail-relay' ); ?> <strong>SMTP</strong></div>
				<?php $show_smtp_submit = true; ?>
<form id="scalyn-wizard-smtp-form" class="scalyn-smtp-form" method="post" action="<?php echo esc_url( $wizard_base_url ); ?>">
					<?php wp_nonce_field( 'scalyn_wizard_step3' ); ?>
					<?php \Scalyn\MailRelay\Admin\ConfigurationGuard::field( $settings ); ?>
					<input type="hidden" name="wizard_step" value="3" />

					<section class="scalyn-smtp-section">
						<h3><?php esc_html_e( 'Server', 'scalyn-mail-relay' ); ?></h3><p><?php esc_html_e( 'Where WordPress hands off outgoing mail.', 'scalyn-mail-relay' ); ?></p>
						<div class="scalyn-smtp-server-row">
							<div class="scalyn-smtp-field">
								<label for="smtp_host"><?php esc_html_e( 'SMTP Host', 'scalyn-mail-relay' ); ?> <span class="description">(<?php esc_html_e( 'required', 'scalyn-mail-relay' ); ?>)</span></label>
								<input
								type="text"
								id="smtp_host"
								name="smtp[host]"
								value="<?php echo esc_attr( $smtp_config['host'] ); ?>"
								class="regular-text"
								autocomplete="off"
								/>
								<?php if ( $has_error( 'host' ) ) : ?>
								<p class="description scalyn-error"><?php esc_html_e( 'SMTP host is required and must not contain invalid characters.', 'scalyn-mail-relay' ); ?></p>
								<?php endif; ?>
							</div>
							<div class="scalyn-smtp-field">
								<label for="smtp_port"><?php esc_html_e( 'SMTP Port', 'scalyn-mail-relay' ); ?></label>
								<input
								type="number"
								id="smtp_port"
								name="smtp[port]"
								value="<?php echo esc_attr( (string) $smtp_config['port'] ); ?>"
								class="small-text"
								min="1"
								max="65535"
								/>
								<?php if ( $has_error( 'port' ) ) : ?>
								<p class="description scalyn-error"><?php esc_html_e( 'Port must be between 1 and 65535.', 'scalyn-mail-relay' ); ?></p>
								<?php endif; ?>
							</div>
						</div>
						<div class="scalyn-smtp-field">
							<label for="smtp_encryption"><?php esc_html_e( 'Encryption', 'scalyn-mail-relay' ); ?></label>
							<select id="smtp_encryption" name="smtp[encryption]">
							<option value="tls" <?php selected( $smtp_config['encryption'], 'tls' ); ?>><?php esc_html_e( 'TLS (STARTTLS) — Recommended', 'scalyn-mail-relay' ); ?></option>
							<option value="ssl" <?php selected( $smtp_config['encryption'], 'ssl' ); ?>><?php esc_html_e( 'SSL / TLS (SMTPS)', 'scalyn-mail-relay' ); ?></option>
							<option value="none" <?php selected( $smtp_config['encryption'], 'none' ); ?>><?php esc_html_e( 'None', 'scalyn-mail-relay' ); ?></option>
							</select>
						</div>
					</section>
					<section class="scalyn-smtp-section">
						<h3><?php esc_html_e( 'Authentication', 'scalyn-mail-relay' ); ?></h3><p><?php esc_html_e( 'Leave both fields blank to keep the saved login.', 'scalyn-mail-relay' ); ?></p>
						<div class="scalyn-smtp-field">
							<label for="smtp_username"><?php esc_html_e( 'SMTP Username', 'scalyn-mail-relay' ); ?>
								<?php if ( ! empty( $smtp_has_username ) ) : ?>
									<span class="scalyn-smtp-saved"><span aria-hidden="true">&#10003;</span> <?php esc_html_e( 'Username saved', 'scalyn-mail-relay' ); ?></span>
								<?php endif; ?>
							</label>
							<input
							type="text"
							id="smtp_username"
							name="smtp[username]"
							value="<?php echo esc_attr( $smtp_config['username'] ); ?>"
							class="regular-text"
							autocomplete="username"
							/>
							<p class="description"><?php esc_html_e( 'The saved username is never displayed. Leave username and password blank to keep the saved login. Enter both to replace an unreadable login.', 'scalyn-mail-relay' ); ?></p>
						</div>
						<div class="scalyn-smtp-field">
							<label for="smtp_password"><?php esc_html_e( 'SMTP Password', 'scalyn-mail-relay' ); ?>
								<?php if ( $smtp_has_password ) : ?>
									<span class="scalyn-smtp-saved"><span aria-hidden="true">&#10003;</span> <?php esc_html_e( 'Password saved', 'scalyn-mail-relay' ); ?></span>
								<?php endif; ?>
							</label>
							<div class="scalyn-smtp-password"><input
								type="password"
								id="smtp_password"
								name="smtp[password]"
								value=""
								class="regular-text"
								autocomplete="new-password"
								/>
								<button type="button" class="scalyn-smtp-reveal" aria-controls="smtp_password" aria-pressed="false" aria-label="<?php esc_attr_e( 'Show password', 'scalyn-mail-relay' ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Show password', 'scalyn-mail-relay' ); ?></span></button>
							</div>
							<p class="description">
							<?php if ( $smtp_has_password ) : ?>
								<?php esc_html_e( 'A password is currently stored. Leave blank to keep it unchanged.', 'scalyn-mail-relay' ); ?>
							<?php else : ?>
								<?php esc_html_e( 'Leave blank if no authentication is required.', 'scalyn-mail-relay' ); ?>
							<?php endif; ?>
							</p>
							<?php if ( $has_error( 'password' ) ) : ?>
							<p class="description scalyn-error"><?php esc_html_e( 'A password is required when a username is provided.', 'scalyn-mail-relay' ); ?></p>
							<?php endif; ?>
						</div>
					</section>
					<section class="scalyn-smtp-section">
						<h3><?php esc_html_e( 'Sender', 'scalyn-mail-relay' ); ?></h3><p><?php esc_html_e( 'How outgoing email is addressed.', 'scalyn-mail-relay' ); ?></p>
						<div class="scalyn-smtp-sender-row">
							<div class="scalyn-smtp-field">
								<label for="smtp_from_name"><?php esc_html_e( 'From Name', 'scalyn-mail-relay' ); ?></label>
								<input
								type="text"
								id="smtp_from_name"
								name="smtp[from_name]"
								value="<?php echo esc_attr( $smtp_config['from_name'] ); ?>"
								class="regular-text"
								/>
								<p class="description"><?php esc_html_e( 'Optional display name for outgoing emails.', 'scalyn-mail-relay' ); ?></p>
							</div>
							<div class="scalyn-smtp-field">
								<label for="smtp_from_email"><?php esc_html_e( 'From Email Address', 'scalyn-mail-relay' ); ?> <span class="description">(<?php esc_html_e( 'required', 'scalyn-mail-relay' ); ?>)</span></label>
								<input
								type="email"
								id="smtp_from_email"
								name="smtp[from_email]"
								value="<?php echo esc_attr( $smtp_config['from_email'] ); ?>"
								class="regular-text"
								/>
								<?php if ( $has_error( 'from_email' ) ) : ?>
								<p class="description scalyn-error"><?php esc_html_e( 'A valid sender email address is required.', 'scalyn-mail-relay' ); ?></p>
								<?php endif; ?>
							</div>
						</div>
					</section>
					<div class="scalyn-smtp-storage">
						<strong><?php esc_html_e( 'Credentials are stored securely', 'scalyn-mail-relay' ); ?></strong>
						<p class="description"><?php esc_html_e( 'Saving SMTP login fields uses protected storage, normally a separate private site key outside the database. Back up WordPress files and database together; restores need the matching key. No manual server-key or cPanel setup is required on supported hosts.', 'scalyn-mail-relay' ); ?></p>
					</div>
				</form>
				<?php
				break;

			// -----------------------------------------------------------------
			case 4:
				?>
				<h2><?php esc_html_e( 'Verify Connection', 'scalyn-mail-relay' ); ?></h2>
				<dl class="scalyn-wizard-facts"><dt><?php esc_html_e( 'Provider', 'scalyn-mail-relay' ); ?></dt><dd><?php echo esc_html( $registered_providers[ $active_provider_id ] ?? __( 'Unknown', 'scalyn-mail-relay' ) ); ?></dd><dt><?php esc_html_e( 'Last verified', 'scalyn-mail-relay' ); ?></dt><dd><?php echo esc_html( $settings->get_provider_verified_at() ?? __( 'Never for this configuration', 'scalyn-mail-relay' ) ); ?></dd></dl>
				<h3><?php esc_html_e( 'What this test checks', 'scalyn-mail-relay' ); ?></h3>
				<?php if ( 'brevo' === $active_provider_id ) : ?>
					<p><?php esc_html_e( 'Check Brevo API account access without sending mail. This does not verify transactional activation, sender authorization, sending allowance or delivery.', 'scalyn-mail-relay' ); ?></p>
				<?php elseif ( 'smtp2go' === $active_provider_id ) : ?>
					<p><?php esc_html_e( 'Check API read access without sending mail. Allow /stats/email_cycle on your SMTP2GO key. This does not verify sending permission, sender authorization or delivery.', 'scalyn-mail-relay' ); ?></p>
				<?php elseif ( 'postmark' === $active_provider_id ) : ?>
					<p><?php esc_html_e( 'Check the Postmark Server API token and Live server type without sending email. This does not verify sender authorization, sending allowance or delivery. Sandbox servers are not supported.', 'scalyn-mail-relay' ); ?></p>
				<?php elseif ( 'sendgrid' === $active_provider_id ) : ?>
					<p><?php esc_html_e( 'Validate the SendGrid key and request format in sandbox mode. No email is sent, and this does not prove real-send permission or recipient delivery.', 'scalyn-mail-relay' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Test the connection to your SMTP server. No email is sent during this step.', 'scalyn-mail-relay' ); ?></p>
				<?php endif; ?>

				<?php if ( is_array( $conn_result ) ) : ?>
					<?php if ( $conn_result['success'] ) : ?>
						<div class="notice notice-success inline">
							<p><?php echo esc_html( $conn_result['message'] ); ?></p>
						</div>
					<?php else : ?>
						<div class="notice notice-error inline">
							<p><?php echo esc_html( $conn_result['message'] ); ?></p>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( $wizard_base_url ); ?>">
					<?php wp_nonce_field( 'scalyn_wizard_step4' ); ?>
					<?php \Scalyn\MailRelay\Admin\ConfigurationGuard::field( $settings ); ?>
					<input type="hidden" name="wizard_step" value="4" />
					<p>
						<button type="submit" class="button button-primary">
							<?php esc_html_e( 'Run Connection Test', 'scalyn-mail-relay' ); ?>
						</button>
					</p>
				</form>
				<?php
				break;

			// -----------------------------------------------------------------
			case 5:
				?>
				<h2><?php esc_html_e( 'Send Test Email', 'scalyn-mail-relay' ); ?></h2>
				<p><?php esc_html_e( 'Send one real test email to an inbox you control. Provider acceptance is not proof of recipient delivery; check your inbox and provider activity.', 'scalyn-mail-relay' ); ?></p>

				<?php if ( is_array( $email_result ) ) : ?>
					<?php if ( $email_result['success'] ) : ?>
						<div class="notice notice-success inline">
							<p><?php echo esc_html( $email_result['message'] ); ?></p>
						</div>
					<?php else : ?>
						<div class="notice notice-error inline">
							<p><?php echo esc_html( $email_result['message'] ); ?></p>
						</div>
					<?php endif; ?>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( $wizard_base_url ); ?>">
					<?php wp_nonce_field( 'scalyn_wizard_step5' ); ?>
					<?php \Scalyn\MailRelay\Admin\ConfigurationGuard::field( $settings ); ?>
					<input type="hidden" name="wizard_step" value="5" />
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="test_recipient"><?php esc_html_e( 'Test Recipient Email', 'scalyn-mail-relay' ); ?></label>
							</th>
							<td>
								<input
									type="email"
									id="test_recipient"
									name="test_recipient"
									value=""
									class="regular-text"
									required
									autocomplete="email"
								/>
								<p class="description"><?php esc_html_e( 'Enter an email address you can check. The test email will be sent to this address.', 'scalyn-mail-relay' ); ?></p>
							</td>
						</tr>
					</table>
					<p class="submit">
						<button type="submit" class="button button-primary">
							<?php esc_html_e( 'Send Test Email', 'scalyn-mail-relay' ); ?>
						</button>
					</p>
				</form>
				<?php
				break;

			// -----------------------------------------------------------------
			case 6:
				?>
				<h2><?php esc_html_e( 'Health Check', 'scalyn-mail-relay' ); ?></h2>
				<p><?php esc_html_e( 'Run diagnostics for the selected provider and sending domain. Checks contact DNS and, only for SMTP, the configured SMTP server. No test email is sent.', 'scalyn-mail-relay' ); ?></p>
				<?php if ( current_user_can( \Scalyn\MailRelay\Core\Capabilities::RUN_DIAGNOSTICS ) ) : ?>
					<?php require __DIR__ . '/wizard-health.php'; ?>
					<p>
					<button type="button" class="button button-primary" id="scalyn-run-diagnostics" data-scalyn-action="run-diagnostics" data-endpoint="<?php echo esc_url( rest_url( 'scalyn-mail-relay/v1/diagnostics/run' ) ); ?>"><?php esc_html_e( 'Run Health Check', 'scalyn-mail-relay' ); ?></button>
					</p>
					<noscript><p><?php esc_html_e( 'Enable JavaScript to run the health check. No check runs automatically.', 'scalyn-mail-relay' ); ?></p></noscript>
				<?php else : ?>
					<p><?php esc_html_e( 'You do not have permission to run diagnostics or view health results. Ask an administrator to complete the health check.', 'scalyn-mail-relay' ); ?></p>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'You may continue without running a check, but this does not mark email health as verified. Changing the provider or its configuration requires a fresh check; previous results remain historical.', 'scalyn-mail-relay' ); ?></p>
				<?php
				break;

			case 7:
				?>
				<h2><?php esc_html_e( 'Provider Configuration Complete', 'scalyn-mail-relay' ); ?></h2>
				<p><?php esc_html_e( 'Review the recorded state before relying on site email. Reaching this step does not confirm that a test email arrived.', 'scalyn-mail-relay' ); ?></p>
				<h3><?php esc_html_e( 'Recorded state', 'scalyn-mail-relay' ); ?></h3>
				<dl class="scalyn-wizard-facts">
					<dt><?php esc_html_e( 'Selected provider:', 'scalyn-mail-relay' ); ?></dt><dd><?php echo esc_html( $registered_providers[ $active_provider_id ] ?? __( 'Unknown', 'scalyn-mail-relay' ) ); ?></dd>
					<dt><?php esc_html_e( 'Connection test', 'scalyn-mail-relay' ); ?></dt><dd><?php echo esc_html( $settings->is_provider_verified() ? __( 'Passed', 'scalyn-mail-relay' ) : __( 'No current verification', 'scalyn-mail-relay' ) ); ?></dd>
					<dt><?php esc_html_e( 'Test email', 'scalyn-mail-relay' ); ?></dt><dd><?php echo esc_html( $settings->has_accepted_test_email() ? __( 'Accepted by provider', 'scalyn-mail-relay' ) : __( 'No acceptance recorded', 'scalyn-mail-relay' ) ); ?></dd>
				</dl>
				<?php if ( current_user_can( \Scalyn\MailRelay\Core\Capabilities::VIEW_LOGS ) ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay-logs' ) ); ?>"><?php esc_html_e( 'Open email logs', 'scalyn-mail-relay' ); ?></a>
				<?php endif; ?>
				<?php if ( current_user_can( \Scalyn\MailRelay\Core\Capabilities::RUN_DIAGNOSTICS ) ) : ?>
					<?php require __DIR__ . '/wizard-health.php'; ?>
				<?php endif; ?>

				<?php if ( '' !== $active_provider_id ) : ?>
					<p><?php esc_html_e( 'Your mail provider has been configured.', 'scalyn-mail-relay' ); ?></p>
					<p class="description">
						<?php esc_html_e( 'Visit the Diagnostics page to run email health checks, verify DNS configuration (SPF/DKIM/DMARC/MX), and view detailed findings with remediation guidance. Recent mail failures are automatically classified and monitored.', 'scalyn-mail-relay' ); ?>
					</p>
				<?php else : ?>
					<div class="notice notice-warning inline">
						<p><?php esc_html_e( 'No mail provider has been configured. Return to step 2 to select and configure a provider.', 'scalyn-mail-relay' ); ?></p>
					</div>
				<?php endif; ?>

				<p>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=scalyn-mail-relay' ) ); ?>" class="button button-primary">
						<?php esc_html_e( 'Go to Dashboard', 'scalyn-mail-relay' ); ?>
					</a>
				</p>
				<?php
				break;
		}
		?>
	<?php if ( isset( $wizard_api_id ) ) : ?>
		<?php require __DIR__ . '/wizard-api-storage.php'; ?>
	<?php endif; ?>
	<div class="scalyn-wizard-footer">
		<?php if ( $current_step > 1 ) : ?>
			<a href="<?php echo esc_url( add_query_arg( 'step', $current_step - 1, $wizard_base_url ) ); ?>" class="button scalyn-wizard-btn scalyn-wizard-btn--back">
				&larr; <?php esc_html_e( 'Back', 'scalyn-mail-relay' ); ?>
			</a>
		<?php endif; ?>
		<?php
		// Show Next button only on non-form steps. Steps 2 and 3 have forms with submit buttons.
		$has_form = ( 2 === $current_step || 3 === $current_step );
		?>
		<?php
		if ( isset( $wizard_api_id ) ) {
			// IDs originate only from the four provider branches above.
			$config         = $settings->{'get_' . $wizard_api_id . '_settings'}();
			$api_form_id    = 'scalyn-wizard-' . $wizard_api_id . '-form';
			$can_manage     = current_user_can( \Scalyn\MailRelay\Core\Capabilities::MANAGE_MAIL ) && ! \Scalyn\MailRelay\Agency\ManagedAccess::is_locked( 'providers' );
			$wizard_step    = 4;
			$api_save_label = match ( $wizard_api_id ) {
				'brevo' => __( 'Save Brevo configuration', 'scalyn-mail-relay' ),
				'smtp2go' => __( 'Save SMTP2GO configuration', 'scalyn-mail-relay' ),
				'sendgrid' => __( 'Save SendGrid configuration', 'scalyn-mail-relay' ),
				'postmark' => __( 'Save Postmark configuration', 'scalyn-mail-relay' ),
			};
			require __DIR__ . '/wizard-api-actions.php';
		}
		?>
		<?php if ( ! empty( $show_smtp_submit ) ) : ?>
			<button type="submit" form="scalyn-wizard-smtp-form" class="button button-primary scalyn-wizard-btn--next"><?php esc_html_e( 'Save SMTP Settings', 'scalyn-mail-relay' ); ?></button>
		<?php endif; ?>
		<?php if ( ! empty( $show_provider_submit ) ) : ?>
			<button type="submit" form="scalyn-wizard-provider-form" class="button button-primary scalyn-wizard-btn scalyn-wizard-btn--next">
				<?php esc_html_e( 'Save and continue', 'scalyn-mail-relay' ); ?> <span aria-hidden="true">&rarr;</span>
			</button>
		<?php endif; ?>
		<?php if ( $current_step < $total_steps && ! $has_form ) : ?>
			<a href="<?php echo esc_url( add_query_arg( 'step', $current_step + 1, $wizard_base_url ) ); ?>" class="button button-primary scalyn-wizard-btn scalyn-wizard-btn--next">
				<?php echo esc_html( 1 === $current_step ? __( 'Start setup', 'scalyn-mail-relay' ) : __( 'Continue', 'scalyn-mail-relay' ) ); ?> &rarr;
			</a>
		<?php endif; ?>
	</div>
	</div>
	</div>
	<?php require __DIR__ . '/wizard-help.php'; ?>
	</div>

</div>
