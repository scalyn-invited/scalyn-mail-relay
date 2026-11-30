<?php
/**
 * Validated audit history filters.
 *
 * @package ScalynMailRelay
 */

namespace Scalyn\MailRelay\Audit;

defined( 'ABSPATH' ) || exit;

/** Query options include the normalized value used for unrecognized history. */
final class AuditFilters {
	/** Returns filterable actions. */
	public static function actions(): array {
		return array_merge( array_keys( AuditEvent::OUTCOMES ), array( 'unknown' ) );
	}

	/** Returns distinct filterable outcomes across all actions. */
	public static function outcomes(): array {
		return array_values( array_unique( array_merge( array( 'unknown' ), ...array_values( AuditEvent::OUTCOMES ) ) ) );
	}

	/** Returns filterable attribution sources. */
	public static function sources(): array {
		return AuditActor::SOURCES;
	}

	/**
	 * Validates the supplied history filters without retaining unrelated request data.
	 *
	 * @param array $input Raw filter values.
	 * @return array Nonempty, normalized query filters.
	 * @throws \InvalidArgumentException When a supplied filter is not valid.
	 */
	public static function validate( array $input ): array {
		$result = array();
		foreach ( array( 'date_from', 'date_to', 'action', 'outcome', 'source', 'actor_id', 'correlation_id' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = $input[ $key ];
			if ( is_string( $value ) ) {
				$value = trim( $value );
			}
			if ( '' === $value ) {
				continue;
			}
			$valid = match ( $key ) {
				'date_from', 'date_to' => is_string( $value ) && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ),
				'action' => in_array( $value, self::actions(), true ),
				'outcome' => in_array( $value, self::outcomes(), true ),
				'source' => in_array( $value, self::sources(), true ),
				'actor_id' => ( is_int( $value ) || is_string( $value ) ) && ctype_digit( (string) $value ) && 0 < (int) $value && ltrim( (string) $value, '0' ) === (string) (int) $value,
				'correlation_id' => is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $value ),
			};
			if ( ! $valid ) {
				throw new \InvalidArgumentException(
					match ( $key ) {
					'actor_id' => 'Enter a positive actor ID.',
					'correlation_id' => 'Enter a valid correlation UUID.',
					'date_from', 'date_to' => 'Enter a valid date in YYYY-MM-DD format.',
					default => 'Select a listed audit filter option.',
					}
				);
			}
			$result[ $key ] = match ( $key ) {
				'actor_id' => (int) $value,
				'correlation_id' => strtolower( $value ),
				default => $value,
			};
		}
		if ( isset( $result['date_from'], $result['date_to'] ) && $result['date_from'] > $result['date_to'] ) {
			throw new \InvalidArgumentException( 'Date from must not be later than Date to.' );
		}
		return $result;
	}
}
