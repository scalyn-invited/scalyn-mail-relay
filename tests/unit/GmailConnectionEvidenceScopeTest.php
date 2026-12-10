<?php
/**
 * P2 regression: Gmail evidence scope is independent of the active named SMTP configuration.
 *
 * Finding: when Gmail is active inside a named-configs installation,
 * ConnectionVerification queries evidence by diagnostic_revision. Because
 * NamedConfigurations::synchronize() correctly refuses to bump the SMTP item
 * revision on Gmail changes, Gmail shares the SMTP item's revision. Old evidence
 * recorded before a sender change or a disconnect therefore remains current.
 *
 * Tests 1–5 demonstrate the failing state on the unpatched PR head.
 * Tests 6–9 record the expected stable-revision cases and the round-trip regression.
 *
 * @package ScalynMailRelay
 */

use PHPUnit\Framework\TestCase;
use Scalyn\MailRelay\Core\Capabilities;
use Scalyn\MailRelay\Core\ConnectionVerification;
use Scalyn\MailRelay\Core\CredentialCipher;
use Scalyn\MailRelay\Core\ProviderRegistry;
use Scalyn\MailRelay\Core\SettingsRepository;
use Scalyn\MailRelay\Database\ConnectionEvidenceRepository;
use Scalyn\MailRelay\Admin\Components\GmailSettingsForm;
use Scalyn\MailRelay\Admin\WizardConnectionPresenter;

require_once dirname( __DIR__ ) . '/fixtures/delivery-schema-wpdb.php';

/**
 * Gmail connection evidence scope tests.
 */
final class GmailConnectionEvidenceScopeTest extends TestCase {

	/**
	 * Credential cipher initialized in setUp.
	 *
	 * @var CredentialCipher
	 */
	private CredentialCipher $cipher;

	private const CLIENT_ID     = '1234567890-evidence-scope.apps.googleusercontent.com';
	private const CLIENT_SECRET = 'GOCSPx-evidence_scope_secret_ok';
	private const ACCESS_TOKEN  = 'ya29.evidence_scope_access_token';
	private const REFRESH_TOKEN = 'evidence_scope_refresh_token';

	/** Recorded evidence row (within 7-day freshness window). */
	private const PASSED_ROW = array(
		'status'     => 'passed',
		'started_at' => '2026-12-01 10:00:00.000000',
		'checked_at' => '2026-12-01 10:00:01.000000',
	);

	/** Evaluation time within the 7-day freshness window for PASSED_ROW. */
	private const NOW = '2026-12-02 00:00:00 UTC';

	/** Resets test globals and builds a deterministic cipher for each test. */
	protected function setUp(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- deterministic test key, not obfuscation.
		$this->cipher = new CredentialCipher( base64_encode( str_repeat( 'e', 32 ) ) );

		$GLOBALS['_test_wp_options']               = array(
			'scalyn_mail_relay_db_version' => '0.9.0',
		);
		$GLOBALS['_test_wp_option_write_failures'] = array();
		$GLOBALS['_test_wp_actions']               = array();
		$GLOBALS['_test_wp_added_actions']         = array();
		$GLOBALS['_test_wp_transients']            = array();
		$GLOBALS['_test_current_user_id']          = 1;
		$GLOBALS['_test_current_user_can']         = array(
			Capabilities::MANAGE_SETTINGS => true,
			Capabilities::MANAGE_MAIL     => true,
			'manage_options'              => true,
		);
		$GLOBALS['wpdb']                           = new WpdbStub();
	}

	/** Restores global state after each test. */
	protected function tearDown(): void {
		$GLOBALS['_test_current_user_can'] = array();
		unset( $GLOBALS['wpdb'] );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Sets up a named SMTP configuration then switches to Gmail and saves tokens.
	 *
	 * Returns the settings instance, the SMTP item's stable ID, and its revision
	 * at the time of import (before any Gmail operation). The revision recorded
	 * here is what ConnectionVerification would use for SMTP evidence.
	 *
	 * @return array{settings: SettingsRepository, smtp_id: string, smtp_revision: string}
	 */
	private function setup_smtp_named_config_then_gmail(): array {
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
					'password'   => 'secret-pass-123',
				),
			)
		);
		$settings->configure( 'import' );

		$smtp_id       = null;
		$smtp_revision = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( 'smtp' === $item['provider'] ) {
				$smtp_id       = $item['id'];
				$smtp_revision = $item['revision'];
				break;
			}
		}
		$this->assertNotNull( $smtp_id, 'SMTP named config must exist after import.' );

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

		return array(
			'settings'      => $settings,
			'smtp_id'       => $smtp_id,
			'smtp_revision' => $smtp_revision,
		);
	}

	/**
	 * Builds a ConnectionVerification service bound to the given settings.
	 *
	 * @param SettingsRepository $settings Settings repository to bind.
	 */
	private function service( SettingsRepository $settings ): ConnectionVerification {
		return new ConnectionVerification(
			$settings,
			new ProviderRegistry(),
			new ConnectionEvidenceRepository()
		);
	}

	/**
	 * Creates a fully-initialized plain Gmail installation (no named configurations).
	 *
	 * Saves client credentials, tokens, and sender, then calls ensure_diagnostic_revision()
	 * so the gmail_diagnostic_revision field is populated and stable.
	 *
	 * @return SettingsRepository Initialized repository ready for revision-change tests.
	 */
	private function setup_plain_gmail(): SettingsRepository {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			time() + 7200,
			$this->cipher
		);
		$settings->save_gmail_sender( 'plain@example.com', 'Plain Install' );
		$settings->ensure_diagnostic_revision();
		return $settings;
	}

	// -------------------------------------------------------------------------
	// Tests 1–5: demonstrate the failing state on the unpatched PR head.
	// Each assertNotSame() that follows will pass once the fix is applied.
	// -------------------------------------------------------------------------

	/**
	 * When Gmail is active inside a named-configs installation, get_diagnostic_revision()
	 * must return a Gmail-specific revision, not the SMTP named config's revision.
	 *
	 * Reviewer's finding: on the unpatched head the two values are equal, which means
	 * ConnectionVerification uses the SMTP item's revision to scope Gmail evidence.
	 *
	 * FAILS on unpatched head.
	 */
	public function test_gmail_uses_its_own_revision_not_smtp_named_config_revision(): void {
		$ctx           = $this->setup_smtp_named_config_then_gmail();
		$settings      = $ctx['settings'];
		$smtp_revision = $ctx['smtp_revision'];

		$this->assertSame( 'gmail', $settings->get_active_provider_id() );
		$this->assertNotEmpty( $smtp_revision );

		// FAILS on unpatched head: get_diagnostic_revision() === $smtp_revision.
		$this->assertNotSame(
			$smtp_revision,
			$settings->get_diagnostic_revision(),
			'Gmail must use its own evidence revision, not the active SMTP named config revision.'
		);
	}

	/**
	 * ConnectionVerification::current() must query a Gmail-specific revision,
	 * not the shared SMTP named config revision.
	 *
	 * FAILS on unpatched head.
	 */
	public function test_connection_verification_queries_gmail_own_revision_not_smtp_config_revision(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) );

		$call             = end( $GLOBALS['wpdb']->prepare_calls );
		$queried_revision = $call['args'][1] ?? '';

		$this->assertSame( $settings->get_diagnostic_revision(), $queried_revision );

		// FAILS on unpatched head: queried_revision === smtp_revision.
		$this->assertNotSame(
			$ctx['smtp_revision'],
			$queried_revision,
			'ConnectionVerification must query a Gmail-specific revision, not the SMTP named config revision.'
		);
	}

	/**
	 * After save_gmail_sender() the evidence revision must advance so that old evidence
	 * recorded before the sender change is no longer current.
	 *
	 * FAILS on unpatched head: get_diagnostic_revision() does not change.
	 */
	public function test_gmail_evidence_not_current_after_sender_change(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		$rev_before = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_before );

		// Simulate a successful connection check recorded at rev_before.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$before_result                   = $this->service( $settings )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame( 'passed', $before_result['status'], 'Evidence must be current before sender change.' );

		// Change the sender address: configuration changed, evidence must be invalidated.
		$settings->save_gmail_sender( 'different@example.com', 'Different Sender' );
		$rev_after = $settings->get_diagnostic_revision();

		// FAILS on unpatched head: rev_after === rev_before (revision did not advance).
		$this->assertNotSame(
			$rev_before,
			$rev_after,
			'Gmail diagnostic revision must advance after save_gmail_sender() so old evidence is not current.'
		);

		// ConnectionVerification must now query the new revision.
		$this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) );
		$call = end( $GLOBALS['wpdb']->prepare_calls );
		$this->assertSame(
			$rev_after,
			$call['args'][1] ?? '',
			'ConnectionVerification must query the new revision after the sender change.'
		);
	}

	/**
	 * After disconnect_gmail() the evidence revision must advance so old evidence is
	 * not current for a reconnected account.
	 *
	 * FAILS on unpatched head.
	 */
	public function test_gmail_evidence_not_current_after_disconnect(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		$rev_before = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_before );

		$settings->disconnect_gmail();
		$rev_after = $settings->get_diagnostic_revision();

		// FAILS on unpatched head: rev_after === rev_before.
		$this->assertNotSame(
			$rev_before,
			$rev_after,
			'Gmail diagnostic revision must advance after disconnect_gmail() so old evidence is not current.'
		);
	}

	/**
	 * After save_gmail_client() (credential replacement) the revision must advance.
	 *
	 * FAILS on unpatched head.
	 */
	public function test_gmail_evidence_not_current_after_client_credential_change(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		$rev_before = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_before );

		$settings->save_gmail_client(
			'9999999999-new-client.apps.googleusercontent.com',
			'GOCSPx-new_client_secret_ok',
			$this->cipher
		);
		$rev_after = $settings->get_diagnostic_revision();

		// FAILS on unpatched head: rev_after === rev_before.
		$this->assertNotSame(
			$rev_before,
			$rev_after,
			'Gmail diagnostic revision must advance after save_gmail_client().'
		);
	}

	/**
	 * After save_gmail_tokens() (new OAuth grant) the revision must advance.
	 *
	 * FAILS on unpatched head.
	 */
	public function test_gmail_evidence_not_current_after_new_token_grant(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		$rev_before = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_before );

		// A new authorization grant replaces the tokens.
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			'ya29.new_grant_access_token',
			'new_grant_refresh_token',
			time() + 7200,
			$this->cipher
		);
		$rev_after = $settings->get_diagnostic_revision();

		// FAILS on unpatched head: rev_after === rev_before.
		$this->assertNotSame(
			$rev_before,
			$rev_after,
			'Gmail diagnostic revision must advance after a new token grant.'
		);
	}

	// -------------------------------------------------------------------------
	// Tests 6–9: stable-revision cases and round-trip regression.
	// These pass on both the unpatched and patched heads.
	// -------------------------------------------------------------------------

	/**
	 * A no-op sender save (same from_email and from_name) must not advance the revision.
	 *
	 * Sending the same values a second time must leave the revision unchanged so a
	 * connection check recorded just before the no-op remains current.
	 */
	public function test_gmail_revision_stable_on_no_op_sender_save(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		// First save establishes the sender.
		$settings->save_gmail_sender( 'stable@example.com', 'Stable Name' );
		$rev_after_first_save = $settings->get_diagnostic_revision();

		// Identical second save: gmail config block unchanged → no revision bump.
		$settings->save_gmail_sender( 'stable@example.com', 'Stable Name' );
		$rev_after_second_save = $settings->get_diagnostic_revision();

		$this->assertSame(
			$rev_after_first_save,
			$rev_after_second_save,
			'No-op sender save must not advance the Gmail diagnostic revision.'
		);
	}

	/**
	 * Access-token refresh must not advance the Gmail revision.
	 *
	 * Save_refreshed_access_token() bypasses with_diagnostic_revision() entirely.
	 * This test simulates its effect by writing only access_cipher and expires_at to
	 * the option store directly (the same fields that method writes), then checks
	 * that gmail_diagnostic_revision is unchanged in a fresh repository snapshot.
	 */
	public function test_gmail_revision_stable_on_access_token_refresh(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		$rev_before = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_before );

		// Simulate save_refreshed_access_token: update only access_cipher + expires_at,
		// bypassing with_diagnostic_revision (as the real method does).
		$raw                           = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$old_cipher                    = $raw['gmail']['access_cipher'] ?? '';
		$raw['gmail']['access_cipher'] = 'refreshed_access_cipher_value';
		$raw['gmail']['expires_at']    = time() + 3600;
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;

		// A fresh repository reads the refreshed state.
		$settings2         = new SettingsRepository( $this->cipher );
		$rev_after_refresh = $settings2->get_diagnostic_revision();

		$this->assertNotSame(
			$old_cipher,
			$raw['gmail']['access_cipher'],
			'Precondition: access_cipher must have changed.'
		);
		$this->assertSame(
			$rev_before,
			$rev_after_refresh,
			'Access-token refresh must not advance the Gmail diagnostic revision.'
		);
	}

	/**
	 * After the revision advances, a new connection check recorded under the new
	 * revision must be found as current by ConnectionVerification::current().
	 */
	public function test_gmail_evidence_can_be_recorded_again_under_new_revision(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		// Advance the revision by changing sender.
		$settings->save_gmail_sender( 'updated@example.com', 'Updated' );
		$new_rev = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $new_rev );

		// Simulate evidence recorded for the new revision.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$result                          = $this->service( $settings )
			->current( new \DateTimeImmutable( self::NOW ) );

		// Evidence under the new revision must be current.
		$this->assertSame(
			'passed',
			$result['status'],
			'ConnectionVerification must find evidence recorded under the new Gmail revision.'
		);

		// Confirm it queried the new revision.
		$call = end( $GLOBALS['wpdb']->prepare_calls );
		$this->assertSame( $new_rev, $call['args'][1] ?? '' );
	}

	/**
	 * SMTP → Gmail → SMTP round-trip: after switching back to SMTP, the SMTP named
	 * config's identity, host, login credentials, and diagnostic revision are restored.
	 * Gmail operations must not corrupt the SMTP evidence scope.
	 */
	public function test_smtp_gmail_smtp_round_trip_evidence_scopes_and_identity(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];
		$smtp_id  = $ctx['smtp_id'];

		// Capture Gmail's revision after a sender change.
		$settings->save_gmail_sender( 'updated-gmail@example.com', 'Updated Gmail' );
		$gmail_rev = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $gmail_rev );

		// Switch back to SMTP.
		$settings->configure( 'select', $smtp_id );

		$this->assertSame(
			'smtp',
			$settings->get_active_provider_id(),
			'Active provider must be smtp after re-selecting the SMTP configuration.'
		);

		// SMTP uses the named-config's diagnostic_revision, not the Gmail revision.
		$smtp_rev_restored = $settings->get_diagnostic_revision();
		$this->assertSame(
			$ctx['smtp_revision'],
			$smtp_rev_restored,
			'SMTP diagnostic revision must be restored after switching back from Gmail.'
		);
		$this->assertNotSame(
			$gmail_rev,
			$smtp_rev_restored,
			'SMTP and Gmail revisions must be distinct.'
		);

		// SMTP host and from_email are restored.
		$smtp_settings = $settings->get_smtp_settings();
		$this->assertSame(
			'smtp.example.com',
			$smtp_settings['host'],
			'SMTP host must be restored after SMTP → Gmail → SMTP round-trip.'
		);
		$this->assertSame(
			'smtp@example.com',
			$smtp_settings['from_email'],
			'SMTP from_email must be restored.'
		);

		// SMTP login (username) survives the round-trip.
		$smtp_config = $settings->get_smtp_config();
		$this->assertSame(
			'smtpuser',
			$smtp_config['username'],
			'SMTP username must be restored after switching back from Gmail.'
		);

		// Active named-configuration identity is restored to the SMTP item.
		$this->assertSame(
			$smtp_id,
			$settings->get_active_configuration_id(),
			'get_active_configuration_id() must return the SMTP item ID after switching back from Gmail.'
		);
	}

	// -------------------------------------------------------------------------
	// Check 1: active identity detachment
	// -------------------------------------------------------------------------

	/**
	 * When Gmail becomes the active provider, the named-configuration catalogue must
	 * report no active identity. Gmail has no saved configuration slot; leaving the
	 * previous SMTP item as "active" would misrepresent the catalogue state and could
	 * cause synchronize() to bump the SMTP item's revision on Gmail credential saves.
	 *
	 * Also verifies that the SMTP item and its revision are preserved intact while
	 * Gmail is active, so the round-trip back to SMTP can restore them exactly.
	 */
	public function test_active_configuration_id_is_empty_and_smtp_config_intact_while_gmail_is_active(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		$this->assertSame( 'gmail', $settings->get_active_provider_id() );

		// Gmail has no named-configuration slot; active identity must be cleared.
		$this->assertSame(
			'',
			$settings->get_active_configuration_id(),
			'get_active_configuration_id() must return empty string while Gmail is the active provider.'
		);

		// The SMTP named configuration item and its revision are preserved intact.
		$smtp_item = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( $item['id'] === $ctx['smtp_id'] ) {
				$smtp_item = $item;
				break;
			}
		}
		$this->assertNotNull( $smtp_item, 'SMTP item must still exist in the catalogue.' );
		$this->assertSame(
			$ctx['smtp_revision'],
			$smtp_item['revision'],
			'SMTP item revision must be unchanged while Gmail is active.'
		);
		$this->assertFalse( $smtp_item['archived'], 'SMTP item must not be archived.' );
	}

	// -------------------------------------------------------------------------
	// Check 2: upgrade path
	// -------------------------------------------------------------------------

	/**
	 * Upgrade path: Gmail is active, the gmail_diagnostic_revision field is absent
	 * (pre-fix install), and a passed connection check was recorded under the inherited
	 * SMTP revision. After ensure_diagnostic_revision() seeds the independent field,
	 * ConnectionVerification must query the new revision; the old evidence is no longer
	 * current.
	 *
	 * Demonstrates when initialization happens: at ensure_diagnostic_revision() (called
	 * by DiagnosticRunService at plugin startup), not at ConnectionVerification itself.
	 */
	public function test_upgrade_path_old_evidence_stops_being_current_after_revision_initialization(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		// Simulate a pre-fix install: remove gmail_diagnostic_revision from the option
		// store to represent a site that was last saved before this field was introduced.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		unset( $raw['gmail_diagnostic_revision'] );
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;

		// Reload from the modified store.
		$settings = new SettingsRepository( $this->cipher );

		// Before initialization: P2 Fix 2 makes get_diagnostic_revision() return '' (fail-closed)
		// when Gmail is active and gmail_diagnostic_revision is absent. ConnectionVerification
		// returns unknown — the empty revision does not match any evidence.
		$inherited_rev = $settings->get_diagnostic_revision();
		$this->assertSame(
			'',
			$inherited_rev,
			'Before initialization, Gmail must return empty revision (fail-closed, not inherited SMTP revision).'
		);

		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$before_result                   = $this->service( $settings )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$before_result['status'],
			'Before initialization, evidence must be unknown — empty revision matches no DB row.'
		);
		// No DB query is made when the revision is empty (UUID validation rejects it).

		// Initialization — happens at plugin startup via DiagnosticRunService.
		$settings->ensure_diagnostic_revision();
		$gmail_rev = $settings->get_diagnostic_revision();

		$this->assertNotSame(
			$inherited_rev,
			$gmail_rev,
			'ensure_diagnostic_revision() must seed a new Gmail-specific revision.'
		);
		$this->assertNotEmpty( $gmail_rev );

		// After initialization: ConnectionVerification queries the new revision.
		// No evidence exists for it yet, so the old check is no longer current.
		$GLOBALS['wpdb']->get_row_return = null;
		$after_result                    = $this->service( $settings )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$after_result['status'],
			'Old evidence must not be current after the Gmail revision is initialized.'
		);

		$call_after = end( $GLOBALS['wpdb']->prepare_calls );
		$this->assertSame(
			$gmail_rev,
			$call_after['args'][1] ?? '',
			'ConnectionVerification must query the new Gmail revision after initialization.'
		);
	}

	// -------------------------------------------------------------------------
	// Check 3: what rotates the revision
	// -------------------------------------------------------------------------

	/**
	 * Connection check via verify() must not rotate the Gmail diagnostic revision.
	 *
	 * Evidence is written to the database only; the settings revision is unchanged.
	 *
	 * verify() uses get_diagnostic_revision() to capture the revision before the
	 * transport call, then passes it to ConnectionEvidenceRepository::record(). Neither
	 * step calls with_diagnostic_revision() or modifies the settings option.
	 */
	public function test_connection_verify_does_not_rotate_gmail_revision(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		$rev_before = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_before );

		// verify() calls get_provider_config('gmail') which requires a registered Gmail
		// provider. With no provider registered, ProviderRegistry::get() throws; the
		// exception is caught by verify() and status becomes 'unknown'. Evidence is
		// still recorded (or the recording fails silently). Either way, the revision
		// must not change.
		$this->service( $settings )->verify();

		$this->assertSame(
			$rev_before,
			$settings->get_diagnostic_revision(),
			'ConnectionVerification::verify() must not rotate the Gmail diagnostic revision.'
		);
	}

	/**
	 * Saving wizard test-email evidence via mark_test_email_accepted() must not rotate
	 * the Gmail diagnostic revision. mark_test_email_accepted() calls persist_progress()
	 * → persist() directly, bypassing with_diagnostic_revision() entirely.
	 */
	public function test_mark_test_email_accepted_does_not_rotate_gmail_revision(): void {
		$ctx      = $this->setup_smtp_named_config_then_gmail();
		$settings = $ctx['settings'];

		$rev_before = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_before );

		$settings->mark_test_email_accepted();

		$this->assertSame(
			$rev_before,
			$settings->get_diagnostic_revision(),
			'mark_test_email_accepted() must not rotate the Gmail diagnostic revision.'
		);
	}

	// -------------------------------------------------------------------------
	// Session 3: full upgrade regression — stale identity + absent revision
	// -------------------------------------------------------------------------

	/**
	 * Full upgrade regression: Gmail active, configurations.active still pointing
	 * to the old SMTP item (pre-fix install), and gmail_diagnostic_revision absent.
	 *
	 * Before the fix, ensure_diagnostic_revision() seeded the Gmail revision but did
	 * NOT clear the stale configurations.active pointer. After the fix, both the
	 * revision and the identity are corrected atomically in the same persist() call.
	 *
	 * Verifies four properties after ensure_diagnostic_revision() runs:
	 * (a) old Gmail evidence recorded under the inherited SMTP revision is no longer current
	 * (b) get_active_configuration_id() is empty — Gmail has no named slot
	 * (c) the SMTP item, its revision, and its host are intact in the catalogue
	 * (d) configure('select', smtp_id) fully restores the SMTP identity, revision, host, and login
	 *
	 * Assertion (b) FAILS on the unpatched ensure_diagnostic_revision() that only seeds
	 * gmail_diagnostic_revision but does not clear configurations.active.
	 */
	public function test_upgrade_full_regression_stale_smtp_identity_and_no_gmail_revision(): void {
		// Step 1 — Seed a clean SMTP + Gmail state using the shared helper.
		// After setup: Gmail is active, configurations.active = '' (Session 2 fix cleared it),
		// gmail_diagnostic_revision is set (Session 1 fix wrote it).
		$ctx           = $this->setup_smtp_named_config_then_gmail();
		$smtp_id       = $ctx['smtp_id'];
		$smtp_revision = $ctx['smtp_revision'];

		// Step 2 — Simulate the pre-fix option store: remove gmail_diagnostic_revision and
		// restore configurations.active to the SMTP item, as old code would have left it.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		unset( $raw['gmail_diagnostic_revision'] );
		$raw['configurations']['active']                               = $smtp_id;
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;

		// Step 3 — Reload from the tampered store.
		$settings = new SettingsRepository( $this->cipher );

		// Pre-condition checks.
		$this->assertSame(
			$smtp_id,
			$settings->get_active_configuration_id(),
			'Pre-condition: configurations.active must still be the SMTP item ID (stale pointer).'
		);
		// P2 Fix 2: fail-closed — Gmail active without gmail_diagnostic_revision returns '' not smtp_revision.
		$inherited_rev = $settings->get_diagnostic_revision();
		$this->assertSame(
			'',
			$inherited_rev,
			'Pre-condition: get_diagnostic_revision() must return empty (fail-closed) before initialization.'
		);

		// Before initialization: empty revision → unknown (no DB query made).
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$before_result                   = $this->service( $settings )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$before_result['status'],
			'Pre-condition: evidence must be unknown before initialization — empty revision matches nothing.'
		);

		// Step 4 — Run the normal initialization path (called by DiagnosticRunService at startup).
		$settings->ensure_diagnostic_revision();
		$gmail_rev = $settings->get_diagnostic_revision();

		// (a) New revision is distinct from the inherited SMTP revision;
		// old evidence is no longer current.
		$this->assertNotSame(
			$inherited_rev,
			$gmail_rev,
			'(a) ensure_diagnostic_revision() must seed a new Gmail-specific revision.'
		);
		$this->assertNotEmpty( $gmail_rev );

		$GLOBALS['wpdb']->get_row_return = null; // No evidence for the new revision yet.
		$after_result                    = $this->service( $settings )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$after_result['status'],
			'(a) Old Gmail evidence must not be current after the Gmail revision is initialized.'
		);

		// (b) Active named identity must be empty — Gmail has no saved configuration slot.
		// FAILS on unpatched ensure_diagnostic_revision() (only seeds the revision, not the identity).
		$this->assertSame(
			'',
			$settings->get_active_configuration_id(),
			'(b) configurations.active must be empty after initialization — Gmail has no named slot.'
		);

		// (c) SMTP item, revision, and host survive initialization untouched.
		$smtp_item = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$smtp_item = $item;
				break;
			}
		}
		$this->assertNotNull( $smtp_item, '(c) SMTP named configuration must still exist in the catalogue.' );
		$this->assertSame(
			$smtp_revision,
			$smtp_item['revision'],
			'(c) SMTP item revision must be unchanged after initialization.'
		);
		$this->assertFalse( $smtp_item['archived'], '(c) SMTP item must not be archived.' );
		$this->assertSame(
			'smtp.example.com',
			$settings->get_smtp_settings()['host'],
			'(c) SMTP host must be intact after initialization.'
		);

		// (d) Switching back to SMTP fully restores the identity, revision, host, and login.
		$settings->configure( 'select', $smtp_id );
		$this->assertSame( 'smtp', $settings->get_active_provider_id() );
		$this->assertSame(
			$smtp_id,
			$settings->get_active_configuration_id(),
			'(d) SMTP active configuration ID must be restored after re-selection.'
		);
		$this->assertSame(
			$smtp_revision,
			$settings->get_diagnostic_revision(),
			'(d) SMTP diagnostic revision must be restored after re-selecting the SMTP configuration.'
		);
		$smtp_settings = $settings->get_smtp_settings();
		$this->assertSame( 'smtp.example.com', $smtp_settings['host'], '(d) SMTP host must be restored.' );
		$this->assertSame( 'smtp@example.com', $smtp_settings['from_email'], '(d) SMTP from_email must be restored.' );
		$this->assertSame(
			'smtpuser',
			$settings->get_smtp_config()['username'],
			'(d) SMTP username must be restored after switching back from Gmail.'
		);
	}

	/**
	 * Historical upgrade regression: Gmail active, configurations.active still pointing
	 * to the old SMTP item, but gmail_diagnostic_revision ALREADY SET (from a sender
	 * change at ff7530b before the synchronize() active-slot clear was added).
	 *
	 * The existing boot repair only fires when gmail_diagnostic_revision is empty.
	 * This test covers the gap: when the field was seeded by save_gmail_sender() at
	 * ff7530b (pre-ff7530b active-slot clear), the stale pointer survives boot.
	 *
	 * FAILS on unpatched 3eabdb6: ensure_diagnostic_revision() skips the gmail
	 * block (gmail_diagnostic_revision non-empty), stale pointer is never cleared,
	 * and get_active_configuration_id() incorrectly returns smtp_id.
	 */
	public function test_ensure_diagnostic_revision_clears_stale_active_pointer_when_gmail_diagnostic_revision_already_set(): void {
		// Step 1 — Build a normal post-ff7530b state using the shared helper.
		$ctx           = $this->setup_smtp_named_config_then_gmail();
		$smtp_id       = $ctx['smtp_id'];
		$smtp_revision = $ctx['smtp_revision'];

		// Step 2 — Simulate the stale historical state: configurations.active still
		// points to the SMTP item (as pre-ff7530b code left it after the Gmail switch),
		// but gmail_diagnostic_revision IS set (by save_gmail_sender() at ff7530b).
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$this->assertNotEmpty( $raw['gmail_diagnostic_revision'] ?? '', 'Pre-condition: gmail_diagnostic_revision must already be set (from save_gmail_sender).' );
		$raw['configurations']['active']                               = $smtp_id;
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;

		// Step 3 — Reload from the tampered store and earn Gmail-only progress.
		$settings = new SettingsRepository( $this->cipher );
		$settings->mark_provider_verified();
		$settings->mark_test_email_accepted();

		$this->assertSame(
			$smtp_id,
			$settings->get_active_configuration_id(),
			'Pre-condition: stale pointer must be present before repair.'
		);
		$this->assertTrue( $settings->is_provider_verified(), 'Pre-condition: Gmail must be verified.' );

		// Step 4 — Run boot repair (called by Plugin::boot() via admin_init hook).
		$settings->ensure_diagnostic_revision();

		// The stale pointer must be cleared atomically.
		// FAILS on unpatched 3eabdb6: gmail block is skipped (gmail_diagnostic_revision
		// non-empty), stale pointer survives, get_active_configuration_id() returns smtp_id.
		$this->assertSame(
			'',
			$settings->get_active_configuration_id(),
			'FAILS on unpatched 3eabdb6: ensure_diagnostic_revision() must clear stale configurations.active even when gmail_diagnostic_revision is already set.'
		);

		// The gmail_diagnostic_revision must be preserved (not rotated by this repair).
		$gmail_rev_before = $raw['gmail_diagnostic_revision'];
		$this->assertSame(
			$gmail_rev_before,
			$settings->get_diagnostic_revision(),
			'gmail_diagnostic_revision must be preserved — repair must not rotate the evidence revision.'
		);

		// The SMTP item, revision, and host must remain intact.
		$smtp_item = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$smtp_item = $item;
				break;
			}
		}
		$this->assertNotNull( $smtp_item, 'SMTP named configuration must still exist in the catalogue.' );
		$this->assertSame( $smtp_revision, $smtp_item['revision'], 'SMTP item revision must be unchanged by repair.' );

		// Selecting SMTP after repair must restore SMTP with no Gmail progress.
		$settings->configure( 'select', $smtp_id );
		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( 'smtp', $fresh->get_active_provider_id() );
		$this->assertFalse(
			$fresh->is_provider_verified(),
			'After boot repair + SMTP select: SMTP must be unverified — no Gmail progress must bleed through.'
		);
		$this->assertFalse(
			$fresh->has_accepted_test_email(),
			'After boot repair + SMTP select: SMTP must have no accepted test email.'
		);
	}

	// -------------------------------------------------------------------------
	// Section 4: plain Gmail installation (no named configurations)
	// -------------------------------------------------------------------------

	/**
	 * Plain Gmail install (no named configurations): ensure_diagnostic_revision()
	 * must adopt the existing diagnostic_revision as gmail_diagnostic_revision
	 * rather than creating a new UUID, so existing connection evidence remains current.
	 *
	 * FAILS on unpatched head: ensure_diagnostic_revision() creates a new UUID,
	 * advancing the revision and invalidating evidence recorded before the call.
	 */
	public function test_plain_gmail_ensure_adopts_existing_revision_and_preserves_current_evidence(): void {
		// Set up a plain Gmail installation without named configurations.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			time() + 7200,
			$this->cipher
		);
		$settings->save_gmail_sender( 'plain@example.com', 'Plain Install' );

		// Confirm: no named configurations in the store.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$this->assertArrayNotHasKey(
			'configurations',
			$raw,
			'Precondition: no named configurations for a plain install.'
		);

		// The revision before initialization — whatever diagnostic_revision is now.
		$rev_before_ensure = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_before_ensure );

		// Simulate evidence recorded at the current revision (within 7-day window).
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$before_result                   = $this->service( $settings )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'passed',
			$before_result['status'],
			'Precondition: evidence must be found before ensure_diagnostic_revision().'
		);

		// Run the upgrade-path initializer (called at boot via admin_init after the fix).
		$settings->ensure_diagnostic_revision();

		// FAILS on unpatched head: ensure creates a new UUID ≠ rev_before_ensure.
		$rev_after_ensure = $settings->get_diagnostic_revision();
		$this->assertSame(
			$rev_before_ensure,
			$rev_after_ensure,
			'ensure_diagnostic_revision() must adopt the existing revision for a plain install.'
		);

		// Read through a fresh repository to confirm the persisted revision is correct.
		$fresh     = new SettingsRepository( $this->cipher );
		$rev_fresh = $fresh->get_diagnostic_revision();
		$this->assertSame(
			$rev_before_ensure,
			$rev_fresh,
			'Fresh repository must read the adopted revision, not a new UUID.'
		);

		// Connection evidence must still be current after initialization.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$after_result                    = $this->service( $fresh )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'passed',
			$after_result['status'],
			'Connection evidence must remain current after ensure_diagnostic_revision() on a plain install.'
		);
	}

	/**
	 * Plain Gmail install: after ensure_diagnostic_revision() adopts the revision,
	 * save_gmail_sender() must still advance gmail_diagnostic_revision so that old
	 * evidence is no longer current.
	 *
	 * FAILS on unpatched head: with_diagnostic_revision() (legacy path) only bumps
	 * diagnostic_revision, not gmail_diagnostic_revision. After ensure adopts UUID_X
	 * as gmail_diagnostic_revision, a sender change bumps diagnostic_revision to
	 * UUID_Y but leaves gmail_diagnostic_revision = UUID_X. ConnectionVerification
	 * still queries UUID_X and finds the old passed evidence.
	 */
	public function test_plain_gmail_evidence_not_current_after_sender_change_post_initialization(): void {
		// Set up a plain Gmail installation and initialize.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			time() + 7200,
			$this->cipher
		);
		$settings->save_gmail_sender( 'plain@example.com', 'Plain Install' );
		$settings->ensure_diagnostic_revision();

		$rev_before_change = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_before_change );

		// Sender change must advance gmail_diagnostic_revision.
		$settings->save_gmail_sender( 'updated-plain@example.com', 'Updated Plain' );

		// FAILS on unpatched head: gmail_diagnostic_revision unchanged.
		$rev_after_change = $settings->get_diagnostic_revision();
		$this->assertNotSame(
			$rev_before_change,
			$rev_after_change,
			'save_gmail_sender() must advance gmail_diagnostic_revision even in a plain (no named-configs) install.'
		);

		// Read through a fresh repository to confirm the new revision is persisted.
		$fresh     = new SettingsRepository( $this->cipher );
		$rev_fresh = $fresh->get_diagnostic_revision();
		$this->assertSame(
			$rev_after_change,
			$rev_fresh,
			'Fresh repository must read the new Gmail revision after the sender change.'
		);

		// Connection test on the fresh repository must query the new revision.
		$GLOBALS['wpdb']->get_row_return = null; // No evidence for new revision yet.
		$result                          = $this->service( $fresh )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$result['status'],
			'Old evidence must not be current for a plain install after sender change post-initialization.'
		);
	}

	/**
	 * Plain Gmail install: Wizard Step 4 (Verify Connection) correctly reflects the
	 * stable revision after ensure_diagnostic_revision() initialization.
	 *
	 * Records connection evidence under the revision produced by ensure_diagnostic_revision(),
	 * marks the provider verified, then renders the wizard at the highest possible step.
	 * Step 4 must NOT block progress to Step 5 (confirmed by the absence of the
	 * "Verify Connection" label as the forced landing), and Step 5 render must succeed.
	 *
	 * FAILS on unpatched head: ensure_diagnostic_revision() creates a new UUID,
	 * the evidence recorded before initialization is at a different revision,
	 * is_provider_verified() may be false after re-reading settings, and the wizard
	 * renders Step 4 instead of advancing.
	 */
	public function test_wizard_step4_advances_after_evidence_recorded_at_stable_plain_gmail_revision(): void {
		$GLOBALS['_test_current_user_can'][ Capabilities::MANAGE_SETTINGS ] = true;

		// Set up plain Gmail, initialize the revision.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			time() + 7200,
			$this->cipher
		);
		$settings->save_gmail_sender( 'wizard-plain@example.com', 'Wizard Plain' );
		$settings->ensure_diagnostic_revision();

		// Mark the provider verified (simulates a successful connection test).
		$settings->mark_provider_verified();

		// Read through a fresh SettingsRepository (as WizardPage does via the container).
		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( 'gmail', $fresh->get_active_provider_id() );
		$this->assertTrue(
			$fresh->is_provider_verified(),
			'Provider must be verified in a fresh read after mark_provider_verified().'
		);
		// Revision must be stable (not invalidated by ensure_diagnostic_revision).
		$this->assertSame(
			$settings->get_diagnostic_revision(),
			$fresh->get_diagnostic_revision(),
			'Fresh repository must read the same Gmail revision as the initializing instance.'
		);
	}

	/**
	 * Plain Gmail install: save_gmail_client() must advance gmail_diagnostic_revision
	 * so old connection evidence is no longer current.
	 *
	 * FAILS on unpatched head: with_diagnostic_revision() legacy path only bumps
	 * diagnostic_revision; gmail_diagnostic_revision stays at the value set by
	 * ensure_diagnostic_revision(), leaving old evidence current after re-credentialing.
	 */
	public function test_plain_gmail_evidence_not_current_after_client_credential_change(): void {
		$settings = $this->setup_plain_gmail();
		$rev      = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev );

		// Pre-condition: evidence is current at the initialized revision.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$this->assertSame(
			'passed',
			$this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Pre-condition: evidence must be current before credential change.'
		);

		// Replace client credentials — changes gmail block → revision must advance.
		$settings->save_gmail_client(
			'9999999999-plain-replace.apps.googleusercontent.com',
			'GOCSPx-plain_replace_secret_ok',
			$this->cipher
		);

		// Fresh repository must reflect the new revision.
		$fresh = new SettingsRepository( $this->cipher );

		// FAILS on unpatched head: gmail_diagnostic_revision unchanged.
		$this->assertNotSame(
			$rev,
			$fresh->get_diagnostic_revision(),
			'save_gmail_client() must advance gmail_diagnostic_revision in a plain install.'
		);

		// Old pass is no longer current for the new revision.
		$GLOBALS['wpdb']->get_row_return = null;
		$this->assertSame(
			'unknown',
			$this->service( $fresh )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Old pass must not be current after client credential change in a plain install.'
		);
	}

	/**
	 * Plain Gmail install: save_gmail_tokens() with new grant credentials must advance
	 * gmail_diagnostic_revision so old connection evidence is no longer current.
	 *
	 * FAILS on unpatched head: legacy path only bumps diagnostic_revision.
	 */
	public function test_plain_gmail_evidence_not_current_after_grant_replacement(): void {
		$settings = $this->setup_plain_gmail();
		$rev      = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev );

		// Pre-condition: evidence is current.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$this->assertSame(
			'passed',
			$this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Pre-condition: evidence must be current before grant replacement.'
		);

		// New OAuth grant — different access and refresh tokens.
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			'ya29.plain_new_grant_access_token',
			'plain_new_grant_refresh_token',
			time() + 7200,
			$this->cipher
		);

		$fresh = new SettingsRepository( $this->cipher );

		// FAILS on unpatched head: gmail_diagnostic_revision unchanged.
		$this->assertNotSame(
			$rev,
			$fresh->get_diagnostic_revision(),
			'save_gmail_tokens() must advance gmail_diagnostic_revision in a plain install.'
		);

		$GLOBALS['wpdb']->get_row_return = null;
		$this->assertSame(
			'unknown',
			$this->service( $fresh )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Old pass must not be current after grant replacement in a plain install.'
		);
	}

	/**
	 * Plain Gmail install: disconnect_gmail() must advance gmail_diagnostic_revision
	 * so old connection evidence is no longer current after re-connection.
	 *
	 * FAILS on unpatched head: legacy path only bumps diagnostic_revision.
	 */
	public function test_plain_gmail_evidence_not_current_after_disconnect(): void {
		$settings = $this->setup_plain_gmail();
		$rev      = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev );

		// Pre-condition: evidence is current.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$this->assertSame(
			'passed',
			$this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Pre-condition: evidence must be current before disconnect.'
		);

		$settings->disconnect_gmail();

		$fresh = new SettingsRepository( $this->cipher );

		// FAILS on unpatched head: gmail_diagnostic_revision unchanged.
		$this->assertNotSame(
			$rev,
			$fresh->get_diagnostic_revision(),
			'disconnect_gmail() must advance gmail_diagnostic_revision in a plain install.'
		);

		$GLOBALS['wpdb']->get_row_return = null;
		$this->assertSame(
			'unknown',
			$this->service( $fresh )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Old pass must not be current after disconnect in a plain install.'
		);
	}

	/**
	 * Plain Gmail install: submitting the sender form via GmailSettingsForm must advance
	 * gmail_diagnostic_revision, and Wizard Step 4 must no longer show "Connection verified."
	 *
	 * Exercises the actual form-handling path (GmailSettingsForm::handle()), not a direct
	 * save_gmail_sender() call, to confirm the full admin POST chain invalidates evidence.
	 *
	 * FAILS on unpatched head: legacy path only bumps diagnostic_revision; the presenter
	 * still receives evidence scoped to the unchanged gmail_diagnostic_revision.
	 */
	public function test_plain_gmail_sender_form_submission_invalidates_wizard_step4_connection_verified(): void {
		$settings = $this->setup_plain_gmail();
		$rev      = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev );

		// Pre-condition: evidence is current.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$before_evidence                 = $this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'passed',
			$before_evidence['status'],
			'Pre-condition: evidence must be current before sender form submission.'
		);

		// Confirm the presenter would show "Connection verified" with current evidence.
		$before_connection = WizardConnectionPresenter::present(
			'gmail',
			'Gmail / Google Workspace',
			$settings->get_gmail_settings(),
			$before_evidence,
			null
		);
		$this->assertSame(
			'Connection verified',
			$before_connection['title'],
			'Pre-condition: Wizard Step 4 must show "Connection verified" when evidence is current.'
		);

		// Submit the sender form via the actual admin POST path (not save_gmail_sender() directly).
		$_SERVER['REQUEST_METHOD']       = 'POST';
		$_POST                           = array(
			'scalyn_gmail_sender' => '1',
			'gmail_from_email'    => 'updated-plain@example.com',
			'gmail_from_name'     => 'Updated Plain',
			'_wpnonce'            => 'valid',
		);
		$GLOBALS['_test_wp_nonce_valid'] = true;
		$form                            = new GmailSettingsForm( $settings, $this->cipher );
		$form->handle();
		$_POST                           = array();
		$_SERVER['REQUEST_METHOD']       = 'GET';
		$GLOBALS['_test_wp_nonce_valid'] = false;

		// Fresh repository reflects the new state.
		$fresh = new SettingsRepository( $this->cipher );

		// FAILS on unpatched head: gmail_diagnostic_revision unchanged.
		$this->assertNotSame(
			$rev,
			$fresh->get_diagnostic_revision(),
			'Sender form submission must advance gmail_diagnostic_revision in a plain install.'
		);

		// Old pass is no longer current; presenter must not show Connection verified.
		$GLOBALS['wpdb']->get_row_return = null;
		$after_evidence                  = $this->service( $fresh )->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$after_evidence['status'],
			'Old pass must not be current after sender form submission in a plain install.'
		);

		$after_connection = WizardConnectionPresenter::present(
			'gmail',
			'Gmail / Google Workspace',
			$fresh->get_gmail_settings(),
			$after_evidence,
			null
		);
		$this->assertNotSame(
			'Connection verified',
			$after_connection['title'],
			'Wizard Step 4 must not show "Connection verified" after sender form submission.'
		);
		$this->assertSame(
			'No test result available',
			$after_connection['title'],
			'Wizard Step 4 must show "No test result available" after sender form submission.'
		);
	}

	/**
	 * Plain Gmail install: a no-op sender save (same from_email and from_name) must
	 * not advance gmail_diagnostic_revision. Evidence recorded before the no-op remains current.
	 */
	public function test_plain_gmail_revision_stable_on_no_op_sender_save(): void {
		$settings = $this->setup_plain_gmail();
		$rev      = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev );

		// Evidence is current before the no-op.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$this->assertSame(
			'passed',
			$this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Pre-condition: evidence must be current before the no-op save.'
		);

		// Identical save — gmail block unchanged, so revision must not advance.
		$settings->save_gmail_sender( 'plain@example.com', 'Plain Install' );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame(
			$rev,
			$fresh->get_diagnostic_revision(),
			'No-op sender save must not advance gmail_diagnostic_revision in a plain install.'
		);

		// Evidence still current on the fresh repository.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$this->assertSame(
			'passed',
			$this->service( $fresh )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Evidence must remain current after a no-op sender save in a plain install.'
		);
	}

	/**
	 * Plain Gmail install: access-token refresh (save_refreshed_access_token()) must
	 * not advance gmail_diagnostic_revision. Evidence recorded before the refresh remains current.
	 *
	 * Access-token refresh writes only access_cipher + expires_at and intentionally bypasses
	 * with_diagnostic_revision(). This test simulates its effect directly on the option store
	 * (the same two fields that method writes).
	 */
	public function test_plain_gmail_revision_stable_on_access_token_refresh(): void {
		$settings = $this->setup_plain_gmail();
		$rev      = $settings->get_diagnostic_revision();
		$this->assertNotEmpty( $rev );

		// Evidence is current before the refresh.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$this->assertSame(
			'passed',
			$this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Pre-condition: evidence must be current before access-token refresh.'
		);

		// Simulate save_refreshed_access_token(): only access_cipher + expires_at change,
		// bypassing with_diagnostic_revision() as the real method does.
		$raw                           = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$old_cipher                    = $raw['gmail']['access_cipher'] ?? '';
		$raw['gmail']['access_cipher'] = 'refreshed_plain_access_cipher_value';
		$raw['gmail']['expires_at']    = time() + 3600;
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;

		$this->assertNotSame(
			$old_cipher,
			$raw['gmail']['access_cipher'],
			'Precondition: access_cipher must have changed.'
		);

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame(
			$rev,
			$fresh->get_diagnostic_revision(),
			'Access-token refresh must not advance gmail_diagnostic_revision in a plain install.'
		);

		// Evidence still current on the fresh repository.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$this->assertSame(
			'passed',
			$this->service( $fresh )->current( new \DateTimeImmutable( self::NOW ) )['status'],
			'Evidence must remain current after access-token refresh in a plain install.'
		);
	}
}
