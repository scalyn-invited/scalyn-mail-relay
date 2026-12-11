<?php
/**
 * P2 Finding 3: Plugin::boot() triggers ensure_diagnostic_revision() via admin_init
 * so that upgrade repair happens on first admin access, not only when diagnostics run.
 *
 * Tests:
 *   1. After Plugin::boot() + admin_init, stale SMTP active pointer is cleared and
 *      old Gmail evidence is no longer current — without manually calling
 *      ensure_diagnostic_revision() or running diagnostics.
 *   2. A second boot (second admin_init) keeps the new Gmail revision stable.
 *
 * @package ScalynMailRelay
 */

use PHPUnit\Framework\TestCase;
use Scalyn\MailRelay\Core\Capabilities;
use Scalyn\MailRelay\Core\ConnectionVerification;
use Scalyn\MailRelay\Core\CredentialCipher;
use Scalyn\MailRelay\Core\Plugin;
use Scalyn\MailRelay\Core\ProviderRegistry;
use Scalyn\MailRelay\Core\SettingsRepository;
use Scalyn\MailRelay\Database\ConnectionEvidenceRepository;

require_once dirname( __DIR__ ) . '/fixtures/delivery-schema-wpdb.php';

/**
 * P2 Finding 3 integration tests for boot-time upgrade repair.
 */
final class GmailBootRepairTest extends TestCase {

	/**
	 * Credential cipher used throughout the tests.
	 *
	 * @var CredentialCipher
	 */
	private CredentialCipher $cipher;

	private const CLIENT_ID     = '1234567890-boot-repair.apps.googleusercontent.com';
	private const CLIENT_SECRET = 'GOCSPx-boot_repair_secret_ok';
	private const ACCESS_TOKEN  = 'ya29.boot_repair_access_token';
	private const REFRESH_TOKEN = 'boot_repair_refresh_token';

	private const PASSED_ROW = array(
		'status'     => 'passed',
		'started_at' => '2026-12-01 10:00:00.000000',
		'checked_at' => '2026-12-01 10:00:01.000000',
	);
	private const NOW        = '2026-12-02 00:00:00 UTC';

	/**
	 * Sets up global test state before each test.
	 */
	protected function setUp(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$this->cipher = new CredentialCipher( base64_encode( str_repeat( 'b', 32 ) ) );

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
			'manage_options'              => true,
		);
		$GLOBALS['wpdb']                           = new WpdbStub();

		( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
	}

	/**
	 * Tears down global test state after each test.
	 */
	protected function tearDown(): void {
		$GLOBALS['_test_current_user_can'] = array();
		( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * Builds a ConnectionVerification service bound to the given repository.
	 *
	 * @param SettingsRepository $settings The settings repository to use.
	 * @return ConnectionVerification
	 */
	private function service( SettingsRepository $settings ): ConnectionVerification {
		return new ConnectionVerification(
			$settings,
			new ProviderRegistry(),
			new ConnectionEvidenceRepository()
		);
	}

	/**
	 * Seeds the option store to simulate an older Gmail installation:
	 *   - Gmail is the active provider.
	 *   - configurations.active still points to the old SMTP item (stale pointer).
	 *   - gmail_diagnostic_revision is absent.
	 *   - diagnostic_revision equals the SMTP item's revision.
	 *
	 * Returns the seeded SMTP item ID and its revision (= the stale diagnostic_revision).
	 *
	 * @return array{smtp_id: string, smtp_revision: string}
	 */
	private function seed_stale_upgrade_state(): array {
		// 1 — Build a clean SMTP + Gmail state via the normal API.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.com',
					'port'       => 587,
					'encryption' => 'tls',
					'from_email' => 'smtp@example.com',
					'from_name'  => 'SMTP Boot',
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

		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->save_gmail_client( self::CLIENT_ID, self::CLIENT_SECRET, $this->cipher );
		$settings->save_gmail_tokens(
			self::CLIENT_SECRET,
			self::ACCESS_TOKEN,
			self::REFRESH_TOKEN,
			time() + 7200,
			$this->cipher
		);
		$settings->save_gmail_sender( 'gmail@example.com', 'Gmail Boot' );

		// 2 — Tamper the option store to simulate the old code state.
		// Remove gmail_diagnostic_revision and restore the stale SMTP active pointer.
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		unset( $raw['gmail_diagnostic_revision'] );
		$raw['configurations']['active']                               = $smtp_id;
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;

		return array(
			'smtp_id'       => $smtp_id,
			'smtp_revision' => $smtp_revision,
		);
	}

	/**
	 * After Plugin::boot() and admin_init, the stale SMTP active pointer is cleared
	 * and old Gmail evidence recorded under the inherited SMTP revision is no longer
	 * current — without manually calling ensure_diagnostic_revision().
	 *
	 * FAILS on unpatched head: Plugin::boot() does not register an admin_init hook
	 * that calls ensure_diagnostic_revision(), so the stale state is never repaired.
	 */
	public function test_plugin_boot_and_admin_init_repairs_stale_upgrade_state(): void {
		$ctx      = $this->seed_stale_upgrade_state();
		$smtp_id  = $ctx['smtp_id'];
		$smtp_rev = $ctx['smtp_revision'];

		// Precondition: stale pointer is in place; with P2 Fix 2 the revision is '' (fail-closed)
		// and evidence is unknown — old inherited SMTP evidence cannot masquerade as Gmail evidence.
		$before_settings = new SettingsRepository( $this->cipher );
		$this->assertSame(
			$smtp_id,
			$before_settings->get_active_configuration_id(),
			'Pre-condition: configurations.active must still be the SMTP item ID (stale pointer).'
		);
		$this->assertSame(
			'',
			$before_settings->get_diagnostic_revision(),
			'Pre-condition: get_diagnostic_revision() must return empty (fail-closed) before boot repair.'
		);
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$before_result                   = $this->service( $before_settings )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$before_result['status'],
			'Pre-condition: evidence must be unknown before boot repair — empty revision matches nothing.'
		);

		// Boot the plugin (registers hooks including admin_init).
		// FAILS on unpatched head: no admin_init hook for ensure_diagnostic_revision.
		Plugin::instance()->boot();

		// Fire admin_init (the hook that triggers the upgrade repair).
		do_action( 'admin_init' );

		// After boot + admin_init, read a fresh repository to verify the repair.
		$after_settings = new SettingsRepository( $this->cipher );
		$gmail_rev      = $after_settings->get_diagnostic_revision();

		// (a) New Gmail revision is distinct from the SMTP revision.
		$this->assertNotSame(
			$smtp_rev,
			$gmail_rev,
			'(a) Boot repair must seed a new Gmail-specific revision.'
		);
		$this->assertNotEmpty( $gmail_rev );

		// (b) Stale SMTP active pointer is cleared.
		$this->assertSame(
			'',
			$after_settings->get_active_configuration_id(),
			'(b) configurations.active must be empty after boot repair.'
		);

		// (c) Old Gmail evidence at the SMTP revision is no longer current.
		$GLOBALS['wpdb']->get_row_return = null; // No evidence for the new revision.
		$after_result                    = $this->service( $after_settings )
			->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$after_result['status'],
			'(c) Old Gmail evidence must not be current after boot repair.'
		);

		// (d) SMTP item, revision, and credentials are preserved.
		$smtp_item = null;
		foreach ( $after_settings->get_configurations() as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$smtp_item = $item;
				break;
			}
		}
		$this->assertNotNull( $smtp_item, '(d) SMTP named configuration must still exist.' );
		$this->assertSame(
			$smtp_rev,
			$smtp_item['revision'],
			'(d) SMTP item revision must be unchanged by boot repair.'
		);
	}

	/**
	 * A second boot (or second admin_init fire) must not change the Gmail revision
	 * that the first boot established.
	 *
	 * FAILS on unpatched head: boot repair is not triggered, so both boot+admin_init
	 * invocations see the same (unrepaired) stale state.
	 */
	public function test_second_boot_keeps_gmail_revision_stable(): void {
		$this->seed_stale_upgrade_state();

		// First boot + admin_init.
		Plugin::instance()->boot();
		do_action( 'admin_init' );

		$rev_after_first_boot = ( new SettingsRepository( $this->cipher ) )->get_diagnostic_revision();
		$this->assertNotEmpty( $rev_after_first_boot );

		// Second boot is a no-op (booted guard).
		// Fire admin_init a second time to simulate two admin page loads.
		do_action( 'admin_init' );

		$rev_after_second_boot = ( new SettingsRepository( $this->cipher ) )->get_diagnostic_revision();
		$this->assertSame(
			$rev_after_first_boot,
			$rev_after_second_boot,
			'Second admin_init must not advance the Gmail revision established by the first boot repair.'
		);
	}

	// -------------------------------------------------------------------------
	// P2 Finding 2: fail-closed on inherited Gmail evidence when repair fails
	// -------------------------------------------------------------------------

	/**
	 * Before boot repair, an unrepaired legacy Gmail install must report unknown
	 * evidence — the stale SMTP revision must not masquerade as Gmail evidence.
	 *
	 * FAILS on unpatched head: get_diagnostic_revision() falls back to the inherited
	 * SMTP revision, allowing stale evidence recorded there to appear current.
	 */
	public function test_unrepaired_legacy_gmail_reports_unknown_before_repair(): void {
		$ctx      = $this->seed_stale_upgrade_state();
		$smtp_id  = $ctx['smtp_id'];
		$smtp_rev = $ctx['smtp_revision'];

		$settings = new SettingsRepository( $this->cipher );

		// FAILS on unpatched head: returns smtp_rev (fallback) instead of ''.
		$this->assertSame(
			'',
			$settings->get_diagnostic_revision(),
			'FAILS on unpatched head: unrepaired Gmail must return empty revision (fail-closed).'
		);

		// FAILS on unpatched head: find(smtp_rev, gmail) finds the PASSED_ROW → 'passed'.
		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$result = $this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$result['status'],
			'FAILS on unpatched head: unrepaired Gmail must report unknown — empty revision matches no evidence.'
		);

		// SMTP item must still exist.
		$smtp_item = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$smtp_item = $item;
				break;
			}
		}
		$this->assertNotNull( $smtp_item, 'SMTP named configuration must still exist.' );
		$this->assertSame( $smtp_rev, $smtp_item['revision'], 'SMTP item revision must be unchanged.' );
	}

	/**
	 * When update_option() returns false for the settings key during admin_init,
	 * boot repair fails but admin initialization remains nonfatal and evidence stays unknown.
	 *
	 * FAILS on unpatched head: get_diagnostic_revision() falls back to smtp_rev → current() = 'passed'.
	 */
	public function test_admin_init_update_option_failure_keeps_evidence_unknown(): void {
		$this->seed_stale_upgrade_state();

		// Make update_option() fail for the settings key.
		$GLOBALS['_test_wp_option_write_failures'][ \Scalyn\MailRelay\Core\SettingsRepository::OPTION_KEY ] = true;

		// Boot + admin_init. The nonfatal try/catch must swallow the RuntimeException.
		Plugin::instance()->boot();
		do_action( 'admin_init' );

		// Clear the write failure before reading so fresh settings can be constructed.
		unset( $GLOBALS['_test_wp_option_write_failures'][ \Scalyn\MailRelay\Core\SettingsRepository::OPTION_KEY ] );

		$settings = new SettingsRepository( $this->cipher );

		// FAILS on unpatched head: fallback returns smtp_rev.
		$this->assertSame(
			'',
			$settings->get_diagnostic_revision(),
			'FAILS on unpatched head: failed repair must leave revision empty (fail-closed).'
		);

		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$result = $this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$result['status'],
			'FAILS on unpatched head: failed repair must keep evidence unknown.'
		);
	}

	/**
	 * When a write lock is already set during admin_init, boot repair fails but
	 * admin initialization remains nonfatal and evidence stays unknown.
	 *
	 * FAILS on unpatched head: get_diagnostic_revision() falls back to smtp_rev → current() = 'passed'.
	 */
	public function test_admin_init_settings_lock_keeps_evidence_unknown(): void {
		$this->seed_stale_upgrade_state();

		// Pre-set the write lock so persist() throws immediately.
		$GLOBALS['_test_wp_options'][ \Scalyn\MailRelay\Core\SettingsRepository::OPTION_KEY . '_write_lock' ] = 'taken';

		// Boot + admin_init. The nonfatal try/catch must swallow the RuntimeException.
		Plugin::instance()->boot();
		do_action( 'admin_init' );

		// Remove the lock before asserting so a new SettingsRepository can be constructed.
		unset( $GLOBALS['_test_wp_options'][ \Scalyn\MailRelay\Core\SettingsRepository::OPTION_KEY . '_write_lock' ] );

		$settings = new SettingsRepository( $this->cipher );

		// FAILS on unpatched head: fallback returns smtp_rev.
		$this->assertSame(
			'',
			$settings->get_diagnostic_revision(),
			'FAILS on unpatched head: locked repair must leave revision empty (fail-closed).'
		);

		$GLOBALS['wpdb']->get_row_return = self::PASSED_ROW;
		$result = $this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame(
			'unknown',
			$result['status'],
			'FAILS on unpatched head: locked repair must keep evidence unknown.'
		);
	}

	/**
	 * After a failed repair, a later successful admin_init establishes the Gmail
	 * revision and subsequent initialization keeps it stable.
	 */
	public function test_repair_succeeds_on_next_admin_init_after_failure(): void {
		$ctx      = $this->seed_stale_upgrade_state();
		$smtp_id  = $ctx['smtp_id'];
		$smtp_rev = $ctx['smtp_revision'];

		// First admin_init: write failure makes repair nonfatal.
		$GLOBALS['_test_wp_option_write_failures'][ \Scalyn\MailRelay\Core\SettingsRepository::OPTION_KEY ] = true;
		Plugin::instance()->boot();
		do_action( 'admin_init' );
		unset( $GLOBALS['_test_wp_option_write_failures'][ \Scalyn\MailRelay\Core\SettingsRepository::OPTION_KEY ] );

		// Second admin_init: write succeeds, repair completes.
		do_action( 'admin_init' );

		$settings  = new SettingsRepository( $this->cipher );
		$gmail_rev = $settings->get_diagnostic_revision();

		$this->assertNotEmpty( $gmail_rev, 'Repair must establish a Gmail revision on the second admin_init.' );
		$this->assertNotSame( $smtp_rev, $gmail_rev, 'Gmail revision must be distinct from the SMTP revision.' );
		$this->assertSame( '', $settings->get_active_configuration_id(), 'configurations.active must be cleared.' );

		// Evidence is unknown — no row for the new revision.
		$GLOBALS['wpdb']->get_row_return = null;
		$result = $this->service( $settings )->current( new \DateTimeImmutable( self::NOW ) );
		$this->assertSame( 'unknown', $result['status'], 'No evidence for the new revision yet.' );

		// SMTP item is preserved.
		$smtp_item = null;
		foreach ( $settings->get_configurations() as $item ) {
			if ( $item['id'] === $smtp_id ) {
				$smtp_item = $item;
				break;
			}
		}
		$this->assertNotNull( $smtp_item, 'SMTP named configuration must still exist after repair.' );
		$this->assertSame( $smtp_rev, $smtp_item['revision'], 'SMTP item revision must be unchanged by repair.' );
	}
}
