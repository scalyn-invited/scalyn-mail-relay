<?php
/**
 * Credential-free presentation of wizard connection evidence.
 *
 * @package ScalynMailRelay
 */

namespace Scalyn\MailRelay\Admin;

defined( 'ABSPATH' ) || exit;

/** Uses scoped connection evidence, never legacy send-success timestamps. */
final class WizardConnectionPresenter {
	/**
	 * Builds the verification screen without running a provider operation.
	 *
	 * @param string     $provider Registered provider ID.
	 * @param string     $label Registered provider label.
	 * @param array      $public_config Public sender fields and credential-presence flags.
	 * @param array      $evidence ConnectionVerification::current() projection.
	 * @param array|null $result Normalized result of the latest explicit wizard POST.
	 * @return array Allowlisted view data.
	 */
	public static function present( string $provider, string $label, array $public_config, array $evidence, ?array $result ): array {
		$descriptions = array(
			'smtp'     => __( 'Test the connection to your SMTP server. No email is sent during this step.', 'scalyn-mail-relay' ),
			'brevo'    => __( 'Check Brevo API account access without sending mail. This does not verify transactional activation, sender authorization, sending allowance or delivery.', 'scalyn-mail-relay' ),
			'smtp2go'  => __( 'Check API read access without sending mail. Allow /stats/email_cycle on your SMTP2GO key. This does not verify sending permission, sender authorization or delivery.', 'scalyn-mail-relay' ),
			'sendgrid' => __( 'Validate the SendGrid key and request format in sandbox mode. No email is sent, and this does not prove real-send permission or recipient delivery.', 'scalyn-mail-relay' ),
			'postmark' => __( 'Check the Postmark Server API token and Live server type without sending email. This does not verify sender authorization, sending allowance or delivery. Sandbox servers are not supported.', 'scalyn-mail-relay' ),
			'gmail'    => __( 'Verify the Gmail OAuth token is valid and the gmail.send scope is granted. No email is sent.', 'scalyn-mail-relay' ),
		);
		$checks       = match ( $provider ) {
			'brevo' => array( __( 'API account access', 'scalyn-mail-relay' ) ),
			'smtp2go' => array( __( 'API read access via /stats/email_cycle', 'scalyn-mail-relay' ) ),
			'sendgrid' => array( __( 'API key validation', 'scalyn-mail-relay' ), __( 'Request format in sandbox mode', 'scalyn-mail-relay' ) ),
			'postmark' => array( __( 'Server API token access', 'scalyn-mail-relay' ), __( 'Live server type', 'scalyn-mail-relay' ) ),
			'gmail' => array( __( 'OAuth token validity', 'scalyn-mail-relay' ), __( 'gmail.send scope grant', 'scalyn-mail-relay' ) ),
			default => array(),
		};
		$limits = match ( $provider ) {
			'brevo' => array( __( 'Transactional activation', 'scalyn-mail-relay' ), __( 'Sender authorization', 'scalyn-mail-relay' ), __( 'Sending allowance', 'scalyn-mail-relay' ), __( 'Delivery', 'scalyn-mail-relay' ) ),
			'smtp2go' => array( __( 'Sending permission', 'scalyn-mail-relay' ), __( 'Sender authorization', 'scalyn-mail-relay' ), __( 'Delivery', 'scalyn-mail-relay' ) ),
			'sendgrid' => array( __( 'Real-send permission', 'scalyn-mail-relay' ), __( 'Recipient delivery', 'scalyn-mail-relay' ) ),
			'postmark' => array( __( 'Sender authorization', 'scalyn-mail-relay' ), __( 'Sending allowance', 'scalyn-mail-relay' ), __( 'Delivery', 'scalyn-mail-relay' ) ),
			'gmail' => array( __( 'Sender authorization', 'scalyn-mail-relay' ), __( 'Sending quota', 'scalyn-mail-relay' ), __( 'Recipient delivery', 'scalyn-mail-relay' ) ),
			default => array(),
		};
		$callout = match ( $provider ) {
			'smtp2go' => array( __( 'Required key permission', 'scalyn-mail-relay' ), __( 'Allow /stats/email_cycle on your SMTP2GO API key, or the test cannot read your account.', 'scalyn-mail-relay' ) ),
			'postmark' => array( __( 'Live servers only', 'scalyn-mail-relay' ), __( 'Sandbox servers are not supported. Use a token from a Live server.', 'scalyn-mail-relay' ) ),
			default => array(),
		};
		$status = $evidence['status'] ?? 'unknown';
		if ( ! in_array( $status, array( 'passed', 'failed', 'stale' ), true ) ) {
			$status = 'unknown';
		}
		// Per-user flashes have no configuration or ordering identity.
		// Only current-scoped evidence may classify the saved configuration.
		$latest     = is_array( $result ) && is_bool( $result['success'] ?? null );
		$titles     = array(
			'passed'  => __( 'Connection verified', 'scalyn-mail-relay' ),
			'failed'  => __( 'Connection failed', 'scalyn-mail-relay' ),
			'stale'   => __( 'Previous test result is stale', 'scalyn-mail-relay' ),
			'unknown' => __( 'No test result available', 'scalyn-mail-relay' ),
		);
		$messages   = array(
			'passed'  => __( 'The connection test passed for this configuration. Review the verification scope above. No email was sent.', 'scalyn-mail-relay' ),
			'failed'  => __( 'The recorded connection test failed. Review your provider configuration and run the test again.', 'scalyn-mail-relay' ),
			'stale'   => __( 'The previous check is more than seven days old. Run a new connection test to check the saved configuration.', 'scalyn-mail-relay' ),
			'unknown' => __( 'Run a connection test to see its result here. A current result has not been recorded or is unavailable.', 'scalyn-mail-relay' ),
		);
		$feedback   = $latest && is_string( $result['message'] ?? null ) ? $result['message'] : '';
		$checked_at = 'unknown' !== $status ? ( $evidence['checked_at'] ?? null ) : null;
		$timestamp  = is_string( $checked_at ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d+)?$/D', $checked_at ) ? substr( $checked_at, 0, 19 ) . ' UTC' : '';
		$credential = ! empty( $public_config['has_key'] ) ? __( 'Stored · hidden', 'scalyn-mail-relay' ) : __( 'No credential saved', 'scalyn-mail-relay' );
		if ( 'smtp' === $provider ) {
			$credential = match ( true ) {
				! empty( $public_config['has_username'] ) && ! empty( $public_config['has_password'] ) => __( 'Stored · hidden', 'scalyn-mail-relay' ),
				! empty( $public_config['has_username'] ) => __( 'Username saved; no password saved', 'scalyn-mail-relay' ),
				! empty( $public_config['has_password'] ) => __( 'Password saved; no username saved', 'scalyn-mail-relay' ),
				default => __( 'No login saved', 'scalyn-mail-relay' ),
			};
		} elseif ( 'gmail' === $provider ) {
			$credential = ! empty( $public_config['connected'] )
				? ( ! empty( $public_config['from_email'] ) ? (string) $public_config['from_email'] : __( 'Connected', 'scalyn-mail-relay' ) )
				: __( 'Not connected', 'scalyn-mail-relay' );
		}
		$email  = $public_config['from_email'] ?? '';
		$domain = is_string( $email ) && str_contains( $email, '@' ) ? substr( $email, strrpos( $email, '@' ) + 1 ) : '';
		return array(
			'provider'         => $label,
			'is_smtp'          => 'smtp' === $provider,
			'description'      => $descriptions[ $provider ] ?? __( 'Test the connection to the configured provider without sending a test email.', 'scalyn-mail-relay' ),
			'credential_label' => 'smtp' === $provider ? __( 'Login', 'scalyn-mail-relay' ) : ( 'postmark' === $provider ? __( 'Server API token', 'scalyn-mail-relay' ) : ( 'gmail' === $provider ? __( 'Authorized account', 'scalyn-mail-relay' ) : __( 'API key', 'scalyn-mail-relay' ) ) ),
			'credential'       => $credential,
			'domain'           => $domain,
			'checks'           => $checks,
			'limits'           => $limits,
			'callout'          => $callout,
			'status'           => $status,
			'title'            => $titles[ $status ],
			'message'          => $messages[ $status ],
			'feedback'         => $feedback,
			'timestamp'        => $timestamp,
			'retry'            => 'unknown' !== $status,
		);
	}
}
