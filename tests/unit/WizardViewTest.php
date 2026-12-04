<?php

use PHPUnit\Framework\TestCase;
use Scalyn\MailRelay\Core\Capabilities;

/** Presentation regressions; controller tests own state and submission rules. */
final class WizardViewTest extends TestCase {
	private function render_view( int $step, string $provider = 'smtp', bool $ready = false, ?array $result = null, bool $named = false, bool $saved_login = true, bool $provider_lock = false, array $evidence = array(), ?array $health_scope = null ): string {
		$current_step = $step;
		$total_steps = 7;
		$step_labels = array( 1 => 'Welcome', 2 => 'Choose Provider', 3 => 'Configure Provider', 4 => 'Verify Connection', 5 => 'Send Test Email', 6 => 'Health Check', 7 => 'Completion' );
		$wizard_health = \Scalyn\MailRelay\Admin\HealthScorePresenter::present( null );
		$wizard_freshness = '';
		if ( null !== $health_scope ) {
			$diagnostic_scope = $health_scope;
			$wizard_health = \Scalyn\MailRelay\Admin\HealthScorePresenter::present( $health_scope['health'] ?? null );
		}
		$registered_providers = array( 'smtp' => 'SMTP', 'sendgrid' => 'SendGrid API', 'postmark' => 'Postmark API', 'custom' => '<script>unsafe</script>' );
		$active_provider_id = $provider;
		$smtp_config = array( 'host' => 'smtp.example.test', 'port' => 587, 'encryption' => 'tls', 'username' => 'example', 'from_name' => 'Example', 'from_email' => 'sender@example.test' );
		$smtp_has_password = $saved_login;
		$smtp_has_username = $saved_login;
		$sendgrid_settings = array( 'has_key' => $ready, 'from_email' => $ready ? 'sender@example.test' : '' );
		$step3_errors = null;
		$conn_result = $result;
		$email_result = $result;
		$prior_options = $GLOBALS['_test_wp_options'] ?? array();
		$settings = new \Scalyn\MailRelay\Core\SettingsRepository();
		if (in_array($provider,['smtp2go','brevo'],true)) {
			$GLOBALS['_test_wp_options']=[];
			$settings=new \Scalyn\MailRelay\Core\SettingsRepository();
			$cipher=new \Scalyn\MailRelay\Core\CredentialCipher(base64_encode(str_repeat('a',32)));
			$settings->save(['provider'=>['active'=>$provider]]);
			if ( $named ) {
				$settings->configure( 'import' );
			}
			if ($ready) { $settings->{'save_'.$provider}(['from_email'=>'sender@example.test','from_name'=>'Sender','key_action'=>'replace','api_key'=>'synthetic_credential_0123456789'],$cipher); }
			$api_webhook_form=new \Scalyn\MailRelay\Admin\Components\ApiWebhookForm(new \Scalyn\MailRelay\Core\ApiWebhookSettings($cipher,$provider,null,$settings));
			$smtp2go_form=new \Scalyn\MailRelay\Admin\Components\Smtp2goSettingsForm($settings,$cipher);
			$brevo_form=new \Scalyn\MailRelay\Admin\Components\BrevoSettingsForm($settings,$cipher);
		}
		if ( 'postmark' === $provider ) {
			$GLOBALS['_test_wp_options'] = array();
			$settings = new \Scalyn\MailRelay\Core\SettingsRepository();
			$cipher = new \Scalyn\MailRelay\Core\CredentialCipher(base64_encode(str_repeat('a',32)));
			$settings->save(['provider'=>['active'=>'postmark']]);
			if ($ready) { $settings->save_postmark(['from_email'=>'sender@example.test','from_name'=>'Sender','key_action'=>'replace','api_key'=>'PM.synthetic_test_credential_0123456789'],$cipher); }
			$postmark_form = new \Scalyn\MailRelay\Admin\Components\PostmarkSettingsForm($settings,$cipher);
			$postmark_webhook_form = new \Scalyn\MailRelay\Admin\Components\PostmarkWebhookForm( new \Scalyn\MailRelay\Core\PostmarkWebhookSettings( $cipher, null, $settings ) );
		}
		if ( 'sendgrid' === $provider ) {
			$GLOBALS['_test_wp_options'] = array();
			$settings = new \Scalyn\MailRelay\Core\SettingsRepository();
			$cipher = new \Scalyn\MailRelay\Core\CredentialCipher( base64_encode( str_repeat( 'a', 32 ) ) );
			$settings->save( array( 'provider' => array( 'active' => 'sendgrid' ) ) );
			if ( $ready ) {
				$settings->save_sendgrid( array( 'from_email' => 'sender@example.test', 'from_name' => 'Sender', 'key_action' => 'replace', 'api_key' => 'SG.synthetic_test_credential_0123456789' ), $cipher );
			}
			$sendgrid_form = new \Scalyn\MailRelay\Admin\Components\SendGridSettingsForm( $settings, $cipher );
		}
		if ( $provider_lock ) {
			$GLOBALS['_test_wp_options'][\Scalyn\MailRelay\Agency\AgencyRepository::OPTION] = array( 'managed' => true, 'providers' => true );
		}
		$connection_evidence = $evidence;
		if ( in_array( $step, array( 5, 7 ), true ) && $ready ) {
			$settings->mark_test_email_accepted();
			$this->assertTrue( $settings->is_provider_verified() );
		}
		$connection = \Scalyn\MailRelay\Admin\WizardConnectionPresenter::present(
			$provider, $registered_providers[$provider] ?? ( 'smtp2go' === $provider ? 'SMTP2GO' : ucfirst($provider) ),
			array('from_email'=>'sender@example.test','has_key'=>$ready,'has_username'=>$saved_login,'has_password'=>$saved_login),
			$evidence, $result
		);
		if ( 4 === $step && 'passed' === ( $evidence['status'] ?? '' ) ) {
			$settings->mark_provider_verified();
		}
		ob_start();
		require SCALYN_MAIL_RELAY_PATH . 'admin/views/wizard.php';
		$GLOBALS['_test_wp_options'] = $prior_options;
		return (string) ob_get_clean();
	}

	public function test_connection_states_preserve_scope_and_hide_credentials(): void {
		foreach ( array( 'smtp', 'brevo', 'smtp2go', 'sendgrid', 'postmark' ) as $provider ) {
			foreach ( array( 'unknown', 'passed', 'failed', 'stale' ) as $status ) {
				$html = $this->render_view( 4, $provider, true, evidence: array( 'status' => $status, 'checked_at' => '2026-12-02 01:02:03.000000' ) );
				$this->assertStringContainsString( 'scalyn-connection-result--' . $status, $html );
				$this->assertStringContainsString( 'id="scalyn-connection-test"', $html );
				$this->assertStringNotContainsString( 'sender@example.test', $html );
				$this->assertStringNotContainsString( 'synthetic_credential', $html );
				$this->assertSame( 'unknown' !== $status, str_contains( $html, '2026-12-02 01:02:03 UTC' ) );
				$this->assertSame( 'smtp' !== $provider, str_contains( $html, 'What it does not verify' ) );
				$this->assertSame( 'passed' === $status, str_contains( $html, 'step=5' ) );
			}
		}
	}

	public function test_old_failure_does_not_replace_current_pass_or_timestamp(): void {
		$html = $this->render_view( 4, 'smtp', true, array( 'success' => false, 'message' => 'Connection failed safely.' ), evidence: array( 'status' => 'passed', 'checked_at' => '2026-12-01 01:02:03' ) );
		$this->assertStringContainsString( 'scalyn-connection-result--passed', $html );
		$this->assertStringContainsString( 'Previous test request', $html );
		$this->assertStringContainsString( 'Connection failed safely.', $html );
		$this->assertStringContainsString( '2026-12-01', $html );
		$this->assertStringNotContainsString( 'scalyn-connection-result--failed', $html );
	}

	public function test_old_success_cannot_certify_unknown_failed_or_stale_configuration(): void {
		foreach ( array( 'unknown', 'failed', 'stale' ) as $status ) {
			$html = $this->render_view( 4, result: array( 'success' => true, 'message' => 'Earlier request succeeded.' ), evidence: array( 'status' => $status ) );
			$this->assertStringContainsString( 'scalyn-connection-result--' . $status, $html );
			$this->assertStringNotContainsString( 'Connection verified', $html );
			$this->assertStringContainsString( 'Earlier request succeeded.', $html );
			$this->assertStringContainsString( 'may refer to earlier settings or an older test', $html );
		}
	}

	public function test_connection_presenter_only_returns_public_fields(): void {
		$data = \Scalyn\MailRelay\Admin\WizardConnectionPresenter::present( 'smtp', 'SMTP', array( 'username' => 'private-login', 'password' => 'private-secret', 'from_email' => 'private-person@example.test', 'has_username' => true, 'has_password' => false ), array( 'status' => 'invalid', 'checked_at' => 'invalid' ), null );
		$this->assertSame( 'unknown', $data['status'] );
		$this->assertSame( '', $data['timestamp'] );
		$this->assertSame( 'example.test', $data['domain'] );
		$this->assertSame( 'Username saved; no password saved', $data['credential'] );
		$this->assertStringNotContainsString( 'private-', json_encode( $data ) );
	}

	public function test_completion_exposes_recorded_verification_and_acceptance(): void {
		$html = $this->render_view( 7 );
		$this->assertStringContainsString( 'Recorded state', $html );
		$this->assertStringContainsString( 'No acceptance recorded', $html );
		$this->assertStringContainsString( 'No current verification', $html );
	}

	public function test_completion_uses_current_evidence_despite_legacy_verified_flag(): void {
		foreach ( array( 'passed' => 'Passed', 'failed' => 'Failed', 'stale' => 'Stale — run a new connection test', 'unknown' => 'No current verification' ) as $status => $label ) {
			$html = $this->render_view( 7, ready: true, evidence: array( 'status' => $status ) );
			$this->assertStringContainsString( 'Accepted by provider', $html );
			$this->assertMatchesRegularExpression( '~Connection test</dt><dd><span[^>]*>' . preg_quote( $label, '~' ) . '</span></dd>~u', $html );
		}
	}

	public function test_saved_login_badges_follow_credential_presence(): void {
		$saved = $this->render_view( 3 );
		$this->assertStringContainsString( 'Username saved', $saved );
		$this->assertStringContainsString( 'Password saved', $saved );
		$empty = $this->render_view( 3, 'smtp', false, null, false, false );
		$this->assertStringNotContainsString( 'Username saved', $empty );
		$this->assertStringNotContainsString( 'Password saved', $empty );
	}

	public function test_completion_health_uses_recorded_findings_and_links_require_capabilities(): void {
		$previous = $GLOBALS['_test_current_user_can'] ?? array();
		try {
			$GLOBALS['_test_current_user_can'] = array( Capabilities::RUN_DIAGNOSTICS => true, Capabilities::VIEW_LOGS => true, Capabilities::VIEW_DASHBOARD => true, Capabilities::MANAGE_MAIL => true );
			$empty = $this->render_view( 7 );
			$this->assertStringContainsString( 'Not run for this configuration', $empty );
			$this->assertStringNotContainsString( 'id="scalyn-run-diagnostics"', $empty );
			$this->assertStringContainsString( 'Final step', $empty );
			$this->assertStringContainsString( 'scalyn-completion-inbox', $empty );
			$this->assertStringContainsString( 'Return to test email', $empty );
			$this->assertStringContainsString( 'scalyn-mail-relay-logs', $empty );
			$this->assertStringContainsString( 'scalyn-mail-relay-providers', $empty );
			$this->assertStringContainsString( 'scalyn-completion-dashboard', $empty );
			$this->assertStringNotContainsString( 'Setup only runs once', $empty );
			foreach ( array( 'pass' => 'Recorded checks passed', 'warn' => 'Recorded with warnings', 'fail' => 'Recorded with failed checks', 'error' => 'Recorded with unavailable checks', 'unknown' => 'Recorded with unknown checks', '<script>invalid</script>' => 'Recorded with unknown checks' ) as $status => $expected ) {
				$scope = array( 'results' => array( array( 'check_name' => 'spf_record', 'status' => 'pass' ), array( 'check_name' => 'dkim_record', 'status' => $status ) ) );
				$html = $this->render_view( 7, health_scope: $scope );
				$this->assertStringContainsString( $expected, $html );
				$this->assertStringNotContainsString( '<script>', $html );
			}
			$scope['results'][1] = array( 'check_name' => 'dkim_record' );
			$this->assertStringContainsString( 'Recorded with unknown checks', $this->render_view( 7, health_scope: $scope ) );
			$GLOBALS['_test_current_user_can'] = array();
			$restricted = $this->render_view( 7, health_scope: $scope );
			$this->assertStringContainsString( '>Restricted</span>', $restricted );
			$this->assertStringNotContainsString( 'Recorded with unknown checks', $restricted );
			$this->assertStringNotContainsString( 'scalyn-mail-relay-diagnostics', $restricted );
			$this->assertStringNotContainsString( 'scalyn-mail-relay-logs', $restricted );
			$this->assertStringNotContainsString( 'scalyn-mail-relay-providers', $restricted );
			$this->assertStringNotContainsString( 'scalyn-completion-dashboard', $restricted );
			$this->assertStringContainsString( '&lt;script&gt;unsafe&lt;/script&gt;', $this->render_view( 7, 'custom' ) );
			$this->assertStringContainsString( 'Provider configuration incomplete', $this->render_view( 7, '' ) );
		} finally {
			$GLOBALS['_test_current_user_can'] = $previous;
		}
	}

	public function test_locked_api_providers_hide_forms_and_footer_saves_unless_overridden(): void {
		$permissions = $GLOBALS['_test_current_user_can'] ?? array();
		try {
			foreach ( array( 'brevo', 'smtp2go', 'sendgrid', 'postmark' ) as $provider ) {
				foreach ( array( false, true ) as $saved ) {
					$GLOBALS['_test_current_user_can'] = array( Capabilities::MANAGE_MAIL => true, Capabilities::MANAGE_SETTINGS => true );
					$html = $this->render_view( 3, $provider, $saved, provider_lock: true );
					$this->assertStringContainsString( 'Provider configuration is managed', $html );
					$this->assertStringNotContainsString( 'id="scalyn-wizard-' . $provider . '-form"', $html );
					$this->assertStringNotContainsString( 'form="scalyn-wizard-' . $provider . '-form"', $html );
					foreach ( array( 'manage_options', Capabilities::MANAGE_AGENCY ) as $override ) {
						$GLOBALS['_test_current_user_can'][$override] = true;
						$html = $this->render_view( 3, $provider, $saved, provider_lock: true );
						$this->assertStringContainsString( 'id="scalyn-wizard-' . $provider . '-form"', $html );
						$this->assertStringContainsString( 'form="scalyn-wizard-' . $provider . '-form"', $html );
						unset( $GLOBALS['_test_current_user_can'][$override] );
					}
				}
			}
		} finally {
			$GLOBALS['_test_current_user_can'] = $permissions;
		}
	}

	public function test_api_provider_footer_submits_its_form_and_preserves_key_actions(): void {
		$permissions = $GLOBALS['_test_current_user_can'] ?? array();
		$GLOBALS['_test_current_user_can'] = array( Capabilities::MANAGE_MAIL => true, Capabilities::MANAGE_SETTINGS => true );
		try {
			foreach ( array( 'brevo', 'smtp2go', 'sendgrid', 'postmark' ) as $provider ) {
				foreach ( array( false, true ) as $saved ) {
					$html = $this->render_view( 3, $provider, $saved );
					$this->assertStringContainsString( 'id="scalyn-wizard-' . $provider . '-form"', $html );
					$this->assertMatchesRegularExpression( '~class="scalyn-wizard-footer".*?form="scalyn-wizard-' . $provider . '-form"~s', $html );
					$this->assertStringContainsString( 'name="confirm_remove"', $html );
					$this->assertStringContainsString( 'autocomplete="new-password" value=""', $html );
					$this->assertSame( $saved, str_contains( $html, 'data-api-continue' ) );
					$this->assertSame( $saved, str_contains( $html, 'key saved' ) || str_contains( $html, 'token saved' ) );
					$this->assertStringNotContainsString( 'synthetic_credential', $html );
					$this->assertSame( 'sendgrid' !== $provider, str_contains( $html, 'scalyn-api-webhook-summary' ) );
				}
			}
		} finally {
			$GLOBALS['_test_current_user_can'] = $permissions;
		}
	}

	public function test_provider_hint_selects_only_registered_providers(): void {
		$query = $_GET;
		try {
			foreach ( array( 'sendgrid', 'unknown', array( 'sendgrid' ), null ) as $hint ) {
				$_GET['preselect_provider'] = $hint;
				$expected = 'sendgrid' === $hint ? 'sendgrid' : 'smtp';
				$this->assertMatchesRegularExpression( '/value="' . $expected . '"\s+checked="checked"/', $this->render_view( 2 ) );
			}
		} finally {
			$_GET = $query;
		}
	}

	public function test_step_two_can_return_to_provider_radios_with_saved_configurations(): void {
		$query = $_GET;
		$capabilities = $GLOBALS['_test_current_user_can'] ?? array();
		$GLOBALS['_test_current_user_can'] = array( Capabilities::MANAGE_SETTINGS => true, 'manage_options' => true );
		try {
			$_GET['view'] = 'configurations';
			$this->assertStringNotContainsString( 'name="provider_id"', $this->render_view( 2, 'brevo', true, null, true ) );
			unset( $_GET['view'] );
			$html = $this->render_view( 2, 'brevo', true, null, true );
			$this->assertStringContainsString( 'name="provider_id"', $html );
			$this->assertMatchesRegularExpression( '/name="configuration_revision" value="[a-f0-9-]{36}"/', $html );
			$this->assertStringNotContainsString( 'id="scalyn-configurations-heading"', $html );
		} finally {
			$_GET = $query;
			$GLOBALS['_test_current_user_can'] = $capabilities;
		}
	}

	public function test_smtp_configuration_explains_automatic_storage_and_backup_dependency(): void {
		$html=$this->render_view(3,'smtp');
		$this->assertStringContainsString('Saving SMTP login fields uses protected storage', $html);
		$this->assertStringContainsString('Back up WordPress files and database together', $html);
		$this->assertStringContainsString('restores need the matching key', $html);
		$this->assertStringContainsString('No manual server-key or cPanel setup is required on supported hosts', $html);
	}

	public function test_all_steps_have_accessible_progress_and_contextual_help(): void {
		for ( $step = 1; $step <= 7; ++$step ) {
			$output = $this->render_view( $step );
			$this->assertStringContainsString( "Step $step of 7", $output );
			$this->assertSame( 1, substr_count( $output, 'aria-current="step"' ) );
			$this->assertStringContainsString( 'aria-labelledby="scalyn-wizard-help-title"', $output );
			$this->assertStringContainsString( 'Acceptance is not delivery', $output );
			$this->assertStringNotContainsString( 'verifying delivery', $output );
		}
	}

	public function test_expanded_providers_configure_inside_wizard_and_gate_continue(): void {
		$GLOBALS['_test_current_user_can']=[Capabilities::MANAGE_SETTINGS=>true,Capabilities::MANAGE_MAIL=>true];
		$_POST=[]; $_SERVER['REQUEST_METHOD']='GET';
		foreach (['smtp2go'=>'SMTP2GO','brevo'=>'Brevo'] as $id=>$label) {
			$html=$this->render_view(3,$id,false);
			$this->assertStringContainsString('Configure '.$label,$html);
			$this->assertStringContainsString('name="scalyn_'.$id.'_settings"',$html);
			$this->assertStringNotContainsString('Continue to verification',$html);
			$this->assertStringNotContainsString('Configure SMTP<',$html);
			$html=$this->render_view(3,$id,true);
			$this->assertStringContainsString('Continue to verification',$html);
			$this->assertStringNotContainsString('synthetic_credential',$html);
			$this->assertStringContainsString('without sending mail',$this->render_view(4,$id,true));
		}
	}

	public function test_postmark_has_inline_configuration_and_truthful_verification(): void {
		$GLOBALS['_test_current_user_can'] = [Capabilities::MANAGE_SETTINGS=>true,Capabilities::MANAGE_MAIL=>true];
		$_POST=[]; $_SERVER['REQUEST_METHOD']='GET';
		$html=$this->render_view(3,'postmark',false);
		$this->assertStringContainsString('Configure Postmark',$html);
		$this->assertStringContainsString('name="scalyn_postmark_settings"',$html);
		$this->assertStringNotContainsString('Continue to verification',$html);
		$this->assertStringNotContainsString('Configure SMTP',$html);
		$html=$this->render_view(3,'postmark',true);
		$this->assertStringContainsString('Continue to verification',$html);
		$this->assertStringContainsString('wizard&step=4',$html);
		$this->assertStringNotContainsString('PM.synthetic_test_credential',$html);
		$html=$this->render_view(4,'postmark',true);
		$this->assertStringContainsString('without sending email',$html);
		$this->assertStringContainsString('Sandbox servers are not supported',$html);
		$this->assertStringNotContainsString('Test the connection to your SMTP server',$html);
	}

	public function test_provider_cards_preserve_selection_fields_and_escape_labels(): void {
		$output = $this->render_view( 2 );
		$this->assertStringContainsString( 'name="provider_id"', $output );
		$this->assertStringContainsString( 'name="wizard_step" value="2"', $output );
		$this->assertStringContainsString( 'name="_wpnonce"', $output );
		$this->assertStringContainsString( '&lt;script&gt;unsafe&lt;/script&gt;', $output );
		$this->assertStringNotContainsString( '<script>unsafe</script>', $output );
		$this->assertMatchesRegularExpression( '~</fieldset>\s*<p class="scalyn-provider-warning">.*?Saving changes the active provider immediately.*?scalyn-wizard-footer~s', $output );
	}

	public function test_sendgrid_continue_requires_saved_configuration(): void {
		$blocked = $this->render_view( 3, 'sendgrid' );
		$this->assertStringNotContainsString( '>Continue to verification</a>', $blocked );
		$this->assertStringNotContainsString( 'name="wizard_step"', $blocked );
		$ready = $this->render_view( 3, 'sendgrid', true );
		$this->assertStringContainsString( '>Continue to verification</a>', $ready );
		$this->assertStringNotContainsString( 'Open SendGrid Settings', $ready );
		$this->assertStringNotContainsString( 'name="smtp[host]"', $ready );
	}

	public function test_smtp_form_keeps_password_empty_and_test_actions_explicit(): void {
		$smtp_html = $this->render_view( 3 );
		$this->assertStringContainsString( 'id="scalyn-wizard-smtp-form"', $smtp_html );
		$this->assertStringContainsString( 'form="scalyn-wizard-smtp-form"', $smtp_html );
		$this->assertStringContainsString( 'aria-controls="smtp_password"', $smtp_html );
		$output = $this->render_view( 3 );
		$this->assertMatchesRegularExpression( '/id="smtp_password"\s+name="smtp\[password\]"\s+value=""/', $output );
		foreach ( array( 3, 4, 5 ) as $step ) {
			$output = $this->render_view( $step );
			$this->assertStringContainsString( 'method="post"', $output );
			$this->assertStringContainsString( 'name="_wpnonce"', $output );
			$this->assertStringContainsString( 'name="wizard_step" value="' . $step . '"', $output );
		}
	}

	public function test_results_are_escaped_and_delivery_limitations_remain(): void {
		foreach ( array( 4, 5 ) as $step ) {
			$output = $this->render_view( $step, 'sendgrid', true, array( 'success' => false, 'message' => '<script>bad</script>' ) );
			$this->assertStringContainsString( '&lt;script&gt;bad&lt;/script&gt;', $output );
			$this->assertStringNotContainsString( '<script>bad</script>', $output );
		}
		$this->assertStringContainsString( 'does not prove real-send permission', $this->render_view( 4, 'sendgrid' ) );
		$this->assertStringContainsString( 'This action sends a real email', $this->render_view( 5 ) );
	}

	public function test_email_step_has_accessible_explicit_send_and_empty_result(): void {
		$html = $this->render_view( 5 );
		$this->assertStringContainsString( 'id="scalyn-test-email-form" method="post"', $html );
		$this->assertStringContainsString( 'label for="test_recipient"', $html );
		$this->assertStringContainsString( 'aria-describedby="scalyn-test-email-help"', $html );
		$this->assertStringContainsString( 'required autocomplete="email"', $html );
		$this->assertStringContainsString( 'This sends a real email', $html );
		$this->assertStringContainsString( 'No test email acceptance recorded', $html );
		$this->assertStringContainsString( 'role="status" hidden', $html );
		$this->assertStringContainsString( 'step=6', $html );
	}

	public function test_email_step_retains_saved_acceptance_without_hiding_a_new_failure(): void {
		$html = $this->render_view( 5, ready: true );
		$this->assertStringContainsString( 'Previous test email accepted by provider', $html );
		$this->assertStringNotContainsString( 'No test email acceptance recorded', $html );
		$this->assertStringContainsString( 'acceptance does not confirm delivery', $html );
		$failed = $this->render_view( 5, ready: true, result: array( 'success' => false, 'message' => 'Latest attempt failed.' ) );
		$this->assertStringContainsString( 'Latest attempt failed.', $failed );
		$this->assertStringNotContainsString( 'Previous test email accepted by provider', $failed );
	}

	public function test_email_step_distinguishes_acceptance_and_recoverable_failure(): void {
		$accepted = $this->render_view( 5, 'smtp', true, array( 'success' => true, 'message' => 'Provider acknowledged the message.' ) );
		$this->assertStringContainsString( 'Accepted by provider', $accepted );
		$this->assertStringNotContainsString( 'No test email sent yet', $accepted );
		$this->assertStringContainsString( 'Provider acceptance is not proof of recipient delivery', $accepted );
		$failed = $this->render_view( 5, 'smtp', true, array( 'success' => false, 'message' => 'Check configuration.' ) );
		$this->assertStringContainsString( 'Test email needs attention', $failed );
		$this->assertStringContainsString( 'use Send test email to try again', $failed );
		$this->assertStringNotContainsString( 'Accepted by provider', $failed );
	}

	public function test_health_check_rows_follow_provider_and_current_evidence(): void {
		$previous = $GLOBALS['_test_current_user_can'] ?? array();
		try {
			$GLOBALS['_test_current_user_can'] = array( Capabilities::RUN_DIAGNOSTICS => true );
			$empty = $this->render_view( 6 );
			$this->assertSame( 5, substr_count( $empty, '>Not run</span>' ) );
			$this->assertStringContainsString( 'No check starts automatically', $empty );
			$this->assertStringNotContainsString( 'scalyn-health-result-summary', $empty );
			$this->assertStringContainsString( 'step=7', $empty );
			$api = $this->render_view( 6, 'sendgrid' );
			$this->assertSame( 4, substr_count( $api, '>Not run</span>' ) );
			$this->assertStringNotContainsString( 'data-check="smtp_tls"', $api );
			$scope = array( 'provider' => 'smtp', 'domain' => '<script>domain</script>', 'results' => array(
				array( 'check_name' => 'spf_record', 'status' => 'pass', 'created_at' => '2026-12-03 02:00:00', 'result_message' => 'SPF record found.' ),
				array( 'check_name' => 'dkim_record', 'status' => 'unknown', 'result_message' => 'No selector <script>recorded</script>.', 'recommended_action' => 'Configure <script>selector</script>.', 'raw_result' => 'private_raw_fixture' ),
				array( 'check_name' => 'dmarc_policy', 'status' => 'warn' ),
				array( 'check_name' => 'smtp_tls', 'status' => 'error' ),
			) );
			$html = $this->render_view( 6, health_scope: $scope );
			$this->assertStringContainsString( '>Passed</span>', $html );
			$this->assertStringContainsString( '>Warning</span>', $html );
			$this->assertStringContainsString( '>Unavailable</span>', $html );
			$dom = new DOMDocument();
			@$dom->loadHTML( $html );
			$xpath = new DOMXPath( $dom );
			$this->assertSame( 5, $xpath->query( '//details[@class="scalyn-health-check-disclosure" and not(@open) and not(@name)]' )->length );
			$this->assertSame( 5, $xpath->query( '//details[@class="scalyn-health-check-disclosure"]/summary/span[contains(@class,"scalyn-health-check-status")]' )->length );
			$this->assertSame( 5, $xpath->query( '//details[@class="scalyn-health-check-disclosure"]/div[@class="scalyn-health-check-detail"]' )->length );
			$this->assertSame( 1, $xpath->query( '//div[@class="scalyn-health-result-summary" and not(ancestor::details)]' )->length );
			$this->assertSame( 1, $xpath->query( '//div[@class="scalyn-health-result-summary"]//a' )->length );
			$this->assertStringContainsString( 'Recorded: <time>2026-12-03 02:00:00</time>', $html );
			$this->assertStringContainsString( 'SPF record found.', $html );
			$this->assertStringContainsString( 'No selector &lt;script&gt;recorded&lt;/script&gt;.', $html );
			$this->assertStringContainsString( 'Configure &lt;script&gt;selector&lt;/script&gt;.', $html );
			$this->assertStringContainsString( 'No explanation was recorded for this check.', $html );
			$this->assertStringContainsString( 'scalyn-health-check--pass', $html );
			$this->assertStringContainsString( 'scalyn-health-check--unknown', $html );
			$this->assertStringNotContainsString( 'private_raw_fixture', $html );
			$this->assertSame( 2, substr_count( $html, '>Unknown</span>' ) );
			$this->assertStringNotContainsString( '>Not run</span>', $html );
			$this->assertStringContainsString( '&lt;script&gt;domain&lt;/script&gt;', $html );
			$scope['results'][0]['status'] = 'fail';
			$scope['results'][1]['status'] = '<script>invalid</script>';
			$scope['health'] = array( 'overall_score' => 60, 'dns_score' => 60, 'created_at' => '2026-12-03 00:00:00', 'summary' => '<script>summary</script>' );
			$html = $this->render_view( 6, health_scope: $scope );
			$this->assertStringContainsString( '>Failed</span>', $html );
			$this->assertStringContainsString( '60/100', $html );
			$this->assertStringContainsString( '&lt;script&gt;summary&lt;/script&gt;', $html );
			$this->assertStringNotContainsString( '<script>', $html );
			$GLOBALS['_test_current_user_can'] = array();
			$restricted = $this->render_view( 6, health_scope: $scope );
			$this->assertStringNotContainsString( 'data-check=', $restricted );
			$this->assertStringNotContainsString( '60/100', $restricted );
			$this->assertStringNotContainsString( 'scalyn-health-result-summary', $restricted );
			$this->assertStringNotContainsString( 'SPF record found.', $restricted );
			$this->assertStringNotContainsString( 'id="scalyn-run-diagnostics"', $restricted );
			$this->assertStringContainsString( 'Ask an administrator', $restricted );
		} finally {
			$GLOBALS['_test_current_user_can'] = $previous;
		}
	}

	public function test_diagnostics_next_action_requires_capability(): void {
		$previous = $GLOBALS['_test_current_user_can'] ?? array();
		try {
			$GLOBALS['_test_current_user_can'] = array();
			$this->assertStringNotContainsString( '>Open Diagnostics</a>', $this->render_view( 7 ) );
			$this->assertStringNotContainsString( 'id="scalyn-run-diagnostics"', $this->render_view( 6 ) );
			$GLOBALS['_test_current_user_can'] = array( Capabilities::RUN_DIAGNOSTICS => true );
			$this->assertStringContainsString( '>Open Diagnostics</a>', $this->render_view( 7 ) );
			$health_step = $this->render_view( 6 );
			$this->assertStringContainsString( 'id="scalyn-run-diagnostics"', $health_step );
			$this->assertStringContainsString( 'data-scalyn-action="run-diagnostics"', $health_step );
			$this->assertStringContainsString( 'No health snapshot is recorded', $health_step );
			$this->assertStringContainsString( 'Unknown', $health_step );
			$this->assertStringNotContainsString( 'Provider Configuration Complete', $health_step );
		} finally {
			$GLOBALS['_test_current_user_can'] = $previous;
		}
	}
}
