<?php
/** Offline native-wpdb audit regression. No SQL connection or mail. */
$fixture = $argv[1] ?? '';
if ( ! is_file( $fixture . '/wp-includes/class-wpdb.php' ) ) { exit( 2 ); }
define( 'ABSPATH', dirname( __DIR__ ) . '/fixtures/wordpress/' );
define( 'SCALYN_MAIL_RELAY_PATH', dirname( __DIR__, 2 ) . '/' );
require ABSPATH . 'wp-stubs.php';
require SCALYN_MAIL_RELAY_PATH . 'includes/Core/Autoloader.php';
Scalyn\MailRelay\Core\Autoloader::register();
require $fixture . '/wp-includes/class-wpdb.php';
class OfflineAuditWpdb extends wpdb {
	public string $mode;
	public int $reads = 0;
	public function __construct( string $mode ) { $this->mode = $mode; $this->prefix = 'fixture_'; $this->ready = false; $this->check_current_query = false; }
	public function prepare( $query, ...$args ) { return $query; }
	public function get_caller() { return 'offline_audit'; }
	public function query( $query ) {
		++$this->reads;
		if ( 'early' === $this->mode ) { return parent::query( $query ); }
		if ( 'throw' === $this->mode ) { throw new RuntimeException( 'SYNTHETIC_PRIVATE' ); }
		if ( 'sql' === $this->mode ) { $this->last_error = 'SYNTHETIC_PRIVATE'; $this->print_error( $this->last_error ); return false; }
		$this->last_result = array(); return 0;
	}
}
function wp_load_translations_early() {}
function is_multisite() { return false; }
$checks = 0; $failures = array();
foreach ( array( 'early', 'throw', 'sql', 'empty' ) as $mode ) {
	foreach ( array( false, true ) as $matching ) {
		foreach ( array( false, true ) as $suppressed ) {
			foreach ( array( false, true ) as $display ) {
				$wpdb = new OfflineAuditWpdb( $mode );
				$wpdb->suppress_errors( $suppressed ); $wpdb->show_errors = $display;
				$wpdb->last_result = array();
				for ( $id = 100; $id > 0; --$id ) {
					$wpdb->last_result[] = (object) array( 'id' => $id, 'action' => 'diagnostic_run', 'metadata' => $matching ? '{"version":2,"source":"rest","outcome":"completed"}' : '{}' );
				}
				$log = tmpfile(); $previous = ini_set( 'error_log', stream_get_meta_data( $log )['uri'] );
				$error = null; $page = null; ob_start();
				try { $page = ( new Scalyn\MailRelay\Audit\AuditRepository() )->page( 0, 10, array( 'source' => 'rest' ) ); }
				catch ( Throwable $caught ) { $error = $caught; }
				$output = ob_get_clean(); rewind( $log ); $logged = stream_get_contents( $log );
				ini_set( 'error_log', $previous ); fclose( $log );
				$valid = 'empty' === $mode ? null === $error && array( 'rows' => array(), 'next' => 0 ) === $page : $error instanceof RuntimeException && 'Audit history is unavailable.' === $error->getMessage() && null === $error->getPrevious();
				$valid = $valid && 1 === $wpdb->reads && '' === $output && '' === $logged && $suppressed === $wpdb->suppress_errors && $display === $wpdb->show_errors;
				++$checks; if ( ! $valid ) { $failures[] = compact( 'mode', 'matching', 'suppressed', 'display' ); }
			}
		}
	}
}
echo json_encode( array( 'checks' => $checks, 'failures' => $failures, 'no_database_connection' => true, 'wpdb_sha256' => hash_file( 'sha256', $fixture . '/wp-includes/class-wpdb.php' ) ), JSON_PRETTY_PRINT ) . "\n";
exit( $failures ? 1 : 0 );
