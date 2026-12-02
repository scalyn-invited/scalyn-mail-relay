<?php
/**
 * Append-only audit persistence.
 *
 * @package ScalynMailRelay
 */

namespace Scalyn\MailRelay\Audit;

defined( 'ABSPATH' ) || exit;

/** Owns audit appends, bounded safe reads and age-limited retention. */
final class AuditRepository {

	/**
	 * Appends a validated event with captured request attribution.
	 *
	 * @param AuditEvent $event Credential-free contract.
	 * @throws \RuntimeException When insertion fails, with no internal details.
	 */
	public function append( AuditEvent $event ): void {
		global $wpdb;
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Repository-owned append-only audit INSERT.
			$inserted = $wpdb->insert(
				$wpdb->prefix . 'scalyn_audit_logs',
				array(
					'user_id'       => $event->actor->user_id,
					'action'        => $event->action,
					'resource_type' => 'operation',
					'resource_id'   => $event->correlation_id,
					'ip_address'    => '',
					'user_agent'    => '',
					'metadata'      => wp_json_encode( $event->metadata() ),
					'created_at'    => current_time( 'mysql' ),
				),
				array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
			if ( 1 !== $inserted ) {
				throw new \RuntimeException( 'Audit persistence failed.' );
			}
		} catch ( \Throwable $error ) {
			throw new \RuntimeException( 'Audit persistence failed.' );
		}
	}

	/**
	 * Returns a bounded keyset page with only normalized, allowlisted fields.
	 *
	 * @param int   $before Exclusive prior row ID, or zero for newest.
	 * @param int   $limit Page size, bounded between one and 100.
	 * @param array $filters Optional audit history filters.
	 * @return array Rows and next cursor, with no raw metadata exposed.
	 * @throws \RuntimeException When reading fails.
	 */
	public function page( int $before = 0, int $limit = 50, array $filters = array() ): array {
		global $wpdb;
		$limit = max( 1, min( 100, $limit ) );
		$table = $wpdb->prefix . 'scalyn_audit_logs';
		if ( $filters ) {
			$filters = AuditFilters::validate( $filters );
		}
		try {
			if ( $filters ) {
				return $this->filtered_page( max( 0, $before ), $limit, $filters );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table; cursor is prepared, fixed bounded limit.
			$sql = $wpdb->prepare( "SELECT id,user_id,action,resource_id,metadata,created_at FROM {$table} WHERE (%d = 0 OR id < %d) ORDER BY id DESC LIMIT %d", max( 0, $before ), max( 0, $before ), $limit + 1 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Repository-owned prepared keyset read.
			$rows = $wpdb->get_results( $sql, ARRAY_A );
			if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
				throw new \RuntimeException( 'Audit history is unavailable.' );
			}
			$more = count( $rows ) > $limit;
			$rows = array_slice( $rows, 0, $limit );
			$safe = array_map( array( $this, 'normalize_row' ), $rows );
			return array(
				'rows' => $safe,
				'next' => $more ? (int) end( $safe )['id'] : 0,
			);
		} catch ( \Throwable $error ) {
			throw new \RuntimeException( 'Audit history is unavailable.' );
		}
	}

	/**
	 * Reads at most 1,000 candidates per request, including page lookahead.
	 * SQL narrows by stored columns. Metadata-dependent matches use the same projection
	 * as the table, without requiring DB-specific JSON functions on legacy text.
	 *
	 * @param int   $before Exclusive cursor.
	 * @param int   $limit Page size.
	 * @param array $filters Validated filter values.
	 * @return array Rows and next cursor.
	 * @throws \RuntimeException When a batch cannot be read.
	 */
	private function filtered_page( int $before, int $limit, array $filters ): array {
		global $wpdb;
		$where = array( '(%d = 0 OR id < %d)' );
		$args  = array();
		if ( isset( $filters['date_from'] ) ) {
			$where[] = 'created_at >= %s';
			$args[]  = $filters['date_from'] . ' 00:00:00';
		}
		if ( isset( $filters['date_to'] ) && '9999-12-31' !== $filters['date_to'] ) {
			$where[] = 'created_at < %s';
			$args[]  = ( new \DateTimeImmutable( $filters['date_to'], new \DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d 00:00:00' );
		}
		foreach ( array(
			'actor_id'       => 'user_id = %d',
			'action'         => 'action = %s',
			'correlation_id' => 'LOWER(resource_id) = %s',
		) as $key => $clause ) {
			if ( isset( $filters[ $key ] ) && 'unknown' !== $filters[ $key ] ) {
				$where[] = $clause;
				$args[]  = $filters[ $key ];
			}
		}
		$found   = array();
		$batches = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed clauses above; identifier and all input values are bound.
			$sql  = $wpdb->prepare( 'SELECT id,user_id,action,resource_id,metadata,created_at FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT 100', ...array_merge( array( $wpdb->prefix . 'scalyn_audit_logs', $before, $before ), $args ) );
			$rows = $this->read_filtered_batch( $sql, $before );
			++$batches;
			foreach ( $rows as $row ) {
				$safe = $this->normalize_row( $row );
				foreach ( array( 'action', 'source', 'outcome', 'actor_id', 'correlation_id' ) as $key ) {
					if ( ! isset( $filters[ $key ] ) ) {
						continue;
					}
					$value = match ( $key ) {
						'actor_id' => $safe['user_id'],
						'correlation_id' => strtolower( $safe['correlation_id'] ),
						default => $safe[ $key ],
					};
					if ( $value !== $filters[ $key ] ) {
						continue 2;
					}
				}
				if ( count( $found ) === $limit ) {
					return array(
						'rows' => $found,
						'next' => end( $found )['id'],
					);
				}
				$found[] = $safe;
			}
			$before     = $rows ? (int) end( $rows )['id'] : 0;
			$batch_size = count( $rows );
		} while ( 100 === $batch_size && 10 > $batches );
		return array(
			'rows' => $found,
			// A full final batch leaves older candidates unexamined, even with no matches.
			'next' => 100 === $batch_size ? $before : 0,
		);
	}

	/**
	 * Checks native query success and strict descending IDs before using a batch.
	 *
	 * @param string $sql Prepared bounded SELECT.
	 * @param int    $before Exclusive cursor, or zero for newest.
	 * @return array Stored rows.
	 * @throws \RuntimeException When the read fails or cannot advance safely.
	 */
	private function read_filtered_batch( string $sql, int $before ): array {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			// get_results() discards query(false) and can expose a stale last_result.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Prepared repository-owned keyset query.
			$result = $wpdb->query( $sql );
			if ( false === $result || ! empty( $wpdb->last_error ) || ! is_array( $wpdb->last_result ) || count( $wpdb->last_result ) > 100 || count( $wpdb->last_result ) !== $result ) {
				throw new \RuntimeException( 'Audit history is unavailable.' );
			}
			$rows = array_map( 'get_object_vars', $wpdb->last_result );
			foreach ( $rows as $row ) {
				$id = filter_var( $row['id'] ?? null, FILTER_VALIDATE_INT );
				if ( false === $id || $id <= 0 || ( $before > 0 && $id >= $before ) ) {
					throw new \RuntimeException( 'Audit history is unavailable.' );
				}
				$before = $id;
			}
			return $rows;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Projects stored data through the event contract, including legacy rows.
	 *
	 * @param array $row Stored row.
	 * @return array Safe display model; unexpected values are never passed through.
	 */
	private function normalize_row( array $row ): array {
		$safe = array(
			'id'             => max( 0, (int) ( $row['id'] ?? 0 ) ),
			'user_id'        => 0,
			'action'         => 'unknown',
			'outcome'        => 'unknown',
			'source'         => 'unknown',
			'correlation_id' => '',
			'changed_fields' => array(),
			'export'         => array(),
			'access'         => array(),
			'created_at'     => '',
		);
		$date = $row['created_at'] ?? '';
		if ( is_string( $date ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $date ) ) {
			$safe['created_at'] = $date;
		}
		try {
			$meta = json_decode( $row['metadata'] ?? '', true, 16, JSON_THROW_ON_ERROR );
			if ( ! is_array( $meta ) || ! in_array( $meta['version'] ?? null, array( 1, 2, 3, 4 ), true ) ) {
				return $safe;
			}
			if ( ( 3 === $meta['version'] ) !== ( 'report_export' === ( $row['action'] ?? '' ) ) ) {
				return $safe;
			}
			if ( ( 4 === $meta['version'] ) !== ( 'agency_access' === ( $row['action'] ?? '' ) ) ) {
				return $safe;
			}
			$event                  = new AuditEvent( $row['action'] ?? '', $meta['outcome'] ?? '', $row['resource_id'] ?? '', $meta['changed_fields'] ?? array(), 3 === $meta['version'] ? ( $meta['export'] ?? array() ) : array(), 4 === $meta['version'] ? ( $meta['access'] ?? array() ) : array() );
			$safe['action']         = $event->action;
			$safe['outcome']        = $event->outcome;
			$safe['correlation_id'] = $event->correlation_id;
			$safe['changed_fields'] = $event->metadata()['changed_fields'];
			$safe['export']         = $event->export;
			$safe['access']         = $event->access;
			if ( $meta['version'] >= 2 && in_array( $meta['source'] ?? '', AuditActor::SOURCES, true ) ) {
				$safe['source']  = $meta['source'];
				$safe['user_id'] = 'scheduled' === $meta['source'] ? 0 : max( 0, (int) ( $row['user_id'] ?? 0 ) );
			}
		} catch ( \Throwable $error ) {
			// Malformed historical records have a safe unknown display, never raw data.
			return $safe;
		}
		return $safe;
	}

	/**
	 * Removes at most 100 expired audit rows atomically; recent rows are retained.
	 *
	 * @param string $cutoff Exclusive site-time expiry boundary.
	 * @return int Deleted rows.
	 * @throws \RuntimeException On failed queries or incomplete deletes.
	 * @throws \InvalidArgumentException When the cutoff is not a valid timestamp.
	 */
	public function delete_expired_batch( string $cutoff ): int {
		global $wpdb;
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $cutoff );
		if ( false === $date || $date->format( 'Y-m-d H:i:s' ) !== $cutoff ) {
			throw new \InvalidArgumentException( 'Invalid audit retention cutoff.' );
		}
		$table = $wpdb->prefix . 'scalyn_audit_logs';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Repository-owned retention transaction.
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new \RuntimeException( 'Audit retention failed.' );
		}
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table; prepared cutoff.
			$sql = $wpdb->prepare( "SELECT id FROM {$table} WHERE created_at < %s ORDER BY created_at ASC,id ASC LIMIT 100 FOR UPDATE", $cutoff );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared bounded lock.
			$ids = $wpdb->get_col( $sql );
			if ( ! is_array( $ids ) || ! empty( $wpdb->last_error ) ) {
				throw new \RuntimeException( 'Audit retention failed.' );
			}
			$deleted = 0;
			if ( array() !== $ids ) {
				$slots = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Internal identifiers and placeholders, prepared values.
				$sql = $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$slots}) AND created_at < %s", ...array_merge( $ids, array( $cutoff ) ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared retention delete.
				$deleted = $wpdb->query( $sql );
				if ( count( $ids ) !== $deleted ) {
					throw new \RuntimeException( 'Audit retention failed.' );
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit retention batch.
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException( 'Audit retention failed.' );
			}
			return $deleted;
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Roll back failed retention.
			$wpdb->query( 'ROLLBACK' );
			throw new \RuntimeException( 'Audit retention failed.' );
		}
	}
}
