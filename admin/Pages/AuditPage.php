<?php
/**
 * Capability-protected audit history.
 *
 * @package ScalynMailRelay
 */

namespace Scalyn\MailRelay\Admin\Pages;

use Scalyn\MailRelay\Audit\AuditFilters;
use Scalyn\MailRelay\Audit\AuditRepository;
use Scalyn\MailRelay\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

/** Read-only audit page using an allowlisted repository read model. */
final class AuditPage {

	/**
	 * Creates the page.
	 *
	 * @param AuditRepository $repository Audit history read model.
	 */
	public function __construct( private AuditRepository $repository ) {}

	/** Checks permission before reading, then renders escaped bounded results. */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) && ! current_user_can( Capabilities::VIEW_AUDIT ) ) {
			wp_die( esc_html__( 'You do not have permission to view audit history.', 'scalyn-mail-relay' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination, capability checked above.
		$before = isset( $_GET['before'] ) && is_string( $_GET['before'] ) ? absint( wp_unslash( $_GET['before'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page size, capability checked above.
		$raw_size   = isset( $_GET['per_page'] ) && is_string( $_GET['per_page'] ) ? sanitize_text_field( wp_unslash( $_GET['per_page'] ) ) : '';
		$page_sizes = array( 10, 25, 50, 100 );
		$per_page   = in_array( $raw_size, array( '10', '25', '50', '100' ), true ) ? (int) $raw_size : 50;
		$page       = array(
			'rows' => array(),
			'next' => 0,
		);
		$labels     = array(
			'date_from'      => __( 'Date from', 'scalyn-mail-relay' ),
			'date_to'        => __( 'Date to', 'scalyn-mail-relay' ),
			'action'         => __( 'Action', 'scalyn-mail-relay' ),
			'outcome'        => __( 'Outcome', 'scalyn-mail-relay' ),
			'source'         => __( 'Source', 'scalyn-mail-relay' ),
			'actor_id'       => __( 'Actor ID', 'scalyn-mail-relay' ),
			'correlation_id' => __( 'Exact correlation ID', 'scalyn-mail-relay' ),
		);
		$options    = array(
			'action'  => AuditFilters::actions(),
			'outcome' => AuditFilters::outcomes(),
			'source'  => AuditFilters::sources(),
		);
		$values     = array_fill_keys( array_keys( $labels ), '' );
		$filters    = array();
		$errors     = array();
		foreach ( $labels as $key => $label ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Capability-protected read-only query.
			if ( ! isset( $_GET[ $key ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter; reject non-scalar input.
			if ( ! is_string( $_GET[ $key ] ) ) {
				$errors[ $key ] = __( 'Enter one value for this field.', 'scalyn-mail-relay' );
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict per-field validation below rejects invalid values rather than silently rewriting them.
			$values[ $key ] = trim( wp_unslash( $_GET[ $key ] ) );
			try {
				$filters += AuditFilters::validate( array( $key => $values[ $key ] ) );
			} catch ( \InvalidArgumentException $exception ) {
				$errors[ $key ] = match ( $key ) {
					'date_from', 'date_to' => __( 'Enter a valid date in YYYY-MM-DD format.', 'scalyn-mail-relay' ),
					'actor_id' => __( 'Enter a positive WordPress user ID.', 'scalyn-mail-relay' ),
					'correlation_id' => __( 'Enter a complete correlation UUID.', 'scalyn-mail-relay' ),
					default => __( 'Choose a value from the list.', 'scalyn-mail-relay' ),
				};
			}
		}
		if ( isset( $filters['date_from'], $filters['date_to'] ) && $filters['date_from'] > $filters['date_to'] ) {
			$errors['date_to'] = __( 'Date to must be on or after Date from.', 'scalyn-mail-relay' );
		}
		$error = false;
		try {
			if ( ! $errors ) {
				$page = $this->repository->page( $before, $per_page, $filters );
			}
		} catch ( \Throwable $exception ) {
			$error = true;
		}
		require SCALYN_MAIL_RELAY_PATH . 'admin/views/audit.php';
	}
}
