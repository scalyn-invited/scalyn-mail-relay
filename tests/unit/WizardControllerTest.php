<?php

use PHPUnit\Framework\TestCase;
use Scalyn\MailRelay\Admin\WizardController;
use Scalyn\MailRelay\Core\Capabilities;
use Scalyn\MailRelay\Core\Plugin;
use Scalyn\MailRelay\Core\ProviderRegistry;
use Scalyn\MailRelay\Core\SettingsRepository;
use Scalyn\MailRelay\Core\CredentialCipher;
use Scalyn\MailRelay\Mail\MailDispatcher;
use Scalyn\MailRelay\Mail\MailMessage;
use Scalyn\MailRelay\Mail\SendResult;
use Scalyn\MailRelay\Providers\ConnectionResult;
use Scalyn\MailRelay\Providers\ValidationResult;
use Scalyn\MailRelay\Contracts\ProviderInterface;

/**
 * Stub provider for WizardController tests.
 *
 * Allows control of validate_config, test_connection, and send results.
 */
final class WizardTestProvider implements ProviderInterface {
	public string $id                           = 'smtp';
	public string $label                        = 'SMTP (Test)';
	public ?ValidationResult $validation_result = null;
	public ?ConnectionResult $connection_result = null;
	public ?SendResult $send_result             = null;

	/** Records the config passed to validate_config(). */
	public array $last_validate_config = array();
	public array $last_connection_config = array();

	/** Records the message passed to send(). */
	public ?MailMessage $last_sent_message = null;

	/** Tracks whether send() was called. */
	public bool $send_called = false;

	public function get_id(): string {
		return $this->id; }
	public function get_label(): string {
		return $this->label; }
	public function get_capabilities(): array {
		return array(); }

	public function validate_config( array $config ): ValidationResult {
		$this->last_validate_config = $config;
		return $this->validation_result ?? new ValidationResult( true );
	}

	public function test_connection( array $config ): ConnectionResult {
		$this->last_connection_config = $config;
		return $this->connection_result ?? new ConnectionResult( true, 'Connection OK.' );
	}

	public function send( MailMessage $message, array $config ): SendResult {
		$this->send_called       = true;
		$this->last_sent_message = $message;
		return $this->send_result ?? new SendResult( true, 'smtp', null, null, 'Message accepted by the configured SMTP server.', false );
	}
}

final class WizardControllerTest extends TestCase {

	public function test_redirected_page_does_not_certify_changed_settings_from_old_success(): void {
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;
		$GLOBALS['_test_wp_options']['scalyn_mail_relay_db_version'] = SCALYN_MAIL_RELAY_DB_VERSION;
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'smtp' ), 'smtp' => array( 'host' => 'smtp.example.test', 'port' => 587, 'from_email' => 'sender@a.test' ) ) );
		$settings->configure( 'import' );
		$prior_db = $GLOBALS['wpdb'] ?? null;
		$query = $_GET;
		try {
			$GLOBALS['wpdb'] = new WpdbStub();
			$this->post_step( 4, array( 'configuration_revision' => $settings->get_diagnostic_revision() ) );
			$this->run_handle();
			$this->assertTrue( get_transient( 'scalyn_wizard_conn_1' )['success'] );
			$changed = new SettingsRepository( $this->cipher );
			$this->assertTrue( $changed->save( array( 'smtp' => array( 'host' => 'smtp.example.test', 'port' => 587, 'from_email' => 'sender@b.test' ) ) ) );
			$this->assertFalse( $changed->is_provider_verified() );
			// The redirect is a new request, with a fresh lazy container snapshot.
			( new ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
			Plugin::instance()->container()->set( ProviderRegistry::class, $this->registry );
			Plugin::instance()->container()->set( SettingsRepository::class, $changed );
			Plugin::instance()->container()->set( \Scalyn\MailRelay\Core\ConnectionVerification::class, new \Scalyn\MailRelay\Core\ConnectionVerification( $changed, $this->registry, new \Scalyn\MailRelay\Database\ConnectionEvidenceRepository() ) );
			$_GET = array( 'step' => '4' );
			ob_start();
			try {
				( new \Scalyn\MailRelay\Admin\Pages\WizardPage() )->render();
				$html = ob_get_contents();
			} finally { ob_end_clean(); }
			$this->assertStringContainsString( 'b.test', $html );
			$this->assertStringContainsString( 'scalyn-connection-result--unknown', $html );
			$this->assertStringNotContainsString( 'Connection verified', $html );
			$this->assertStringContainsString( 'Previous test request', $html );
			$this->assertFalse( get_transient( 'scalyn_wizard_conn_1' ) );
			$this->assertFalse( $this->provider->send_called );
		} finally {
			$GLOBALS['wpdb'] = $prior_db;
			$_GET = $query;
		}
	}

	public function test_skipped_optional_steps_remain_navigation_history_on_actual_completion_page(): void {
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;
		$GLOBALS['_test_wp_options']['scalyn_mail_relay_db_version'] = SCALYN_MAIL_RELAY_DB_VERSION;
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'smtp' ), 'smtp' => array( 'host' => 'smtp.example.test', 'port' => 587, 'from_email' => 'sender@example.test' ) ) );
		$settings->mark_provider_verified();
		Plugin::instance()->container()->set( \Scalyn\MailRelay\Diagnostics\CurrentDiagnostics::class, new \Scalyn\MailRelay\Diagnostics\CurrentDiagnostics(
			new \Scalyn\MailRelay\Database\DiagnosticRepository(),
			new \Scalyn\MailRelay\Database\HealthScoreRepository(),
			$settings,
			new \Scalyn\MailRelay\Diagnostics\DiagnosticContextBuilder()
		) );
		$prior_db = $GLOBALS['wpdb'] ?? null;
		$query = $_GET;
		try {
			$GLOBALS['wpdb'] = new WpdbStub();
			$_GET = array( 'step' => '7' );
			foreach ( array( false, true ) as $allowed ) {
				$GLOBALS['_test_current_user_can'][ Capabilities::RUN_DIAGNOSTICS ] = $allowed;
				ob_start();
				try {
					( new \Scalyn\MailRelay\Admin\Pages\WizardPage() )->render();
					$html = ob_get_contents();
				} finally { ob_end_clean(); }
				$this->assertStringContainsString( 'Step 7 of 7', $html );
				$this->assertStringContainsString( 'No acceptance recorded', $html );
				$this->assertStringContainsString( $allowed ? 'Not run for this configuration' : 'Restricted', $html );
				$dom = new DOMDocument();
				@$dom->loadHTML( $html );
				$xpath = new DOMXPath( $dom );
				foreach ( array( 5, 6 ) as $step ) {
					$rail_step = $xpath->query( '//ol[@class="scalyn-wizard-steps"]/li[' . $step . ']' )->item( 0 );
					$this->assertStringContainsString( 'Previous step', $rail_step->textContent );
					$this->assertStringNotContainsString( 'Completed', $rail_step->textContent );
					$this->assertStringNotContainsString( '✓', $rail_step->textContent );
					$this->assertStringNotContainsString( '--complete', $rail_step->getAttribute( 'class' ) );
				}
			}
			$this->assertFalse( $this->provider->send_called );
			$this->assertSame( array(), $this->provider->last_connection_config );
		} finally {
			$GLOBALS['wpdb'] = $prior_db;
			$_GET = $query;
		}
	}

	public function test_completion_reads_current_connection_evidence_without_testing_provider(): void {
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;
		$GLOBALS['_test_wp_options']['scalyn_mail_relay_db_version'] = SCALYN_MAIL_RELAY_DB_VERSION;
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'smtp' ), 'smtp' => array( 'host' => 'smtp.example.test', 'port' => 587, 'from_email' => 'sender@example.test' ) ) );
		$settings->mark_test_email_accepted();
		$this->assertTrue( $settings->is_provider_verified() );
		$prior_db = $GLOBALS['wpdb'] ?? null;
		$query = $_GET;
		$_GET = array( 'step' => '7' );
		try {
			$db = new WpdbStub();
			$GLOBALS['wpdb'] = $db;
			foreach ( array( 'passed' => 'Passed', 'failed' => 'Failed', 'stale' => 'Stale — run a new connection test', 'unknown' => 'No current verification' ) as $state => $label ) {
				$time = gmdate( 'Y-m-d H:i:s', time() - ( 'stale' === $state ? 8 * DAY_IN_SECONDS : 60 ) ) . '.000000';
				$db->get_row_return = 'unknown' === $state ? null : array( 'status' => 'stale' === $state ? 'passed' : $state, 'started_at' => $time, 'checked_at' => $time );
				ob_start();
				try {
					( new \Scalyn\MailRelay\Admin\Pages\WizardPage() )->render();
					$html = ob_get_contents();
				} finally { ob_end_clean(); }
				$this->assertMatchesRegularExpression( '~Connection test</dt><dd><span[^>]*>' . preg_quote( $label, '~' ) . '</span></dd>~u', $html );
			}
			$this->assertSame( array(), $this->provider->last_connection_config );
			$this->assertFalse( $this->provider->send_called );
		} finally {
			$GLOBALS['wpdb'] = $prior_db;
			$_GET = $query;
		}
	}

	public function test_verification_audit_records_correlated_outcomes_without_response(): void {
		$events = array();
		$GLOBALS['_test_wp_actions'][\Scalyn\MailRelay\Core\HookNames::AUDIT_EVENT] = static function($event) use (&$events) { $events[] = $event; };
		$GLOBALS['_test_wp_options'][SettingsRepository::OPTION_KEY] = array('provider'=>array('active'=>'smtp'));
		$this->provider->connection_result = new ConnectionResult(false, 'private-provider-response');
		$this->post_step(4);
		$this->run_handle();
		$this->assertSame(array('started','failed'), array_column($events,'outcome'));
		$this->assertSame($events[0]->correlation_id, $events[1]->correlation_id);
		$this->assertStringNotContainsString('private', json_encode($events));
	}

	public function test_test_email_audit_records_acceptance_without_recipient_or_body(): void {
		$events = array();
		$GLOBALS['_test_wp_actions'][\Scalyn\MailRelay\Core\HookNames::AUDIT_EVENT] = static function($event) use (&$events) { $events[] = $event; };
		$GLOBALS['_test_wp_options'][SettingsRepository::OPTION_KEY] = array('provider'=>array('active'=>'smtp'),'smtp'=>array('from_email'=>'from@example.com'));
		$this->post_step(5, array('test_recipient'=>'recipient@example.com'));
		$this->run_handle();
		$this->assertSame(array('started','accepted'), array_column($events,'outcome'));
		$this->assertSame($this->provider->last_sent_message->uuid, $events[1]->correlation_id);
		$this->assertStringNotContainsString('example.com', json_encode($events));
		$this->assertStringNotContainsString('subject', json_encode($events));
	}

	public function test_denied_verification_has_no_audit_operation(): void {
		$events = array();
		$GLOBALS['_test_wp_actions'][\Scalyn\MailRelay\Core\HookNames::AUDIT_EVENT] = static function($event) use (&$events) { $events[] = $event; };
		$this->post_step(4);
		$GLOBALS['_test_wp_nonce_valid'] = false;
		try { $this->run_handle(); } catch (RuntimeException $error) { $this->assertSame(array(),$events); }
	}

	private WizardTestProvider $provider;
	private ProviderRegistry $registry;
	private CredentialCipher $cipher;

	protected function setUp(): void {
		// Reset Plugin singleton so each test gets a fresh Container.
		$reflection = new ReflectionClass( Plugin::class );
		$prop       = $reflection->getProperty( 'instance' );
		$prop->setValue( null, null );

		// Reset all test globals.
		$GLOBALS['_test_wp_options']       = array();
		$GLOBALS['_test_wp_actions']       = array();
		$GLOBALS['_test_wp_added_actions'] = array();
		$GLOBALS['_test_wp_transients']    = array();
		$GLOBALS['_test_current_user_id']  = 1;
		$GLOBALS['_test_wp_nonce_valid']   = true; // Default: nonce is valid.
		$GLOBALS['_test_wp_redirect']      = null;
		$GLOBALS['_test_current_user_can'] = array();

		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';

		// Build the stub provider and registry.
		$this->provider = new WizardTestProvider();
		$this->registry = new ProviderRegistry();
		$this->registry->register( $this->provider );
		$this->cipher = new CredentialCipher( base64_encode( str_repeat( 'x', 32 ) ) );

		// Pre-populate the fresh container with our stubs.
		$container    = Plugin::instance()->container();
		$registry_ref = $this->registry;
		$container->set( ProviderRegistry::class, $this->registry );
		// SettingsRepository factory so each get() produces a fresh instance.
		$cipher_ref = $this->cipher;
		$container->set( SettingsRepository::class, static fn() => new SettingsRepository( $cipher_ref ) );
		$container->set( \Scalyn\MailRelay\Core\ConnectionVerification::class, static fn( $c ) => new \Scalyn\MailRelay\Core\ConnectionVerification( $c->get( SettingsRepository::class ), $registry_ref, new \Scalyn\MailRelay\Database\ConnectionEvidenceRepository() ) );
		// MailDispatcher constructed with our stub registry and fresh settings.
		$container->set(
			MailDispatcher::class,
			static fn() => new MailDispatcher( $registry_ref, new SettingsRepository( $cipher_ref ) )
		);
	}

	protected function tearDown(): void {
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Sets up a POST for the given step with capability granted.
	 */
	private function post_step( int $step, array $extra = array() ): void {
		$_POST = array_merge( array( 'wizard_step' => (string) $step ), $extra );
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;
	}

	/**
	 * Returns the redirect URL stored by the wp_safe_redirect stub.
	 */
	private function get_redirect(): ?string {
		return $GLOBALS['_test_wp_redirect'];
	}

	/**
	 * Runs the controller and catches the WpRedirectException thrown by
	 * the wp_safe_redirect stub (which simulates the exit; call that follows).
	 */
	private function run_handle(): void {
		try {
			( new WizardController() )->handle();
		} catch ( WpRedirectException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Expected — redirect occurred; test asserts on $GLOBALS['_test_wp_redirect'].
		}
	}

	/** @dataProvider named_provider_submissions */
	public function test_rendered_provider_submission( bool $active, string $choice, bool $stale, string $destination ): void {
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;
		$settings = new SettingsRepository( $this->cipher );
		$settings->configure( 'create', 'smtp', 'Existing SMTP' );
		$id = $settings->get_configurations()[0]['id'];
		if ( $active ) {
			$settings->configure( 'select', $id );
		}
		$brevo = new WizardTestProvider();
		$brevo->id = 'brevo';
		$this->registry->register( $brevo );
		$query = $_GET;
		$_GET = array( 'step' => '2' );
		ob_start();
		try {
			( new \Scalyn\MailRelay\Admin\Pages\WizardPage() )->render();
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
			$_GET = $query;
		}
		$dom = new DOMDocument();
		@$dom->loadHTML( $html );
		$xpath = new DOMXPath( $dom );
		$form = $xpath->query( '//form[.//input[@name="provider_id"]]' )->item(0);
		$this->assertNotNull( $form );
		foreach ( $xpath->query( './/input', $form ) as $input ) {
			if ( 'hidden' === $input->getAttribute('type') || $choice === $input->getAttribute('value') ) {
				$_POST[$input->getAttribute('name')] = $input->getAttribute('value');
			}
		}
		$this->assertSame( $choice, $_POST['provider_id'] );
		if ( $stale ) {
			$settings->configure( 'create', 'brevo', 'Other tab' );
			$settings->configure( 'select', $settings->get_configurations()[1]['id'] );
		}
		$before = get_option( SettingsRepository::OPTION_KEY );
		try {
			$this->run_handle();
			$this->assertFalse( $stale );
			$this->assertStringContainsString( $destination, (string) $this->get_redirect() );
		} catch ( RuntimeException $error ) {
			$this->assertTrue( $stale );
			$this->assertStringContainsString( 'selected configuration changed', $error->getMessage() );
		}
		if ( $stale || 'brevo' === $choice ) {
			$this->assertSame( $before, get_option( SettingsRepository::OPTION_KEY ) );
		} else {
			$this->assertSame( $id, (new SettingsRepository($this->cipher))->get_active_configuration_id() );
		}
	}

	public static function named_provider_submissions(): array {
		return array(
			'same provider' => array( true, 'smtp', false, 'step=3' ),
			'new provider' => array( true, 'brevo', false, 'view=configurations&choose_provider=brevo' ),
			'inactive catalog' => array( false, 'brevo', false, 'view=configurations&choose_provider=brevo' ),
			'select existing inactive' => array( false, 'smtp', false, 'step=3' ),
			'stale revision' => array( true, 'smtp', true, '' ),
		);
	}

	private function configure_postmark(): WizardTestProvider {
		$postmark = new WizardTestProvider();
		$postmark->id = 'postmark';
		$this->registry->register( $postmark );
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_postmark(
			array(
				'key_action' => 'replace',
				'api_key' => 'PM.synthetic_test_credential_0123456789',
				'from_email' => 'verified@example.com',
				'from_name' => 'Scalyn, Studio',
			),
			$this->cipher
		);
		$settings->save( array( 'provider' => array( 'active' => 'postmark' ) ) );
		return $postmark;
	}

	public function test_postmark_wizard_uses_encrypted_config_and_its_own_sender(): void {
		$postmark = $this->configure_postmark();
		$this->post_step( 3 );
		$this->run_handle();
		$this->assertStringContainsString( 'step=4', (string) $this->get_redirect() );
		$this->assertSame( 'PM.synthetic_test_credential_0123456789', $postmark->last_validate_config['api_key'] );
		$this->assertSame( '', ( new SettingsRepository( $this->cipher ) )->get_smtp_config()['host'] );

		$this->post_step( 4 );
		$this->run_handle();
		$this->assertSame( 'PM.synthetic_test_credential_0123456789', $postmark->last_connection_config['api_key'] );
		$this->assertTrue( ( new SettingsRepository( $this->cipher ) )->is_provider_verified() );

		$postmark->send_result = new SendResult( true, 'postmark', null, '200', 'Accepted by Postmark.' );
		$this->post_step( 5, array( 'test_recipient' => 'inbox@example.com' ) );
		$this->run_handle();
		$this->assertSame( 'verified@example.com', $postmark->last_sent_message->from );
		$this->assertSame( 'inbox@example.com', $postmark->last_sent_message->to[0] );
		$this->assertTrue( ( new SettingsRepository( $this->cipher ) )->has_accepted_test_email() );
		$this->assertStringNotContainsString( 'PM.synthetic_test_credential', json_encode( get_transient( 'scalyn_wizard_email_1' ) ) );
	}

	public function test_postmark_wizard_rejects_unreadable_key_before_verification(): void {
		$postmark = $this->configure_postmark();
		$container = Plugin::instance()->container();
		$container->set( SettingsRepository::class, static fn() => new SettingsRepository( new CredentialCipher( base64_encode( str_repeat( 'z', 32 ) ) ) ) );
		$this->post_step( 3 );
		$this->run_handle();
		$this->assertStringContainsString( 'step=3', (string) $this->get_redirect() );
		$this->assertSame( array( 'postmark' ), get_transient( 'scalyn_wizard_step3_errors_1' ) );
		$this->assertSame( array(), $postmark->last_validate_config );
	}

	public function test_postmark_unconfirmed_test_email_is_not_audited_as_failed(): void {
		$postmark = $this->configure_postmark();
		$postmark->send_result = new SendResult( false, 'postmark', null, null, 'Acceptance unconfirmed.', false, 'unknown', array(), true );
		$events = array();
		$GLOBALS['_test_wp_actions'][\Scalyn\MailRelay\Core\HookNames::AUDIT_EVENT] = static function( $event ) use ( &$events ): void { $events[] = $event->outcome; };
		$this->post_step( 5, array( 'test_recipient' => 'inbox@example.com' ) );
		$this->run_handle();
		$this->assertSame( array( 'started', 'unconfirmed' ), $events );
		$this->assertFalse( ( new SettingsRepository( $this->cipher ) )->has_accepted_test_email() );
	}


	private function configure_sendgrid(): WizardTestProvider {
		$sendgrid = new WizardTestProvider();
		$sendgrid->id = 'sendgrid';
		$this->registry->register( $sendgrid );
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_sendgrid(
			array(
				'key_action' => 'replace',
				'api_key' => 'SG.synthetic_test_credential_0123456789',
				'from_email' => 'verified@example.com',
				'from_name' => 'Scalyn, Studio',
			),
			$this->cipher
		);
		$settings->save( array( 'provider' => array( 'active' => 'sendgrid' ) ) );
		return $sendgrid;
	}

	public function test_sendgrid_wizard_uses_encrypted_config_and_its_own_sender(): void {
		$sendgrid = $this->configure_sendgrid();
		$this->post_step( 3 );
		$this->run_handle();
		$this->assertStringContainsString( 'step=4', (string) $this->get_redirect() );
		$this->assertSame( 'SG.synthetic_test_credential_0123456789', $sendgrid->last_validate_config['api_key'] );
		$this->assertSame( '', ( new SettingsRepository( $this->cipher ) )->get_smtp_config()['host'] );

		$this->post_step( 4 );
		$this->run_handle();
		$this->assertSame( 'SG.synthetic_test_credential_0123456789', $sendgrid->last_connection_config['api_key'] );
		$this->assertTrue( ( new SettingsRepository( $this->cipher ) )->is_provider_verified() );

		$sendgrid->send_result = new SendResult( true, 'sendgrid', null, '202', 'Accepted by SendGrid.' );
		$this->post_step( 5, array( 'test_recipient' => 'inbox@example.com' ) );
		$this->run_handle();
		$this->assertSame( 'verified@example.com', $sendgrid->last_sent_message->from );
		$this->assertSame( 'inbox@example.com', $sendgrid->last_sent_message->to[0] );
		$this->assertTrue( ( new SettingsRepository( $this->cipher ) )->has_accepted_test_email() );
		$this->assertStringNotContainsString( 'SG.synthetic_test_credential', json_encode( get_transient( 'scalyn_wizard_email_1' ) ) );
	}

	public function test_sendgrid_wizard_rejects_unreadable_key_before_verification(): void {
		$sendgrid = $this->configure_sendgrid();
		$container = Plugin::instance()->container();
		$container->set( SettingsRepository::class, static fn() => new SettingsRepository( new CredentialCipher( base64_encode( str_repeat( 'z', 32 ) ) ) ) );
		$this->post_step( 3 );
		$this->run_handle();
		$this->assertStringContainsString( 'step=3', (string) $this->get_redirect() );
		$this->assertSame( array( 'sendgrid' ), get_transient( 'scalyn_wizard_step3_errors_1' ) );
		$this->assertSame( array(), $sendgrid->last_validate_config );
	}

	public function test_sendgrid_unconfirmed_test_email_is_not_audited_as_failed(): void {
		$sendgrid = $this->configure_sendgrid();
		$sendgrid->send_result = new SendResult( false, 'sendgrid', null, null, 'Acceptance unconfirmed.', false, 'unknown', array(), true );
		$events = array();
		$GLOBALS['_test_wp_actions'][\Scalyn\MailRelay\Core\HookNames::AUDIT_EVENT] = static function( $event ) use ( &$events ): void { $events[] = $event->outcome; };
		$this->post_step( 5, array( 'test_recipient' => 'inbox@example.com' ) );
		$this->run_handle();
		$this->assertSame( array( 'started', 'unconfirmed' ), $events );
		$this->assertFalse( ( new SettingsRepository( $this->cipher ) )->has_accepted_test_email() );
	}

	// -------------------------------------------------------------------------
	// Step 2 — Provider selection
	// -------------------------------------------------------------------------

	public function test_step2_valid_selection_saves_provider_and_redirects_to_step3(): void {
		$this->post_step( 2, array( 'provider_id' => 'smtp' ) );

		$this->run_handle();

		$settings = new SettingsRepository( $this->cipher );
		$this->assertSame( 'smtp', $settings->get_active_provider_id() );
		$this->assertStringContainsString( 'step=3', (string) $this->get_redirect() );
	}

	public function test_step2_unregistered_provider_id_is_rejected(): void {
		$this->post_step( 2, array( 'provider_id' => 'nonexistent' ) );

		$this->run_handle();

		$settings = new SettingsRepository( $this->cipher );
		$this->assertSame( '', $settings->get_active_provider_id() );
		$this->assertStringContainsString( 'step=2', (string) $this->get_redirect() );
	}

	public function test_step2_empty_provider_id_is_rejected(): void {
		$this->post_step( 2, array( 'provider_id' => '' ) );

		$this->run_handle();

		$settings = new SettingsRepository( $this->cipher );
		$this->assertSame( '', $settings->get_active_provider_id() );
		$this->assertStringContainsString( 'step=2', (string) $this->get_redirect() );
	}

	public function test_step2_missing_capability_dies(): void {
		$_POST = array(
			'wizard_step' => '2',
			'provider_id' => 'smtp',
		);
		// No capability granted.

		$this->expectException( RuntimeException::class );
		( new WizardController() )->handle();
	}

	public function test_step2_invalid_nonce_dies(): void {
		$this->post_step( 2, array( 'provider_id' => 'smtp' ) );
		$GLOBALS['_test_wp_nonce_valid'] = false;

		$this->expectException( RuntimeException::class );
		( new WizardController() )->handle();
	}

	// -------------------------------------------------------------------------
	// Step 2 — P2 Finding 1: SMTP progress preserved after Gmail round trip
	// -------------------------------------------------------------------------

	/**
	 * SMTP verified+accepted state is restored when Step 2 selects SMTP after a
	 * Gmail round trip with no Gmail-only wizard progress.
	 *
	 * FAILS on unpatched head: NamedConfigurations::select() overwrites the saved
	 * SMTP progress snapshot with the reset state from the Gmail→SMTP transition.
	 */
	public function test_step2_smtp_progress_preserved_after_gmail_round_trip_verified_accepted(): void {
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;

		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.com',
					'port'       => 587,
					'encryption' => 'tls',
					'from_email' => 'smtp@example.com',
					'from_name'  => 'P2 SMTP',
				),
			)
		);
		$settings->configure( 'import' );

		$smtp_id  = null;
		$smtp_rev = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( 'smtp' === $item['provider'] ) {
				$smtp_id  = $item['id'];
				$smtp_rev = $item['revision'];
				break;
			}
		}
		$this->assertNotNull( $smtp_id, 'Pre-condition: SMTP named configuration must be created.' );

		$settings->mark_provider_verified();
		$settings->mark_test_email_accepted();

		// Switch to Gmail (simulating a provider change without full OAuth).
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );

		// Re-select SMTP via the Step 2 handler (exactly one matching named config).
		$this->post_step( 2, array( 'provider_id' => 'smtp' ) );
		$this->run_handle();

		$this->assertStringContainsString( 'step=3', (string) $this->get_redirect() );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( 'smtp', $fresh->get_active_provider_id() );
		$this->assertSame( $smtp_id, $fresh->get_active_configuration_id(), 'SMTP configuration slot must be re-selected.' );
		$this->assertSame( $smtp_rev, $fresh->get_diagnostic_revision(), 'SMTP evidence revision must be unchanged.' );
		$this->assertTrue( $fresh->is_provider_verified(), 'FAILS on unpatched head: SMTP verified flag must be preserved after Gmail round trip.' );
		$this->assertTrue( $fresh->has_accepted_test_email(), 'FAILS on unpatched head: SMTP test-email acceptance must be preserved after Gmail round trip.' );
		$this->assertSame( 'smtp.example.com', $fresh->get_smtp_settings()['host'], 'SMTP host must survive the round trip.' );
	}

	/**
	 * SMTP unverified state is preserved when Step 2 selects SMTP after a Gmail round trip.
	 *
	 * Guard: an unverified SMTP slot must not be falsely inflated by the round trip.
	 */
	public function test_step2_smtp_unverified_state_preserved_after_gmail_round_trip(): void {
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;

		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.com',
					'port'       => 587,
					'encryption' => 'tls',
					'from_email' => 'smtp@example.com',
					'from_name'  => 'P2 SMTP',
				),
			)
		);
		$settings->configure( 'import' );

		// Do NOT mark verified — SMTP was never validated.
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );

		$this->post_step( 2, array( 'provider_id' => 'smtp' ) );
		$this->run_handle();

		$this->assertStringContainsString( 'step=3', (string) $this->get_redirect() );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( 'smtp', $fresh->get_active_provider_id() );
		$this->assertFalse( $fresh->is_provider_verified(), 'Guard: unverified SMTP must remain unverified after Gmail round trip.' );
		$this->assertFalse( $fresh->has_accepted_test_email(), 'Guard: unaccepted test email must remain unaccepted after Gmail round trip.' );
	}

	/**
	 * SMTP verified+accepted state is not contaminated by Gmail wizard progress when
	 * Step 2 selects SMTP after a Gmail round trip where Gmail was verified.
	 *
	 * FAILS on unpatched head: buggy snapshot from the Gmail→SMTP transition overwrites
	 * the saved SMTP progress with the reset unverified state.
	 */
	public function test_step2_smtp_progress_not_contaminated_by_gmail_verification(): void {
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;

		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.com',
					'port'       => 587,
					'encryption' => 'tls',
					'from_email' => 'smtp@example.com',
					'from_name'  => 'P2 SMTP',
				),
			)
		);
		$settings->configure( 'import' );
		$settings->mark_provider_verified();
		$settings->mark_test_email_accepted();

		// Switch to Gmail and earn Gmail-only wizard progress.
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->mark_provider_verified(); // Gmail-only: marks Gmail verified.

		// Re-select SMTP via Step 2.
		$this->post_step( 2, array( 'provider_id' => 'smtp' ) );
		$this->run_handle();

		$this->assertStringContainsString( 'step=3', (string) $this->get_redirect() );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( 'smtp', $fresh->get_active_provider_id() );
		$this->assertTrue( $fresh->is_provider_verified(), 'FAILS on unpatched head: prior SMTP verified flag must survive Gmail verification.' );
		$this->assertTrue( $fresh->has_accepted_test_email(), 'FAILS on unpatched head: prior SMTP acceptance must survive Gmail verification.' );
	}

	/**
	 * Unverified SMTP slot is not inflated by Gmail verification when Step 2 selects
	 * SMTP after a Gmail round trip where Gmail was verified.
	 *
	 * Guard: Gmail-only progress must not raise SMTP from unverified to verified.
	 */
	public function test_step2_smtp_unverified_not_inflated_by_gmail_verification(): void {
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;

		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.com',
					'port'       => 587,
					'encryption' => 'tls',
					'from_email' => 'smtp@example.com',
					'from_name'  => 'P2 SMTP',
				),
			)
		);
		$settings->configure( 'import' );
		// Do NOT mark verified.

		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->mark_provider_verified(); // Gmail-only.

		$this->post_step( 2, array( 'provider_id' => 'smtp' ) );
		$this->run_handle();

		$this->assertStringContainsString( 'step=3', (string) $this->get_redirect() );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( 'smtp', $fresh->get_active_provider_id() );
		$this->assertFalse( $fresh->is_provider_verified(), 'Guard: Gmail verification must not inflate unverified SMTP.' );
		$this->assertFalse( $fresh->has_accepted_test_email(), 'Guard: Gmail verification must not mark SMTP test email as accepted.' );
	}

	// -------------------------------------------------------------------------
	// Step 3 — SMTP configuration
	// -------------------------------------------------------------------------

	/**
	 * Returns a valid SMTP POST array for step 3 tests.
	 */
	private function valid_smtp_post(): array {
		return array(
			'host'       => 'smtp.example.com',
			'port'       => '587',
			'encryption' => 'tls',
			'username'   => 'user@example.com',
			'password'   => 'secret123',
			'from_name'  => 'Test Sender',
			'from_email' => 'from@example.com',
		);
	}

	public function test_step3_valid_config_is_saved_and_redirects_to_step4(): void {
		$this->post_step( 3, array( 'smtp' => $this->valid_smtp_post() ) );
		$this->provider->validation_result = new ValidationResult( true );

		$this->run_handle();

		$smtp = ( new SettingsRepository( $this->cipher ) )->get_smtp_config();
		$this->assertSame( 'smtp.example.com', $smtp['host'] );
		$this->assertStringContainsString( 'step=4', (string) $this->get_redirect() );
	}

	public function test_step3_invalid_config_stores_error_keys_and_redirects_to_step3(): void {
		$post = array_merge( $this->valid_smtp_post(), array( 'host' => '' ) );
		$this->post_step( 3, array( 'smtp' => $post ) );
		$this->provider->validation_result = new ValidationResult( false, array( 'host' => 'SMTP host is required.' ) );

		$this->run_handle();

		$this->assertStringContainsString( 'step=3', (string) $this->get_redirect() );
		$errors = get_transient( 'scalyn_wizard_step3_errors_1' );
		$this->assertIsArray( $errors );
		$this->assertContains( 'host', $errors );
	}

	public function test_step3_validation_errors_do_not_contain_credential_values(): void {
		$post = array_merge( $this->valid_smtp_post(), array( 'password' => '' ) );
		$this->post_step( 3, array( 'smtp' => $post ) );
		$this->provider->validation_result = new ValidationResult( false, array( 'password' => 'Password required.' ) );

		$this->run_handle();

		$errors = get_transient( 'scalyn_wizard_step3_errors_1' );
		// Only keys stored, never the error message values or config values.
		$this->assertSame( array( 'password' ), $errors );
	}

	public function test_step3_blank_password_uses_stored_password_for_validation(): void {
		// Pre-store a password.
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'smtp' => array( 'password' => 'stored-secret' ),
		);

		$smtp_post             = $this->valid_smtp_post();
		$smtp_post['password'] = ''; // Blank submitted password.
		$this->post_step( 3, array( 'smtp' => $smtp_post ) );

		$this->run_handle();

		// Validation was called with the stored password substituted, not blank.
		$this->assertSame( 'stored-secret', $this->provider->last_validate_config['password'] );
	}

	public function test_step3_password_not_present_in_stored_validation_error_transient(): void {
		$this->post_step( 3, array( 'smtp' => $this->valid_smtp_post() ) );
		$this->provider->validation_result = new ValidationResult( false, array( 'host' => 'Bad host.' ) );

		$this->run_handle();

		$errors = get_transient( 'scalyn_wizard_step3_errors_1' );
		// Stored transient must be an array of keys only, not an assoc of key => message.
		$this->assertIsArray( $errors );
		foreach ( $errors as $v ) {
			$this->assertIsString( $v );
			$this->assertStringNotContainsStringIgnoringCase( 'secret', $v );
			$this->assertStringNotContainsStringIgnoringCase( 'password', $v );
		}
	}

	public function test_step3_missing_capability_dies(): void {
		$_POST = array(
			'wizard_step' => '3',
			'smtp'        => $this->valid_smtp_post(),
		);
		$this->expectException( RuntimeException::class );
		( new WizardController() )->handle();
	}

	public function test_step3_invalid_nonce_dies(): void {
		$this->post_step( 3, array( 'smtp' => $this->valid_smtp_post() ) );
		$GLOBALS['_test_wp_nonce_valid'] = false;
		$this->expectException( RuntimeException::class );
		( new WizardController() )->handle();
	}

	public function test_step3_save_preserves_active_provider_set_by_step2(): void {
		// Pre-store provider.active as written by a prior Step 2 save.
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
		);

		$this->post_step( 3, array( 'smtp' => $this->valid_smtp_post() ) );
		$this->provider->validation_result = new ValidationResult( true );

		$this->run_handle();

		// A fresh repository constructed from the DB must still report 'smtp'.
		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame(
			'smtp',
			$fresh->get_active_provider_id(),
			'Step 3 save must not overwrite provider.active written during Step 2.'
		);
		$this->assertSame(
			'smtp.example.com',
			$fresh->get_smtp_config()['host'],
			'SMTP settings saved in Step 3 must also be readable from a fresh instance.'
		);
	}

	public function test_step3_blank_password_preserves_stored_password_and_provider_active(): void {
		// Pre-store both provider.active and an existing SMTP password.
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array( 'password' => 'already-stored-secret' ),
		);

		$smtp_post             = $this->valid_smtp_post();
		$smtp_post['password'] = ''; // Blank — must keep stored password.
		$this->post_step( 3, array( 'smtp' => $smtp_post ) );
		$this->provider->validation_result = new ValidationResult( true );

		$this->run_handle();

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame(
			'smtp',
			$fresh->get_active_provider_id(),
			'provider.active must survive a Step 3 save with a blank password field.'
		);
		$this->assertSame(
			'already-stored-secret',
			$fresh->get_smtp_config()['password'],
			'Stored password must be preserved when the submitted password field is blank.'
		);
	}

	// -------------------------------------------------------------------------
	// Step 4 — Connection test
	// -------------------------------------------------------------------------

	public function test_step4_calls_test_connection_not_send(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
		);
		$this->provider->connection_result                             = new ConnectionResult( true, 'Connected.' );
		$this->post_step( 4 );

		$this->run_handle();

		$this->assertFalse( $this->provider->send_called );
		$result = get_transient( 'scalyn_wizard_conn_1' );
		$this->assertTrue( $result['success'] );
	}

	public function test_step4_success_stored_in_transient(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
		);
		$this->provider->connection_result                             = new ConnectionResult( true, 'Successfully connected to the configured SMTP server.' );
		$this->post_step( 4 );

		$this->run_handle();

		$result = get_transient( 'scalyn_wizard_conn_1' );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertNotEmpty( $result['message'] );
	}

	public function test_step4_failure_stored_in_transient(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
		);
		$this->provider->connection_result                             = new ConnectionResult( false, 'Unable to connect to the SMTP server.' );
		$this->post_step( 4 );

		$this->run_handle();

		$result = get_transient( 'scalyn_wizard_conn_1' );
		$this->assertFalse( $result['success'] );
	}

	public function test_step4_transient_contains_no_credentials(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array( 'password' => 'super-secret-password' ),
		);
		$this->provider->connection_result                             = new ConnectionResult( true, 'OK.' );
		$this->post_step( 4 );

		$this->run_handle();

		$result  = get_transient( 'scalyn_wizard_conn_1' );
		$encoded = json_encode( $result );
		$this->assertStringNotContainsString( 'super-secret-password', (string) $encoded );
		$this->assertArrayNotHasKey( 'password', $result );
		$this->assertArrayNotHasKey( 'config', $result );
	}

	public function test_step4_redirects_to_step4(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
		);
		$this->post_step( 4 );

		$this->run_handle();

		$this->assertStringContainsString( 'step=4', (string) $this->get_redirect() );
	}

	public function test_step4_no_provider_configured_stores_failure(): void {
		// No active provider in settings.
		$this->post_step( 4 );

		$this->run_handle();

		$result = get_transient( 'scalyn_wizard_conn_1' );
		$this->assertFalse( $result['success'] );
	}

	public function test_step4_missing_capability_dies(): void {
		$_POST = array( 'wizard_step' => '4' );
		$this->expectException( RuntimeException::class );
		( new WizardController() )->handle();
	}

	public function test_step4_invalid_nonce_dies(): void {
		$this->post_step( 4 );
		$GLOBALS['_test_wp_nonce_valid'] = false;
		$this->expectException( RuntimeException::class );
		( new WizardController() )->handle();
	}

	// -------------------------------------------------------------------------
	// Step 5 — Test email
	// -------------------------------------------------------------------------

	/**
	 * Regression guard: WizardPage clamps navigation to step 4 until the
	 * provider is verified, so a successful connection test must persist the
	 * verified flag or the wizard can never reach step 5.
	 */
	public function test_step4_success_marks_provider_verified(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
		);
		$this->provider->connection_result                             = new ConnectionResult( true, 'Connected.' );
		$this->post_step( 4 );

		$this->run_handle();

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertTrue( $fresh->is_provider_verified() );
		$this->assertFalse( $fresh->has_accepted_test_email(), 'A connection test must not complete the test-email step.' );
		$this->assertNotNull( $fresh->get_provider_verified_at() );
		$this->assertSame( 'smtp', $fresh->get_active_provider_id(), 'Marking verified must not clobber the active provider.' );
	}

	public function test_step4_failure_does_not_mark_provider_verified(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
		);
		$this->provider->connection_result                             = new ConnectionResult( false, 'Unable to connect to the SMTP server.' );
		$this->post_step( 4 );

		$this->run_handle();

		$this->assertFalse( ( new SettingsRepository( $this->cipher ) )->is_provider_verified() );
	}

	public function test_step5_invalid_recipient_stores_failure_and_redirects(): void {
		$this->post_step( 5, array( 'test_recipient' => 'not-an-email' ) );

		$this->run_handle();

		$result = get_transient( 'scalyn_wizard_email_1' );
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'step=5', (string) $this->get_redirect() );
	}

	public function test_step5_dispatches_via_mail_dispatcher(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array(
				'from_email' => 'from@example.com',
				'from_name'  => 'Test',
			),
		);
		$this->provider->send_result                                   = new SendResult( true, 'smtp', null, null, 'Message accepted by the configured SMTP server.', false );

		$this->post_step( 5, array( 'test_recipient' => 'recipient@example.com' ) );

		$this->run_handle();

		$this->assertTrue( $this->provider->send_called );
		$this->assertNotNull( $this->provider->last_sent_message );
		$this->assertInstanceOf( MailMessage::class, $this->provider->last_sent_message );
		$this->assertSame( array( 'recipient@example.com' ), $this->provider->last_sent_message->to );
	}

	public function test_step5_success_message_does_not_contain_delivered(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array( 'from_email' => 'from@example.com' ),
		);
		$this->provider->send_result                                   = new SendResult( true, 'smtp', null, null, 'Message accepted by the configured SMTP server.', false );

		$this->post_step( 5, array( 'test_recipient' => 'recipient@example.com' ) );
		$this->run_handle();

		$result = get_transient( 'scalyn_wizard_email_1' );
		$this->assertStringNotContainsStringIgnoringCase( 'delivered', $result['message'] );
		$this->assertStringContainsString( 'does not confirm recipient delivery or SPF/DKIM authentication', $result['message'] );
		$this->assertStringContainsString( 'bounce reports', $result['message'] );
	}

	public function test_step5_failure_result_is_normalized(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array( 'from_email' => 'from@example.com' ),
		);
		$this->provider->send_result                                   = new SendResult( false, 'smtp', null, null, 'SMTP transport failed.', false, 'network' );

		$this->post_step( 5, array( 'test_recipient' => 'recipient@example.com' ) );
		$this->run_handle();

		$result = get_transient( 'scalyn_wizard_email_1' );
		$this->assertFalse( $result['success'] );
		// Must not contain raw credentials or PHPMailer internals.
		$this->assertStringNotContainsStringIgnoringCase( 'password', $result['message'] );
	}

	public function test_step5_mail_message_constructed_with_valid_fields(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array(
				'from_email' => 'from@example.com',
				'from_name'  => 'Sender Name',
			),
		);
		$this->provider->send_result                                   = new SendResult( true, 'smtp' );

		$this->post_step( 5, array( 'test_recipient' => 'to@example.com' ) );
		$this->run_handle();

		$msg = $this->provider->last_sent_message;
		$this->assertNotNull( $msg );
		$this->assertNotEmpty( $msg->uuid );
		$this->assertStringContainsString( 'from@example.com', $msg->from );
		$this->assertSame( array( 'to@example.com' ), $msg->to );
		$this->assertNotEmpty( $msg->subject );
		$this->assertSame( 'text/html', $msg->content_type );
	}

	public function test_step5_redirects_to_step5(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array( 'from_email' => 'from@example.com' ),
		);
		$this->provider->send_result                                   = new SendResult( true, 'smtp' );

		$this->post_step( 5, array( 'test_recipient' => 'to@example.com' ) );
		$this->run_handle();

		$this->assertStringContainsString( 'step=5', (string) $this->get_redirect() );
	}

	public function test_step5_missing_capability_dies(): void {
		$_POST = array(
			'wizard_step'    => '5',
			'test_recipient' => 'to@example.com',
		);
		$this->expectException( RuntimeException::class );
		( new WizardController() )->handle();
	}

	public function test_step5_invalid_nonce_dies(): void {
		$this->post_step( 5, array( 'test_recipient' => 'to@example.com' ) );
		$GLOBALS['_test_wp_nonce_valid'] = false;
		$this->expectException( RuntimeException::class );
		( new WizardController() )->handle();
	}

	public function test_step5_success_result_stored_in_transient(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array( 'from_email' => 'from@example.com' ),
		);
		$this->provider->send_result                                   = new SendResult( true, 'smtp' );

		$this->post_step( 5, array( 'test_recipient' => 'to@example.com' ) );
		$this->run_handle();

		$result = get_transient( 'scalyn_wizard_email_1' );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertNotEmpty( $result['message'] );
	}

	public function test_step5_success_marks_provider_verified(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array( 'from_email' => 'from@example.com' ),
		);
		$this->provider->send_result                                   = new SendResult( true, 'smtp' );

		$this->post_step( 5, array( 'test_recipient' => 'to@example.com' ) );
		$this->run_handle();

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertTrue( $fresh->is_provider_verified() );
		$this->assertTrue( $fresh->has_accepted_test_email() );
		$this->assertSame( 'from@example.com', $fresh->get_smtp_config()['from_email'], 'Marking verified must not clobber SMTP settings.' );
	}

	public function test_step5_failure_does_not_mark_provider_verified(): void {
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array( 'from_email' => 'from@example.com' ),
		);
		$this->provider->send_result                                   = new SendResult( false, 'smtp', null, null, 'SMTP transport failed.', false, 'network' );

		$this->post_step( 5, array( 'test_recipient' => 'to@example.com' ) );
		$this->run_handle();

		$this->assertFalse( ( new SettingsRepository( $this->cipher ) )->is_provider_verified() );
		$this->assertFalse( ( new SettingsRepository( $this->cipher ) )->has_accepted_test_email() );
	}

	// -------------------------------------------------------------------------
	// Step 3 — Windows credential storage error (F-10 mitigation)
	// -------------------------------------------------------------------------

	/**
	 * On Windows without SCALYN_MAIL_RELAY_ENCRYPTION_KEY, a save() exception
	 * must surface an actionable message directing the administrator to define
	 * the key in wp-config.php. Settings must not be changed.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_step3_simulated_windows_save_exception_without_configured_key_shows_actionable_error(): void {
		// Test-process namespace constants simulate Windows branches, not Windows filesystem acceptance.
		require __DIR__ . '/../fixtures/windows-platform.php';
		$this->assertFalse( \Scalyn\MailRelay\Core\function_exists( 'posix_geteuid' ) );
		// v2 path: CredentialCipher with no encoded_key and no SCALYN_MAIL_RELAY_ENCRYPTION_KEY
		// → LocalCredentialKeyStore::initialize_for_write() → can_initialize() returns false on
		// Windows (effective_owner() has no Windows branch) → fail() throws RuntimeException.
		$container = Plugin::instance()->container();
		$store = new \Scalyn\MailRelay\Core\LocalCredentialKeyStore( __DIR__ );
		$this->assertFalse( $store->can_initialize() );
		$container->set( SettingsRepository::class, static fn() => new SettingsRepository( new CredentialCipher( null, $store ) ) );
		$before = array( 'smtp' => array( 'host' => 'unchanged.example.test' ) );
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $before;

		$this->post_step( 3, array( 'smtp' => $this->valid_smtp_post() ) );

		try {
			( new WizardController() )->handle();
			$this->fail( 'Expected wp_die with Windows actionable error.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Windows', constant( 'Scalyn\\MailRelay\\Admin\\PHP_OS_FAMILY' ) );
			$this->assertFalse( defined( 'SCALYN_MAIL_RELAY_ENCRYPTION_KEY' ) );
			$this->assertStringContainsString( 'SCALYN_MAIL_RELAY_ENCRYPTION_KEY', $error->getMessage() );
			$this->assertStringContainsString( 'wp-config.php', $error->getMessage() );
			$this->assertStringContainsString( 'Windows', $error->getMessage() );
			foreach ( array( 'base64-encoded 32-byte random key', 'once offline', 'literal', 'before wp-settings.php', 'OpenSSL', 'separate protected backup', 'Never regenerate', 'https://github.com/scalyn-invited/scalyn-mail-relay/blob/develop/README.md#windows-external-credential-key' ) as $guidance ) {
				$this->assertStringContainsString( $guidance, $error->getMessage() );
			}
			$this->assertStringNotContainsString( 'secret123', $error->getMessage() );
			$this->assertStringNotContainsString( 'user@example.com', $error->getMessage() );
			$this->assertSame( $before, get_option( SettingsRepository::OPTION_KEY ) );
			$this->assertFalse( $this->provider->send_called );
			$this->assertNull( $this->get_redirect() );
			$this->assertStringNotContainsString( 'Check server encryption', $error->getMessage() );
		}
	}

	/** Synthetic configured external key: Windows branches do not prevent protected saves. */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_step3_simulated_windows_with_configured_synthetic_key_saves_without_sending(): void {
		require __DIR__ . '/../fixtures/windows-platform.php';
		define( 'SCALYN_MAIL_RELAY_ENCRYPTION_KEY', base64_encode( str_repeat( 'x', 32 ) ) );
		Plugin::instance()->container()->set( SettingsRepository::class, static fn() => new SettingsRepository( new CredentialCipher() ) );
		$this->post_step( 3, array( 'smtp' => $this->valid_smtp_post() ) );

		$this->run_handle();

		$persisted = get_option( SettingsRepository::OPTION_KEY );
		$this->assertStringStartsWith( 'v1:', $persisted['smtp']['credentials_cipher'] );
		$this->assertStringNotContainsString( 'secret123', json_encode( $persisted ) );
		$this->assertSame( 'secret123', ( new SettingsRepository( new CredentialCipher() ) )->get_smtp_config()['password'] );
		$this->assertStringContainsString( 'step=4', (string) $this->get_redirect() );
		$this->assertFalse( $this->provider->send_called );
		$this->assertSame( array(), $this->provider->last_connection_config );
	}

	/**
	 * On Windows without SCALYN_MAIL_RELAY_ENCRYPTION_KEY, a RuntimeException
	 * that is NOT the credential-storage failure must still show the generic
	 * error. A write-lock collision causes persist() to throw its own
	 * RuntimeException; the narrowed condition must not fire Windows guidance.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_step3_non_credential_storage_exception_shows_generic_error_on_simulated_windows(): void {
		// Platform branches are simulated; save() and its write lock are real.
		require __DIR__ . '/../fixtures/windows-platform.php';
		$before = array( 'smtp' => array( 'host' => 'unchanged.example.test' ) );
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $before;
		// Pre-set the write lock so add_option() returns false → persist() throws
		// "Settings are being updated." — a RuntimeException whose message does NOT
		// contain "Secure credential storage is unavailable".
		// The setUp() v1 cipher is used: sanitize() succeeds so persist() is reached.
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY . '_write_lock' ] = 'taken';

		$this->post_step( 3, array( 'smtp' => $this->valid_smtp_post() ) );

		try {
			( new WizardController() )->handle();
			$this->fail( 'Expected wp_die with generic error.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Windows', constant( 'Scalyn\\MailRelay\\Admin\\PHP_OS_FAMILY' ) );
			$this->assertFalse( defined( 'SCALYN_MAIL_RELAY_ENCRYPTION_KEY' ) );
			$this->assertStringContainsString( 'Check server encryption', $error->getMessage() );
			$this->assertStringNotContainsString( 'SCALYN_MAIL_RELAY_ENCRYPTION_KEY', $error->getMessage() );
			$this->assertStringNotContainsString( 'secret123', $error->getMessage() );
			$this->assertSame( $before, get_option( SettingsRepository::OPTION_KEY ) );
			$this->assertSame( 'taken', get_option( SettingsRepository::OPTION_KEY . '_write_lock' ) );
			$this->assertFalse( $this->provider->send_called );
			$this->assertNull( $this->get_redirect() );
		}
	}
}
