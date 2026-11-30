<?php
/**
 * Tests that Gmail operations do not contaminate named SMTP configurations.
 *
 * Finding 2: Named configurations round trip — verify that saving Gmail
 * credentials does not alter the revision of an SMTP named configuration.
 *
 * @package ScalynMailRelay
 */

use PHPUnit\Framework\TestCase;
use Scalyn\MailRelay\Core\CredentialCipher;
use Scalyn\MailRelay\Core\Capabilities;
use Scalyn\MailRelay\Core\SettingsRepository;

final class GmailNamedConfigRoundTripTest extends TestCase {

	private CredentialCipher $cipher;

	private const CLIENT_ID     = '1234567890-roundtrip.apps.googleusercontent.com';
	private const CLIENT_SECRET = 'GOCSPx-roundtrip_test_secret_ok';
	private const ACCESS_TOKEN  = 'ya29.roundtrip_access_token';
	private const REFRESH_TOKEN = 'roundtrip_refresh_token_value';

	protected function setUp(): void {
		$this->cipher = new CredentialCipher( base64_encode( str_repeat( 'r', 32 ) ) );
		$GLOBALS['_test_wp_options']               = array();
		$GLOBALS['_test_wp_option_write_failures'] = array();
		$GLOBALS['_test_wp_actions']               = array();
		$GLOBALS['_test_wp_added_actions']         = array();
		$GLOBALS['_test_current_user_can']         = array(
			Capabilities::MANAGE_SETTINGS => true,
			'manage_options'              => true,
		);
	}

	protected function tearDown(): void {
		$GLOBALS['_test_current_user_can'] = array();
	}

	/**
	 * When a named SMTP configuration exists and Gmail credentials are saved
	 * afterwards, the SMTP configuration's revision must remain unchanged.
	 *
	 * This test first creates an SMTP named configuration, records its revision,
	 * then performs all Gmail operations (save client, save tokens, save sender,
	 * set active provider), and asserts the SMTP revision is intact.
	 */
	public function test_named_smtp_round_trip_does_not_contaminate_smtp_revision(): void {
		// Step 1 — Set up SMTP configuration.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array(
				'host'       => 'smtp.example.com',
				'port'       => 587,
				'encryption' => 'tls',
				'from_email' => 'smtp@example.com',
				'from_name'  => 'SMTP Test',
				'username'   => 'user',
				'password'   => 'secret-password-123',
			),
		) );

		// Step 2 — Import SMTP into named configurations.
		$settings->configure( 'import' );
		$items  = $settings->get_configurations();
		$this->assertNotEmpty( $items, 'Must have at least one named configuration after import.' );

		// Find the SMTP item.
		$smtp_item = null;
		foreach ( $items as $item ) {
			if ( 'smtp' === $item['provider'] ) {
				$smtp_item = $item;
				break;
			}
		}
		$this->assertNotNull( $smtp_item, 'SMTP named configuration must exist after import.' );
		$smtp_id = $smtp_item['id'];

		// Step 3 — Record the SMTP config revision BEFORE Gmail operations.
		$items_before       = $settings->get_configurations();
		$revision_before    = null;
		foreach ( $items_before as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$revision_before = $item['revision'];
				break;
			}
		}
		$this->assertNotNull( $revision_before, 'SMTP item revision must be non-null before Gmail operations.' );

		// Step 4 — Switch active provider to Gmail and configure it.
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			time() + 7200,
			$this->cipher
		);
		$settings->save_gmail_sender( 'gmail@example.com', 'Gmail Test' );

		// Step 5 — Record the SMTP config revision AFTER Gmail operations.
		$items_after     = $settings->get_configurations();
		$revision_after  = null;
		foreach ( $items_after as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$revision_after = $item['revision'];
				break;
			}
		}
		$this->assertNotNull( $revision_after, 'SMTP item revision must still exist after Gmail operations.' );

		// Step 6 — Assert the revision is unchanged.
		$this->assertSame(
			$revision_before,
			$revision_after,
			'SMTP named configuration revision must NOT change when Gmail credentials are saved.'
		);

		// Step 7 — Restore SMTP: set active provider back to smtp.
		$settings->configure( 'select', $smtp_id );
		$this->assertSame( 'smtp', $settings->get_active_provider_id() );
		$smtp_settings = $settings->get_smtp_settings();
		$this->assertSame( 'smtp.example.com', $smtp_settings['host'] );
		$this->assertSame( 'smtp@example.com', $smtp_settings['from_email'] );

		// Step 8 — Verify login (username) survives the round trip.
		$smtp_config = $settings->get_smtp_config();
		$this->assertSame( 'user', $smtp_config['username'], 'SMTP username must be restored after switching back from Gmail.' );
	}

	/**
	 * Gmail verification resets and test-email evidence writes do not alter the
	 * SMTP named configuration item's revision.
	 *
	 * save_gmail_tokens() resets provider.verified and calls with_diagnostic_revision();
	 * the revision guard must prevent the SMTP item from being touched.
	 */
	public function test_verification_and_evidence_writes_do_not_contaminate_smtp_named_config_revision(): void {
		// Step 1 — Set up SMTP with named config (same seeding as main round-trip test).
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array(
			'provider' => array( 'active' => 'smtp' ),
			'smtp'     => array(
				'host'       => 'smtp.example.com',
				'port'       => 587,
				'encryption' => 'tls',
				'from_email' => 'smtp@example.com',
				'from_name'  => 'SMTP Test',
				'username'   => 'user',
				'password'   => 'secret-password-123',
			),
		) );
		$settings->configure( 'import' );
		$items   = $settings->get_configurations();
		$smtp_id = null;
		foreach ( $items as $item ) {
			if ( 'smtp' === $item['provider'] ) {
				$smtp_id = $item['id'];
				break;
			}
		}
		$this->assertNotNull( $smtp_id );

		// Step 2 — Record revision before Gmail verification operations.
		$revision_before = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$revision_before = $item['revision'];
				break;
			}
		}
		$this->assertNotNull( $revision_before );

		// Step 3 — Save Gmail client (clears tokens, fires verification reset).
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );

		// Step 4 — Save Gmail tokens (resets provider.verified, calls with_diagnostic_revision).
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			time() + 7200,
			$this->cipher
		);

		// Step 5 — Inject test-email evidence into the option store (simulates mark_provider_verified
		// + test_email_accepted_at being written — these go through save() not through_diagnostic_revision()).
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$raw['provider']['verified']               = true;
		$raw['provider']['verified_at']            = date( 'c' );
		$raw['provider']['test_email_accepted_at'] = date( 'c' );
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;

		// Step 6 — Check SMTP item revision is unchanged.
		$settings2      = new SettingsRepository( $this->cipher );
		$revision_after = null;
		foreach ( $settings2->get_configurations() as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$revision_after = $item['revision'];
				break;
			}
		}
		$this->assertNotNull( $revision_after );
		$this->assertSame(
			$revision_before,
			$revision_after,
			'Gmail verification resets and evidence writes must not alter the SMTP named config revision.'
		);
	}
}
