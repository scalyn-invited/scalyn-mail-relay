<?php
/**
 * Unit tests for SettingsRepository Gmail methods.
 *
 * Tests persistence, encryption, projections (get_gmail_settings),
 * credential security, verification invalidation, and the silent
 * access-token refresh path in get_gmail_config().
 *
 * @package ScalynMailRelay
 */

/**
 * Namespace-scoped HTTP stubs for OAuthClient used in the token-refresh test.
 *
 * These are only declared if GmailOAuthClientTest has not already declared them
 * in the same process (e.g. when running the full test suite together).
 * The stubs share the same globals so both test files can configure responses.
 */
namespace Scalyn\MailRelay\Providers\Gmail {

	if ( ! function_exists( 'Scalyn\MailRelay\Providers\Gmail\wp_safe_remote_post' ) ) {
		function wp_safe_remote_post( string $url, array $args ): mixed {
			$GLOBALS['_test_gmail_oauth_http_calls'][] = array( 'url' => $url, 'args' => $args );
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
use PHPUnit\Framework\Attributes\DataProvider;
use Scalyn\MailRelay\Core\CredentialCipher;
use Scalyn\MailRelay\Core\SettingsRepository;
use Scalyn\MailRelay\Core\Capabilities;
use Scalyn\MailRelay\Core\HookNames;

final class GmailSettingsTest extends TestCase {

	private CredentialCipher $cipher;

	// Synthetic-only credentials that never interact with real Google APIs.
	private const CLIENT_ID     = '1234567890-syntheticabc.apps.googleusercontent.com';
	private const CLIENT_SECRET = 'GOCSPx-synthetic_test_secret_ok';
	private const ACCESS_TOKEN  = 'ya29.synthetic_access_token_for_unit_test';
	private const REFRESH_TOKEN = 'synthetic_refresh_token_for_unit_test';

	protected function setUp(): void {
		$this->cipher = new CredentialCipher( base64_encode( str_repeat( 'g', 32 ) ) );
		$GLOBALS['_test_wp_options']             = array();
		$GLOBALS['_test_wp_option_write_failures'] = array();
		$GLOBALS['_test_wp_actions']             = array();
		$GLOBALS['_test_wp_added_actions']       = array();
		$GLOBALS['_test_current_user_can']       = array( Capabilities::MANAGE_SETTINGS => true );
	}

	protected function tearDown(): void {
		$GLOBALS['_test_wp_option_write_failures'] = array();
		$GLOBALS['_test_wp_actions']               = array();
	}

	// -------------------------------------------------------------------------
	// get_gmail_settings — defaults
	// -------------------------------------------------------------------------

	public function test_fresh_gmail_settings_returns_empty_defaults(): void {
		$s = ( new SettingsRepository() )->get_gmail_settings();
		$this->assertSame( '', $s['client_id'] );
		$this->assertFalse( $s['has_secret'] );
		$this->assertFalse( $s['connected'] );
		$this->assertSame( 0, $s['expires_at'] );
		$this->assertSame( '', $s['from_email'] );
		$this->assertSame( '', $s['from_name'] );
	}

	// -------------------------------------------------------------------------
	// save_gmail_client
	// -------------------------------------------------------------------------

	public function test_save_gmail_client_stores_encrypted_secret(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$s = $settings->get_gmail_settings();
		$this->assertSame( self::CLIENT_ID, $s['client_id'] );
		$this->assertTrue( $s['has_secret'] );
	}

	public function test_save_gmail_client_clears_existing_tokens(): void {
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings );
		$this->assertTrue( $settings->get_gmail_settings()['connected'] );
		// Saving new client credentials resets the token grant.
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$this->assertFalse( $settings->get_gmail_settings()['connected'] );
		$this->assertSame( 0, $settings->get_gmail_settings()['expires_at'] );
	}

	public function test_save_gmail_client_invalidates_verification_when_active(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'gmail', 'verified' => true, 'verified_at' => 'old', 'test_email_accepted_at' => 'old' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$this->assertFalse( $settings->is_provider_verified() );
		$this->assertFalse( $settings->has_accepted_test_email() );
	}

	public function test_save_gmail_client_does_not_invalidate_verification_for_other_provider(): void {
		// Seed verified sendgrid state directly — save() resets verified when switching active provider.
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = array(
			'provider' => array( 'active' => 'sendgrid', 'verified' => true, 'verified_at' => 'old' ),
		);
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$this->assertTrue( $settings->is_provider_verified() );
	}

	public function test_client_secret_never_in_settings_projection(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$projection = $settings->get_gmail_settings();
		$this->assertStringNotContainsString( self::CLIENT_SECRET, json_encode( $projection ) );
		$this->assertArrayNotHasKey( 'client_secret', $projection );
	}

	public function test_client_secret_encrypted_in_storage(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$this->assertStringNotContainsString( self::CLIENT_SECRET, json_encode( $raw ) );
		// But it must be retrievable via decrypt.
		$this->assertSame( self::CLIENT_SECRET, $this->cipher->decrypt( $raw['secret_cipher'], 'gmail-secret' ) );
	}

	public function test_save_gmail_client_audit_event_fires(): void {
		$events = array();
		$GLOBALS['_test_wp_actions'][ HookNames::AUDIT_EVENT ] = static function ( $event ) use ( &$events ): void {
			$events[] = $event;
		};
		( new SettingsRepository( $this->cipher ) )->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$this->assertCount( 1, $events );
		$this->assertContains( 'gmail.client_id', $events[0]->changed_fields );
		$this->assertContains( 'gmail.client_secret', $events[0]->changed_fields );
	}

	public function test_audit_payload_does_not_expose_client_secret(): void {
		$events = array();
		$GLOBALS['_test_wp_actions'][ HookNames::AUDIT_EVENT ] = static function ( $event ) use ( &$events ): void {
			$events[] = $event;
		};
		( new SettingsRepository( $this->cipher ) )->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$this->assertStringNotContainsString( self::CLIENT_SECRET, json_encode( $events ) );
	}

	#[DataProvider( 'invalid_client_ids' )]
	public function test_invalid_client_id_format_throws( string $bad_id ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new SettingsRepository() )->save_gmail_client( $bad_id, self::CLIENT_SECRET, $this->cipher );
	}

	public static function invalid_client_ids(): array {
		return array(
			'empty'                  => array( '' ),
			'no_googleusercontent'   => array( '1234567890.apps.example.com' ),
			'plain_string'           => array( 'not-a-client-id' ),
			'short_prefix'           => array( '12.apps.googleusercontent.com' ),
		);
	}

	#[DataProvider( 'invalid_client_secrets' )]
	public function test_invalid_client_secret_format_throws( string $bad_secret ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new SettingsRepository() )->save_gmail_client( self::CLIENT_ID, $bad_secret, $this->cipher );
	}

	public static function invalid_client_secrets(): array {
		return array(
			'too_short'    => array( 'short' ),
			'with_spaces'  => array( 'secret with spaces' ),
			'too_long'     => array( str_repeat( 'a', 201 ) ),
		);
	}

	// -------------------------------------------------------------------------
	// save_gmail_tokens
	// -------------------------------------------------------------------------

	public function test_save_gmail_tokens_marks_connected(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$expiry = time() + 3600;
		$settings->save_gmail_tokens( self::CLIENT_SECRET, self::ACCESS_TOKEN, self::REFRESH_TOKEN, $expiry, $this->cipher );
		$s = $settings->get_gmail_settings();
		$this->assertTrue( $s['connected'] );
		$this->assertSame( $expiry, $s['expires_at'] );
	}

	public function test_save_gmail_tokens_without_client_throws(): void {
		$this->expectException( \RuntimeException::class );
		( new SettingsRepository( $this->cipher ) )->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			time() + 3600,
			$this->cipher
		);
	}

	public function test_tokens_encrypted_in_storage(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$settings->save_gmail_tokens( self::CLIENT_SECRET, self::ACCESS_TOKEN, self::REFRESH_TOKEN, time() + 3600, $this->cipher );
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$this->assertStringNotContainsString( self::ACCESS_TOKEN, json_encode( $raw ) );
		$this->assertStringNotContainsString( self::REFRESH_TOKEN, json_encode( $raw ) );
		// But decryptable with the right context.
		$this->assertSame( self::ACCESS_TOKEN, $this->cipher->decrypt( $raw['access_cipher'], 'gmail-access' ) );
		$this->assertSame( self::REFRESH_TOKEN, $this->cipher->decrypt( $raw['refresh_cipher'], 'gmail-refresh' ) );
	}

	public function test_tokens_never_in_gmail_settings_projection(): void {
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings );
		$projection = $settings->get_gmail_settings();
		$serialized = json_encode( $projection );
		$this->assertStringNotContainsString( self::ACCESS_TOKEN, $serialized );
		$this->assertStringNotContainsString( self::REFRESH_TOKEN, $serialized );
	}

	public function test_save_gmail_tokens_invalidates_verification_when_active(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'gmail', 'verified' => true, 'verified_at' => 'old', 'test_email_accepted_at' => 'old' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		// Re-load to pick up fresh state before saving tokens.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_tokens( self::CLIENT_SECRET, self::ACCESS_TOKEN, self::REFRESH_TOKEN, time() + 3600, $this->cipher );
		$this->assertFalse( $settings->is_provider_verified() );
	}

	// -------------------------------------------------------------------------
	// save_gmail_sender
	// -------------------------------------------------------------------------

	public function test_save_gmail_sender_persists_email_and_name(): void {
		$settings = new SettingsRepository();
		$settings->save_gmail_sender( 'sender@example.com', 'Test Sender' );
		$s = $settings->get_gmail_settings();
		$this->assertSame( 'sender@example.com', $s['from_email'] );
		$this->assertSame( 'Test Sender', $s['from_name'] );
	}

	public function test_save_gmail_sender_accepts_empty_name(): void {
		$settings = new SettingsRepository();
		$settings->save_gmail_sender( 'sender@example.com', '' );
		$this->assertSame( '', $settings->get_gmail_settings()['from_name'] );
	}

	public function test_save_gmail_sender_invalidates_verification_when_active(): void {
		$settings = new SettingsRepository();
		$settings->save( array( 'provider' => array( 'active' => 'gmail', 'verified' => true, 'verified_at' => 'old', 'test_email_accepted_at' => 'old' ) ) );
		$settings->save_gmail_sender( 'newsender@example.com', '' );
		$this->assertFalse( $settings->is_provider_verified() );
	}

	#[DataProvider( 'invalid_sender_inputs' )]
	public function test_invalid_sender_throws( string $email, string $name ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new SettingsRepository() )->save_gmail_sender( $email, $name );
	}

	public static function invalid_sender_inputs(): array {
		return array(
			'empty_email'           => array( '', '' ),
			'malformed_email'       => array( 'not-an-email', '' ),
			'crlf_in_name'          => array( 'x@example.com', "Name\r\nX-Inject: bad" ),
			'name_too_long'         => array( 'x@example.com', str_repeat( 'a', 201 ) ),
		);
	}

	// -------------------------------------------------------------------------
	// disconnect_gmail
	// -------------------------------------------------------------------------

	public function test_disconnect_clears_tokens_and_keeps_client(): void {
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings );
		$this->assertTrue( $settings->get_gmail_settings()['connected'] );
		$settings->disconnect_gmail();
		$s = $settings->get_gmail_settings();
		$this->assertFalse( $s['connected'] );
		$this->assertSame( self::CLIENT_ID, $s['client_id'] );
		$this->assertTrue( $s['has_secret'] );
		$this->assertSame( 0, $s['expires_at'] );
	}

	public function test_disconnect_invalidates_verification_when_active(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'gmail', 'verified' => true, 'verified_at' => 'old', 'test_email_accepted_at' => 'old' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		// Need a fresh repo that picks up the new provider state.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_tokens( self::CLIENT_SECRET, self::ACCESS_TOKEN, self::REFRESH_TOKEN, time() + 3600, $this->cipher );
		// mark_provider_verified manually.
		$settings->save( array( 'provider' => array( 'active' => 'gmail', 'verified' => true, 'verified_at' => 'recent' ) ) );
		$settings = new SettingsRepository( $this->cipher );
		$settings->disconnect_gmail();
		$this->assertFalse( $settings->is_provider_verified() );
	}

	public function test_disconnect_audit_event_fires(): void {
		$events = array();
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings );
		$GLOBALS['_test_wp_actions'][ HookNames::AUDIT_EVENT ] = static function ( $event ) use ( &$events ): void {
			$events[] = $event;
		};
		$settings->disconnect_gmail();
		$this->assertCount( 1, $events );
		$this->assertContains( 'gmail.tokens', $events[0]->changed_fields );
	}

	// -------------------------------------------------------------------------
	// get_gmail_config — credential decryption
	// -------------------------------------------------------------------------

	public function test_get_gmail_config_decrypts_all_credentials(): void {
		$settings = new SettingsRepository( $this->cipher );
		$expiry   = time() + 7200;
		$this->seed_tokens( $settings, $expiry );
		$config = $settings->get_gmail_config();
		$this->assertSame( self::ACCESS_TOKEN, $config['access_token'] );
		$this->assertSame( self::REFRESH_TOKEN, $config['refresh_token'] );
		$this->assertSame( self::CLIENT_ID, $config['client_id'] );
		$this->assertSame( 'sender@example.com', $config['from_email'] );
	}

	public function test_get_gmail_config_throws_without_credentials(): void {
		$this->expectException( \RuntimeException::class );
		( new SettingsRepository( $this->cipher ) )->get_gmail_config();
	}

	public function test_get_gmail_config_throws_after_disconnect(): void {
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings );
		$settings->disconnect_gmail();
		$this->expectException( \RuntimeException::class );
		$settings->get_gmail_config();
	}

	public function test_get_provider_config_routes_to_gmail_config(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$this->seed_tokens( $settings );
		$config = $settings->get_provider_config( 'gmail' );
		$this->assertSame( self::ACCESS_TOKEN, $config['access_token'] );
	}

	// -------------------------------------------------------------------------
	// Cipher context separation
	// -------------------------------------------------------------------------

	public function test_provider_bound_contexts_cannot_be_swapped(): void {
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings );
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		// access_cipher must NOT decrypt with the secret or refresh context.
		$this->expectException( \RuntimeException::class );
		$this->cipher->decrypt( $raw['access_cipher'], 'gmail-secret' );
	}

	public function test_refresh_cipher_cannot_decrypt_as_access(): void {
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings );
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$this->expectException( \RuntimeException::class );
		$this->cipher->decrypt( $raw['refresh_cipher'], 'gmail-access' );
	}

	// -------------------------------------------------------------------------
	// Failed write
	// -------------------------------------------------------------------------

	public function test_failed_write_returns_false_and_leaves_state_unchanged(): void {
		$settings = new SettingsRepository( $this->cipher );
		$GLOBALS['_test_wp_option_write_failures'] = array( SettingsRepository::OPTION_KEY => true );
		$result = $settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$this->assertFalse( $result );
		$this->assertArrayNotHasKey( SettingsRepository::OPTION_KEY, $GLOBALS['_test_wp_options'] );
	}

	// -------------------------------------------------------------------------
	// get_gmail_config — expired-token silent refresh
	// -------------------------------------------------------------------------

	/**
	 * When the stored access token is expired, get_gmail_config() must silently
	 * call OAuthClient::refresh_access_token() and return the new token.
	 *
	 * The namespace-scoped wp_safe_remote_post stub intercepts the HTTP POST to
	 * Google's token endpoint. The stub returns a refreshed access token so no
	 * real network traffic is generated.
	 */
	public function test_get_gmail_config_uses_refreshed_token_on_expiry(): void {
		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array(
				'access_token' => 'ya29.refreshed_access_token',
				'expires_in'   => 3600,
			) ),
		);

		// Seed credentials with an already-expired access token (1 second in the past).
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings, time() - 1 );

		$config = $settings->get_gmail_config();

		// The returned access token must be the refreshed one, not the original.
		$this->assertSame( 'ya29.refreshed_access_token', $config['access_token'] );

		// Exactly one HTTP call must have been made to the token endpoint.
		$this->assertCount( 1, $GLOBALS['_test_gmail_oauth_http_calls'] );
		$this->assertStringContainsString(
			'oauth2.googleapis.com/token',
			$GLOBALS['_test_gmail_oauth_http_calls'][0]['url']
		);

		// The new token must be persisted in storage.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$stored_access = $this->cipher->decrypt( $raw['access_cipher'], 'gmail-access' );
		$this->assertSame( 'ya29.refreshed_access_token', $stored_access );

		// Clean up globals.
		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = null;
	}

	// -------------------------------------------------------------------------
	// Finding 5 — save_refreshed_access_token does not touch verification or audit
	// -------------------------------------------------------------------------

	public function test_routine_refresh_preserves_verification(): void {
		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'access_token' => 'ya29.refreshed', 'expires_in' => 3600 ) ),
		);
		// Seed tokens with expired access, then directly inject verified state into the
		// raw option store (bypassing save_gmail_tokens which would reset verification).
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings, time() - 1 );
		// Directly set verified flag in the stored option to simulate post-verification state.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$raw['provider']['active']     = 'gmail';
		$raw['provider']['verified']   = true;
		$raw['provider']['verified_at'] = date( 'c' );
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;
		// Fresh settings instance reads the verified flag.
		$settings2 = new SettingsRepository( $this->cipher );
		$this->assertTrue( $settings2->is_provider_verified(), 'Must be verified before refresh.' );
		$settings2->get_gmail_config(); // triggers silent refresh
		$this->assertTrue( $settings2->is_provider_verified(), 'Verification must be preserved after routine refresh.' );
	}

	public function test_routine_refresh_preserves_test_email_progress(): void {
		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'access_token' => 'ya29.refreshed', 'expires_in' => 3600 ) ),
		);
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings, time() - 1 );
		// Directly inject test_email_accepted_at into stored option.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$raw['provider']['active']                = 'gmail';
		$raw['provider']['verified']              = true;
		$raw['provider']['verified_at']           = date( 'c' );
		$raw['provider']['test_email_accepted_at'] = date( 'c' );
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;
		$settings2 = new SettingsRepository( $this->cipher );
		$this->assertTrue( $settings2->has_accepted_test_email(), 'Must have test email before refresh.' );
		$settings2->get_gmail_config();
		$this->assertTrue( $settings2->has_accepted_test_email(), 'Test email progress must be preserved after routine refresh.' );
	}

	public function test_routine_refresh_does_not_fire_audit_event(): void {
		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'access_token' => 'ya29.refreshed', 'expires_in' => 3600 ) ),
		);
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings, time() - 1 );
		// Set up audit hook AFTER seeding (seeding fires audit events we don't want to count).
		$audit_calls = 0;
		$GLOBALS['_test_wp_actions'][ HookNames::AUDIT_EVENT ] = static function () use ( &$audit_calls ): void { ++$audit_calls; };
		$settings->get_gmail_config();
		$this->assertSame( 0, $audit_calls, 'Routine token refresh must not fire an audit event.' );
	}

	public function test_new_grant_via_callback_still_resets_verification(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'gmail', 'verified' => true, 'verified_at' => date( 'c' ) ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_tokens( self::CLIENT_SECRET, self::ACCESS_TOKEN, self::REFRESH_TOKEN, time() + 3600, $this->cipher );
		$this->assertFalse( $settings->is_provider_verified(), 'New OAuth grant must reset verification.' );
	}

	public function test_in_flight_refresh_cannot_overwrite_newer_grant(): void {
		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'access_token' => 'ya29.refreshed', 'expires_in' => 3600 ) ),
		);
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings, time() - 1 );
		// Trigger routine refresh.
		$settings->get_gmail_config();
		// Now simulate a new OAuth grant arriving (different access+refresh tokens).
		$settings->save_gmail_tokens( self::CLIENT_SECRET, 'ya29.new_grant_access', 'new_grant_refresh_token', time() + 7200, $this->cipher );
		// The final stored refresh token must be the new grant's one.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$stored_refresh = $this->cipher->decrypt( $raw['refresh_cipher'], 'gmail-refresh' );
		$this->assertSame( 'new_grant_refresh_token', $stored_refresh, 'New grant refresh token must win over routine-refresh token.' );
	}

	public function test_routine_refresh_cannot_undo_disconnect(): void {
		$settings = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings );
		$settings->disconnect_gmail();
		// After disconnect, get_gmail_config() must throw (no credentials to refresh).
		$this->expectException( \RuntimeException::class );
		$settings->get_gmail_config();
	}

	/**
	 * Concurrent-disconnect race: a stale in-flight refresh must not restore the
	 * connection after a concurrent disconnect has cleared the credential store.
	 *
	 * Simulated with two SettingsRepository instances sharing the same option store:
	 * Instance A holds a stale (pre-disconnect) in-memory cache; Instance B performs
	 * the disconnect. When Instance A's save_refreshed_access_token runs afterwards,
	 * the re-read guard detects the empty refresh_cipher and aborts without persisting.
	 */
	public function test_concurrent_disconnect_prevents_stale_refresh_from_restoring_connection(): void {
		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'access_token' => 'ya29.stale_refresh_result', 'expires_in' => 3600 ) ),
		);

		// Instance A: seed expired tokens (represents a request that started get_gmail_config).
		$settings_a = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings_a, time() - 1 );

		// Instance B: concurrent disconnect (another admin session / request).
		$settings_b = new SettingsRepository( $this->cipher );
		$settings_b->disconnect_gmail();

		// Confirm the option store is now disconnected.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$this->assertSame( '', $raw['access_cipher'], 'Disconnect must clear access_cipher in the store.' );
		$this->assertSame( '', $raw['refresh_cipher'], 'Disconnect must clear refresh_cipher in the store.' );

		// Instance A still has a stale in-memory cache (non-empty ciphers, expired token).
		// Calling get_gmail_config() triggers the HTTP refresh and then save_refreshed_access_token.
		// The re-read guard must detect the disconnected store and prevent restoration.
		// get_gmail_config() returns in-memory values (the refresh HTTP call succeeds), but the
		// STORED state must remain disconnected.
		try {
			$settings_a->get_gmail_config();
		} catch ( \RuntimeException $e ) {
			// A RuntimeException is acceptable (the stale cache may be invalidated during the call).
		}

		// Critical: the option store must still reflect the disconnected state.
		$raw_after = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$this->assertSame( '', $raw_after['access_cipher'],
			'Stale in-flight refresh must not restore access_cipher after concurrent disconnect.' );
		$this->assertSame( '', $raw_after['refresh_cipher'],
			'Stale in-flight refresh must not restore refresh_cipher after concurrent disconnect.' );
	}

	/**
	 * Concurrent-grant race (reverse direction): a stale in-flight refresh must
	 * not overwrite the refresh token from a newer OAuth grant.
	 *
	 * After a new grant saves a new refresh token, any in-flight save_refreshed_access_token
	 * call must only update access_cipher and expires_at, leaving the new refresh_cipher intact.
	 */
	public function test_concurrent_grant_refresh_token_survives_stale_refresh(): void {
		$GLOBALS['_test_gmail_oauth_http_calls']    = array();
		$GLOBALS['_test_gmail_oauth_http_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => json_encode( array( 'access_token' => 'ya29.stale_access', 'expires_in' => 3600 ) ),
		);

		// Instance A: seed expired tokens, trigger the refresh HTTP call + persist.
		$settings_a = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings_a, time() - 1 );
		$settings_a->get_gmail_config(); // completes the refresh and persists access_cipher.

		// Instance B: a new OAuth grant arrives and saves new tokens (overwrites the refreshed state).
		$settings_b = new SettingsRepository( $this->cipher );
		$settings_b->save_gmail_tokens(
			self::CLIENT_SECRET,
			'ya29.new_grant_access',
			'new_grant_refresh_token',
			time() + 7200,
			$this->cipher
		);

		// The new grant's refresh_token must win.
		$raw            = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$stored_refresh = $this->cipher->decrypt( $raw['refresh_cipher'], 'gmail-refresh' );
		$this->assertSame( 'new_grant_refresh_token', $stored_refresh,
			'New grant refresh token must survive a concurrent in-flight refresh.' );
	}

	/**
	 * save_gmail_tokens write-boundary guard.
	 *
	 * When a caller provides an expected_nonce that no longer matches the live
	 * option store (because another admin rotated it via disconnect, credential
	 * replacement, or a newer grant), the method must return false without writing
	 * any tokens to the store.
	 */
	public function test_save_gmail_tokens_write_boundary_aborts_on_nonce_mismatch(): void {
		// Seed credentials — save_gmail_client() rotates the nonce.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );

		// Capture the nonce that was written by save_gmail_client().
		$nonce_at_start = $settings->get_gmail_grant_nonce();
		$this->assertNotEmpty( $nonce_at_start, 'Setup: save_gmail_client must have stored a grant nonce.' );

		// Another admin rotates the nonce by disconnecting.
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail']['grant_nonce'] = 'nonce_after_concurrent_change';

		// save_gmail_tokens() with the stale expected_nonce must abort.
		$result = $settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			'ya29.stale_access',
			'1//stale_refresh',
			time() + 3600,
			$this->cipher,
			$nonce_at_start // stale — no longer matches the option store
		);
		$this->assertFalse( $result, 'save_gmail_tokens must return false when grant nonce has rotated.' );

		// No tokens must have been written to the option store.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$this->assertSame( '', $raw['access_cipher'] ?? '',
			'access_cipher must remain empty after a write-boundary abort.' );
		$this->assertSame( '', $raw['refresh_cipher'] ?? '',
			'refresh_cipher must remain empty after a write-boundary abort.' );
	}

	/**
	 * Grant-replacement race (the write-boundary guard).
	 *
	 * When a new OAuth grant (G2) has been saved BEFORE an in-flight G1 refresh
	 * completes, the guard in save_refreshed_access_token must detect that the
	 * stored refresh_cipher is now G2's (not G1's) and abort. G2's access token
	 * must remain untouched — the stale G1 access token must NOT be written.
	 */
	public function test_stale_grant_refresh_cannot_overwrite_newer_grant_access_token(): void {
		// Seed G1 tokens on Instance A.
		$settings_a = new SettingsRepository( $this->cipher );
		$this->seed_tokens( $settings_a, time() + 3600 );

		// Record G1's ciphers.
		$raw_g1       = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$access_g1    = $raw_g1['access_cipher'];

		// Instance B saves G2 tokens (new grant) — rotates access_cipher, refresh_cipher, grant_nonce.
		$settings_b = new SettingsRepository( $this->cipher );
		$settings_b->save_gmail_tokens(
			self::CLIENT_SECRET,
			'ya29.access_token_grant_g2',
			'refresh_token_grant_g2',
			time() + 7200,
			$this->cipher
		);

		// Record G2's access_cipher to compare after the stale refresh attempt.
		$raw_g2    = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$access_g2 = $raw_g2['access_cipher'];
		$this->assertNotSame( $access_g1, $access_g2, 'Setup: G2 must produce a different access_cipher from G1.' );

		// Instance A's stale G1 refresh now tries to write back via save_refreshed_access_token.
		// Instance A's $this->data still has G1's refresh_cipher, but the option store now has G2's.
		// The guard must detect stored_refresh_cipher !== A's in-memory refresh_cipher → abort.
		$ref = new \ReflectionMethod( SettingsRepository::class, 'save_refreshed_access_token' );
		$ref->setAccessible( true );
		$ref->invoke( $settings_a, 'ya29.stale_refreshed_access_g1', time() + 1800, $this->cipher );

		// G2's access_cipher must be unchanged — the stale write must have been aborted.
		$raw_after = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$this->assertSame(
			$access_g2,
			$raw_after['access_cipher'],
			'Stale G1 refresh must not overwrite G2\'s access_cipher at the write boundary.'
		);
	}

	/**
	 * Stale-loaded-snapshot regression: a write that slips past the early grant-nonce
	 * check is caught by persist()'s $this->loaded stale-writer guard.
	 *
	 * Timeline:
	 *   1. Admin A constructs a SettingsRepository (loaded = S1, nonce X).
	 *   2. Admin B calls save_gmail_sender() — changes S1 → S2; grant nonce unchanged.
	 *   3. Admin A calls save_gmail_tokens() with expected_nonce = X:
	 *      a. Early nonce re-read returns X (save_gmail_sender does not rotate it) → passes.
	 *      b. persist() compares get_option() (S2) with $this->loaded (S1) → stale → throws.
	 *   4. Admin B's sender is preserved; Admin A's tokens are not written.
	 *
	 * Verifies that the $this->loaded snapshot used by persist() is the same construction-
	 * time snapshot that all Gmail mutations share, and that it acts as the definitive
	 * write-boundary guard even when the specific-field nonce check passes.
	 */
	public function test_intervening_write_after_nonce_check_is_rejected_by_stale_writer_guard(): void {
		// Seed client credentials. Admin A's instance captures the post-seed state as $this->loaded.
		$admin_a = new SettingsRepository( $this->cipher );
		$admin_a->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$nonce_x = $admin_a->get_gmail_grant_nonce();
		$this->assertNotEmpty( $nonce_x, 'Setup: save_gmail_client must store a grant nonce.' );

		// Admin B: saves sender mid-flight (save_gmail_sender does NOT rotate the grant nonce).
		// Fresh construction so b->$this->loaded = current option state (S1).
		$admin_b = new SettingsRepository();
		$admin_b->save_gmail_sender( 'admin_b@example.com', 'Admin B Sender' );

		// Confirm the nonce was not rotated by Admin B's sender save.
		$this->assertSame( $nonce_x, $admin_a->get_gmail_grant_nonce(),
			'save_gmail_sender must not rotate the grant nonce.' );

		// Admin A's save_gmail_tokens() flow:
		//   • Early nonce check: get_option() returns nonce X (unchanged) → passes.
		//   • persist(): get_option() returns S2 (Admin B's state) ≠ a->$this->loaded (S1) → throws.
		$thrown = null;
		try {
			$admin_a->save_gmail_tokens(
				self::CLIENT_SECRET,
				'ya29.stale_access_should_not_persist',
				'stale_refresh_should_not_persist',
				time() + 3600,
				$this->cipher,
				$nonce_x // matches live nonce — early check passes; persist() catches the race
			);
		} catch ( \RuntimeException $e ) {
			$thrown = $e;
		}

		$this->assertInstanceOf( \RuntimeException::class, $thrown,
			'persist() must throw RuntimeException when $this->loaded is stale.' );

		// Admin B's sender settings must be intact in the option store.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ]['gmail'];
		$this->assertSame( 'admin_b@example.com', $raw['from_email'] ?? '',
			'Admin B\'s sender must be preserved after a rejected stale write.' );

		// Admin A's tokens must NOT have been written.
		$this->assertSame( '', $raw['access_cipher'] ?? '',
			'access_cipher must not be written after stale-writer rejection.' );
		$this->assertSame( '', $raw['refresh_cipher'] ?? '',
			'refresh_cipher must not be written after stale-writer rejection.' );
	}

	// -------------------------------------------------------------------------
	// Helper
	// -------------------------------------------------------------------------

	/** Seeds the repository with a full set of Gmail credentials plus a sender. */
	private function seed_tokens( SettingsRepository $settings, int $expires_at = 0 ): void {
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			$expires_at > 0 ? $expires_at : time() + 7200,
			$this->cipher
		);
		$settings->save_gmail_sender( 'sender@example.com', 'Test Sender' );
	}
}

} // namespace
