<?php

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Scalyn\MailRelay\Audit\AuditRepository;

final class AuditBoundedReadTest extends TestCase {
	private function database( int $total, int $matchEvery = 0 ): WpdbStub {
		$db = new class extends WpdbStub {
			public int $total = 0;
			public int $matchEvery = 0;
			public int $reads = 0;
			public int $fetched = 0;
			public function query( string $query ): int|false {
				++$this->reads;
				$before = end( $this->prepare_calls )['args'][1];
				$top = $before ? min( $this->total, $before - 1 ) : $this->total;
				$this->last_result = array();
				for ( $id = $top; $id > max( 0, $top - 100 ); --$id ) {
					$source = $this->matchEvery && 0 === $id % $this->matchEvery ? 'rest' : 'manual';
					$this->last_result[] = (object) array( 'id' => $id, 'user_id' => 7, 'action' => 'diagnostic_run', 'resource_id' => '', 'metadata' => json_encode( array( 'version' => 2, 'source' => $source, 'outcome' => 'completed' ) ) );
				}
				$this->fetched += count( $this->last_result );
				return count( $this->last_result );
			}
		};
		$db->total = $total;
		$db->matchEvery = $matchEvery;
		$GLOBALS['wpdb'] = $db;
		return $db;
	}

	public function test_nonmatching_100000_candidates_cost_ten_selects_and_continue(): void {
		$db = $this->database( 100000 );
		$page = ( new AuditRepository() )->page( 0, 10, array( 'source' => 'rest' ) );
		$this->assertSame( array(), $page['rows'] );
		$this->assertSame( 99001, $page['next'] );
		$this->assertSame( 10, $db->reads );
		$this->assertSame( 1000, $db->fetched );
	}

	public function test_sparse_matches_survive_budget_continuation_without_duplicates(): void {
		$db = $this->database( 5000, 333 );
		$ids = array();
		$cursor = 0;
		do {
			$reads = $db->reads;
			$page = ( new AuditRepository() )->page( $cursor, 10, array( 'source' => 'rest', 'outcome' => 'completed' ) );
			$this->assertLessThanOrEqual( 10, $db->reads - $reads );
			$ids = array_merge( $ids, array_column( $page['rows'], 'id' ) );
			$this->assertTrue( 0 === $page['next'] || 0 === $cursor || $page['next'] < $cursor );
			$cursor = $page['next'];
		} while ( $cursor );
		$this->assertSame( range( 4995, 333, -333 ), $ids );
	}

	public function test_200_combined_matches_have_exact_twenty_pages(): void {
		$this->database( 1000, 5 );
		$ids = array();
		$cursor = 0;
		$pages = 0;
		do {
			$page = ( new AuditRepository() )->page( $cursor, 10, array( 'source' => 'rest', 'outcome' => 'completed' ) );
			$ids = array_merge( $ids, array_column( $page['rows'], 'id' ) );
			$cursor = $page['next'];
			++$pages;
		} while ( $cursor );
		$this->assertSame( range( 1000, 5, -5 ), $ids );
		$this->assertSame( 20, $pages );
	}

	#[DataProvider( 'failed_reads' )]
	public function test_failed_or_nonprogressing_batches_are_rejected( string $mode, bool $suppressed ): void {
		$db = new class extends WpdbStub {
			public string $mode;
			public string $last_error = '';
			public int $reads = 0;
			public function query( string $query ): int|false {
				++$this->reads;
				if ( 'throw' === $this->mode ) { throw new RuntimeException( 'SYNTHETIC_PRIVATE' ); }
				if ( 'error' === $this->mode ) { $this->last_error = 'SYNTHETIC_PRIVATE'; return false; }
				if ( str_starts_with( $this->mode, 'false' ) ) { return false; }
				return count( $this->last_result );
			}
		};
		$db->mode = $mode;
		$db->suppress_errors( $suppressed );
		$row = (object) array( 'id' => 100, 'action' => 'diagnostic_run', 'metadata' => '{"version":2,"source":"rest","outcome":"completed"}' );
		$db->last_result = 'false_nonmatching' === $mode ? array_fill( 0, 100, (object) array( 'id' => 1 ) ) : array( $row );
		if ( 'duplicate' === $mode ) { $db->last_result = array( $row, $row ); }
		if ( 'zero' === $mode ) { $db->last_result = array( (object) array( 'id' => 0 ) ); }
		$GLOBALS['wpdb'] = $db;
		try {
			( new AuditRepository() )->page( 'nonprogress' === $mode ? 100 : 0, 10, array( 'source' => 'rest' ) );
			$this->fail( 'Unsafe batch accepted.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Audit history is unavailable.', $error->getMessage() );
			$this->assertNull( $error->getPrevious() );
		}
		$this->assertSame( 1, $db->reads );
		$this->assertSame( $suppressed, $db->errors_suppressed );
	}

	public static function failed_reads(): array {
		$cases = array();
		foreach ( array( 'false_matching', 'false_nonmatching', 'throw', 'error', 'nonprogress', 'duplicate', 'zero' ) as $mode ) {
			foreach ( array( false, true ) as $suppressed ) { $cases[] = array( $mode, $suppressed ); }
		}
		return $cases;
	}

	public function test_repeated_full_nonmatching_batch_stops_on_second_read(): void {
		$db = new class extends WpdbStub {
			public int $reads = 0;
			public function query( string $query ): int|false {
				++$this->reads;
				return count( $this->last_result );
			}
		};
		for ( $id = 100; $id > 0; --$id ) { $db->last_result[] = (object) array( 'id' => $id ); }
		$GLOBALS['wpdb'] = $db;
		try {
			( new AuditRepository() )->page( 0, 10, array( 'source' => 'rest' ) );
			$this->fail( 'Repeated batch accepted.' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'Audit history is unavailable.', $error->getMessage() );
		}
		$this->assertSame( 2, $db->reads );
		$this->assertSame( array( 0, 1 ), array_map( static fn( $call ) => $call['args'][1], $db->prepare_calls ) );
	}
}
