<?php

use PHPUnit\Framework\TestCase;
use Scalyn\MailRelay\Audit\AuditRepository;

final class AuditFilteredPageTest extends TestCase {
	public function test_filters_apply_before_page_and_cursor_are_computed(): void {
		$db = new class extends WpdbStub {
			public array $batches = array();
			public function query( string $query ): int|false {
				$this->last_result = array_map( static fn( $row ) => (object) $row, array_shift( $this->batches ) ?? array() ); return count( $this->last_result );
			}
		};
		$GLOBALS['wpdb'] = $db;
		$row = array( 'user_id' => 7, 'resource_id' => '', 'action' => 'diagnostic_run', 'created_at' => '2026-09-21 23:59:59', 'metadata' => '{"version":2,"source":"rest","outcome":"completed"}' );
		$invalid = array_merge( $row, array( 'metadata' => '{"version":2,"source":"rest","outcome":"completed","changed_fields":["invalid"]}' ) );
		for ( $id = 103; $id > 3; --$id ) {
			$db->batches[0][] = array( 'id' => $id ) + $invalid;
		}
		$db->batches[] = array( array( 'id' => 3 ) + $row, array( 'id' => 2 ) + $row );
		$page = ( new AuditRepository() )->page( 0, 1, array( 'actor_id' => 7, 'outcome' => 'completed', 'date_to' => '2026-09-21' ) );
		$this->assertSame( array( 3 ), array_column( $page['rows'], 'id' ) );
		$this->assertSame( 3, $page['next'] );
		$this->assertContains( '2026-09-22 00:00:00', $db->prepare_calls[0]['args'] );
	}
}
