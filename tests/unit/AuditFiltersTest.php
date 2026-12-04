<?php

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Scalyn\MailRelay\Audit\AuditActor;
use Scalyn\MailRelay\Audit\AuditEvent;
use Scalyn\MailRelay\Audit\AuditFilters;

final class AuditFiltersTest extends TestCase {
	#[DataProvider( 'invalid_inputs' )]
	public function test_invalid_filters_are_rejected( array $input ): void {
		$this->expectException( InvalidArgumentException::class );
		AuditFilters::validate( $input );
	}

	public static function invalid_inputs(): array {
		return array(
			array( array( 'source' => array() ) ), array( array( 'outcome' => 'invalid' ) ),
			array( array( 'action' => 'invalid' ) ), array( array( 'source' => 'invalid' ) ),
			array( array( 'actor_id' => '123abc' ) ), array( array( 'actor_id' => 0 ) ),
			array( array( 'correlation_id' => 'invalid' ) ), array( array( 'date_from' => '2023-02-29' ) ),
			array( array( 'date_from' => '2026-12-01', 'date_to' => '2026-11-30' ) ),
		);
	}

	public function test_catalogs_include_all_recordable_and_normalized_values(): void {
		$this->assertEqualsCanonicalizing( array_merge( array_keys( AuditEvent::OUTCOMES ), array( 'unknown' ) ), AuditFilters::actions() );
		$this->assertEqualsCanonicalizing( array_unique( array_merge( array( 'unknown' ), ...array_values( AuditEvent::OUTCOMES ) ) ), AuditFilters::outcomes() );
		$this->assertSame( AuditActor::SOURCES, AuditFilters::sources() );
	}

	public function test_returns_only_populated_filters_in_canonical_types(): void {
		$expected = array(
			'date_from' => '2024-02-29', 'date_to' => '2024-02-29',
			'action' => 'test_email', 'outcome' => 'accepted', 'source' => 'rest',
			'actor_id' => 42, 'correlation_id' => 'abcdef01-2345-6789-abcd-0123456789ab',
		);
		$input = $expected;
		$input['actor_id'] = '42';
		$input['correlation_id'] = strtoupper( $expected['correlation_id'] );
		$this->assertSame( $expected, AuditFilters::validate( $input ) );
		$this->assertSame( $expected, AuditFilters::validate( $expected ) );
		$this->assertSame( array(), AuditFilters::validate( array( 'source' => '', 'date_to' => ' ', 'page' => 'audit' ) ) );
		$unknown = array_fill_keys( array( 'action', 'outcome', 'source' ), 'unknown' );
		$this->assertSame( $unknown, AuditFilters::validate( $unknown ) );
	}
}
