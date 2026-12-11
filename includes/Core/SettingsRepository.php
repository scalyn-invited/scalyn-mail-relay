<?php
/**
 * Centralized plugin settings repository.
 *
 * @package ScalynMailRelay
 */

namespace Scalyn\MailRelay\Core;

use Scalyn\MailRelay\Audit\AuditEvent;

defined( 'ABSPATH' ) || exit;

/**
 * Single access point for reading and writing all plugin settings.
 *
 * All plugin code must read settings through this class.
 * Direct calls to get_option( 'scalyn_mail_relay_settings' ) are prohibited
 * outside of this class.
 *
 * Stored option structure:
 *
 *   array(
 *       'provider' => array(
 *           'active'                 => string,      // Registered provider ID, e.g. 'smtp'.
 *           'verified'               => bool,        // True if connection/send verified after config.
 *           'verified_at'            => string|null, // ISO 8601 timestamp of last successful verification.
 *           'test_email_accepted_at' => string|null, // ISO 8601 timestamp of the last accepted wizard test email.
 *       ),
 *       'smtp' => array(
 *           'host'       => string,
 *           'port'       => int,
 *           'encryption' => string,  // 'tls' | 'ssl' | 'none'
 *           'username'   => string,
 *           'password'   => string,  // @see security note below
 *           'from_name'  => string,
 *           'from_email' => string,
 *       ),
 *       'advanced' => array(
 *           'log_retention_days'       => int,
 *           'delete_data_on_uninstall' => bool,
 *       ),
 *   )
 *
 * @security SMTP credentials (smtp.password, smtp.username) and any future
 * provider API keys or OAuth tokens must NEVER appear in:
 *   - PHP error logs or debug output
 *   - REST API responses
 *   - Exported reports
 *   - Diagnostic evidence or raw diagnostic results
 *   - Exception messages
 *
 * The get_smtp_config() and get_provider_config() return values contain the
 * password field. Callers must treat the returned array as sensitive and must
 * not log, serialize, or expose it.
 */
final class SettingsRepository {

	public const OPTION_KEY           = 'scalyn_mail_relay_settings';
	public const DIAGNOSTIC_SCHEDULES = array( 'disabled', 'hourly', 'twicedaily', 'daily' );

	private const DEFAULTS = array(
		'provider' => array(
			'active'                 => '',
			'verified'               => false,
			'verified_at'            => null,
			'test_email_accepted_at' => null,
		),
		'smtp'     => array(
			'host'       => '',
			'port'       => 587,
			'encryption' => 'tls',
			'username'   => '',
			'password'   => '',
			'from_name'  => '',
			'from_email' => '',
		),
		'advanced' => array(
			'dkim_selector'            => '',
			'alert_webhook_enabled'    => false,
			'diagnostic_schedule'      => 'disabled',
			'log_retention_days'       => 30,
			'log_message_metadata'     => true,
			'delete_data_on_uninstall' => false,
		),
	);

	/**
	 * Merged settings loaded from the database option.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Exact loaded option for stale-writer detection.
	 *
	 * @var mixed
	 */
	private mixed $loaded;

	/**
	 * Loads settings from the database and merges with defaults.
	 *
	 * @param CredentialCipher|null $cipher Optional credential service for transport use.
	 */
	public function __construct( private readonly ?CredentialCipher $cipher = null ) {
		$stored       = get_option( self::OPTION_KEY, null );
		$this->loaded = null === $stored ? array() : $stored;
		$defaults     = self::DEFAULTS;
		// New installations capture metadata by default. Existing installations
		// without an explicit preference retain their previous off policy.
		if ( null !== $stored ) {
			$defaults['advanced']['log_message_metadata'] = false;
		}
		$this->data = is_array( $stored )
			? array_replace_recursive( $defaults, $stored )
			: $defaults;
	}

	/**
	 * Returns the ID of the currently configured active provider.
	 * Returns an empty string when no provider has been configured.
	 */
	public function get_active_provider_id(): string {
		return (string) ( $this->data['provider']['active'] ?? '' );
	}

	/**
	 * Returns whether the currently configured provider has been verified.
	 *
	 * Verified means the provider's connection has been tested and succeeded,
	 * or a test email has been sent successfully, or a real send succeeded.
	 *
	 * @return bool True if verified; false if not yet verified or no provider configured.
	 */
	public function is_provider_verified(): bool {
		return (bool) ( $this->data['provider']['verified'] ?? false );
	}

	/**
	 * Returns the ISO 8601 timestamp of the last successful provider verification.
	 *
	 * @return string|null ISO 8601 timestamp, or null if never verified.
	 */
	public function get_provider_verified_at(): ?string {
		return $this->data['provider']['verified_at'] ?? null;
	}

	/**
	 * Marks the provider as verified with a timestamp.
	 *
	 * Called after a successful connection test, test email send, or real send.
	 *
	 * @return bool True on success; false if the option was not updated.
	 */
	public function mark_provider_verified(): bool {
		$before                                = $this->data;
		$this->data['provider']['verified']    = true;
		$this->data['provider']['verified_at'] = current_time( 'c' );
		return $this->persist_progress( $before );
	}

	/**
	 * Returns whether the setup wizard has recorded an accepted test email.
	 *
	 * Provider verification alone is insufficient because a connection test can
	 * verify the provider without sending a message.
	 */
	public function has_accepted_test_email(): bool {
		return null !== ( $this->data['provider']['test_email_accepted_at'] ?? null );
	}

	/**
	 * Records an accepted setup-wizard test email and verifies the provider.
	 *
	 * Accepted means the configured provider acknowledged the message. It does
	 * not assert inbox delivery.
	 *
	 * @return bool True on success; false if the option was not updated.
	 */
	public function mark_test_email_accepted(): bool {
		$before = $this->data;
		$now    = current_time( 'c' );

		$this->data['provider']['verified']               = true;
		$this->data['provider']['verified_at']            = $now;
		$this->data['provider']['test_email_accepted_at'] = $now;

		return $this->persist_progress( $before );
	}

	/**
	 * A concurrent selection cannot overwrite the new default after a slow send.
	 *
	 * @param array $before Previous private state.
	 * @return bool Whether wizard progress was saved.
	 */
	private function persist_progress( #[\SensitiveParameter] array $before ): bool {
		try {
			$saved = $this->persist( $this->data );
		} catch ( \RuntimeException $error ) {
			$saved = false;
		}
		if ( ! $saved ) {
			$this->data = $before;
		}
		return $saved;
	}

	/**
	 * Returns the full SMTP transport configuration array.
	 *
	 * @security The returned array contains the SMTP password. Do not log,
	 * serialize, or expose this value.
	 *
	 * @return array{host:string,port:int,encryption:string,username:string,password:string,from_name:string,from_email:string}
	 * @throws \RuntimeException When encrypted login fields are unavailable.
	 */
	public function get_smtp_config(): array {
		$config = array_replace( self::DEFAULTS['smtp'], $this->data['smtp'] ?? array() );
		if ( isset( $config['credentials_cipher'] ) ) {
			$login = json_decode( ( $this->cipher ?? new CredentialCipher() )->decrypt( $config['credentials_cipher'], 'smtp' ), true );
			if ( ! is_array( $login ) || ! is_string( $login['username'] ?? null ) || ! is_string( $login['password'] ?? null ) ) {
				throw new \RuntimeException( 'Stored SMTP login is unavailable. Replace it.' );
			}
			$config['username'] = $login['username'];
			$config['password'] = $login['password'];
			unset( $config['credentials_cipher'] );
		}
		unset( $config['has_password'], $config['has_username'] );
		return $config;
	}

	/** Returns a credential-free SMTP form/read-model projection. */
	public function get_smtp_settings(): array {
		$config                 = array_replace( self::DEFAULTS['smtp'], $this->data['smtp'] ?? array() );
		$config['has_password'] = isset( $config['credentials_cipher'] ) ? true === ( $config['has_password'] ?? false ) : '' !== $config['password'];
		$config['has_username'] = isset( $config['credentials_cipher'] ) ? true === ( $config['has_username'] ?? false ) : '' !== $config['username'];
		unset( $config['password'], $config['username'], $config['credentials_cipher'] );
		return $config;
	}

	/**
	 * Returns the provider-specific configuration array for the given provider ID.
	 * Returns an empty array when the provider ID is not recognized.
	 *
	 * @security The returned array may contain credentials. Do not log,
	 * serialize, or expose it.
	 *
	 * @param string $provider_id The registered provider ID.
	 * @return array<string, mixed>
	 */
	public function get_provider_config( string $provider_id ): array {
		if ( 'smtp' === $provider_id ) {
			return $this->get_smtp_config();
		}
		if ( in_array( $provider_id, array( 'sendgrid', 'postmark', 'smtp2go', 'brevo' ), true ) ) {
			$config = $this->data[ $provider_id ] ?? array();
			$stored = $config['key_cipher'] ?? '';
			if ( ! is_string( $stored ) || '' === $stored ) {
				return array();
			}
			return array(
				'api_key'    => ( $this->cipher ?? new CredentialCipher() )->decrypt( $stored, $provider_id ),
				'from_email' => $config['from_email'] ?? '',
				'from_name'  => $config['from_name'] ?? '',
			);
		}

		if ( 'gmail' === $provider_id ) {
			return $this->get_gmail_config();
		}

		return array();
	}

	/**
	 * Credential-free SendGrid configuration for Admin.
	 *
	 * @return array Public configuration and credential presence only.
	 */
	public function get_sendgrid_settings(): array {
		$config = $this->data['sendgrid'] ?? array();
		return array(
			'from_email' => is_string( $config['from_email'] ?? null ) ? sanitize_email( $config['from_email'] ) : '',
			'from_name'  => is_string( $config['from_name'] ?? null ) ? sanitize_text_field( $config['from_name'] ) : '',
			'has_key'    => ! empty( $config['key_cipher'] ),
		);
	}

	/**
	 * Saves SendGrid configuration, with explicit credential intent.
	 *
	 * @param array            $input Strictly validated configuration and action.
	 * @param CredentialCipher $cipher Credential protection service.
	 * @return bool Whether the desired settings were persisted (including no-op).
	 * @throws \InvalidArgumentException When input is invalid.
	 */
	public function save_sendgrid( #[\SensitiveParameter] array $input, CredentialCipher $cipher ): bool {
		\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'providers' );
		$action = $input['key_action'] ?? null;
		$secret = $input['api_key'] ?? '';
		$email  = $input['from_email'] ?? null;
		$name   = $input['from_name'] ?? null;
		if ( ! in_array( $action, array( 'keep', 'replace', 'remove' ), true ) || ! is_string( $secret )
			|| ! is_string( $email ) || strlen( $email ) > 254 || ! filter_var( $email, FILTER_VALIDATE_EMAIL )
			|| ! is_string( $name ) || strlen( $name ) > 200 || preg_match( '/[\r\n\x00]/', $name )
			|| ( 'replace' !== $action && '' !== $secret )
			|| ( 'replace' === $action && ( strlen( $secret ) < 16 || strlen( $secret ) > 512 || ! preg_match( '/^[A-Za-z0-9._-]+$/D', $secret ) ) )
			|| ( 'remove' === $action && true !== ( $input['confirm_remove'] ?? false ) ) ) {
			throw new \InvalidArgumentException( 'Invalid SendGrid settings. No changes were saved.' );
		}
		$before = $this->data;
		$old    = $before['sendgrid'] ?? array();
		$stored = $old['key_cipher'] ?? '';
		if ( 'replace' === $action ) {
			$cipher->initialize_for_write();
			$stored = $cipher->encrypt( $secret );
		} elseif ( 'remove' === $action ) {
			$stored = '';
		} elseif ( ! is_string( $stored ) || '' === $stored ) {
			throw new \InvalidArgumentException( 'Provide a new API key using Replace.' );
		} else {
			$cipher->decrypt( $stored );
		}
		$config = array(
			'from_email' => $email,
			'from_name'  => sanitize_text_field( $name ),
			'key_cipher' => $stored,
		);
		if ( $config === $old ) {
			return true;
		}
		$next             = $before;
		$next['sendgrid'] = $config;
		if ( 'sendgrid' === $this->get_active_provider_id() ) {
			$next['provider']['verified']               = false;
			$next['provider']['verified_at']            = null;
			$next['provider']['test_email_accepted_at'] = null;
		}
		$next = $this->with_diagnostic_revision( $before, $next );
		if ( ! $this->persist( $next ) ) {
			return false;
		}
		$this->data = $next;
		$fields     = array();
		foreach ( array( 'from_email', 'from_name', 'key_cipher' ) as $field ) {
			if ( ( $old[ $field ] ?? null ) !== $config[ $field ] ) {
				$fields[] = 'sendgrid.' . ( 'key_cipher' === $field ? 'api_key' : $field );
			}
		}
		try {
			do_action( HookNames::AUDIT_EVENT, new AuditEvent( 'settings_changed', 'changed', '', $fields ) );
		} catch ( \Throwable $error ) {
			// Audit observer failure must not repeat or undo an already saved credential.
			return true;
		}
		return true;
	}

	/**
	 * Credential-free Postmark configuration for Admin.
	 *
	 * @return array Public configuration and credential presence only.
	 */
	public function get_postmark_settings(): array {
		$config = $this->data['postmark'] ?? array();
		return array(
			'from_email' => is_string( $config['from_email'] ?? null ) ? sanitize_email( $config['from_email'] ) : '',
			'from_name'  => is_string( $config['from_name'] ?? null ) ? sanitize_text_field( $config['from_name'] ) : '',
			'has_key'    => ! empty( $config['key_cipher'] ),
		);
	}

	/**
	 * Saves Postmark configuration, with explicit credential intent.
	 *
	 * @param array            $input Strictly validated configuration and action.
	 * @param CredentialCipher $cipher Credential protection service.
	 * @return bool Whether the desired settings were persisted (including no-op).
	 * @throws \InvalidArgumentException When input is invalid.
	 */
	public function save_postmark( #[\SensitiveParameter] array $input, CredentialCipher $cipher ): bool {
		\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'providers' );
		$action = $input['key_action'] ?? null;
		$secret = $input['api_key'] ?? '';
		$email  = $input['from_email'] ?? null;
		$name   = $input['from_name'] ?? null;
		if ( ! in_array( $action, array( 'keep', 'replace', 'remove' ), true ) || ! is_string( $secret )
			|| ! is_string( $email ) || strlen( $email ) > 254 || ! filter_var( $email, FILTER_VALIDATE_EMAIL )
			|| ! is_string( $name ) || strlen( $name ) > 200 || preg_match( '/[\r\n\x00]/', $name )
			|| ( 'replace' !== $action && '' !== $secret )
			|| ( 'replace' === $action && ( 'POSTMARK_API_TEST' === $secret || strlen( $secret ) < 16 || strlen( $secret ) > 512 || ! preg_match( '/^[A-Za-z0-9._-]+$/D', $secret ) ) )
			|| ( 'remove' === $action && true !== ( $input['confirm_remove'] ?? false ) ) ) {
			throw new \InvalidArgumentException( 'Invalid Postmark settings. No changes were saved.' );
		}
		$before = $this->data;
		$old    = $before['postmark'] ?? array();
		$stored = $old['key_cipher'] ?? '';
		if ( 'replace' === $action ) {
			$cipher->initialize_for_write();
			$stored = $cipher->encrypt( $secret, 'postmark' );
		} elseif ( 'remove' === $action ) {
			$stored = '';
		} elseif ( ! is_string( $stored ) || '' === $stored ) {
			throw new \InvalidArgumentException( 'Provide a new API key using Replace.' );
		} else {
			$cipher->decrypt( $stored, 'postmark' );
		}
		$config = array(
			'from_email' => $email,
			'from_name'  => sanitize_text_field( $name ),
			'key_cipher' => $stored,
		);
		if ( $config === $old ) {
			return true;
		}
		$next             = $before;
		$next['postmark'] = $config;
		if ( 'postmark' === $this->get_active_provider_id() ) {
			$next['provider']['verified']               = false;
			$next['provider']['verified_at']            = null;
			$next['provider']['test_email_accepted_at'] = null;
		}
		$next = $this->with_diagnostic_revision( $before, $next );
		if ( ! $this->persist( $next ) ) {
			return false;
		}
		$this->data = $next;
		$fields     = array();
		foreach ( array( 'from_email', 'from_name', 'key_cipher' ) as $field ) {
			if ( ( $old[ $field ] ?? null ) !== $config[ $field ] ) {
				$fields[] = 'postmark.' . ( 'key_cipher' === $field ? 'api_key' : $field );
			}
		}
		try {
			do_action( HookNames::AUDIT_EVENT, new AuditEvent( 'settings_changed', 'changed', '', $fields ) );
		} catch ( \Throwable $error ) {
			// Audit observer failure must not repeat or undo an already saved credential.
			return true;
		}
		return true;
	}

	/**
	 * Credential-free SMTP2GO configuration for Admin.
	 *
	 * @return array Public configuration and credential presence only.
	 */
	public function get_smtp2go_settings(): array {
		$config = $this->data['smtp2go'] ?? array();
		return array(
			'from_email' => is_string( $config['from_email'] ?? null ) ? sanitize_email( $config['from_email'] ) : '',
			'from_name'  => is_string( $config['from_name'] ?? null ) ? sanitize_text_field( $config['from_name'] ) : '',
			'has_key'    => ! empty( $config['key_cipher'] ),
		);
	}

	/**
	 * Saves SMTP2GO configuration, with explicit credential intent.
	 *
	 * @param array            $input Strictly validated configuration and action.
	 * @param CredentialCipher $cipher Credential protection service.
	 * @return bool Whether the desired settings were persisted (including no-op).
	 * @throws \InvalidArgumentException When input is invalid.
	 */
	public function save_smtp2go( #[\SensitiveParameter] array $input, CredentialCipher $cipher ): bool {
		\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'providers' );
		$action = $input['key_action'] ?? null;
		$secret = $input['api_key'] ?? '';
		$email  = $input['from_email'] ?? null;
		$name   = $input['from_name'] ?? null;
		if ( ! in_array( $action, array( 'keep', 'replace', 'remove' ), true ) || ! is_string( $secret )
			|| ! is_string( $email ) || strlen( $email ) > 254 || ! filter_var( $email, FILTER_VALIDATE_EMAIL )
			|| ! is_string( $name ) || strlen( $name ) > 200 || preg_match( '/[\r\n\x00]/', $name )
			|| ( 'replace' !== $action && '' !== $secret )
			|| ( 'replace' === $action && ( strlen( $secret ) < 16 || strlen( $secret ) > 512 || ! preg_match( '/^[A-Za-z0-9._-]+$/D', $secret ) ) )
			|| ( 'remove' === $action && true !== ( $input['confirm_remove'] ?? false ) ) ) {
			throw new \InvalidArgumentException( 'Invalid SMTP2GO settings. No changes were saved.' );
		}
		$before = $this->data;
		$old    = $before['smtp2go'] ?? array();
		$stored = $old['key_cipher'] ?? '';
		if ( 'replace' === $action ) {
			$cipher->initialize_for_write();
			$stored = $cipher->encrypt( $secret, 'smtp2go' );
		} elseif ( 'remove' === $action ) {
			$stored = '';
		} elseif ( ! is_string( $stored ) || '' === $stored ) {
			throw new \InvalidArgumentException( 'Provide a new API key using Replace.' );
		} else {
			$cipher->decrypt( $stored, 'smtp2go' );
		}
		$config = array(
			'from_email' => $email,
			'from_name'  => sanitize_text_field( $name ),
			'key_cipher' => $stored,
		);
		if ( $config === $old ) {
			return true;
		}
		$next            = $before;
		$next['smtp2go'] = $config;
		if ( 'smtp2go' === $this->get_active_provider_id() ) {
			$next['provider']['verified']               = false;
			$next['provider']['verified_at']            = null;
			$next['provider']['test_email_accepted_at'] = null;
		}
		$next = $this->with_diagnostic_revision( $before, $next );
		if ( ! $this->persist( $next ) ) {
			return false;
		}
		$this->data = $next;
		$fields     = array();
		foreach ( array( 'from_email', 'from_name', 'key_cipher' ) as $field ) {
			if ( ( $old[ $field ] ?? null ) !== $config[ $field ] ) {
				$fields[] = 'smtp2go.' . ( 'key_cipher' === $field ? 'api_key' : $field );
			}
		}
		try {
			do_action( HookNames::AUDIT_EVENT, new AuditEvent( 'settings_changed', 'changed', '', $fields ) );
		} catch ( \Throwable $error ) {
			// Audit observer failure must not repeat or undo an already saved credential.
			return true;
		}
		return true;
	}

	/**
	 * Credential-free Brevo configuration for Admin.
	 *
	 * @return array Public configuration and credential presence only.
	 */
	public function get_brevo_settings(): array {
		$config = $this->data['brevo'] ?? array();
		return array(
			'from_email' => is_string( $config['from_email'] ?? null ) ? sanitize_email( $config['from_email'] ) : '',
			'from_name'  => is_string( $config['from_name'] ?? null ) ? sanitize_text_field( $config['from_name'] ) : '',
			'has_key'    => ! empty( $config['key_cipher'] ),
		);
	}

	/**
	 * Saves Brevo configuration, with explicit credential intent.
	 *
	 * @param array            $input Strictly validated configuration and action.
	 * @param CredentialCipher $cipher Credential protection service.
	 * @return bool Whether the desired settings were persisted (including no-op).
	 * @throws \InvalidArgumentException When input is invalid.
	 */
	public function save_brevo( #[\SensitiveParameter] array $input, CredentialCipher $cipher ): bool {
		\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'providers' );
		$action = $input['key_action'] ?? null;
		$secret = $input['api_key'] ?? '';
		$email  = $input['from_email'] ?? null;
		$name   = $input['from_name'] ?? null;
		if ( ! in_array( $action, array( 'keep', 'replace', 'remove' ), true ) || ! is_string( $secret )
			|| ! is_string( $email ) || strlen( $email ) > 254 || ! filter_var( $email, FILTER_VALIDATE_EMAIL )
			|| ! is_string( $name ) || strlen( $name ) > 200 || preg_match( '/[\r\n\x00]/', $name )
			|| ( 'replace' !== $action && '' !== $secret )
			|| ( 'replace' === $action && ( strlen( $secret ) < 16 || strlen( $secret ) > 512 || ! preg_match( '/^[A-Za-z0-9._-]+$/D', $secret ) ) )
			|| ( 'remove' === $action && true !== ( $input['confirm_remove'] ?? false ) ) ) {
			throw new \InvalidArgumentException( 'Invalid Brevo settings. No changes were saved.' );
		}
		$before = $this->data;
		$old    = $before['brevo'] ?? array();
		$stored = $old['key_cipher'] ?? '';
		if ( 'replace' === $action ) {
			$cipher->initialize_for_write();
			$stored = $cipher->encrypt( $secret, 'brevo' );
		} elseif ( 'remove' === $action ) {
			$stored = '';
		} elseif ( ! is_string( $stored ) || '' === $stored ) {
			throw new \InvalidArgumentException( 'Provide a new API key using Replace.' );
		} else {
			$cipher->decrypt( $stored, 'brevo' );
		}
		$config = array(
			'from_email' => $email,
			'from_name'  => sanitize_text_field( $name ),
			'key_cipher' => $stored,
		);
		if ( $config === $old ) {
			return true;
		}
		$next          = $before;
		$next['brevo'] = $config;
		if ( 'brevo' === $this->get_active_provider_id() ) {
			$next['provider']['verified']               = false;
			$next['provider']['verified_at']            = null;
			$next['provider']['test_email_accepted_at'] = null;
		}
		$next = $this->with_diagnostic_revision( $before, $next );
		if ( ! $this->persist( $next ) ) {
			return false;
		}
		$this->data = $next;
		$fields     = array();
		foreach ( array( 'from_email', 'from_name', 'key_cipher' ) as $field ) {
			if ( ( $old[ $field ] ?? null ) !== $config[ $field ] ) {
				$fields[] = 'brevo.' . ( 'key_cipher' === $field ? 'api_key' : $field );
			}
		}
		try {
			do_action( HookNames::AUDIT_EVENT, new AuditEvent( 'settings_changed', 'changed', '', $fields ) );
		} catch ( \Throwable $error ) {
			// Audit observer failure must not repeat or undo an already saved credential.
			return true;
		}
		return true;
	}

	// -------------------------------------------------------------------------
	// Gmail OAuth provider
	// -------------------------------------------------------------------------

	/**
	 * Credential-free Gmail configuration for Admin display.
	 *
	 * @return array{client_id: string, has_secret: bool, connected: bool, expires_at: int, from_email: string, from_name: string}
	 */
	public function get_gmail_settings(): array {
		$config = $this->data['gmail'] ?? array();
		return array(
			'client_id'  => is_string( $config['client_id'] ?? null ) ? sanitize_text_field( $config['client_id'] ) : '',
			'has_secret' => ! empty( $config['secret_cipher'] ),
			'connected'  => ! empty( $config['access_cipher'] ) && ! empty( $config['refresh_cipher'] ),
			'expires_at' => is_int( $config['expires_at'] ?? null ) ? $config['expires_at'] : 0,
			'from_email' => is_string( $config['from_email'] ?? null ) ? sanitize_email( $config['from_email'] ) : '',
			'from_name'  => is_string( $config['from_name'] ?? null ) ? sanitize_text_field( $config['from_name'] ) : '',
		);
	}

	/**
	 * Returns the full Gmail transport configuration with decrypted credentials.
	 *
	 * When the access token is expired and a refresh token is available, this
	 * method attempts a silent refresh using OAuthClient and saves the new token.
	 * Callers must treat this return value as sensitive.
	 *
	 * @security The returned array contains OAuth tokens. Never log, serialize,
	 * or expose this value.
	 *
	 * @return array{client_id: string, client_secret: string, access_token: string, refresh_token: string, expires_at: int, from_email: string, from_name: string}
	 * @throws \RuntimeException When credentials are unavailable or unreadable.
	 */
	public function get_gmail_config(): array {
		$config = $this->data['gmail'] ?? array();
		if ( empty( $config['secret_cipher'] ) || empty( $config['access_cipher'] ) || empty( $config['refresh_cipher'] ) ) {
			throw new \RuntimeException( 'Gmail credentials are unavailable. Connect a Google account first.' );
		}
		$cipher = $this->cipher ?? new CredentialCipher();
		try {
			$client_secret = $cipher->decrypt( $config['secret_cipher'], 'gmail-secret' );
			$access_token  = $cipher->decrypt( $config['access_cipher'], 'gmail-access' );
			$refresh_token = $cipher->decrypt( $config['refresh_cipher'], 'gmail-refresh' );
		} catch ( \Throwable $error ) {
			throw new \RuntimeException( 'Gmail credentials are unavailable. Reconnect the Google account.' );
		}
		$client_id  = is_string( $config['client_id'] ?? null ) ? $config['client_id'] : '';
		$expires_at = is_int( $config['expires_at'] ?? null ) ? $config['expires_at'] : 0;

		// Silently refresh an expired access token when a refresh token is available.
		if ( $expires_at > 0 && time() >= ( $expires_at - 60 ) ) {
			try {
				$refreshed    = ( new \Scalyn\MailRelay\Providers\Gmail\OAuthClient() )->refresh_access_token( $client_id, $client_secret, $refresh_token );
				$access_token = $refreshed['access_token'];
				$new_expiry   = time() + (int) $refreshed['expires_in'];
				$this->save_refreshed_access_token( $access_token, $new_expiry, $cipher );
				$expires_at = $new_expiry;
			} catch ( \Throwable $error ) {
				// Refresh failed; proceed with the existing (expired) token and let the
				// send/verify attempt fail with an AUTH error requiring reconnect.
				unset( $error );
			}
		}

		return array(
			'client_id'     => $client_id,
			'client_secret' => $client_secret,
			'access_token'  => $access_token,
			'refresh_token' => $refresh_token,
			'expires_at'    => $expires_at,
			'from_email'    => is_string( $config['from_email'] ?? null ) ? $config['from_email'] : '',
			'from_name'     => is_string( $config['from_name'] ?? null ) ? $config['from_name'] : '',
		);
	}

	/**
	 * Returns the current Gmail grant nonce, reading directly from the option store.
	 *
	 * Reading from the option store (not $this->data) ensures cross-admin credential
	 * changes — a disconnect or new grant by another admin — are detected even when
	 * this instance was constructed before those changes were persisted.
	 *
	 * @return string Hex string; empty string if none has been set yet.
	 */
	public function get_gmail_grant_nonce(): string {
		$stored = get_option( self::OPTION_KEY, array() );
		return is_string( $stored['gmail']['grant_nonce'] ?? null ) ? $stored['gmail']['grant_nonce'] : '';
	}

	/**
	 * Saves the Gmail client credentials (ID and encrypted secret).
	 *
	 * Removes any stored OAuth tokens because a changed client ID/secret
	 * invalidates the existing token grant.
	 *
	 * @param string           $client_id     Plain-text OAuth client ID.
	 * @param string           $client_secret OAuth client secret to encrypt.
	 * @param CredentialCipher $cipher        Credential protection service.
	 * @return bool Whether the settings were persisted.
	 * @throws \InvalidArgumentException When client credentials are invalid.
	 */
	public function save_gmail_client( string $client_id, #[\SensitiveParameter] string $client_secret, CredentialCipher $cipher ): bool {
		\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'providers' );
		if ( ! preg_match( '/^[A-Za-z0-9._-]{10,200}\.apps\.googleusercontent\.com$/D', $client_id ) ) {
			throw new \InvalidArgumentException( 'Invalid Google OAuth client ID format. It should end with .apps.googleusercontent.com.' );
		}
		if ( strlen( $client_secret ) < 10 || strlen( $client_secret ) > 200 || ! preg_match( '/^[A-Za-z0-9._\-]+$/D', $client_secret ) ) {
			throw new \InvalidArgumentException( 'Invalid Google OAuth client secret format.' );
		}
		$before = $this->data;
		$old    = $before['gmail'] ?? array();
		$cipher->initialize_for_write();
		$secret_cipher = $cipher->encrypt( $client_secret, 'gmail-secret' );
		$config        = array(
			'client_id'      => $client_id,
			'secret_cipher'  => $secret_cipher,
			'access_cipher'  => '',
			'refresh_cipher' => '',
			'expires_at'     => 0,
			'grant_nonce'    => bin2hex( random_bytes( 8 ) ),
			'from_email'     => is_string( $old['from_email'] ?? null ) ? $old['from_email'] : '',
			'from_name'      => is_string( $old['from_name'] ?? null ) ? $old['from_name'] : '',
		);
		$next          = $before;
		$next['gmail'] = $config;
		if ( 'gmail' === $this->get_active_provider_id() ) {
			$next['provider']['verified']               = false;
			$next['provider']['verified_at']            = null;
			$next['provider']['test_email_accepted_at'] = null;
		}
		$next = $this->with_diagnostic_revision( $before, $next );
		if ( ! $this->persist( $next ) ) {
			return false;
		}
		$this->data = $next;
		try {
			do_action( HookNames::AUDIT_EVENT, new AuditEvent( 'settings_changed', 'changed', '', array( 'gmail.client_id', 'gmail.client_secret' ) ) );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
		return true;
	}

	/**
	 * Returns the decrypted Gmail client secret for OAuth token exchange.
	 *
	 * Unlike get_gmail_config() this method does not require access or refresh
	 * tokens to be present, so it is safe to call during the initial OAuth
	 * callback before tokens have been stored.
	 *
	 * @param CredentialCipher $cipher Credential protection service.
	 * @return string Decrypted client secret.
	 * @throws \RuntimeException When no secret is saved or decryption fails.
	 * @security The return value is a live credential. Never log it.
	 */
	public function get_gmail_client_secret( #[\SensitiveParameter] CredentialCipher $cipher ): string {
		$config = $this->data['gmail'] ?? array();
		if ( empty( $config['secret_cipher'] ) ) {
			throw new \RuntimeException( 'Gmail client secret is not saved. Save client credentials first.' );
		}
		return $cipher->decrypt( $config['secret_cipher'], 'gmail-secret' );
	}

	/**
	 * Saves encrypted Gmail OAuth tokens after a successful authorization exchange.
	 *
	 * @param string           $client_secret   Client secret for re-encryption key-binding.
	 * @param string           $access_token    New access token from Google.
	 * @param string           $refresh_token   New or existing refresh token.
	 * @param int              $expires_at      Unix timestamp when the access token expires.
	 * @param CredentialCipher $cipher          Credential protection service.
	 * @param string           $expected_nonce  When non-empty, the grant nonce is re-read from the
	 *                                           option store just before the write. If it has rotated
	 *                                           (another admin disconnected, replaced credentials, or
	 *                                           completed a newer grant during the HTTP exchange), the
	 *                                           write is aborted and false is returned.
	 * @return bool Whether the settings were persisted.
	 * @throws \RuntimeException When encryption fails or no client credentials exist.
	 */
	public function save_gmail_tokens(
		#[\SensitiveParameter] string $client_secret,
		#[\SensitiveParameter] string $access_token,
		#[\SensitiveParameter] string $refresh_token,
		int $expires_at,
		CredentialCipher $cipher,
		string $expected_nonce = ''
	): bool {
		// Provider lock guard: same live read used by save_gmail_client, save_gmail_sender, and
		// disconnect_gmail. Checked here rather than only at the callback entry so a lock applied
		// during the Google token exchange HTTP call also prevents storage.
		\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'providers' );
		$config = $this->data['gmail'] ?? array();
		if ( empty( $config['client_id'] ) ) {
			throw new \RuntimeException( 'No Gmail client credentials found. Save client credentials before storing tokens.' );
		}
		$before = $this->data;
		// Re-encrypt the secret to ensure the same key-file is used if initialization just occurred.
		$old_secret = $config['secret_cipher'] ?? '';
		if ( '' === $old_secret ) {
			throw new \RuntimeException( 'Gmail client secret is missing. Save client credentials first.' );
		}

		// Write-boundary nonce guard: re-read the option store to detect credential changes
		// (disconnect, replacement, or a newer grant) that occurred during the HTTP token exchange.
		// Checked here, not only at the callback entry, so races that complete between the
		// entry-point check and this write are also caught.
		if ( '' !== $expected_nonce ) {
			$persisted = get_option( self::OPTION_KEY, array() );
			if ( (string) ( $persisted['gmail']['grant_nonce'] ?? '' ) !== $expected_nonce ) {
				return false; // Credential state changed during token exchange — abort stale write.
			}
		}

		$access_cipher  = $cipher->encrypt( $access_token, 'gmail-access' );
		$refresh_cipher = $cipher->encrypt( $refresh_token, 'gmail-refresh' );
		$next           = $before;
		$next['gmail']  = array_merge(
			$config,
			array(
				'access_cipher'  => $access_cipher,
				'refresh_cipher' => $refresh_cipher,
				'expires_at'     => $expires_at,
				'grant_nonce'    => bin2hex( random_bytes( 8 ) ),
			)
		);
		if ( 'gmail' === $this->get_active_provider_id() ) {
			$next['provider']['verified']               = false;
			$next['provider']['verified_at']            = null;
			$next['provider']['test_email_accepted_at'] = null;
		}
		$next = $this->with_diagnostic_revision( $before, $next );
		if ( ! $this->persist( $next ) ) {
			return false;
		}
		$this->data = $next;
		return true;
	}

	/**
	 * Persists a refreshed access token without modifying verification state or diagnostics.
	 *
	 * Called only by get_gmail_config() on automatic token refresh. This is NOT a new
	 * authorization grant — only the access token (not refresh token) changes.
	 *
	 * @param string           $access_token New access token from Google refresh.
	 * @param int              $expires_at   Unix timestamp when the new token expires.
	 * @param CredentialCipher $cipher       Credential protection service.
	 */
	private function save_refreshed_access_token(
		#[\SensitiveParameter] string $access_token,
		int $expires_at,
		CredentialCipher $cipher
	): void {
		$config = $this->data['gmail'] ?? array();
		if ( empty( $config['access_cipher'] ) ) {
			return; // No previous token to update (shouldn't happen, but guard).
		}
		// Re-read the persisted option store to guard against a concurrent disconnect or new grant.
		// A concurrent disconnect clears refresh_cipher; a concurrent grant replaces it.
		$persisted             = get_option( self::OPTION_KEY, array() );
		$stored_refresh_cipher = (string) ( $persisted['gmail']['refresh_cipher'] ?? '' );
		if ( '' === $stored_refresh_cipher ) {
			return; // Concurrent disconnect — do not restore a dangling access token.
		}
		if ( ( $config['refresh_cipher'] ?? '' ) !== $stored_refresh_cipher ) {
			return; // Concurrent grant replacement changed the refresh token; abort stale refresh.
		}
		$access_cipher = $cipher->encrypt( $access_token, 'gmail-access' );
		$next          = $this->data;
		$next['gmail'] = array_merge(
			$config,
			array(
				'access_cipher' => $access_cipher,
				'expires_at'    => $expires_at,
			)
		);
		if ( $this->persist( $next ) ) {
			$this->data = $next;
		}
		// Failure is silently swallowed — the caller will proceed with the refreshed in-memory token.
	}

	/**
	 * Updates only the Gmail sender (from_email, from_name) without touching tokens.
	 *
	 * @param string $from_email Authorized Gmail sender address.
	 * @param string $from_name  Optional display name.
	 * @return bool Whether the settings were persisted.
	 * @throws \InvalidArgumentException When the sender address is invalid.
	 */
	public function save_gmail_sender( string $from_email, string $from_name ): bool {
		\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'providers' );
		if ( '' === $from_email || ! filter_var( $from_email, FILTER_VALIDATE_EMAIL ) ) {
			throw new \InvalidArgumentException( 'A valid authorized Gmail sender address is required.' );
		}
		if ( strlen( $from_name ) > 200 || preg_match( '/[\r\n\x00]/', $from_name ) ) {
			throw new \InvalidArgumentException( 'The sender name is invalid.' );
		}
		$before        = $this->data;
		$next          = $before;
		$next['gmail'] = array_merge(
			$this->data['gmail'] ?? array(),
			array(
				'from_email' => sanitize_email( $from_email ),
				'from_name'  => sanitize_text_field( $from_name ),
			)
		);
		if ( 'gmail' === $this->get_active_provider_id() ) {
			$next['provider']['verified']               = false;
			$next['provider']['verified_at']            = null;
			$next['provider']['test_email_accepted_at'] = null;
		}
		$next = $this->with_diagnostic_revision( $before, $next );
		if ( ! $this->persist( $next ) ) {
			return false;
		}
		$this->data = $next;
		try {
			do_action( HookNames::AUDIT_EVENT, new AuditEvent( 'settings_changed', 'changed', '', array( 'gmail.from_email', 'gmail.from_name' ) ) );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
		return true;
	}

	/**
	 * Removes stored Gmail tokens, leaving client credentials intact.
	 *
	 * Callers should also revoke the token at Google using OAuthClient::revoke().
	 *
	 * @return bool Whether the settings were persisted.
	 */
	public function disconnect_gmail(): bool {
		\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'providers' );
		$before        = $this->data;
		$next          = $before;
		$next['gmail'] = array_merge(
			$this->data['gmail'] ?? array(),
			array(
				'access_cipher'  => '',
				'refresh_cipher' => '',
				'expires_at'     => 0,
				'grant_nonce'    => bin2hex( random_bytes( 8 ) ),
			)
		);
		if ( 'gmail' === $this->get_active_provider_id() ) {
			$next['provider']['verified']               = false;
			$next['provider']['verified_at']            = null;
			$next['provider']['test_email_accepted_at'] = null;
		}
		$next = $this->with_diagnostic_revision( $before, $next );
		if ( ! $this->persist( $next ) ) {
			return false;
		}
		$this->data = $next;
		// Invalidate any pending OAuth flow for the current user so a stale callback
		// arriving after disconnect cannot re-connect without a new authorization.
		delete_transient( 'scalyn_gmail_oauth_' . get_current_user_id() );
		try {
			do_action( HookNames::AUDIT_EVENT, new AuditEvent( 'settings_changed', 'changed', '', array( 'gmail.tokens' ) ) );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
		return true;
	}

	/**
	 * Returns the number of days mail log records are retained before cleanup.
	 */
	public function get_log_retention_days(): int {
		$value = $this->data['advanced']['log_retention_days'] ?? 30;
		return self::valid_retention_days( $value ) ? (int) $value : 30;
	}

	/** Returns the effective policy for retaining recipient and subject metadata. */
	public function get_log_message_metadata(): bool {
		return true === ( $this->data['advanced']['log_message_metadata'] ?? false );
	}

	/** Returns the validated opt-in monitoring cadence. */
	public function get_diagnostic_schedule(): string {
		$value = $this->data['advanced']['diagnostic_schedule'] ?? 'disabled';
		return in_array( $value, self::DIAGNOSTIC_SCHEDULES, true ) ? $value : 'disabled';
	}

	/** Returns strict opt-in; endpoint credentials live only in server configuration. */
	public function get_alert_webhook_enabled(): bool {
		return true === ( $this->data['advanced']['alert_webhook_enabled'] ?? false );
	}

	/** Returns only a validated, explicitly configured public DNS selector. */
	public function get_dkim_selector(): string {
		$value = $this->data['advanced']['dkim_selector'] ?? '';
		return self::valid_dkim_selector( $value ) ? trim( $value ) : '';
	}

	/**
	 * Validates the single-label selector supported by the DKIM check; blank clears it.
	 *
	 * @param mixed $value Submitted selector, never a public/private key.
	 */
	public static function valid_dkim_selector( mixed $value ): bool {
		return is_string( $value ) && ( '' === trim( $value ) || 1 === preg_match( '/^[A-Za-z0-9](?:[A-Za-z0-9_-]{0,61}[A-Za-z0-9])?$/D', trim( $value ) ) );
	}

	/**
	 * Accepts only whole days between one day and ten years. Zero is not unlimited.
	 *
	 * @param mixed $value Submitted or stored value.
	 */
	public static function valid_retention_days( mixed $value ): bool {
		return ( is_int( $value ) || is_string( $value ) )
			&& 1 === preg_match( '/^[1-9][0-9]{0,3}$/D', (string) $value )
			&& (int) $value <= 3650;
	}

	/**
	 * Returns whether all plugin data should be removed on uninstall.
	 */
	public function get_delete_data_on_uninstall(): bool {
		return true === ( $this->data['advanced']['delete_data_on_uninstall'] ?? false );
	}

	/**
	 * Persists settings after sanitization. Only recognized keys are accepted.
	 * Unknown keys in the input are silently discarded.
	 *
	 * @param array<string, mixed> $new_settings Unsanitized input, typically from a form POST.
	 * @return bool True on success; false if the option was not updated.
	 * @throws \Throwable When validation or protected persistence fails.
	 */
	public function save( array $new_settings ): bool {
		foreach ( array(
			'provider' => 'providers',
			'smtp'     => 'smtp',
			'advanced' => 'critical',
		) as $key => $group ) {
			if ( array_key_exists( $key, $new_settings ) ) {
				\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( $group );
			}
		}
		$sanitized  = $this->sanitize( $new_settings );
		$before     = $this->data;
		$this->data = array_replace_recursive( $this->data, $sanitized );
		if ( isset( $sanitized['provider']['active'] ) && ( $before['provider']['active'] ?? '' ) !== $sanitized['provider']['active'] ) {
			$this->data['provider']['verified']               = false;
			$this->data['provider']['verified_at']            = null;
			$this->data['provider']['test_email_accepted_at'] = null;
		}
		try {
			$this->data = $this->with_diagnostic_revision( $before, $this->data );
			$saved      = $this->persist( $this->data );
		} catch ( \Throwable $error ) {
			$this->data = $before;
			throw $error;
		}
		if ( ! $saved ) {
			$this->data = $before;
		}
		if ( $saved ) {
			$changes              = array();
			$smtp_login_rewritten = ( $before['smtp']['credentials_cipher'] ?? null ) !== ( $this->data['smtp']['credentials_cipher'] ?? null );
			foreach ( AuditEvent::FIELDS as $field ) {
				list( $group, $key ) = explode( '.', $field );
				// An envelope rewrite affects the protected login pair; record names only.
				$protected_login = $smtp_login_rewritten && in_array( $field, array( 'smtp.username', 'smtp.password' ), true );
				if ( $protected_login || ( $before[ $group ][ $key ] ?? null ) !== ( $this->data[ $group ][ $key ] ?? null ) ) {
					$action = match ( $field ) {
						'advanced.log_retention_days' => 'retention_changed',
						'advanced.delete_data_on_uninstall' => 'uninstall_policy_changed',
						default => 'settings_changed',
					};
					$changes[ $action ][] = $field;
				}
			}
			foreach ( $changes as $action => $fields ) {
				do_action( HookNames::AUDIT_EVENT, new AuditEvent( $action, 'changed', '', $fields ) );
			}
		}
		return $saved;
	}

	/**
	 * Returns the opaque current diagnostic configuration revision.
	 *
	 * When Gmail is the active provider the evidence revision is maintained
	 * independently of the shared named-configuration diagnostic_revision, which
	 * belongs to the active SMTP/API named configuration slot. This prevents a Gmail
	 * connection check recorded before a sender change, a new grant, or a disconnect
	 * from remaining current after any of those operations.
	 */
	public function get_diagnostic_revision(): string {
		if ( 'gmail' === $this->get_active_provider_id() ) {
			return (string) ( $this->data['gmail_diagnostic_revision'] ?? '' );
		}
		return (string) ( $this->data['diagnostic_revision'] ?? '' );
	}

	/** Credential-free saved identities. Inactive configurations are not assessed here. */
	public function get_configurations(): array {
		$items = array();
		foreach ( $this->data['configurations']['items'] ?? array() as $id => $item ) {
			$items[] = array(
				'id'       => $id,
				'name'     => $item['name'],
				'provider' => $item['provider'],
				'revision' => $item['revision'],
				'archived' => $item['archived'],
				'active'   => ( $this->data['configurations']['active'] ?? '' ) === $id,
			);
		}
		return $items;
	}

	/** Returns the selected stable identity, distinct from evidence revision IDs. */
	public function get_active_configuration_id(): string {
		return $this->data['configurations']['active'] ?? '';
	}

	/** Fresh repository snapshot with the same server cipher; no credentials exposed. */
	public function fresh(): self {
		wp_cache_delete( self::OPTION_KEY, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		return new self( $this->cipher );
	}

	/**
	 * Credential-free current revision for routing. Legacy references cannot replay.
	 *
	 * @param string $id Stable configuration ID.
	 * @return array Pinned public target.
	 * @throws \RuntimeException For archived, legacy or unconfigured identities.
	 */
	public function configuration_target( string $id ): array {
		$item     = NamedConfigurations::item( $this->data, $id );
		$snapshot = $this->data['configurations']['revisions'][ $item['revision'] ] ?? array();
		$config   = $snapshot['config'] ?? array();
		if ( $item['archived'] || ! empty( $snapshot['legacy'] ) || empty( $config['from_email'] ) || ( 'smtp' === $item['provider'] ? empty( $config['host'] ) : empty( $config['key_cipher'] ) ) ) {
			throw new \RuntimeException( 'Routing configuration is unavailable. Configure it in the wizard first.' );
		}
		return array(
			'id'       => $id,
			'revision' => $item['revision'],
			'provider' => $item['provider'],
			'from'     => $config['from_email'],
		);
	}

	/**
	 * Transport-only resolution; never expose this return value to Admin or logs.
	 * Edits, archival and missing keys stop pinned work rather than rerouting it.
	 *
	 * @param array $target Pinned routing target.
	 * @return array Private provider configuration.
	 * @throws \RuntimeException For stale targets or unavailable credentials.
	 */
	public function resolve_target( array $target ): array {
		$current = $this->configuration_target( $target['id'] ?? '' );
		if ( $current !== $target ) {
			throw new \RuntimeException( 'Pinned configuration changed. Review this message before sending.' );
		}
		$config = $this->data['configurations']['revisions'][ $target['revision'] ]['config'];
		$cipher = $this->cipher ?? new CredentialCipher();
		if ( 'smtp' === $target['provider'] ) {
			$login  = json_decode( $cipher->decrypt( $config['credentials_cipher'], 'smtp' ), true, 8, JSON_THROW_ON_ERROR );
			$config = array_merge( self::DEFAULTS['smtp'], $config, $login );
			unset( $config['credentials_cipher'], $config['has_password'], $config['has_username'] );
		} else {
			$config['api_key'] = $cipher->decrypt( $config['key_cipher'], $target['provider'] );
			unset( $config['key_cipher'] );
		}
		return $config;
	}

	/**
	 * Applies an authorized catalogue operation atomically with the active slot.
	 * Controllers must additionally verify their POST nonce.
	 *
	 * @param string $operation import/create/select/rename/archive.
	 * @param string $id Existing identity or provider for create.
	 * @param string $name Plain label for create/rename.
	 * @return bool Persistence outcome, including no-op.
	 * @throws \RuntimeException When unauthorized or the operation cannot be persisted.
	 * @throws \InvalidArgumentException When input is invalid.
	 */
	public function configure( string $operation, string $id = '', string $name = '' ): bool {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			throw new \RuntimeException( 'Configuration management is not authorized.' );
		}
		\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'providers' );
		if ( ! in_array( $operation, array( 'import', 'create', 'select', 'rename', 'archive' ), true ) ) {
			throw new \InvalidArgumentException( 'Unsupported configuration operation.' );
		}
		$cipher = $this->cipher ?? new CredentialCipher();
		if ( 'create' === $operation ) {
			// Validate before initialization can create a separately protected key file.
			NamedConfigurations::name( $name );
			$items     = $this->data['configurations']['items'] ?? array();
			$revisions = $this->data['configurations']['revisions'] ?? array();
			if ( ! in_array( $id, NamedConfigurations::PROVIDERS, true ) || ! is_array( $items ) || ! is_array( $revisions ) || count( $items ) >= 50 || count( $revisions ) >= 1000 ) {
				throw new \InvalidArgumentException( 'Invalid provider or configuration limit reached.' );
			}
			$cipher->initialize_for_write();
		} elseif ( 'import' === $operation && ! isset( $this->data['configurations'] )
			&& ! isset( $this->data['smtp']['credentials_cipher'] )
			&& ( 'smtp' === $this->get_active_provider_id() || ! empty( $this->data['smtp']['host'] ) ) ) {
			// An explicit legacy import protects existing credentials, never duplicates plaintext.
			$cipher->initialize_for_write();
		} elseif ( 'rename' === $operation ) {
			NamedConfigurations::name( $name );
		}
		$next = NamedConfigurations::import( $this->data, $cipher );
		if ( 'create' === $operation ) {
			$next = NamedConfigurations::create( $next, $id, $name );
		} elseif ( 'select' === $operation ) {
			$next = NamedConfigurations::select( $next, $id );
		} elseif ( in_array( $operation, array( 'rename', 'archive' ), true ) ) {
			$item = NamedConfigurations::item( $next, $id );
			if ( 'archive' === $operation ) {
				if ( $next['configurations']['active'] === $id ) {
					throw new \InvalidArgumentException( 'Select another default before archiving this configuration.' );
				}
				$next['configurations']['items'][ $id ]['archived'] = true;
			} else {
				NamedConfigurations::name( $name );
				$next['configurations']['items'][ $id ]['name'] = trim( $name );
			}
			unset( $item );
		} elseif ( 'import' !== $operation ) {
			throw new \InvalidArgumentException( 'Unsupported configuration operation.' );
		}
		if ( $next === $this->data ) {
			return true;
		}
		if ( ! $this->persist( $next ) ) {
			return false;
		}
		$this->data = $next;
		try {
			do_action( HookNames::AUDIT_EVENT, new AuditEvent( 'configuration', $operation, 'import' === $operation || 'create' === $operation ? '' : $id ) );
		} catch ( \Throwable $error ) {
			// An observer cannot undo persisted state or trigger credential re-submission.
			unset( $error );
		}
		return true;
	}

	/**
	 * Serializes settings writes, including legacy requests racing an import.
	 * A crashed writer leaves a fail-closed lock for explicit operator recovery.
	 *
	 * @param array $next Private candidate settings.
	 * @return bool Whether persisted.
	 * @throws \RuntimeException For concurrent or stale writes.
	 */
	private function persist( #[\SensitiveParameter] array $next ): bool {
		if ( ! add_option( self::OPTION_KEY . '_write_lock', wp_generate_uuid4(), '', false ) ) {
			throw new \RuntimeException( 'Settings are being updated. Reload and retry.' );
		}
		try {
			// Drop only option-cache entries needed to observe a concurrent request.
			wp_cache_delete( self::OPTION_KEY, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			if ( get_option( self::OPTION_KEY, array() ) !== $this->loaded ) {
				throw new \RuntimeException( 'Settings changed in another request. Reload before saving.' );
			}
			$saved = $next === $this->loaded || update_option( self::OPTION_KEY, $next, false );
			if ( $saved ) {
				$this->loaded = $next;
			}
			return $saved;
		} finally {
			delete_option( self::OPTION_KEY . '_write_lock' );
		}
	}

	/** Initializes upgraded installations before their first scoped run.
	 *
	 * @throws \RuntimeException When the revision cannot be saved.
	 */
	public function ensure_diagnostic_revision(): string {
		if ( '' === $this->get_diagnostic_revision() ) {
			// Another service may already have initialized the legacy revision.
			$stored       = get_option( self::OPTION_KEY, array() );
			$this->loaded = $stored;
			$this->data   = is_array( $stored ) ? array_replace_recursive( self::DEFAULTS, $stored ) : self::DEFAULTS;
		}
		// Gmail's evidence revision is seeded by save_gmail_tokens/save_gmail_client via
		// with_diagnostic_revision(). For sites upgraded while Gmail is active the field is
		// absent, and get_diagnostic_revision() falls back to the shared diagnostic_revision
		// (the named SMTP slot's revision), allowing stale evidence to stay current.
		// Check the raw field directly — not through the fallback — so the upgrade case is
		// caught even when diagnostic_revision itself is non-empty.
		if ( 'gmail' === $this->get_active_provider_id() && '' === (string) ( $this->data['gmail_diagnostic_revision'] ?? '' ) ) {
			$next = $this->data;
			if ( isset( $next['configurations'] ) ) {
				// Named-configurations upgrade path: create a fresh revision to ensure
				// evidence scoped to the shared SMTP revision is not carried forward.
				// Clear the stale active pointer in the same atomic write.
				$next['gmail_diagnostic_revision'] = wp_generate_uuid4();
				$next['configurations']['active']  = '';
			} else {
				// Plain installation upgrade path: adopt the existing diagnostic_revision
				// so evidence recorded before this field existed remains current.
				$existing                          = (string) ( $this->data['diagnostic_revision'] ?? '' );
				$next['gmail_diagnostic_revision'] = '' !== $existing ? $existing : wp_generate_uuid4();
			}
			if ( ! $this->persist( $next ) ) {
				throw new \RuntimeException( 'Diagnostic configuration could not be saved.' );
			}
			$this->data = $next;
			return $this->get_diagnostic_revision();
		}
		// Repair a stale configurations.active pointer that survived a historical
		// Gmail transition (pre-ff7530b NamedConfigurations::synchronize() did not
		// clear the slot). This can occur when gmail_diagnostic_revision was already
		// set (e.g. by save_gmail_sender() at ff7530b) so the block above was skipped.
		if ( 'gmail' === $this->get_active_provider_id()
			&& isset( $this->data['configurations'] )
			&& '' !== ( $this->data['configurations']['active'] ?? '' ) ) {
			$next                             = $this->data;
			$next['configurations']['active'] = '';
			if ( ! $this->persist( $next ) ) {
				throw new \RuntimeException( 'Diagnostic configuration could not be saved.' );
			}
			$this->data = $next;
		}
		if ( '' === $this->get_diagnostic_revision() && ! $this->save( array() ) ) {
			throw new \RuntimeException( 'Diagnostic configuration could not be saved.' );
		}
		return $this->get_diagnostic_revision();
	}

	/** Rotates an opaque revision, never a credential-derived fingerprint.
	 *
	 * @param array $before Previous private settings.
	 * @param array $next New private settings.
	 * @return array Settings with their diagnostic revision.
	 * @throws \RuntimeException When a named configuration edit is not authorized.
	 */
	private function with_diagnostic_revision( array $before, array $next ): array {
		if ( isset( $before['configurations'] ) ) {
			foreach ( NamedConfigurations::PROVIDERS as $provider ) {
				if ( ( $before[ $provider ] ?? array() ) !== ( $next[ $provider ] ?? array() ) ) {
					if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || ( $before['provider']['active'] ?? '' ) !== $provider ) {
						throw new \RuntimeException( 'Select the configuration before editing its settings.' );
					}
					\Scalyn\MailRelay\Agency\ManagedAccess::assert_unlocked( 'smtp' === $provider ? 'smtp' : 'providers' );
				}
			}
			$next = NamedConfigurations::synchronize( $before, $next, $this->cipher ?? new CredentialCipher() );
			// Gmail has no named-configuration slot. NamedConfigurations::synchronize() returns
			// $next unchanged for Gmail, so the shared diagnostic_revision (which belongs to the
			// active SMTP/API item) is never bumped on Gmail changes — but that leaves Gmail
			// evidence scoped to the SMTP item's revision. Advance an independent Gmail revision
			// whenever the gmail config block itself changes (credentials, sender, tokens, or
			// disconnect). save_refreshed_access_token() bypasses this method entirely, so
			// routine access-token renewals leave the revision stable.
			if ( ( $before['gmail'] ?? array() ) !== ( $next['gmail'] ?? array() ) ) {
				$next['gmail_diagnostic_revision'] = wp_generate_uuid4();
			}
			return $next;
		}
		$provider = (string) ( $next['provider']['active'] ?? '' );
		if ( empty( $before['diagnostic_revision'] )
			|| ( $before['provider']['active'] ?? '' ) !== $provider
			|| ( $before[ $provider ] ?? array() ) !== ( $next[ $provider ] ?? array() )
			|| ( $before['advanced']['dkim_selector'] ?? '' ) !== ( $next['advanced']['dkim_selector'] ?? '' ) ) {
			$next['diagnostic_revision'] = wp_generate_uuid4();
		}
		// Also advance the Gmail revision when the gmail config block changes in a
		// plain (no named configurations) installation.
		if ( ( $before['gmail'] ?? array() ) !== ( $next['gmail'] ?? array() ) ) {
			$next['gmail_diagnostic_revision'] = wp_generate_uuid4();
		}
		return $next;
	}

	/**
	 * Sanitizes recognized fields from a raw input array.
	 *
	 * @security The SMTP password is stored verbatim and is intentionally not
	 * passed through sanitize_text_field(). That function strips tags and trims
	 * whitespace, which can corrupt complex passwords containing special characters.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, mixed> Sanitized subset.
	 * @throws \InvalidArgumentException When retention or deletion confirmation is invalid.
	 * @throws \RuntimeException When a saved SMTP login cannot be kept.
	 */
	private function sanitize( array $input ): array {
		$output = array();

		if ( isset( $input['provider']['active'] ) ) {
			$output['provider']['active'] = sanitize_text_field( (string) $input['provider']['active'] );
		}

		if ( isset( $input['provider']['verified'] ) ) {
			$output['provider']['verified'] = (bool) $input['provider']['verified'];
		}

		if ( isset( $input['provider']['verified_at'] ) ) {
			$output['provider']['verified_at'] = sanitize_text_field( (string) $input['provider']['verified_at'] );
		}

		if ( isset( $input['provider']['test_email_accepted_at'] ) ) {
			$output['provider']['test_email_accepted_at'] = sanitize_text_field( (string) $input['provider']['test_email_accepted_at'] );
		}

		if ( isset( $input['smtp'] ) && is_array( $input['smtp'] ) ) {
			$smtp = $input['smtp'];

			$output['smtp']['host']       = sanitize_text_field( (string) ( $smtp['host'] ?? '' ) );
			$output['smtp']['port']       = absint( $smtp['port'] ?? 587 );
			$output['smtp']['username']   = sanitize_text_field( (string) ( $smtp['username'] ?? '' ) );
			$output['smtp']['from_name']  = sanitize_text_field( (string) ( $smtp['from_name'] ?? '' ) );
			$output['smtp']['from_email'] = sanitize_email( (string) ( $smtp['from_email'] ?? '' ) );

			$output['smtp']['encryption'] = in_array(
				(string) ( $smtp['encryption'] ?? '' ),
				array( 'tls', 'ssl', 'none' ),
				true
			) ? (string) $smtp['encryption'] : 'tls';

			// @security Stored verbatim — see method docblock.
			// A blank submitted password preserves the currently stored value rather
			// than overwriting it with an empty string. This allows the edit form to
			// render without exposing the stored password in an HTML value attribute.
			$submitted_password = (string) ( $smtp['password'] ?? '' );
			try {
				$stored_login = $this->get_smtp_config();
			} catch ( \RuntimeException $error ) {
				if ( '' === $submitted_password || '' === $output['smtp']['username'] ) {
					throw $error;
				}
				// A complete replacement can recover after a server-key rotation.
				$stored_login = self::DEFAULTS['smtp'];
			}
			$output['smtp']['password'] = '' !== $submitted_password
				? $submitted_password
				: (string) $stored_login['password'];
			if ( '' === $output['smtp']['username'] ) {
				$output['smtp']['username'] = $stored_login['username'];
			}
			// Keep a readable unchanged login envelope even when sender/host fields change.
			if ( isset( $this->data['smtp']['credentials_cipher'] )
				&& $output['smtp']['username'] === $stored_login['username']
				&& $output['smtp']['password'] === $stored_login['password'] ) {
				$output['smtp']['credentials_cipher'] = $this->data['smtp']['credentials_cipher'];
				$output['smtp']['has_password']       = '' !== $stored_login['password'];
				$output['smtp']['has_username']       = '' !== $stored_login['username'];
				$output['smtp']['username']           = '';
				$output['smtp']['password']           = '';
			} else {
				// Recursive merging must not resurrect the previous encrypted login.
				$output['smtp']['credentials_cipher'] = null;
			}
			// All explicit SMTP saves protect login fields, including fresh/legacy slots.
			$output['smtp'] = NamedConfigurations::protect( 'smtp', $output['smtp'], $this->cipher ?? new CredentialCipher() );
		}

		if ( isset( $input['advanced'] ) && is_array( $input['advanced'] ) ) {
			$adv = $input['advanced'];
			if ( array_key_exists( 'dkim_selector', $adv ) ) {
				if ( ! self::valid_dkim_selector( $adv['dkim_selector'] ) ) {
					throw new \InvalidArgumentException( 'Invalid DKIM selector.' );
				}
				$output['advanced']['dkim_selector'] = trim( $adv['dkim_selector'] );
			}
			if ( array_key_exists( 'alert_webhook_enabled', $adv ) ) {
				if ( ! is_bool( $adv['alert_webhook_enabled'] ) ) {
					throw new \InvalidArgumentException( 'Invalid webhook enable setting.' );
				}
				$output['advanced']['alert_webhook_enabled'] = $adv['alert_webhook_enabled'];
			}
			if ( array_key_exists( 'diagnostic_schedule', $adv ) ) {
				if ( ! in_array( $adv['diagnostic_schedule'], self::DIAGNOSTIC_SCHEDULES, true ) ) {
					throw new \InvalidArgumentException( 'Invalid diagnostic schedule.' );
				}
				$output['advanced']['diagnostic_schedule'] = $adv['diagnostic_schedule'];
			}
			if ( array_key_exists( 'log_message_metadata', $adv ) ) {
				if ( ! is_bool( $adv['log_message_metadata'] ) ) {
					throw new \InvalidArgumentException( 'Invalid mail metadata setting.' );
				}
				$output['advanced']['log_message_metadata'] = $adv['log_message_metadata'];
			}
			if ( array_key_exists( 'log_retention_days', $adv ) ) {
				if ( ! self::valid_retention_days( $adv['log_retention_days'] ) ) {
					throw new \InvalidArgumentException( 'Retention must be a whole number from 1 to 3650 days.' );
				}
				$output['advanced']['log_retention_days'] = (int) $adv['log_retention_days'];
			}
			if ( array_key_exists( 'delete_data_on_uninstall', $adv ) ) {
				$delete = true === $adv['delete_data_on_uninstall'];
				if ( $delete && ! $this->get_delete_data_on_uninstall() && true !== ( $adv['confirm_delete_data'] ?? false ) ) {
					throw new \InvalidArgumentException( 'Explicit confirmation is required to enable uninstall deletion.' );
				}
				$output['advanced']['delete_data_on_uninstall'] = $delete;
			}
		}

		return $output;
	}
}
