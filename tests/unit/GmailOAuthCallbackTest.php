<?php
/**
 * Unit tests for AdminMenu::handle_providers_load() — Gmail OAuth callback handling.
 *
 * Tests the guard/validation paths that run before Plugin::instance() is ever
 * reached: method gate, parameter presence, capability check, error-param branch,
 * single-use state token, state mismatch, and missing authorization code.
 *
 * The token-exchange success path (first-time flow) is also covered here using
 * a booted plugin container with a known-key cipher injected into the container.
 *
 * @package ScalynMailRelay
 */

/**
 * Namespace-scoped HTTP stubs for OAuthClient used by the first-time callback tests.
 *
 * Declared with function_exists guards so the stubs coexist when the full suite
 * runs GmailSettingsTest (which declares the same stubs) in the same process.
 * Both files share the same $GLOBALS keys so either test file can configure responses.
 */
namespace Scalyn\MailRelay\Providers\Gmail {

	if ( ! function_exists( 'Scalyn\MailRelay\Providers\Gmail\wp_safe_remote_post' ) ) {
		function wp_safe_remote_post( string $url, array $args ): mixed {
			$GLOBALS['_test_gmail_oauth_http_calls'][] = array( 'url' => $url, 'args' => $args );
			// Side-effect hook: lets tests simulate concurrent credential changes that occur
			// DURING the HTTP exchange (between the HTTP call and save_gmail_tokens() write).
			if ( isset( $GLOBALS['_test_gmail_oauth_http_side_effect'] ) && is_callable( $GLOBALS['_test_gmail_oauth_http_side_effect'] ) ) {
				call_user_func( $GLOBALS['_test_gmail_oauth_http_side_effect'] );
				unset( $GLOBALS['_test_gmail_oauth_http_side_effect'] );
			}
			$r = $GLOBALS['_test_gmail_oauth_http_response'] ?? null;
			if ( $r instanceof \Throwable ) {
				throw $r;
			}
			return $r ?? array(
				'response' => array( 'code' => 200 ),
				'body'     => '{"access_token":"ya29.synthetic_access","refresh_token":"1//synthetic_refresh","expires_in":3600}',
			);
		}
	}

	if ( ! function_exists( 'Scalyn\MailRelay\Providers\Gmail\wp_remote_retrieve_response_code' ) ) {
		function wp_remote_retrieve_response_code( mixed $response ): int {
			return (int) ( $response['response']['code'] ?? 0 );
		}
	}

	if ( ! function_exists( 'Scalyn\MailRelay\Providers\Gmail\wp_remote_retrieve_body' ) ) {
		function wp_remote_retrieve_body( mixed $response ): string {
			return (string) ( $response['body'] ?? '' );
		}
	}

	if ( ! function_exists( 'Scalyn\MailRelay\Providers\Gmail\is_wp_error' ) ) {
		function is_wp_error( mixed $value ): bool {
			return $value instanceof \WP_Error;
		}
	}
}

namespace {

use PHPUnit\Framework\TestCase;
use Scalyn\MailRelay\Admin\AdminMenu;
use Scalyn\MailRelay\Core\Capabilities;
use Scalyn\MailRelay\Core\CredentialCipher;
use Scalyn\MailRelay\Core\Plugin;
use Scalyn\MailRelay\Core\SettingsRepository;

final class GmailOAuthCallbackTest extends TestCase {

	private const USER_ID = 1;

	/**
	 * Grant nonce pre-seeded by boot_with_gmail_client(). Tests that need a successful
	 * callback flow must have this nonce in their state transient (set_valid_oauth_state()
	 * includes it automatically).
	 */
	private const BOOT_NONCE = 'boot_test_grant_nonce_01';

	protected function setUp(): void {
		$GLOBALS['_test_current_user_can'] = array( Capabilities::MANAGE_MAIL => true );
		$GLOBALS['_test_wp_transients']    = array();
		$GLOBALS['_test_wp_redirect']      = null;
		$GLOBALS['_test_current_user_id']  = self::USER_ID;
		$_SERVER['REQUEST_METHOD']         = 'GET';
		$_GET                              = array();
	}

	protected function tearDown(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array();
		( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
		unset( $GLOBALS['wpdb'], $GLOBALS['_test_gmail_oauth_http_calls'], $GLOBALS['_test_gmail_oauth_http_response'] );
	}

	// -------------------------------------------------------------------------
	// Method gate — returns silently on POST
	// -------------------------------------------------------------------------

	public function test_does_nothing_on_post(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['code']              = 'auth_code';
		$_GET['state']             = 'state_val';

		( new AdminMenu() )->handle_providers_load();

		$this->assertNull( $GLOBALS['_test_wp_redirect'] );
	}

	// -------------------------------------------------------------------------
	// Parameter presence gate
	// -------------------------------------------------------------------------

	public function test_does_nothing_without_code_or_error_param(): void {
		$_GET['state'] = 'some_state';
		// 'code' and 'error' absent.

		( new AdminMenu() )->handle_providers_load();

		$this->assertNull( $GLOBALS['_test_wp_redirect'] );
	}

	public function test_does_nothing_without_state_param(): void {
		$_GET['code'] = 'auth_code';
		// 'state' absent.

		( new AdminMenu() )->handle_providers_load();

		$this->assertNull( $GLOBALS['_test_wp_redirect'] );
	}

	// -------------------------------------------------------------------------
	// Capability gate
	// -------------------------------------------------------------------------

	public function test_does_nothing_without_manage_mail_capability(): void {
		$GLOBALS['_test_current_user_can'] = array();
		$_GET['code']                      = 'auth_code';
		$_GET['state']                     = 'state_val';

		( new AdminMenu() )->handle_providers_load();

		$this->assertNull( $GLOBALS['_test_wp_redirect'] );
	}

	// -------------------------------------------------------------------------
	// Error param — access_denied
	// -------------------------------------------------------------------------

	public function test_error_access_denied_sets_denied_message(): void {
		$_GET['error'] = 'access_denied';
		$_GET['state'] = 'state_val';

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after access_denied.' );
		} catch ( WpRedirectException $e ) {
			$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
			$this->assertIsArray( $result );
			$this->assertFalse( $result['success'] );
			$this->assertStringContainsString( 'denied', strtolower( $result['message'] ) );
		}
	}

	public function test_error_access_denied_redirects_to_providers_page(): void {
		$_GET['error'] = 'access_denied';
		$_GET['state'] = 'state_val';

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		$this->assertStringContainsString( 'scalyn-mail-relay-providers', $GLOBALS['_test_wp_redirect'] ?? '' );
	}

	// -------------------------------------------------------------------------
	// Error param — generic server error
	// -------------------------------------------------------------------------

	public function test_generic_error_param_sets_failure_result(): void {
		$_GET['error'] = 'server_error';
		$_GET['state'] = 'state_val';

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after server_error.' );
		} catch ( WpRedirectException $e ) {
			$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
			$this->assertIsArray( $result );
			$this->assertFalse( $result['success'] );
		}
	}

	public function test_generic_error_message_differs_from_access_denied_message(): void {
		$_GET['error'] = 'access_denied';
		$_GET['state'] = 'state_val';
		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}
		$denied_message = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ]['message'] ?? '';

		$GLOBALS['_test_wp_transients'] = array();
		$_GET['error'] = 'server_error';
		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}
		$error_message = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ]['message'] ?? '';

		$this->assertNotSame( $denied_message, $error_message );
	}

	// -------------------------------------------------------------------------
	// State transient is single-use
	// -------------------------------------------------------------------------

	public function test_state_transient_deleted_after_error_param(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 's', 'verifier' => 'v' );
		$_GET['error']                             = 'access_denied';
		$_GET['state']                             = 's';

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		$this->assertArrayNotHasKey( $key, $GLOBALS['_test_wp_transients'] );
	}

	// -------------------------------------------------------------------------
	// State validation — missing transient (expired / never started)
	// -------------------------------------------------------------------------

	public function test_missing_state_transient_redirects_with_invalid_state_message(): void {
		// $GLOBALS['_test_wp_transients'] is empty — no flow was initiated.
		$_GET['code']  = 'some_code';
		$_GET['state'] = 'some_state';

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after missing transient.' );
		} catch ( WpRedirectException $e ) {
			$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
			$this->assertIsArray( $result );
			$this->assertFalse( $result['success'] );
			$this->assertStringContainsString( 'state', strtolower( $result['message'] ) );
		}
	}

	public function test_missing_transient_still_redirects_to_providers_page(): void {
		$_GET['code']  = 'some_code';
		$_GET['state'] = 'some_state';

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		$this->assertStringContainsString( 'scalyn-mail-relay-providers', $GLOBALS['_test_wp_redirect'] ?? '' );
	}

	// -------------------------------------------------------------------------
	// State validation — state mismatch (tampered / CSRF attempt)
	// -------------------------------------------------------------------------

	public function test_state_mismatch_redirects_with_failure_result(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 'correct_state', 'verifier' => 'pkce_v' );
		$_GET['code']                              = 'auth_code';
		$_GET['state']                             = 'tampered_state'; // Differs from stored.

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after state mismatch.' );
		} catch ( WpRedirectException $e ) {
			$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
			$this->assertIsArray( $result );
			$this->assertFalse( $result['success'] );
		}
	}

	public function test_state_mismatch_does_not_consume_pending_transient(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 'stored_state', 'verifier' => 'v' );
		$_GET['code']                              = 'auth_code';
		$_GET['state']                             = 'different_state';

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		// The original pending flow transient must NOT be consumed on a state mismatch.
		$this->assertArrayHasKey( $key, $GLOBALS['_test_wp_transients'] );
	}

	// -------------------------------------------------------------------------
	// Missing authorization code (state validates, code absent)
	// -------------------------------------------------------------------------

	public function test_empty_code_after_valid_state_sets_failure_result(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 'valid_state', 'verifier' => 'pkce_v' );
		$_GET['code']                              = ''; // isset() returns true, value is empty.
		$_GET['state']                             = 'valid_state';

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after empty code.' );
		} catch ( WpRedirectException $e ) {
			$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
			$this->assertIsArray( $result );
			$this->assertFalse( $result['success'] );
		}
	}

	public function test_empty_code_still_redirects_to_providers_page(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 'valid_state', 'verifier' => 'pkce_v' );
		$_GET['code']                              = '';
		$_GET['state']                             = 'valid_state';

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		$this->assertStringContainsString( 'scalyn-mail-relay-providers', $GLOBALS['_test_wp_redirect'] ?? '' );
	}

	// -------------------------------------------------------------------------
	// Result transient is keyed by current user ID
	// -------------------------------------------------------------------------

	public function test_result_transient_uses_current_user_id(): void {
		$GLOBALS['_test_current_user_id'] = 42;
		$_GET['error']                    = 'access_denied';
		$_GET['state']                    = 'state_val';

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		$this->assertArrayHasKey( 'scalyn_gmail_oauth_result_42', $GLOBALS['_test_wp_transients'] );
		$this->assertArrayNotHasKey( 'scalyn_gmail_oauth_result_1', $GLOBALS['_test_wp_transients'] );
	}

	// -------------------------------------------------------------------------
	// Security — result message must not expose received state or code values
	// -------------------------------------------------------------------------

	public function test_state_mismatch_message_does_not_contain_received_state(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 'stored_state', 'verifier' => 'v' );
		$_GET['code']                              = 'sensitive_auth_code';
		$_GET['state']                             = 'attacker_controlled_state';

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		$message = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ]['message'] ?? '';
		$this->assertStringNotContainsString( 'attacker_controlled_state', $message );
		$this->assertStringNotContainsString( 'sensitive_auth_code', $message );
	}

	// -------------------------------------------------------------------------
	// First-time OAuth callback — no tokens stored yet (the fixed bug path)
	// -------------------------------------------------------------------------

	/**
	 * Boots a fresh plugin singleton and injects a known-key cipher + pre-seeded settings.
	 *
	 * @return array{cipher: CredentialCipher, settings: SettingsRepository}
	 */
	private function boot_with_gmail_client( bool $include_secret = true ): array {
		$GLOBALS['_test_wp_options']               = array();
		$GLOBALS['_test_wp_added_actions']         = array();
		$GLOBALS['_test_wp_actions']               = array();
		$GLOBALS['_test_wp_option_write_failures'] = array();
		$GLOBALS['_test_wp_filters']               = array();
		$GLOBALS['wpdb']                           = new WpdbStub();

		( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );

		$cipher = new CredentialCipher( base64_encode( str_repeat( 'k', 32 ) ) );

		// Pre-seed the options store with Gmail client credentials but no tokens.
		$secret_cipher = $include_secret ? $cipher->encrypt( 'GOCSPx-synthetic_test_secret_ok', 'gmail-secret' ) : '';
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'gmail' => array(
				'client_id'      => '1234567890-syntheticabc.apps.googleusercontent.com',
				'secret_cipher'  => $secret_cipher,
				'access_cipher'  => '',  // No tokens yet — first-time flow.
				'refresh_cipher' => '',
				'expires_at'     => 0,
				'grant_nonce'    => self::BOOT_NONCE,
				'from_email'     => '',
				'from_name'      => '',
			),
		);

		Plugin::instance()->boot();

		// Override container resolved cache (boot() eagerly resolves CredentialCipher and
		// SettingsRepository via the WordPressMailBridge chain, so set() alone is not enough —
		// we must also replace the already-cached instances in Container::$resolved).
		$container = Plugin::instance()->container();
		$settings  = new SettingsRepository( $cipher );
		$resolved  = ( new \ReflectionProperty( \Scalyn\MailRelay\Core\Container::class, 'resolved' ) )->getValue( $container );
		$resolved[ CredentialCipher::class ]   = $cipher;
		$resolved[ SettingsRepository::class ] = $settings;
		( new \ReflectionProperty( \Scalyn\MailRelay\Core\Container::class, 'resolved' ) )->setValue( $container, $resolved );

		return array( 'cipher' => $cipher, 'settings' => $settings );
	}

	/**
	 * Sets up the OAuth state transient and $_GET parameters for a successful callback.
	 *
	 * Always stores self::BOOT_NONCE so the nonce gate in the callback passes for
	 * tests that use boot_with_gmail_client() (which seeds the same nonce).
	 */
	private function set_valid_oauth_state( string $state = 'valid_state', string $code = 'auth_code_123', string $verifier = 'pkce_verifier' ): void {
		$key                                     = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ] = array( 'state' => $state, 'verifier' => $verifier, 'nonce' => self::BOOT_NONCE );
		$_GET['code']                            = $code;
		$_GET['state']                           = $state;
	}

	public function test_first_time_callback_success(): void {
		$this->boot_with_gmail_client();
		$this->set_valid_oauth_state();

		// Stub OAuthClient HTTP call to return synthetic tokens.
		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'access_token'  => 'ya29.synthetic_access',
				'refresh_token' => '1//synthetic_refresh',
				'expires_in'    => 3600,
			) ),
		);

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after successful OAuth callback.' );
		} catch ( WpRedirectException $e ) {}

		// The result transient must report success.
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'], 'Expected success=true on first-time callback.' );

		// exchange_code must have been called (one HTTP request to Google token endpoint).
		$this->assertCount( 1, $GLOBALS['_test_gmail_oauth_http_calls'] );

		// Active provider must not have been changed by the callback.
		$saved = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$this->assertNotSame( 'gmail', $saved['provider']['active'] ?? '' );
	}

	public function test_first_time_callback_missing_secret(): void {
		// Boot without storing a secret_cipher.
		$this->boot_with_gmail_client( false );
		$this->set_valid_oauth_state();

		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = null;

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException when secret is missing.' );
		} catch ( WpRedirectException $e ) {}

		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'Expected success=false when no secret is saved.' );

		// exchange_code must NOT have been called.
		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'] );
	}

	public function test_first_time_callback_unreadable_secret(): void {
		// Boot with client credentials in place.
		$this->boot_with_gmail_client();
		$this->set_valid_oauth_state();

		// Corrupt the secret_cipher so decryption throws.
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail']['secret_cipher'] = 'v1:AAAAAAAAAAAAAAAAAAAAAA==';

		// Re-create the SettingsRepository from the now-corrupted options and replace in resolved cache.
		$cipher   = new CredentialCipher( base64_encode( str_repeat( 'k', 32 ) ) );
		$settings = new SettingsRepository( $cipher );
		$container = Plugin::instance()->container();
		$resolved  = ( new \ReflectionProperty( \Scalyn\MailRelay\Core\Container::class, 'resolved' ) )->getValue( $container );
		$resolved[ SettingsRepository::class ] = $settings;
		( new \ReflectionProperty( \Scalyn\MailRelay\Core\Container::class, 'resolved' ) )->setValue( $container, $resolved );

		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = null;

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException when secret cannot be decrypted.' );
		} catch ( WpRedirectException $e ) {}

		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'Expected success=false when secret cipher is unreadable.' );

		// exchange_code must NOT have been called.
		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'] );
	}

	// -------------------------------------------------------------------------
	// Finding 6 — Callback does not report success on failed token save
	// -------------------------------------------------------------------------

	public function test_callback_does_not_report_connection_on_failed_token_save(): void {
		$this->boot_with_gmail_client();
		$this->set_valid_oauth_state();

		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'access_token'  => 'ya29.synthetic_access',
				'refresh_token' => '1//synthetic_refresh',
				'expires_in'    => 3600,
			) ),
		);
		// Force token save to fail.
		$GLOBALS['_test_wp_option_write_failures'][ SettingsRepository::OPTION_KEY ] = true;

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after callback.' );
		} catch ( WpRedirectException $e ) {}

		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'Expected success=false when token save fails.' );
	}

	// -------------------------------------------------------------------------
	// Finding 7 — Provider lock prevents token exchange in callback
	// -------------------------------------------------------------------------

	public function test_provider_lock_prevents_token_exchange_in_callback(): void {
		// Boot plugin with known nonce so the nonce gate passes, letting the provider
		// lock check be what actually fires.
		$this->boot_with_gmail_client();
		$this->set_valid_oauth_state( 'lock_valid_state', 'auth_code_lock_valid', 'verifier_lock_valid' );

		// Lock providers.
		$GLOBALS['_test_wp_options'][ \Scalyn\MailRelay\Agency\AgencyRepository::OPTION ] = array(
			'managed'   => true,
			'smtp'      => true,
			'providers' => true,
			'critical'  => true,
		);
		// User does NOT have manage_options or MANAGE_AGENCY.
		$GLOBALS['_test_current_user_can'] = array( Capabilities::MANAGE_MAIL => true );

		$GLOBALS['_test_gmail_oauth_http_calls'] = array();

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after locked callback.' );
		} catch ( WpRedirectException $e ) {}

		// No exchange_code HTTP call must have been made.
		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'], 'Exchange code must not be called when providers are locked.' );
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'Expected failure when providers are locked.' );
	}

	public function test_provider_lock_during_consent_rejected_before_exchange(): void {
		$this->boot_with_gmail_client();
		$this->set_valid_oauth_state( 'lock_test_state', 'auth_code_lock', 'pkce_lock' );

		// Lock providers after boot.
		$GLOBALS['_test_wp_options'][ \Scalyn\MailRelay\Agency\AgencyRepository::OPTION ] = array(
			'managed'   => true,
			'smtp'      => true,
			'providers' => true,
			'critical'  => true,
		);
		$GLOBALS['_test_current_user_can'] = array( Capabilities::MANAGE_MAIL => true );
		$GLOBALS['_test_gmail_oauth_http_calls'] = array();

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after locked callback.' );
		} catch ( WpRedirectException $e ) {}

		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'], 'Exchange code must not be called when providers are locked.' );
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'] );
	}

	// -------------------------------------------------------------------------
	// Finding 9 — State transient consumption semantics
	// -------------------------------------------------------------------------

	public function test_state_mismatch_leaves_pending_flow_intact(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 'correct_state', 'verifier' => 'pkce_v' );
		$_GET['code']                              = 'auth_code';
		$_GET['state']                             = 'wrong_state'; // Mismatch.

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		// The original pending transient must still be present.
		$this->assertArrayHasKey( $key, $GLOBALS['_test_wp_transients'], 'State mismatch must not consume the pending flow transient.' );
		$this->assertSame( 'correct_state', $GLOBALS['_test_wp_transients'][ $key ]['state'] ?? '' );
	}

	public function test_error_param_still_consumes_transient(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 's', 'verifier' => 'v' );
		$_GET['error']                             = 'access_denied';
		$_GET['state']                             = 's';

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		$this->assertArrayNotHasKey( $key, $GLOBALS['_test_wp_transients'], 'Error param must consume the pending flow transient.' );
	}

	public function test_state_matched_then_consumed(): void {
		$this->boot_with_gmail_client();
		$state = 'match_state_123';
		$key   = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ] = array( 'state' => $state, 'verifier' => 'pkce_v' );
		$_GET['code']  = 'auth_code_matched';
		$_GET['state'] = $state;

		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'access_token'  => 'ya29.synthetic_access',
				'refresh_token' => '1//synthetic_refresh',
				'expires_in'    => 3600,
			) ),
		);

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		// The transient must have been consumed after a successful state match.
		$this->assertArrayNotHasKey( $key, $GLOBALS['_test_wp_transients'], 'Matched state must consume the transient.' );
	}

	// -------------------------------------------------------------------------
	// Finding 9 (additional) — error param with wrong state must not consume the
	// pending flow. A CSRF request with error=access_denied and a spoofed state
	// must leave the legitimate transient intact.
	// -------------------------------------------------------------------------

	public function test_error_param_with_wrong_state_does_not_consume_pending_transient(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 'correct_state', 'verifier' => 'v' );
		$_GET['error']                             = 'access_denied';
		$_GET['state']                             = 'spoofed_state'; // Does NOT match.

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		// The error path runs (failure result is set), but the transient must NOT be consumed
		// because the state didn't match — the legitimate pending flow must survive.
		$this->assertArrayHasKey( $key, $GLOBALS['_test_wp_transients'],
			'Error param with wrong state must not consume the pending flow transient.' );
		$this->assertSame( 'correct_state', $GLOBALS['_test_wp_transients'][ $key ]['state'] ?? '' );

		// The result transient must still report failure (the error path ran).
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'] );
	}

	public function test_error_param_with_correct_state_still_consumes_transient(): void {
		$key                                       = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]   = array( 'state' => 'correct_state', 'verifier' => 'v' );
		$_GET['error']                             = 'access_denied';
		$_GET['state']                             = 'correct_state'; // Matches.

		try {
			( new AdminMenu() )->handle_providers_load();
		} catch ( WpRedirectException $e ) {}

		// State matched → legitimate error return from Google → consume transient.
		$this->assertArrayNotHasKey( $key, $GLOBALS['_test_wp_transients'],
			'Error param with matching state must consume the transient (legitimate denial).' );
	}

	// -------------------------------------------------------------------------
	// Item 1 — Missing generation binding: unbound pending flows are rejected
	// -------------------------------------------------------------------------

	/**
	 * A state transient that carries no nonce (pre-nonce code path, upgrade scenario)
	 * must be rejected before any HTTP call is made to Google.
	 */
	public function test_callback_with_unbound_nonce_is_rejected(): void {
		// Boot plugin so the container is available for the nonce check.
		$this->boot_with_gmail_client();

		// Plant a state transient WITHOUT a nonce — simulates a pending flow started
		// by an older code version that did not store a generation nonce.
		$key                                     = 'scalyn_gmail_oauth_' . self::USER_ID;
		$GLOBALS['_test_wp_transients'][ $key ]  = array( 'state' => 'unbound_state', 'verifier' => 'pkce_v' );
		$_GET['code']                            = 'auth_code_unbound';
		$_GET['state']                           = 'unbound_state';

		$GLOBALS['_test_gmail_oauth_http_calls'] = array();

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException for unbound nonce.' );
		} catch ( WpRedirectException $e ) {}

		// Zero HTTP calls — rejected before exchange_code.
		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'],
			'Unbound pending flow must not reach exchange_code.' );

		// A failure result must be set.
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'Unbound flow must yield a failure result.' );
	}

	// -------------------------------------------------------------------------
	// Item 2 — Changes during HTTP: write-boundary guard in save_gmail_tokens()
	// -------------------------------------------------------------------------

	/**
	 * When another admin disconnects Gmail while the token exchange HTTP call is
	 * in-flight, the write-boundary guard in save_gmail_tokens() must abort the
	 * stale write, leave the account disconnected, and produce no success notice.
	 *
	 * The side-effect hook fires INSIDE the HTTP stub, simulating a concurrent
	 * admin action that occurs between the HTTP response arriving and the token
	 * save executing.
	 */
	public function test_callback_tokens_not_persisted_if_disconnect_occurs_during_exchange(): void {
		$ctx    = $this->boot_with_gmail_client();
		$cipher = $ctx['cipher'];

		$this->set_valid_oauth_state( 'state_disconnect_race', 'code_disconnect_race', 'verifier_disconnect_race' );

		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'access_token'  => 'ya29.race_disconnect_access',
				'refresh_token' => '1//race_disconnect_refresh',
				'expires_in'    => 3600,
			) ),
		);

		// Side effect: another admin disconnects Gmail DURING the HTTP call.
		// This runs inside wp_safe_remote_post() and rotates the grant_nonce.
		$GLOBALS['_test_gmail_oauth_http_side_effect'] = static function () use ( $cipher ): void {
			$GLOBALS['_test_current_user_id'] = 2; // Simulate Admin B.
			( new SettingsRepository( $cipher ) )->disconnect_gmail();
			$GLOBALS['_test_current_user_id'] = 1;
		};

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException.' );
		} catch ( WpRedirectException $e ) {}

		// The HTTP exchange was attempted (1 call to Google).
		$this->assertCount( 1, $GLOBALS['_test_gmail_oauth_http_calls'],
			'exchange_code must still have been called — the race guard fires at the write boundary.' );

		// No success notice — save_gmail_tokens() must have returned false due to nonce mismatch.
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'No success notice after a disconnect-during-exchange race.' );

		// The account must remain disconnected — tokens must NOT have been written.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'] ?? array();
		$this->assertSame( '', $raw['access_cipher'] ?? '',
			'access_cipher must be empty after a disconnect-during-exchange race.' );
		$this->assertSame( '', $raw['refresh_cipher'] ?? '',
			'refresh_cipher must be empty after a disconnect-during-exchange race.' );
	}

	public function test_callback_tokens_not_persisted_if_credential_replacement_occurs_during_exchange(): void {
		$ctx    = $this->boot_with_gmail_client();
		$cipher = $ctx['cipher'];

		$this->set_valid_oauth_state( 'state_cred_race', 'code_cred_race', 'verifier_cred_race' );

		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'access_token'  => 'ya29.race_cred_access',
				'refresh_token' => '1//race_cred_refresh',
				'expires_in'    => 3600,
			) ),
		);

		// Side effect: another admin replaces the credentials DURING the HTTP call.
		$GLOBALS['_test_gmail_oauth_http_side_effect'] = static function () use ( $cipher ): void {
			$GLOBALS['_test_current_user_id'] = 2;
			( new SettingsRepository( $cipher ) )->save_gmail_client(
				'1234567890-syntheticabc.apps.googleusercontent.com',
				'GOCSPx-synthetic_test_secret_ok',
				$cipher
			);
			$GLOBALS['_test_current_user_id'] = 1;
		};

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException.' );
		} catch ( WpRedirectException $e ) {}

		$this->assertCount( 1, $GLOBALS['_test_gmail_oauth_http_calls'],
			'exchange_code must still have been called — the race guard fires at the write boundary.' );

		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'No success notice after credential-replacement-during-exchange race.' );

		// The new credentials must still be intact (not overwritten by Admin A's exchange).
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'] ?? array();
		$this->assertSame( '', $raw['access_cipher'] ?? '',
			'No tokens must exist after a credential-replacement race (new credentials have no tokens yet).' );
	}

	/**
	 * A provider lock applied by an agency admin DURING the token-exchange HTTP call
	 * must prevent token storage.
	 *
	 * The lock check in save_gmail_tokens() reads the live AgencyRepository policy
	 * (not a cached value) so it detects the lock even though is_locked() already
	 * passed at the callback entry point.
	 */
	public function test_callback_tokens_not_persisted_if_provider_locked_during_exchange(): void {
		$this->boot_with_gmail_client();
		$this->set_valid_oauth_state( 'state_lock_mid', 'code_lock_mid', 'verifier_lock_mid' );

		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'access_token'  => 'ya29.lock_mid_access',
				'refresh_token' => '1//lock_mid_refresh',
				'expires_in'    => 3600,
			) ),
		);

		// Side effect: an agency admin applies a provider lock DURING the HTTP exchange.
		// The save_gmail_tokens() lock check reads the live option store and throws.
		$GLOBALS['_test_gmail_oauth_http_side_effect'] = static function (): void {
			$GLOBALS['_test_wp_options'][ \Scalyn\MailRelay\Agency\AgencyRepository::OPTION ] = array(
				'managed'   => true,
				'smtp'      => true,
				'providers' => true,
				'critical'  => true,
			);
			// Downgrade the acting user so the lock applies (non-manager, non-options user).
			$GLOBALS['_test_current_user_can'] = array( \Scalyn\MailRelay\Core\Capabilities::MANAGE_MAIL => true );
		};

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException.' );
		} catch ( WpRedirectException $e ) {}

		// The HTTP exchange was attempted (1 call to Google).
		$this->assertCount( 1, $GLOBALS['_test_gmail_oauth_http_calls'],
			'exchange_code must still have been called — the lock is detected at the write boundary.' );

		// No success notice — save_gmail_tokens() must have thrown due to provider lock.
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'No success notice when provider is locked during exchange.' );

		// No tokens must have been written.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'] ?? array();
		$this->assertSame( '', $raw['access_cipher'] ?? '',
			'access_cipher must be empty when provider lock fires during exchange.' );
	}

	public function test_callback_tokens_not_persisted_if_newer_grant_arrives_during_exchange(): void {
		$ctx    = $this->boot_with_gmail_client();
		$cipher = $ctx['cipher'];

		$this->set_valid_oauth_state( 'state_newgrant_race', 'code_newgrant_race', 'verifier_newgrant_race' );

		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'access_token'  => 'ya29.stale_admin_a_access',
				'refresh_token' => '1//stale_admin_a_refresh',
				'expires_in'    => 3600,
			) ),
		);

		// Side effect: another admin completes a newer grant DURING the HTTP call.
		$GLOBALS['_test_gmail_oauth_http_side_effect'] = static function () use ( $cipher ): void {
			$GLOBALS['_test_current_user_id'] = 2;
			( new SettingsRepository( $cipher ) )->save_gmail_tokens(
				'GOCSPx-synthetic_test_secret_ok',
				'ya29.newer_admin_b_access',
				'1//newer_admin_b_refresh',
				time() + 3600,
				$cipher
			);
			$GLOBALS['_test_current_user_id'] = 1;
		};

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException.' );
		} catch ( WpRedirectException $e ) {}

		$this->assertCount( 1, $GLOBALS['_test_gmail_oauth_http_calls'],
			'exchange_code must still have been called — the race guard fires at the write boundary.' );

		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'No success notice after newer-grant-during-exchange race.' );

		// Admin B's newer grant access token must still be in the store — not overwritten.
		$raw          = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'] ?? array();
		$stored_token = $cipher->decrypt( $raw['access_cipher'] ?? '', 'gmail-access' );
		$this->assertSame( 'ya29.newer_admin_b_access', $stored_token,
			'Admin B\'s newer access token must not be overwritten by Admin A\'s stale exchange.' );
	}

	/**
	 * Sets up the OAuth state transient WITH a grant nonce and $_GET parameters.
	 */
	private function set_valid_oauth_state_with_nonce( string $state, string $nonce, string $code = 'auth_code_123', string $verifier = 'pkce_verifier', int $uid = self::USER_ID ): void {
		$key                                     = 'scalyn_gmail_oauth_' . $uid;
		$GLOBALS['_test_wp_transients'][ $key ]  = array( 'state' => $state, 'verifier' => $verifier, 'nonce' => $nonce );
		$_GET['code']                            = $code;
		$_GET['state']                           = $state;
	}

	// -------------------------------------------------------------------------
	// Cross-admin stale callbacks — grant_nonce makes credential changes by one
	// admin invalidate pending OAuth flows started by another admin.
	// -------------------------------------------------------------------------

	public function test_cross_admin_callback_rejected_after_other_admin_disconnects(): void {
		$ctx           = $this->boot_with_gmail_client();
		$initial_nonce = 'nonce_a1b2c3_initial';

		// Inject a known initial grant_nonce into the option store.
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail']['grant_nonce'] = $initial_nonce;

		// Admin A (user 1) starts OAuth — stores state transient with the current nonce.
		$this->set_valid_oauth_state_with_nonce( 'admin_a_state_disconnect', $initial_nonce, 'auth_code_a1', 'verifier_a1', self::USER_ID );

		// Admin B (user 2) disconnects Gmail — rotates the grant_nonce.
		// disconnect_gmail() only deletes B's own transient (scalyn_gmail_oauth_2),
		// so A's transient (scalyn_gmail_oauth_1) is still present — the nonce is the guard.
		$GLOBALS['_test_current_user_id'] = 2;
		( new SettingsRepository( $ctx['cipher'] ) )->disconnect_gmail();

		// Admin A's callback arrives with the stale nonce.
		$GLOBALS['_test_current_user_id'] = self::USER_ID;
		$GLOBALS['_test_gmail_oauth_http_calls'] = array();

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException.' );
		} catch ( WpRedirectException $e ) {}

		// Zero HTTP calls — rejected before exchange_code.
		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'],
			'Cross-admin disconnect must reject stale callback before exchange_code.' );
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'Cross-admin disconnect must yield failure result.' );
	}

	public function test_cross_admin_callback_rejected_after_credential_replacement(): void {
		$ctx           = $this->boot_with_gmail_client();
		$initial_nonce = 'nonce_cred_replace_01';

		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail']['grant_nonce'] = $initial_nonce;

		// Admin A starts OAuth with the current nonce.
		$this->set_valid_oauth_state_with_nonce( 'admin_a_state_cred_replace', $initial_nonce, 'auth_code_a2', 'verifier_a2', self::USER_ID );

		// Admin B replaces credentials — save_gmail_client() rotates the nonce.
		$GLOBALS['_test_current_user_id'] = 2;
		( new SettingsRepository( $ctx['cipher'] ) )->save_gmail_client(
			'1234567890-syntheticabc.apps.googleusercontent.com',
			'GOCSPx-synthetic_test_secret_ok',
			$ctx['cipher']
		);

		// Admin A's callback arrives with the stale nonce.
		$GLOBALS['_test_current_user_id'] = self::USER_ID;
		$GLOBALS['_test_gmail_oauth_http_calls'] = array();

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException.' );
		} catch ( WpRedirectException $e ) {}

		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'],
			'Credential replacement must reject stale cross-admin callback before exchange_code.' );
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'Credential replacement must yield failure result for stale callback.' );
	}

	public function test_cross_admin_callback_rejected_after_newer_grant(): void {
		$ctx           = $this->boot_with_gmail_client();
		$initial_nonce = 'nonce_newer_grant_01';

		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail']['grant_nonce'] = $initial_nonce;

		// Admin A starts OAuth with the current nonce.
		$this->set_valid_oauth_state_with_nonce( 'admin_a_state_newer_grant', $initial_nonce, 'auth_code_a3', 'verifier_a3', self::USER_ID );

		// Admin B completes a newer grant via save_gmail_tokens() — rotates the nonce.
		$GLOBALS['_test_current_user_id'] = 2;
		( new SettingsRepository( $ctx['cipher'] ) )->save_gmail_tokens(
			'GOCSPx-synthetic_test_secret_ok',
			'ya29.access_token_grant_b',
			'1//refresh_token_grant_b',
			time() + 3600,
			$ctx['cipher']
		);

		// Admin A's callback arrives with the stale nonce.
		$GLOBALS['_test_current_user_id'] = self::USER_ID;
		$GLOBALS['_test_gmail_oauth_http_calls'] = array();

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException.' );
		} catch ( WpRedirectException $e ) {}

		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'],
			'Newer grant by another admin must reject stale callback before exchange_code.' );
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'], 'Newer grant must yield failure result for stale callback.' );
	}

	public function test_newer_connection_stays_intact_after_stale_callback_rejected(): void {
		$ctx           = $this->boot_with_gmail_client();
		$initial_nonce = 'nonce_intact_check_01';

		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail']['grant_nonce'] = $initial_nonce;

		// Admin A starts OAuth with the current nonce.
		$this->set_valid_oauth_state_with_nonce( 'admin_a_state_intact', $initial_nonce, 'auth_code_a4', 'verifier_a4', self::USER_ID );

		// Admin B completes a newer grant — tokens from B stored in option.
		$GLOBALS['_test_current_user_id'] = 2;
		$settings_b = new SettingsRepository( $ctx['cipher'] );
		$settings_b->save_gmail_tokens(
			'GOCSPx-synthetic_test_secret_ok',
			'ya29.access_token_from_admin_b',
			'1//refresh_token_from_admin_b',
			time() + 3600,
			$ctx['cipher']
		);

		// Record Admin B's access_cipher before Admin A's rejected callback.
		$stored_after_grant_b = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'] ?? array();
		$access_cipher_b      = $stored_after_grant_b['access_cipher'] ?? '';
		$this->assertNotEmpty( $access_cipher_b, 'Setup: Admin B grant must have stored an access_cipher.' );

		// Admin A's callback arrives with the stale nonce — must be rejected.
		$GLOBALS['_test_current_user_id'] = self::USER_ID;
		$GLOBALS['_test_gmail_oauth_http_calls'] = array();

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException.' );
		} catch ( WpRedirectException $e ) {}

		// Zero HTTP calls — exchange_code not invoked.
		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'],
			'Stale callback must not reach exchange_code.' );

		// Admin B's access_cipher must be unchanged — no token overwrite.
		$stored_after_rejected = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'] ?? array();
		$this->assertSame(
			$access_cipher_b,
			$stored_after_rejected['access_cipher'] ?? '',
			'Admin B\'s access token must not be overwritten by the rejected stale callback.'
		);
	}

	// -------------------------------------------------------------------------
	// Stale callback after disconnect — disconnect_gmail() must clear the state
	// transient so an in-flight callback cannot re-connect after disconnect.
	// -------------------------------------------------------------------------

	public function test_callback_after_disconnect_is_rejected(): void {
		// Boot plugin with Gmail credentials.
		$ctx = $this->boot_with_gmail_client();

		// Set up a valid pending OAuth state.
		$key   = 'scalyn_gmail_oauth_' . self::USER_ID;
		$state = 'pre_disconnect_state';
		$GLOBALS['_test_wp_transients'][ $key ] = array( 'state' => $state, 'verifier' => 'pkce_v' );

		// Disconnect — must clear the pending OAuth state transient.
		$ctx['settings']->disconnect_gmail();

		// The pending flow transient must be gone after disconnect.
		$this->assertArrayNotHasKey( $key, $GLOBALS['_test_wp_transients'],
			'disconnect_gmail() must delete the pending OAuth state transient.' );

		// A callback arriving with the old state must now be rejected (transient is gone).
		$_GET['code']  = 'auth_code_from_before_disconnect';
		$_GET['state'] = $state;

		$GLOBALS['_test_gmail_oauth_http_calls'] = array();

		try {
			( new AdminMenu() )->handle_providers_load();
			$this->fail( 'Expected WpRedirectException after rejected callback.' );
		} catch ( WpRedirectException $e ) {}

		// No token exchange must have occurred (transient was gone — state invalid).
		$this->assertCount( 0, $GLOBALS['_test_gmail_oauth_http_calls'],
			'exchange_code must not be called when the pending flow was cleared by disconnect.' );
		$result = $GLOBALS['_test_wp_transients'][ 'scalyn_gmail_oauth_result_' . self::USER_ID ] ?? null;
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'] );
	}

} // end class GmailOAuthCallbackTest

} // end namespace {}
