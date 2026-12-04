<?php
/**
 * Tests for Gmail routing through WordPressMailBridge.
 *
 * Finding 1: Gmail must be included in the maybe_send() routing allowlist and
 * the prepare() match statement must resolve the Gmail sender config.
 *
 * Uses a stub GmailProvider (BridgeGmailProvider) that intercepts http()
 * to avoid real network calls.
 *
 * @package ScalynMailRelay
 */

use PHPUnit\Framework\TestCase;
use Scalyn\MailRelay\Core\CredentialCipher;
use Scalyn\MailRelay\Core\HookNames;
use Scalyn\MailRelay\Core\ProviderRegistry;
use Scalyn\MailRelay\Core\SettingsRepository;
use Scalyn\MailRelay\Mail\MailDispatcher;
use Scalyn\MailRelay\Mail\WordPressMailBridge;
use Scalyn\MailRelay\Providers\Gmail\GmailProvider;

/**
 * Stub GmailProvider that intercepts http() and returns controlled responses.
 *
 * Mimics BridgeSendGridProvider: records calls and returns a configurable
 * response without making real HTTP requests.
 */
final class BridgeGmailProvider extends GmailProvider {
	/** @var array[] Recorded HTTP calls: [url, args]. */
	public array $calls = array();

	/** HTTP response to return (or Throwable to throw). */
	public mixed $response = array(
		'response' => array( 'code' => 200 ),
		'body'     => '{"id":"1234567890abcdef"}',
	);

	protected function http( string $url, array $args ): mixed {
		$this->calls[] = array( $url, $args );
		if ( $this->response instanceof \Throwable ) {
			throw $this->response;
		}
		return $this->response;
	}
}

final class GmailWordPressMailBridgeTest extends TestCase {

	private const CLIENT_ID     = '1234567890-bridge.apps.googleusercontent.com';
	private const CLIENT_SECRET = 'GOCSPx-bridge_test_secret_123';
	private const ACCESS_TOKEN  = 'ya29.bridge_access_token';
	private const REFRESH_TOKEN = 'bridge_refresh_token';

	private WordPressMailBridge $bridge;
	private BridgeGmailProvider $provider;
	private SettingsRepository $settings;
	private CredentialCipher $cipher;

	protected function setUp(): void {
		$GLOBALS['_test_wp_options']               = array();
		$GLOBALS['_test_wp_option_write_failures'] = array();
		$GLOBALS['_test_wp_actions']               = array();
		$GLOBALS['_test_wp_added_actions']         = array();
		$GLOBALS['_test_wp_filters']               = array();
		$GLOBALS['_test_current_user_can']         = array( \Scalyn\MailRelay\Core\Capabilities::MANAGE_SETTINGS => true );

		$this->cipher   = new CredentialCipher( base64_encode( str_repeat( 'b', 32 ) ) );
		$this->settings = new SettingsRepository( $this->cipher );

		// Seed Gmail credentials and set gmail as the active provider.
		$this->settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$this->settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			time() + 7200,
			$this->cipher
		);
		$this->settings->save_gmail_sender( 'gmail-sender@example.com', 'Gmail Sender' );
		$this->settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );

		$this->provider = new BridgeGmailProvider();
		$registry       = new ProviderRegistry();
		$registry->register( $this->provider );
		$this->bridge = new WordPressMailBridge( $this->settings, new MailDispatcher( $registry, $this->settings ) );
	}

	protected function tearDown(): void {
		$GLOBALS['_test_current_user_can'] = array();
		$GLOBALS['_test_wp_filters']       = array();
	}

	private function atts( array $changes = array() ): array {
		return array_replace(
			array(
				'to'          => 'recipient@example.com',
				'subject'     => 'Subject',
				'message'     => 'Body',
				'headers'     => array(),
				'attachments' => array(),
				'embeds'      => array(),
			),
			$changes
		);
	}

	// -------------------------------------------------------------------------
	// Finding 1 — Gmail routes through dispatcher when routing/recovery are off
	// -------------------------------------------------------------------------

	public function test_wp_mail_routes_through_gmail_when_routing_and_recovery_off(): void {
		// Confirm routing and recovery are off.
		$this->assertFalse( ( new \Scalyn\MailRelay\Mail\RoutingRepository() )->policy()['enabled'] );
		$this->assertFalse( ( new \Scalyn\MailRelay\Recovery\RecoveryPolicyRepository() )->policy()['enabled'] );

		$result = $this->bridge->maybe_send( null, $this->atts() );

		$this->assertTrue( (bool) $result, 'maybe_send() must return truthy when Gmail accepts the message.' );
		$this->assertGreaterThan( 0, count( $this->provider->calls ), 'Stub provider HTTP must have been called.' );
	}

	public function test_gmail_sender_projected_correctly(): void {
		// Capture the MailMessage passed to send().
		$sent_messages = array();
		$GLOBALS['_test_wp_actions'][ HookNames::MAIL_SENT ] = static function ( $result, $message ) use ( &$sent_messages ): void {
			$sent_messages[] = $message;
		};

		$result = $this->bridge->maybe_send( null, $this->atts() );
		$this->assertTrue( (bool) $result );
		$this->assertCount( 1, $sent_messages, 'Must have one sent mail event.' );

		// The from field on the MailMessage must be the bare gmail sender address (no name wrapper).
		$this->assertSame( 'gmail-sender@example.com', $sent_messages[0]->from );
	}

	public function test_gmail_failure_does_not_fall_through_to_native_mail(): void {
		// Make the stub return a 401 auth failure (hard failure, not unconfirmed).
		$this->provider->response = array(
			'response' => array( 'code' => 401 ),
			'body'     => '{"error":"Unauthorized"}',
		);

		$failed_events = array();
		$GLOBALS['_test_wp_actions'][ HookNames::MAIL_FAILED ] = static function ( $result, $message ) use ( &$failed_events ): void {
			$failed_events[] = array( $result, $message );
		};

		$result = $this->bridge->maybe_send( null, $this->atts() );

		// Return value must be false (not null — null would let WP fall through to native PHP mail).
		$this->assertFalse( $result, 'maybe_send() must return false (not null) on Gmail failure.' );
		$this->assertNotNull( $result, 'maybe_send() must NOT return null — null triggers native fallback.' );

		// MAIL_FAILED hook must have fired.
		$this->assertCount( 1, $failed_events, 'MAIL_FAILED must have fired on Gmail failure.' );

		// No WP redirect must have occurred (not an SMTP native-failure path).
		$this->assertNull( $GLOBALS['_test_wp_redirect'] ?? null );
	}

	// -------------------------------------------------------------------------
	// Additional routing coverage
	// -------------------------------------------------------------------------

	public function test_prior_non_null_result_bypasses_gmail(): void {
		foreach ( array( true, false, 'prior' ) as $prior ) {
			$this->provider->calls = array();
			$r                     = $this->bridge->maybe_send( $prior, $this->atts() );
			$this->assertSame( $prior, $r );
			$this->assertSame( array(), $this->provider->calls );
		}
	}

	public function test_gmail_not_routed_when_provider_is_inactive(): void {
		// When no active provider is set (empty string), maybe_send() must return null
		// (pass through to WordPress core), not attempt Gmail.
		$this->settings->save( array( 'provider' => array( 'active' => '' ) ) );
		$r = $this->bridge->maybe_send( null, $this->atts() );
		$this->assertNull( $r, 'No active provider without routing must return null (pass through).' );
		$this->assertSame( array(), $this->provider->calls );
	}
}
