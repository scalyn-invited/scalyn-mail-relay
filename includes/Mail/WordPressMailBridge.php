<?php
/**
 * Routes ordinary WordPress mail through the selected provider.
 *
 * @package ScalynMailRelay
 */

namespace Scalyn\MailRelay\Mail;

use Scalyn\MailRelay\Core\SettingsRepository;
use Scalyn\MailRelay\Core\HookNames;

defined( 'ABSPATH' ) || exit;

/**
 * Intercepts selected SMTP/API mail; routing and recovery are optional.
 * Unsupported mail shapes fail closed instead of silently falling back to PHP mail.
 */
final class WordPressMailBridge {

	/**
	 * Connects the bridge to provider settings and the shared dispatcher.
	 *
	 * @param SettingsRepository                              $settings Provider selection and public sender.
	 * @param MailDispatcher                                  $dispatcher Shared mail orchestrator.
	 * @param \Scalyn\MailRelay\Recovery\RecoveryService|null $recovery Explicit opt-in durable queue.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly MailDispatcher $dispatcher,
		private readonly ?\Scalyn\MailRelay\Recovery\RecoveryService $recovery = null
	) {}

	/** Registers the WordPress short-circuit at its normal priority. */
	public function register(): void {
		add_filter( 'pre_wp_mail', array( $this, 'maybe_send' ), 10, 2 );
	}

	/**
	 * Preserves an earlier short-circuit and leaves unconfigured mail untouched.
	 *
	 * @param mixed $pre  Prior pre_wp_mail result.
	 * @param mixed $atts Filtered WordPress mail arguments.
	 * @return mixed Null for core mail; otherwise acknowledgement or opted-in durable ownership.
	 */
	public function maybe_send( mixed $pre, mixed $atts ): mixed {
		if ( null !== $pre || ( ! $this->recovery?->enabled() && true !== ( new RoutingRepository() )->policy()['enabled'] && ! in_array( $this->settings->get_active_provider_id(), array( 'smtp', 'sendgrid', 'postmark', 'smtp2go', 'brevo', 'gmail' ), true ) ) ) {
			return $pre;
		}
		$native_smtp = ! $this->recovery?->enabled() && true !== ( new RoutingRepository() )->policy()['enabled'] && 'smtp' === $this->settings->get_active_provider_id();
		$uuid        = wp_generate_uuid4();
		try {
			$plan = ( new RoutingRepository() )->plan( $this->settings, MailOrigin::current() );
			if ( array() === $plan && $this->recovery?->enabled() ) {
				$plan = array( $this->settings->configuration_target( $this->settings->get_active_configuration_id() ) );
			}
			$target  = $plan[0] ?? null;
			$message = $this->prepare( $atts, $uuid, $target );
		} catch ( \Throwable $error ) {
			// Do not copy even partially parsed customer content into the failure event.
			$message = new MailMessage(
				$uuid,
				'',
				array(),
				'',
				'',
				context: array(
					'source_type' => 'wordpress',
					'source_name' => 'wp_mail',
				)
			);
			$result  = new SendResult( false, $this->settings->get_active_provider_id(), null, null, 'WordPress mail preparation failed before sending. Check supported sender, headers, content type and attachments.', false, TransportFailureCategory::CONFIG );
			try {
				do_action( HookNames::MAIL_FAILED, $result, $message );
			} catch ( \Throwable $observer_error ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fixed text only.
				error_log( 'Scalyn Mail Relay: mail preparation observer failed.' );
			}
			if ( $native_smtp ) {
				$this->publish_native_failure();
			}
			return false;
		}
		try {
			if ( $this->recovery?->enabled() ) {
				return $this->recovery->own( $message, $plan );
			}
			$accepted = $this->dispatcher->dispatch( $message, $target )->success;
		} catch ( \Throwable $error ) {
			// Do not fabricate a preparation failure after dispatch may have started.
			$accepted = false;
		}
		if ( $native_smtp && $accepted ) {
			try {
				do_action(
					'wp_mail_succeeded',
					array(
						'to'          => $message->to,
						'subject'     => $message->subject,
						'message'     => $message->body,
						'headers'     => $message->headers,
						'attachments' => $message->attachments,
					)
				);
			} catch ( \Throwable $observer_error ) {
				// Publication must never reverse acceptance or trigger another attempt.
				unset( $observer_error );
			}
		}
		if ( $native_smtp && ! $accepted ) {
			$this->publish_native_failure();
		}
		return $accepted;
	}

	/** Publishes only a fixed native error, never configuration or exception data. */
	private function publish_native_failure(): void {
		try {
			do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', 'WordPress SMTP mail could not be accepted. Check mail diagnostics before retrying.' ) );
		} catch ( \Throwable $observer_error ) {
			// Observers cannot change the outcome or cause fallback/retry.
			unset( $observer_error );
		}
	}

	/**
	 * Maps the common wp_mail shape without dropping unsupported headers or embeds.
	 * The selected adapter performs the final address, size and attachment checks.
	 *
	 * @param mixed      $atts WordPress arguments after the wp_mail filter.
	 * @param string     $uuid Correlation allocated before preparation.
	 * @param array|null $target Trusted pinned route, resolved before header validation.
	 * @return MailMessage Prepared message.
	 * @throws \InvalidArgumentException When a structure cannot be mapped safely.
	 */
	private function prepare( mixed $atts, string $uuid, ?array $target ): MailMessage {
		if ( ! is_array( $atts ) || ! is_string( $atts['subject'] ?? null ) || ! is_string( $atts['message'] ?? null ) ) {
			throw new \InvalidArgumentException( 'Unsupported WordPress mail arguments.' );
		}
		$embeds = $atts['embeds'] ?? array();
		if ( ! empty( $embeds ) ) {
			throw new \InvalidArgumentException( 'Inline embeds are unsupported.' );
		}
		$to = $atts['to'] ?? array();
		$to = is_string( $to ) ? explode( ',', $to ) : $to;
		if ( ! is_array( $to ) || array() === $to || count( $to ) > 100 ) {
			throw new \InvalidArgumentException( 'Unsupported recipient list.' );
		}
		foreach ( $to as $address ) {
			if ( ! is_string( $address ) ) {
				throw new \InvalidArgumentException( 'Unsupported recipient.' );
			}
		}
		$headers = $atts['headers'] ?? array();
		$headers = is_string( $headers ) ? preg_split( '/\r\n|\r|\n/', $headers ) : $headers;
		if ( ! is_array( $headers ) ) {
			throw new \InvalidArgumentException( 'Unsupported mail headers.' );
		}
		$config = match ( $this->settings->get_active_provider_id() ) {
			'smtp' => $this->settings->get_smtp_settings(),
			'postmark' => $this->settings->get_postmark_settings(),
			'smtp2go' => $this->settings->get_smtp2go_settings(),
			'brevo' => $this->settings->get_brevo_settings(),
			'gmail' => $this->settings->get_gmail_settings(),
			default => $this->settings->get_sendgrid_settings(),
		};
		$from_email   = $target['from'] ?? $config['from_email'];
		$content_type = apply_filters( 'wp_mail_content_type', 'text/plain' );
		$forwarded    = array();
		$from_seen    = false;
		$type_seen    = false;
		$cf7_type     = null;
		foreach ( $headers as $header ) {
			if ( ! is_string( $header ) || preg_match( '/[\r\n\x00]/', $header ) ) {
				throw new \InvalidArgumentException( 'Unsupported mail header.' );
			}
			$header = trim( $header );
			if ( '' === $header ) {
				continue;
			}
			if ( ! preg_match( '/^([A-Za-z][A-Za-z0-9-]*):[ \t]*(.+)$/D', $header, $parts ) ) {
				throw new \InvalidArgumentException( 'Unsupported mail header.' );
			}
			$name = strtolower( $parts[1] );
			if ( 'from' === $name ) {
				if ( $from_seen || ! $this->matches_sender( trim( $parts[2] ), $from_email ) ) {
					throw new \InvalidArgumentException( 'WordPress sender does not match configured sender.' );
				}
				$from_seen = true;
			} elseif ( 'content-type' === $name ) {
				if ( $type_seen ) {
					throw new \InvalidArgumentException( 'Repeated content type.' );
				}
				$content_type = trim( $parts[2] );
				$type_seen    = true;
			} elseif ( 'x-wpcf7-content-type' === $name ) {
				// CF7 consumes this internal marker in phpmailer_init, which API sends bypass.
				// Do not forward it or broaden the provider's custom-header allowlist.
				$value = strtolower( trim( $parts[2] ) );
				if ( null !== $cf7_type || ! in_array( $value, array( 'text/plain', 'text/html' ), true ) ) {
					throw new \InvalidArgumentException( 'Unsupported or repeated Contact Form 7 content type.' );
				}
				$cf7_type = $value;
			} else {
				// Unknown headers reach the adapter, which rejects rather than drops them.
				$forwarded[] = $header;
			}
		}
		if ( ! is_string( $content_type ) || ! preg_match( '~^(text/plain|text/html)(?:;[ \t]*charset=["\']?UTF-8["\']?)?$~iD', $content_type, $parts ) ) {
			throw new \InvalidArgumentException( 'Unsupported content type.' );
		}
		if ( null !== $cf7_type && strtolower( $parts[1] ) !== $cf7_type ) {
			throw new \InvalidArgumentException( 'Conflicting Contact Form 7 content type.' );
		}
		$attachments = $atts['attachments'] ?? array();
		$attachments = is_string( $attachments ) ? preg_split( '/\r\n|\r|\n/', $attachments ) : $attachments;
		if ( ! is_array( $attachments ) ) {
			throw new \InvalidArgumentException( 'Unsupported attachments.' );
		}
		$attachments = array_values( array_filter( $attachments, static fn( mixed $path ): bool => '' !== $path ) );
		foreach ( $attachments as $path ) {
			if ( ! is_string( $path ) ) {
				throw new \InvalidArgumentException( 'Unsupported attachment path.' );
			}
		}
		$origin  = MailOrigin::current();
		$context = 'unknown/default' === $origin ? array(
			'source_type' => 'wordpress',
			'source_name' => 'wp_mail',
		) : array_combine( array( 'source_type', 'source_name' ), explode( '/', $origin ) );
		return new MailMessage(
			uuid: $uuid,
			from: $from_email,
			to: array_values( $to ),
			subject: $atts['subject'],
			body: $atts['message'],
			content_type: strtolower( $parts[1] ),
			headers: $forwarded,
			attachments: $attachments,
			context: $context
		);
	}

	/**
	 * Only a configured exact sender can be used for this provider identity.
	 *
	 * @param string $header Sender from the mail header.
	 * @param string $configured Configured sender address.
	 */
	private function matches_sender( string $header, string $configured ): bool {
		if ( preg_match( '/^[^<>\r\n]*<([^<>\r\n]+)>$/D', $header, $parts ) ) {
			$header = $parts[1];
		}
		return '' !== $configured && strcasecmp( trim( $header ), $configured ) === 0;
	}
}
