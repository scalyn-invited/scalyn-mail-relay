<?php

use PHPUnit\Framework\TestCase;
use Scalyn\MailRelay\Core\Capabilities;
use Scalyn\MailRelay\Core\CredentialCipher;
use Scalyn\MailRelay\Core\NamedConfigurations;
use Scalyn\MailRelay\Core\SettingsRepository;
use Scalyn\MailRelay\Admin\ConfigurationGuard;

final class NamedConfigurationsTest extends TestCase {
	private const REVISION = '11111111-1111-4111-8111-111111111111';
	private CredentialCipher $cipher;

	protected function setUp(): void {
		$GLOBALS['_test_wp_options'] = [];
		$GLOBALS['_test_wp_option_write_failures'] = [];
		$GLOBALS['_test_current_user_can'] = [Capabilities::MANAGE_SETTINGS => true, 'manage_options' => true];
		$GLOBALS['_test_wp_added_actions'] = [];
		$_POST = [];
		$this->cipher = new CredentialCipher(base64_encode(str_repeat('n',32)));
	}
	protected function tearDown(): void {
		$GLOBALS['_test_wp_options'] = [];
		$GLOBALS['_test_wp_option_write_failures'] = [];
		$GLOBALS['_test_current_user_can'] = [];
		$GLOBALS['_test_wp_added_actions'] = [];
		$_POST = [];
	}
	private function legacy(): SettingsRepository {
		$GLOBALS['_test_wp_options'][SettingsRepository::OPTION_KEY] = [
			'provider'=>['active'=>'smtp','verified'=>true,'verified_at'=>'2026-10-12T00:00:00Z'],
			'diagnostic_revision'=>self::REVISION,
			'smtp'=>['host'=>'smtp.example.test','username'=>'private_login','password'=>'private_password','from_email'=>'sender@example.test'],
			'advanced'=>['dkim_selector'=>'selector'],
		];
		return new SettingsRepository($this->cipher);
	}
	private function second(SettingsRepository $settings, string $provider='smtp'): string {
		$settings->configure('create',$provider,'Secondary');
		$configurations=$settings->get_configurations();
		return $configurations[array_key_last($configurations)]['id'];
	}
	public function test_import_preserves_active_revision_and_encrypts_smtp_without_changing_transport(): void {
		$settings=$this->legacy();
		$transport=$settings->get_smtp_config();
		$this->assertTrue($settings->configure('import'));
		$this->assertSame(self::REVISION,$settings->get_diagnostic_revision());
		$this->assertSame($transport,$settings->get_smtp_config());
		$this->assertTrue($settings->is_provider_verified());
		$this->assertCount(1,$settings->get_configurations());
		$stored=wp_json_encode(get_option(SettingsRepository::OPTION_KEY));
		$this->assertStringNotContainsString('private_password',$stored);
		$this->assertStringNotContainsString('private_login',$stored);
		$this->assertSame('smtp.example.test',$settings->get_smtp_settings()['host']);
		$this->assertArrayNotHasKey('credentials_cipher',$settings->get_smtp_settings());
		$this->assertArrayNotHasKey('username',$settings->get_smtp_settings());
		$before=get_option(SettingsRepository::OPTION_KEY);
		$this->assertTrue($settings->configure('import'));
		$this->assertSame($before,get_option(SettingsRepository::OPTION_KEY));
	}
	public function test_missing_key_import_is_rejected_without_mutating_legacy_sending(): void {
		$this->legacy();
		$settings=new SettingsRepository(new CredentialCipher('invalid'));
		$before=get_option(SettingsRepository::OPTION_KEY);
		try { $settings->configure('import'); $this->fail('A new import must not retain unprotected credentials.'); }
		catch(RuntimeException $error) { $this->assertSame($before,get_option(SettingsRepository::OPTION_KEY)); }
		$this->assertSame('private_password',$settings->get_smtp_config()['password']);
		$this->assertSame([],$settings->get_configurations());
		$this->expectException(RuntimeException::class);
		$settings->configure('create','smtp','New');
	}
	public function test_same_provider_configurations_are_isolated_and_create_does_not_select(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$first=$settings->get_active_configuration_id();
		$second=$this->second($settings);
		$this->assertSame($first,$settings->get_active_configuration_id());
		$settings->configure('select',$second);
		$this->assertSame('smtp',$settings->get_active_provider_id());
		$this->assertSame('',$settings->get_smtp_config()['host']);
		$this->assertSame('',$settings->get_smtp_config()['password']);
		$this->assertFalse($settings->is_provider_verified());
		$settings->save(['smtp'=>['host'=>'second.example.test','from_email'=>'other@example.test','username'=>'other_login','password'=>'other_password']]);
		$revision=$settings->get_diagnostic_revision();
		$settings->configure('select',$first);
		$this->assertSame(self::REVISION,$settings->get_diagnostic_revision());
		$this->assertSame('private_password',$settings->get_smtp_config()['password']);
		$settings->configure('select',$second);
		$this->assertSame($revision,$settings->get_diagnostic_revision());
		$this->assertSame('other_password',$settings->get_smtp_config()['password']);
		$this->assertFalse($settings->is_provider_verified());
	}
	public function test_rename_does_not_rotate_revision_or_touch_verification(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$before=get_option(SettingsRepository::OPTION_KEY)['configurations']['revisions'];
		$settings->configure('rename',$settings->get_active_configuration_id(),'Production');
		$this->assertSame(self::REVISION,$settings->get_diagnostic_revision());
		$this->assertTrue($settings->is_provider_verified());
		$this->assertSame($before,get_option(SettingsRepository::OPTION_KEY)['configurations']['revisions']);
		$this->assertSame('Production',$settings->get_configurations()[0]['name']);
	}
	public function test_edit_rotates_revision_preserves_immutable_snapshot_and_resets_progress(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$before=get_option(SettingsRepository::OPTION_KEY)['configurations']['revisions'][self::REVISION];
		$settings->save(['smtp'=>['host'=>'changed.example.test','from_email'=>'sender@example.test','password'=>'replacement']]);
		$this->assertNotSame(self::REVISION,$settings->get_diagnostic_revision());
		$this->assertFalse($settings->is_provider_verified());
		$this->assertSame('private_login',$settings->get_smtp_config()['username']);
		$this->assertSame('replacement',$settings->get_smtp_config()['password']);
		$this->assertSame($before,get_option(SettingsRepository::OPTION_KEY)['configurations']['revisions'][self::REVISION]);
		$this->assertStringNotContainsString('replacement',wp_json_encode(get_option(SettingsRepository::OPTION_KEY)));
	}
	public function test_noop_smtp_edit_keeps_revision_and_verification(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$config=$settings->get_smtp_config(); $config['password']=''; $config['username']='';
		$settings->save(['smtp'=>$config]);
		$this->assertSame(self::REVISION,$settings->get_diagnostic_revision());
		$this->assertTrue($settings->is_provider_verified());
	}
	public function test_selector_is_revision_scoped_and_restored_on_selection(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$first=$settings->get_active_configuration_id(); $second=$this->second($settings);
		$settings->configure('select',$second);
		$this->assertSame('',$settings->get_dkim_selector());
		$revision=$settings->get_diagnostic_revision();
		$settings->save(['advanced'=>['dkim_selector'=>'second']]);
		$this->assertNotSame($revision,$settings->get_diagnostic_revision());
		$settings->configure('select',$first);
		$this->assertSame('selector',$settings->get_dkim_selector());
	}
	public function test_archive_retains_identity_but_prevents_selection(): void {
		$settings=$this->legacy(); $settings->configure('import'); $second=$this->second($settings);
		$settings->configure('archive',$second);
		$this->assertCount(2,$settings->get_configurations());
		$this->assertTrue($settings->get_configurations()[1]['archived']);
		$this->expectException(InvalidArgumentException::class);
		$settings->configure('select',$second);
	}
	public function test_active_default_cannot_be_archived(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$this->expectException(InvalidArgumentException::class);
		$settings->configure('archive',$settings->get_active_configuration_id());
	}
	public function test_api_credential_edit_does_not_change_another_configuration(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$first=$this->second($settings,'postmark'); $settings->configure('select',$first);
		$input=['from_email'=>'sender@example.test','from_name'=>'Sender','key_action'=>'replace','api_key'=>'synthetic_token_0123456789'];
		$settings->save_postmark($input,$this->cipher); $revision=$settings->get_diagnostic_revision();
		$second=$this->second($settings,'postmark'); $settings->configure('select',$second);
		$this->assertFalse($settings->get_postmark_settings()['has_key']);
		$this->assertSame([],$settings->get_provider_config('postmark'));
		$input['api_key']='second_token_0123456789'; $settings->save_postmark($input,$this->cipher);
		$settings->configure('select',$first);
		$this->assertSame($revision,$settings->get_diagnostic_revision());
		$this->assertSame('synthetic_token_0123456789',$settings->get_provider_config('postmark')['api_key']);
		$this->assertStringNotContainsString('synthetic_token',wp_json_encode($settings->get_configurations()));
	}
	public function test_stale_writer_rejected_without_overwriting_new_state_and_lock_released(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$stale=new SettingsRepository($this->cipher);
		$settings->configure('rename',$settings->get_active_configuration_id(),'Newest');
		try { $stale->configure('rename',$stale->get_active_configuration_id(),'Stale'); $this->fail('Must reject stale writer'); }
		catch(RuntimeException $e) { $this->assertStringContainsString('another request',$e->getMessage()); }
		$this->assertSame('Newest',(new SettingsRepository($this->cipher))->get_configurations()[0]['name']);
		$this->assertFalse(get_option(SettingsRepository::OPTION_KEY.'_write_lock'));
	}
	public function test_failed_write_keeps_selected_identity_and_revisions(): void {
		$settings=$this->legacy(); $settings->configure('import'); $before=get_option(SettingsRepository::OPTION_KEY);
		$GLOBALS['_test_wp_option_write_failures'][SettingsRepository::OPTION_KEY]=true;
		$this->assertFalse($settings->configure('create','postmark','Failed'));
		$this->assertSame($before,get_option(SettingsRepository::OPTION_KEY));
		$this->assertCount(1,$settings->get_configurations());
		$this->assertFalse(get_option(SettingsRepository::OPTION_KEY.'_write_lock'));
	}
	public function test_capability_denial_does_not_import_or_modify_settings(): void {
		$settings=$this->legacy(); $before=get_option(SettingsRepository::OPTION_KEY);
		$GLOBALS['_test_current_user_can']=[];
		try { $settings->configure('import'); $this->fail('Must deny'); }
		catch(RuntimeException $e) { $this->assertSame($before,get_option(SettingsRepository::OPTION_KEY)); }
	}
	public function test_stale_form_is_rejected_and_current_revision_accepted(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$_POST['configuration_revision']=self::REVISION; ConfigurationGuard::check();
		$settings->save(['advanced'=>['dkim_selector'=>'new']]);
		$this->expectException(RuntimeException::class);
		ConfigurationGuard::check();
	}
	public function test_catalogue_read_is_credential_free_and_read_only(): void {
		$settings=$this->legacy(); $before=get_option(SettingsRepository::OPTION_KEY);
		$this->assertSame([],$settings->get_configurations());
		$this->assertSame($before,get_option(SettingsRepository::OPTION_KEY));
	}
	public function test_legacy_selector_edit_does_not_require_a_key_or_duplicate_plaintext(): void {
		$this->legacy();
		// Seed the exact legacy-reference shape that pre-QA4 imports could persist.
		$GLOBALS['_test_wp_options'][SettingsRepository::OPTION_KEY]=NamedConfigurations::import(get_option(SettingsRepository::OPTION_KEY),new CredentialCipher('invalid'));
		$settings=new SettingsRepository(new CredentialCipher('invalid'));
		$settings->save(['advanced'=>['dkim_selector'=>'updated']]);
		$this->assertNotSame(self::REVISION,$settings->get_diagnostic_revision());
		$this->assertSame('private_password',$settings->get_smtp_config()['password']);
		$this->assertStringNotContainsString('private_password',wp_json_encode(get_option(SettingsRepository::OPTION_KEY)['configurations']));
	}
	public function test_key_rotation_allows_complete_smtp_replacement_but_not_blank_keep(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$new_cipher=new CredentialCipher(base64_encode(str_repeat('r',32)));
		$settings=new SettingsRepository($new_cipher);
		try { $settings->save(['smtp'=>['host'=>'smtp.example.test','from_email'=>'sender@example.test']]); $this->fail('Unreadable keep accepted'); }
		catch(RuntimeException $error) { $this->assertSame(self::REVISION,$settings->get_diagnostic_revision()); }
		$this->assertTrue($settings->save(['smtp'=>['host'=>'smtp.example.test','from_email'=>'sender@example.test','username'=>'new_login','password'=>'new_password']]));
		$this->assertSame('new_password',$settings->get_smtp_config()['password']);
		$this->assertNotSame(self::REVISION,$settings->get_diagnostic_revision());
	}
	public function test_webhook_source_pauses_for_another_named_revision_but_retains_historical_ingress(): void {
		foreach (['postmark','smtp2go','brevo'] as $provider) {
			$GLOBALS['_test_wp_options']=[SettingsRepository::OPTION_KEY=>['provider'=>['active'=>$provider],'diagnostic_revision'=>self::REVISION], 'scalyn_mail_relay_db_version'=>'0.11.0'];
			$settings=new SettingsRepository($this->cipher); $settings->configure('import');
			$first=$settings->get_active_configuration_id();
			$source=wp_generate_uuid4();
			$option='scalyn_mail_relay_'.$provider.'_webhook';
			$GLOBALS['_test_wp_options'][$option]=[
				'id'=>$source,'enabled'=>true,'stream'=>'outbound','server_id'=>7,'key_version'=>wp_generate_uuid4(),
				'configuration_id'=>self::REVISION,'verified_revision'=>self::REVISION,
				'credentials'=>$this->cipher->encrypt(wp_json_encode(['username'=>'synthetic_username','password'=>'synthetic_webhook_password_0123456789']),$provider.'-webhook'),
				'allowed_ips'=>['192.0.2.1']
			];
			$service=$provider==='postmark' ? new \Scalyn\MailRelay\Core\PostmarkWebhookSettings($this->cipher,null,$settings) : new \Scalyn\MailRelay\Core\ApiWebhookSettings($this->cipher,$provider,null,$settings);
			$this->assertSame(self::REVISION,$service->dispatch_source()['configuration_id']);
			$second=$this->second($settings,$provider); $settings->configure('select',$second);
			$this->assertNull($service->dispatch_source());
			$this->assertTrue($service->ingress_source($source)['enabled'],'Historical callbacks keep their original source; new sends are not tracked under it.');
			$this->assertSame(self::REVISION,get_option($option)['configuration_id']);
			$settings->configure('select',$first);
			$this->assertSame(self::REVISION,$service->dispatch_source()['configuration_id']);
		}
	}
	public function test_uncredentialed_smtp_does_not_claim_a_saved_password(): void {
		$settings=$this->legacy(); $settings->configure('import'); $second=$this->second($settings); $settings->configure('select',$second);
		$settings->save(['smtp'=>['host'=>'relay.example.test','from_email'=>'sender@example.test']]);
		$this->assertFalse($settings->get_smtp_settings()['has_password']);
		$this->assertSame('',$settings->get_smtp_config()['password']);
	}
	public function test_invalid_labels_and_unknown_providers_are_rejected_without_partial_import(): void {
		foreach ([['smtp',''],['smtp','<b>unsafe</b>'],['smtp',str_repeat('x',81)],['unknown','Name']] as [$provider,$name]) {
			$settings=$this->legacy(); $before=get_option(SettingsRepository::OPTION_KEY);
			try { $settings->configure('create',$provider,$name); $this->fail('Invalid input accepted'); }
			catch(InvalidArgumentException $e) { $this->assertSame($before,get_option(SettingsRepository::OPTION_KEY)); }
		}
	}
	public function test_legacy_request_cannot_overwrite_a_concurrent_import(): void {
		$settings=$this->legacy(); $stale=new SettingsRepository($this->cipher);
		$settings->configure('import');
		$before=get_option(SettingsRepository::OPTION_KEY);
		try { $stale->save(['advanced'=>['log_retention_days'=>90]]); $this->fail('Must reject stale legacy writer'); }
		catch(RuntimeException $error) { $this->assertSame($before,get_option(SettingsRepository::OPTION_KEY)); }
	}
	public function test_late_wizard_progress_cannot_overwrite_a_concurrent_selection(): void {
		$settings=$this->legacy(); $settings->configure('import'); $second=$this->second($settings);
		$stale=new SettingsRepository($this->cipher);
		$settings->configure('select',$second);
		$this->assertFalse($stale->mark_test_email_accepted());
		$fresh=new SettingsRepository($this->cipher);
		$this->assertSame($second,$fresh->get_active_configuration_id());
		$this->assertFalse($fresh->has_accepted_test_email());
	}
	public function test_locked_configuration_management_denies_non_override_actor(): void {
		$settings=$this->legacy();
		$GLOBALS['_test_wp_options']['scalyn_mail_relay_agency']=['managed'=>true,'providers'=>true,'smtp'=>true,'critical'=>true];
		$GLOBALS['_test_current_user_can']=[Capabilities::MANAGE_SETTINGS=>true];
		$this->expectException(RuntimeException::class);
		$settings->configure('import');
	}
	public function test_populated_configuration_markup_contains_no_credentials_and_has_explicit_actions(): void {
		$settings=$this->legacy(); $settings->configure('import'); $this->second($settings,'postmark');
		ob_start();
		try { (new \Scalyn\MailRelay\Admin\Components\ConfigurationList($settings))->render(true); $html=ob_get_contents(); }
		finally { ob_end_clean(); }
		$this->assertStringContainsString('admin.php?page=scalyn-mail-relay-wizard&step=2">Back to provider selection</a>', $html);
		foreach (['Select default and configure','Configure in wizard','Rename','Archive','configuration_revision','Secondary'] as $text) $this->assertStringContainsString($text,$html);
		foreach (['private_password','private_login','credentials_cipher','v1:'] as $text) $this->assertStringNotContainsString($text,$html);
	}
	public function test_smtp_dns_context_does_not_require_decrypting_a_rotated_login(): void {
		$settings=$this->legacy(); $settings->configure('import');
		$rotated=new SettingsRepository(new CredentialCipher(base64_encode(str_repeat('z',32))));
		$context=(new \Scalyn\MailRelay\Diagnostics\DiagnosticContextBuilder())->build($rotated,'fallback.example.test');
		$this->assertSame('example.test',$context->domain);
		$this->assertStringNotContainsString('private_',wp_json_encode($context));
	}
	public function test_guard_rejects_a_new_token_when_the_action_holds_an_old_settings_snapshot(): void {
		$settings=$this->legacy(); $settings->configure('import'); $second=$this->second($settings);
		$old_snapshot=new SettingsRepository($this->cipher);
		$settings->configure('select',$second);
		$_POST['configuration_revision']=$settings->get_diagnostic_revision();
		$this->expectException(RuntimeException::class);
		ConfigurationGuard::check($old_snapshot);
	}

	// -------------------------------------------------------------------------
	// P2-01 — Active configuration reselection clears earned progress
	// -------------------------------------------------------------------------

	/**
	 * When an already-active configuration has earned verified+accepted progress
	 * and was never round-tripped through another configuration (no prior snapshot),
	 * re-selecting it via configure('select') must preserve that progress.
	 *
	 * FAILS on unpatched bcede6f: select() falls back to array() (no snapshot),
	 * resetting verified and test_email_accepted_at to defaults.
	 */
	public function test_reselect_active_configuration_preserves_progress_when_no_prior_snapshot_exists(): void {
		$settings = $this->legacy();
		$settings->configure( 'import' );

		$id       = $settings->get_active_configuration_id();
		$revision = $settings->get_diagnostic_revision();

		$this->assertNotEmpty( $id,       'Pre-condition: active configuration must exist after import.' );
		$this->assertSame( 'smtp',         $settings->get_active_provider_id() );
		$this->assertTrue( $settings->is_provider_verified(), 'Pre-condition: SMTP imported verified.' );

		$settings->mark_test_email_accepted();
		$this->assertTrue( $settings->has_accepted_test_email(), 'Pre-condition: test email accepted.' );

		// Re-select the same configuration that is already active.
		// This simulates the "Configure in wizard" button on the active card.
		$this->assertTrue( $settings->configure( 'select', $id ) );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( $id,       $fresh->get_active_configuration_id(),   'Identity must be unchanged.' );
		$this->assertSame( $revision,  $fresh->get_diagnostic_revision(),       'Revision must be unchanged.' );
		$this->assertSame( 'smtp',     $fresh->get_active_provider_id(),         'Provider must be unchanged.' );
		$this->assertSame( 'smtp.example.test', $fresh->get_smtp_config()['host'], 'Transport settings must survive.' );
		$this->assertTrue(
			$fresh->is_provider_verified(),
			'FAILS on unpatched bcede6f: verified flag must be preserved when re-selecting the active configuration with no prior snapshot.'
		);
		$this->assertTrue(
			$fresh->has_accepted_test_email(),
			'FAILS on unpatched bcede6f: accepted-test flag must be preserved when re-selecting the active configuration with no prior snapshot.'
		);
	}

	/**
	 * When an already-active configuration has earned additional progress after a
	 * prior round-trip (a stale snapshot at the same revision exists in
	 * configurations.progress), re-selecting must use the current live provider
	 * state, not the potentially stale snapshot.
	 *
	 * FAILS on unpatched bcede6f: select() restores the stale snapshot at
	 * progress[revision], which was saved while the config was unverified (before
	 * verification was earned after the round-trip), so re-selecting drops the
	 * earned progress back to unverified.
	 *
	 * Setup:
	 *   - Start with an unverified SMTP config.
	 *   - Round-trip through a second config → snapshot saved as {verified:false}.
	 *   - Return to SMTP (restores unverified state from snapshot, as expected).
	 *   - Earn verification while the config is continuously active.
	 *   - Re-select the same active config.
	 *   - Expected: live verified state must win over the now-stale snapshot.
	 */
	public function test_reselect_active_configuration_uses_live_state_not_stale_snapshot(): void {
		// Use a fresh unverified SMTP config (not the legacy() verified fixture).
		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.test',
					'port'       => 587,
					'from_email' => 'sender@example.test',
					'username'   => 'user',
					'password'   => 'pass',
				),
			)
		);
		$settings->configure( 'import' );

		$id       = $settings->get_active_configuration_id();
		$revision = $settings->get_diagnostic_revision();
		$this->assertFalse( $settings->is_provider_verified(), 'Pre-condition: SMTP starts unverified.' );

		$second = $this->second( $settings );

		// Round-trip: snapshot saved as {verified:false}, then restored as {verified:false}.
		$settings->configure( 'select', $second );
		$settings->configure( 'select', $id );
		$this->assertFalse( $settings->is_provider_verified(), 'Pre-condition: still unverified after round-trip.' );

		// Earn progress while the config is active — progress[$revision] snapshot is now stale.
		$settings->mark_provider_verified();
		$settings->mark_test_email_accepted();
		$this->assertTrue( $settings->is_provider_verified(),   'Pre-condition: now verified.' );
		$this->assertTrue( $settings->has_accepted_test_email(), 'Pre-condition: test email accepted.' );

		// Re-select the active config: the stale snapshot (unverified) must NOT win.
		$this->assertTrue( $settings->configure( 'select', $id ) );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( $revision, $fresh->get_diagnostic_revision(), 'Revision must be unchanged.' );
		$this->assertTrue(
			$fresh->is_provider_verified(),
			'FAILS on unpatched bcede6f: live verified state must win over the stale snapshot when re-selecting the active configuration.'
		);
		$this->assertTrue(
			$fresh->has_accepted_test_email(),
			'FAILS on unpatched bcede6f: live accepted-test state must win over the stale snapshot when re-selecting the active configuration.'
		);
		$this->assertSame( 'smtp.example.test', $fresh->get_smtp_config()['host'], 'Transport settings must survive.' );
	}

	// -------------------------------------------------------------------------
	// P2-02 — Gmail transition through another named provider corrupts SMTP progress
	// -------------------------------------------------------------------------

	/**
	 * Full SMTP → Gmail → Postmark → SMTP round-trip via save() must leave the
	 * original SMTP progress intact.
	 *
	 * The bug is in the synchronize() → select() path: when save() activates
	 * Postmark after a Gmail leg, $next['provider']['active'] is already 'postmark'
	 * when select() runs, and $next['diagnostic_revision'] is still the SMTP
	 * revision. The original guard fires because 'postmark' is in PROVIDERS, and
	 * overwrites progress[smtp_rev] with the current (post-Gmail) state.
	 *
	 * This test must use save({provider:{active:'postmark'}}) for step 4 to route
	 * through synchronize() — that is the only path that exposes the bug. Calling
	 * configure('select', postmark_id) directly does not trigger synchronize() and
	 * does not reproduce the finding.
	 *
	 * FAILS on unpatched bcede6f: select() receives $old_provider='postmark' (from
	 * $next) and $old_revision=smtp_rev, fires the snapshot guard, and overwrites
	 * progress[smtp_rev], corrupting the SMTP snapshot before it can be restored.
	 */
	public function test_gmail_to_postmark_via_save_does_not_corrupt_smtp_progress_snapshot(): void {
		// Step 1 — SMTP named configuration, verified+accepted.
		$settings = $this->legacy();
		$settings->configure( 'import' );

		$smtp_id  = $settings->get_active_configuration_id();
		$smtp_rev = $settings->get_diagnostic_revision();

		$this->assertSame( 'smtp', $settings->get_active_provider_id() );
		$this->assertTrue( $settings->is_provider_verified(), 'Pre-condition: SMTP imported verified.' );
		$settings->mark_test_email_accepted();
		$this->assertTrue( $settings->has_accepted_test_email(), 'Pre-condition: SMTP test email accepted.' );

		// Step 2 — Create a named Postmark configuration without selecting it.
		$this->second( $settings, 'postmark' );
		$this->assertSame( $smtp_id, $settings->get_active_configuration_id(), 'Pre-condition: SMTP must still be active after creating Postmark slot.' );

		// Step 3 — Switch to Gmail via save() (snapshots SMTP progress at smtp_rev,
		// clears configurations.active, leaves diagnostic_revision = smtp_rev).
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$this->assertSame( 'gmail', $settings->get_active_provider_id() );
		$this->assertSame( '', $settings->get_active_configuration_id(), 'configurations.active must be cleared during Gmail transition.' );

		// Step 4 — Activate Postmark through save(), which routes through
		// synchronize() → select(). This is the path that exposes P2-02:
		// select() sees $data['provider']['active'] = 'postmark' (already set by
		// the save() payload merge) while configurations.active is still ''.
		// FAILS on unpatched bcede6f: guard fires, overwrites progress[smtp_rev].
		$this->assertTrue( $settings->save( array( 'provider' => array( 'active' => 'postmark' ) ) ) );
		$this->assertSame( 'postmark', $settings->get_active_provider_id() );

		// Step 5 — Return to the original SMTP configuration via configure('select').
		$this->assertTrue( $settings->configure( 'select', $smtp_id ) );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( $smtp_id,  $fresh->get_active_configuration_id(),   'SMTP slot identity must be restored.' );
		$this->assertSame( $smtp_rev,  $fresh->get_diagnostic_revision(),       'SMTP evidence revision must be unchanged.' );
		$this->assertSame( 'smtp',     $fresh->get_active_provider_id(),         'Active provider must be SMTP.' );
		$this->assertSame( 'smtp.example.test', $fresh->get_smtp_config()['host'], 'SMTP transport settings must survive.' );
		$this->assertTrue(
			$fresh->is_provider_verified(),
			'FAILS on unpatched bcede6f: original SMTP verified flag must survive SMTP → Gmail → Postmark → SMTP round-trip via save().'
		);
		$this->assertTrue(
			$fresh->has_accepted_test_email(),
			'FAILS on unpatched bcede6f: original SMTP accepted-test flag must survive SMTP → Gmail → Postmark → SMTP round-trip via save().'
		);
	}

	/**
	 * Guard: an unverified SMTP configuration must not be inflated by a Gmail
	 * → Postmark → SMTP round-trip via save().
	 */
	public function test_gmail_to_postmark_via_save_does_not_inflate_unverified_smtp_progress(): void {
		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array( 'host' => 'smtp.example.test', 'port' => 587, 'from_email' => 'sender@example.test', 'username' => 'u', 'password' => 'p' ),
			)
		);
		$settings->configure( 'import' );
		// Do NOT mark verified — SMTP was never validated.
		$smtp_id = $settings->get_active_configuration_id();
		$this->assertFalse( $settings->is_provider_verified(), 'Pre-condition: SMTP must start unverified.' );

		$this->second( $settings, 'postmark' );

		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$settings->mark_provider_verified(); // Gmail-only progress.

		$settings->save( array( 'provider' => array( 'active' => 'postmark' ) ) );
		$settings->configure( 'select', $smtp_id );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( 'smtp', $fresh->get_active_provider_id() );
		$this->assertFalse(
			$fresh->is_provider_verified(),
			'Guard: unverified SMTP must not be inflated by a Gmail → Postmark → SMTP round-trip.'
		);
		$this->assertFalse(
			$fresh->has_accepted_test_email(),
			'Guard: SMTP test-email must not be accepted by cross-provider transitions.'
		);
	}

	// -------------------------------------------------------------------------
	// P2-03 — Stale configurations.active pointer attributes Gmail progress to SMTP
	// -------------------------------------------------------------------------

	/**
	 * When configurations.active was not cleared by old code during a Gmail
	 * transition (pre-ff7530b behaviour), select(smtp_id) must not use the
	 * re-select optimisation to attribute live Gmail progress to SMTP.
	 *
	 * The stale pointer makes $id === $old_active_id while the live provider is
	 * Gmail. Without the ownership check, the re-select branch fires and merges
	 * Gmail's verified+accepted state into SMTP's restored provider block.
	 *
	 * FAILS on unpatched 3eabdb6: re-select optimisation fires, SMTP inherits
	 * Gmail's verified and test_email_accepted_at progress.
	 */
	public function test_stale_active_pointer_does_not_attribute_gmail_progress_to_smtp_on_direct_reselect(): void {
		// Step 1 — Create a named SMTP configuration, then switch to Gmail.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.test',
					'port'       => 587,
					'encryption' => 'tls',
					'from_email' => 'sender@example.test',
					'username'   => 'login',
					'password'   => 'secret',
				),
			)
		);
		$settings->configure( 'import' );
		$smtp_id = $settings->get_active_configuration_id();
		$this->assertNotSame( '', $smtp_id, 'Pre-condition: SMTP named config must be active.' );
		$this->assertFalse( $settings->is_provider_verified(), 'Pre-condition: SMTP must start unverified.' );
		$this->assertFalse( $settings->has_accepted_test_email(), 'Pre-condition: SMTP must have no test email accepted.' );

		// Step 2 — Switch to Gmail (simulate old code: configurations.active not cleared).
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		// Inject the stale pointer as historical pre-ff7530b code would have left it.
		$raw                                                           = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$raw['configurations']['active']                               = $smtp_id;
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;
		$settings = new SettingsRepository( $this->cipher );

		// Step 3 — Earn Gmail-only verified+accepted progress.
		$settings->mark_provider_verified();
		$settings->mark_test_email_accepted();
		$this->assertTrue( $settings->is_provider_verified(), 'Pre-condition: Gmail must be verified.' );
		$this->assertTrue( $settings->has_accepted_test_email(), 'Pre-condition: Gmail test email must be accepted.' );

		// Persist the stale pointer alongside the earned Gmail progress (simulates
		// the state produced by save_gmail_sender() at ff7530b after earning progress).
		$raw = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$this->assertSame( $smtp_id, $raw['configurations']['active'], 'Pre-condition: stale pointer must still be present.' );

		// Step 4 — Reload; simulate upgrade to current candidate without calling
		// ensure_diagnostic_revision() (the scenario where the boot repair is bypassed
		// because gmail_diagnostic_revision was already set at ff7530b).
		$settings = new SettingsRepository( $this->cipher );
		$this->assertSame( 'gmail', $settings->get_active_provider_id(), 'Pre-condition: Gmail must remain active.' );
		$this->assertSame( $smtp_id, $settings->get_active_configuration_id(), 'Pre-condition: stale pointer must survive reload.' );

		// Step 5 — Select the SMTP configuration directly (Wizard Step 2 / ConfigurationList).
		$settings->configure( 'select', $smtp_id );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( 'smtp', $fresh->get_active_provider_id(), 'SMTP must become the active provider.' );
		$this->assertFalse(
			$fresh->is_provider_verified(),
			'FAILS on unpatched 3eabdb6: SMTP must remain unverified — Gmail progress must not be attributed to SMTP via the stale active pointer.'
		);
		$this->assertFalse(
			$fresh->has_accepted_test_email(),
			'FAILS on unpatched 3eabdb6: SMTP must have no accepted test email — Gmail test-email acceptance must not cross-contaminate SMTP.'
		);
	}

	/**
	 * Selecting a different named configuration before returning to SMTP must not
	 * contaminate the SMTP snapshot with Gmail progress via the outgoing-snapshot
	 * guard when configurations.active is a stale SMTP pointer.
	 *
	 * Without the ownership check in the guard, selecting "other" with a stale
	 * smtp_id active_id fires the guard, saves data['provider'] (Gmail's) into
	 * progress[smtp_rev], and that Gmail state is restored when SMTP is later
	 * selected.
	 *
	 * FAILS on unpatched 3eabdb6: guard fires when selecting other_id, saves Gmail
	 * progress into progress[smtp_rev]; then selecting smtp_id restores that
	 * contaminated snapshot.
	 */
	public function test_stale_active_pointer_does_not_contaminate_smtp_snapshot_on_cross_select(): void {
		// Step 1 — Create named SMTP and Postmark configurations; leave SMTP active.
		$settings = new SettingsRepository( $this->cipher );
		$settings->save(
			array(
				'provider' => array( 'active' => 'smtp' ),
				'smtp'     => array(
					'host'       => 'smtp.example.test',
					'port'       => 587,
					'encryption' => 'tls',
					'from_email' => 'sender@example.test',
					'username'   => 'login',
					'password'   => 'secret',
				),
			)
		);
		$settings->configure( 'import' );
		$smtp_id = $settings->get_active_configuration_id();
		$this->assertFalse( $settings->is_provider_verified(), 'Pre-condition: SMTP unverified.' );

		$postmark_id = $this->second( $settings, 'postmark' );

		// Step 2 — Switch to Gmail; inject stale SMTP pointer as old code would have left.
		$settings->save( array( 'provider' => array( 'active' => 'gmail' ) ) );
		$raw                                                           = $GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] ?? array();
		$raw['configurations']['active']                               = $smtp_id;
		$GLOBALS['_test_wp_options'][ SettingsRepository::OPTION_KEY ] = $raw;
		$settings = new SettingsRepository( $this->cipher );

		// Step 3 — Earn Gmail-only verified+accepted progress.
		$settings->mark_provider_verified();
		$settings->mark_test_email_accepted();

		// Step 4 — Select the Postmark configuration before returning to SMTP.
		// FAILS on unpatched 3eabdb6: outgoing guard fires, saves Gmail progress
		// into progress[smtp_rev].
		$settings->configure( 'select', $postmark_id );

		// Step 5 — Return to SMTP.
		$settings->configure( 'select', $smtp_id );

		$fresh = new SettingsRepository( $this->cipher );
		$this->assertSame( 'smtp', $fresh->get_active_provider_id(), 'SMTP must be active.' );
		$this->assertFalse(
			$fresh->is_provider_verified(),
			'FAILS on unpatched 3eabdb6: SMTP must remain unverified — cross-select must not contaminate SMTP snapshot with Gmail progress.'
		);
		$this->assertFalse(
			$fresh->has_accepted_test_email(),
			'FAILS on unpatched 3eabdb6: SMTP must have no test email — Gmail acceptance must not bleed into SMTP snapshot via cross-select.'
		);
	}

	/**
	 * Requirement 4 — same-provider re-select where the active slot ID matches
	 * but its stored item revision differs from the effective diagnostic_revision.
	 *
	 * This state cannot arise through any normal code path: select() always
	 * writes diagnostic_revision = item['revision'] (line 152) and synchronize()
	 * always writes them together (lines 219-220).  The test crafts it directly
	 * via NamedConfigurations::select() with synthetic data to prove that the
	 * re-select optimisation requires a provider-match guard AND a revision-match
	 * guard before using live progress.
	 *
	 * Without the revision-match guard, live progress earned at diagnostic_revision
	 * R2 would be attributed to a slot whose canonical revision is R1, violating
	 * the evidence-scope boundary.
	 *
	 * Setup:
	 *   - configurations.active = slot-A
	 *   - provider.active = 'smtp'          (same as slot-A.provider)
	 *   - slot-A item revision = R1
	 *   - diagnostic_revision  = R2         (deliberately different)
	 *   - live provider = {verified:true}   (progress earned at R2 scope)
	 *   - progress[R1] = {}                 (no progress stored for R1)
	 *
	 * Expected: select(slot-A) must NOT carry the live R2 verified flag into
	 * the R1 scope; verified must be false after the re-select.
	 */
	public function test_same_provider_reselect_does_not_attribute_live_progress_when_revision_does_not_match_slot_revision(): void {
		$slot_id = '44444444-4444-4444-8444-444444444444';
		$r1      = '55555555-5555-4555-8555-555555555555'; // item revision
		$r2      = '66666666-6666-4666-8666-666666666666'; // diagnostic_revision (differs)

		// Craft the data structure directly — this is the ONLY way to produce a
		// state where item['revision'] ≠ diagnostic_revision; the SettingsRepository
		// API never creates this inconsistency through normal writes.
		$data = array(
			'provider'             => array(
				'active'                 => 'smtp',
				'verified'               => true,
				'verified_at'            => '2026-12-10T00:00:00Z',
				'test_email_accepted_at' => '2026-12-10T00:00:00Z',
			),
			'diagnostic_revision'  => $r2,
			'smtp'                 => array(
				'host'       => 'smtp.example.test',
				'from_email' => 'sender@example.test',
				// No credentials_cipher — 'legacy' snapshot used below.
			),
			'advanced'             => array( 'dkim_selector' => '' ),
			'configurations'       => array(
				'active'   => $slot_id,
				'items'    => array(
					$slot_id => array(
						'provider' => 'smtp',
						'revision' => $r1,
						'name'     => 'Production',
						'archived' => false,
					),
				),
				'revisions' => array(
					$r1 => array(
						'provider' => 'smtp',
						'config'   => array(),   // empty config — legacy slot
						'selector' => '',
						'legacy'   => true,      // config not restored from snapshot
					),
				),
				'progress'  => array(),          // no stored progress for R1
			),
		);

		// Pre-conditions.
		$this->assertSame( $slot_id, $data['configurations']['active'],
			'Pre-condition: active slot ID is slot-A.' );
		$this->assertSame( $r1, $data['configurations']['items'][ $slot_id ]['revision'],
			'Pre-condition: item revision is R1.' );
		$this->assertNotSame( $r1, $data['diagnostic_revision'],
			'Pre-condition: diagnostic_revision (R2) differs from item revision (R1).' );
		$this->assertTrue( $data['provider']['verified'],
			'Pre-condition: live provider has verified=true (progress earned at R2 scope).' );

		// Execute the re-select via the pure static method.
		$result = NamedConfigurations::select( $data, $slot_id );

		// After select(), diagnostic_revision must be R1 (the item's canonical revision).
		$this->assertSame( $r1, $result['diagnostic_revision'],
			'After re-select, diagnostic_revision must be the slot item revision R1.' );
		$this->assertSame( $slot_id, $result['configurations']['active'],
			'After re-select, configurations.active must remain slot-A.' );
		$this->assertSame( 'smtp', $result['provider']['active'],
			'Provider must be smtp.' );

		// The critical assertion: live progress from R2 scope must NOT be attributed
		// to the R1 slot.  With no stored progress[R1], verified must be false.
		$this->assertFalse(
			$result['provider']['verified'],
			'Live verified flag earned at R2 must NOT be carried into R1 scope via re-select optimisation when item revision ≠ diagnostic_revision.'
		);
		$this->assertNull(
			$result['provider']['test_email_accepted_at'],
			'Live test_email_accepted_at earned at R2 must NOT be carried into R1 scope.'
		);
	}
}
