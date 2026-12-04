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

/**
 * Named SMTP configuration round-trip tests for Gmail integration.
 */
final class GmailNamedConfigRoundTripTest extends TestCase {

	/**
	 * Credential cipher used throughout the tests.
	 *
	 * @var CredentialCipher
	 */
	private CredentialCipher $cipher;

	private const CLIENT_ID     = '1234567890-roundtrip.apps.googleusercontent.com';
	private const CLIENT_SECRET = 'GOCSPx-roundtrip_test_secret_ok';
	private const ACCESS_TOKEN  = 'ya29.roundtrip_access_token';
	private const REFRESH_TOKEN = 'roundtrip_refresh_token_value';

	/**
	 * Sets up global test state before each test.
	 */
	protected function setUp(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->cipher                              = new CredentialCipher( base64_encode( str_repeat( 'r', 32 ) ) );
		$GLOBALS['_test_wp_options']               = array();
		$GLOBALS['_test_wp_option_write_failures'] = array();
		$GLOBALS['_test_wp_actions']               = array();
		$GLOBALS['_test_wp_added_actions']         = array();
		$GLOBALS['_test_current_user_can']         = array(
			Capabilities::MANAGE_SETTINGS => true,
			'manage_options'              => true,
		);
	}

	/**
	 * Tears down global test state after each test.
	 */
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
		$settings->save(
			array(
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
			)
		);

		// Step 2 — Import SMTP into named configurations.
		$settings->configure( 'import' );
		$items = $settings->get_configurations();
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
		$items_before    = $settings->get_configurations();
		$revision_before = null;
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
		$items_after    = $settings->get_configurations();
		$revision_after = null;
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
	 * The save_gmail_tokens() method resets provider.verified and calls with_diagnostic_revision();
	 * the revision guard must prevent the SMTP item from being touched.
	 */
	public function test_verification_and_evidence_writes_do_not_contaminate_smtp_named_config_revision(): void {
		// Step 1 — Set up SMTP with named config (same seeding as main round-trip test).
		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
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
			)
		);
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
		$raw                                       = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$raw['provider']['verified']               = true;
		$raw['provider']['verified_at']            = gmdate( 'c' );
		$raw['provider']['test_email_accepted_at'] = gmdate( 'c' );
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

	/**
	 * P2 Finding 2: SMTP that starts unverified must not inherit Gmail verification
	 * progress when switching back after Gmail-only verification.
	 *
	 * Scenario:
	 *   - Named SMTP configuration, unverified, no accepted test email.
	 *   - Switch to Gmail.
	 *   - Gmail-only: mark provider verified and mark test email accepted.
	 *   - Reselect SMTP through configure('select').
	 *   - SMTP must still show verified=false, no test_email_accepted_at.
	 *   - SMTP credentials, revision, and catalogue entry must be preserved.
	 *
	 * FAILS on unpatched head: NamedConfigurations::select() snapshots Gmail's progress
	 * at $data['diagnostic_revision'] (= the SMTP item's revision), so SMTP inherits
	 * Gmail's verified+test_email_accepted_at state.
	 */
	public function test_smtp_does_not_inherit_gmail_verification_progress_on_switch_back(): void {
		// Step 1 — Set up SMTP with named configuration (unverified).
		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.com',
					'port'       => 587,
					'encryption' => 'tls',
					'from_email' => 'smtp@example.com',
					'from_name'  => 'SMTP Test',
					'username'   => 'smtpuser',
					'password'   => 'secret-password-123',
				),
			)
		);
		$settings->configure( 'import' );

		$smtp_id = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( 'smtp' === $item['provider'] ) {
				$smtp_id = $item['id'];
				break;
			}
		}
		$this->assertNotNull( $smtp_id, 'SMTP named configuration must exist after import.' );
		$smtp_revision_before = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$smtp_revision_before = $item['revision'];
				break;
			}
		}
		$this->assertNotNull( $smtp_revision_before );

		// Confirm SMTP starts unverified.
		$this->assertFalse(
			$settings->is_provider_verified(),
			'Precondition: SMTP must start unverified.'
		);
		$this->assertFalse(
			$settings->has_accepted_test_email(),
			'Precondition: SMTP must have no accepted test email.'
		);

		// Step 2 — Switch to Gmail and configure it.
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

		// Step 3 — Record Gmail-only verification and accepted test email.
		$settings->mark_provider_verified();
		$settings->mark_test_email_accepted();

		$this->assertTrue( $settings->is_provider_verified(), 'Gmail must be verified.' );
		$this->assertTrue( $settings->has_accepted_test_email(), 'Gmail must have an accepted test email.' );

		// Step 4 — Reselect SMTP through the normal configuration path.
		$settings->configure( 'select', $smtp_id );

		$this->assertSame( 'smtp', $settings->get_active_provider_id() );

		// SMTP must NOT inherit Gmail's verification progress.
		// FAILS on unpatched head: select() uses diagnostic_revision (= SMTP revision) as the
		// snapshot key, overwriting it with Gmail's progress, then SMTP reads it back.
		$this->assertFalse(
			$settings->is_provider_verified(),
			'SMTP must not be verified after switching back from Gmail.'
		);
		$this->assertFalse(
			$settings->has_accepted_test_email(),
			'SMTP must not have an accepted test email after switching back from Gmail.'
		);

		// SMTP credentials must be intact.
		$smtp_config = $settings->get_smtp_config();
		$this->assertSame( 'smtp.example.com', $smtp_config['host'] );
		$this->assertSame( 'smtpuser', $smtp_config['username'] );

		// SMTP revision must be unchanged.
		$smtp_revision_after = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$smtp_revision_after = $item['revision'];
				break;
			}
		}
		$this->assertSame(
			$smtp_revision_before,
			$smtp_revision_after,
			'SMTP item revision must be unchanged after switching back from Gmail.'
		);
	}

	/**
	 * SMTP that earned its own verification before the Gmail switch must retain it
	 * after switching back.
	 *
	 * MUST still pass on unpatched head (this is a preserved-behavior regression guard):
	 * verify SMTP, switch to Gmail, switch back — SMTP keeps its own progress.
	 */
	public function test_smtp_retains_its_own_progress_after_gmail_round_trip(): void {
		// Set up and verify SMTP.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.com',
					'port'       => 587,
					'encryption' => 'tls',
					'from_email' => 'smtp@example.com',
					'from_name'  => 'SMTP Test',
					'username'   => 'smtpuser',
					'password'   => 'secret-password-123',
				),
			)
		);
		$settings->configure( 'import' );

		$smtp_id = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( 'smtp' === $item['provider'] ) {
				$smtp_id = $item['id'];
				break;
			}
		}
		$this->assertNotNull( $smtp_id );

		// Verify SMTP itself.
		$settings->mark_test_email_accepted();
		$this->assertTrue( $settings->is_provider_verified() );
		$this->assertTrue( $settings->has_accepted_test_email() );

		// Switch to Gmail and configure + verify it.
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
		$settings->mark_test_email_accepted();

		// Switch back to SMTP.
		$settings->configure( 'select', $smtp_id );

		$this->assertSame( 'smtp', $settings->get_active_provider_id() );
		// SMTP retains its own pre-Gmail verification.
		$this->assertTrue(
			$settings->is_provider_verified(),
			'SMTP must retain its own verification progress after Gmail round-trip.'
		);
		$this->assertTrue(
			$settings->has_accepted_test_email(),
			'SMTP must retain its own accepted test email after Gmail round-trip.'
		);
	}
}
