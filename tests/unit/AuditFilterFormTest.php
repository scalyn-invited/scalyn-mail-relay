<?php

use PHPUnit\Framework\TestCase;

final class AuditFilterFormTest extends TestCase {
	private function render( array $values = array(), array $filters = array(), array $errors = array() ): DOMXPath {
		$options    = array( 'action' => array( 'test_email' ), 'outcome' => array( 'accepted' ), 'source' => array( 'manual' ) );
		$labels     = array( 'date_from' => 'Date from', 'date_to' => 'Date to', 'action' => 'Action', 'outcome' => 'Outcome', 'source' => 'Source', 'actor_id' => 'Actor ID', 'correlation_id' => 'Correlation ID' );
		$per_page   = 25;
		$page_sizes = array( 10, 25, 50 );
		$clear_url  = 'admin.php?page=scalyn-mail-relay-audit&per_page=25';
		$partial    = dirname( __DIR__, 2 ) . '/admin/views/audit-filters.php';
		$this->assertFileExists( $partial );
		ob_start();
		require $partial;
		$html = ob_get_clean();
		$dom  = new DOMDocument();
		$dom->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		return new DOMXPath( $dom );
	}

	public function test_active_filter_places_clear_next_to_apply_before_page_size(): void {
		$x = $this->render( array( 'source' => 'manual' ), array( 'source' => 'manual' ) );
		$this->assertCount( 1, $x->query( '//button/following-sibling::*[1][self::a and normalize-space()="Clear filters"]/following::select[@name="per_page"]' ) );
		$this->assertSame( 'Showing events matching: Source: manual', $x->evaluate( 'normalize-space(//p[@class="scalyn-audit-filter-summary"])' ) );
	}

	public function test_one_explicit_get_form_labels_all_controls_and_resets_cursor(): void {
		$x = $this->render( array( 'outcome' => 'accepted' ) );
		$this->assertCount( 1, $x->query( '//form' ) );
		$this->assertCount( 1, $x->query( '//form[@method="get" and @id="scalyn-audit-page-size-form"]//input[@name="page" and @value="scalyn-mail-relay-audit"]' ) );
		foreach ( array( 'date_from', 'date_to', 'action', 'outcome', 'source', 'actor_id', 'correlation_id', 'per_page' ) as $key ) {
			$id = $x->evaluate( "string(//form//*[@name='$key']/@id)" );
			$this->assertNotSame( '', $id );
			$this->assertCount( 1, $x->query( "//label[@for='$id' and normalize-space()]" ) );
		}
		$this->assertCount( 1, $x->query( '//form//button[@type="submit" and normalize-space()="Apply filters" and not(ancestor::noscript)]' ) );
		$this->assertCount( 0, $x->query( '//form//details' ) );
		$this->assertCount( 1, $x->query( '//div[input[@name="correlation_id"]]/following-sibling::div/button[@type="submit"]' ) );
		$this->assertCount( 0, $x->query( '//select[@name="per_page"]/../button' ) );
		$this->assertSame( 'accepted', $x->evaluate( 'string(//select[@name="outcome"]/option[@selected]/@value)' ) );
		$this->assertSame( '25', $x->evaluate( 'string(//select[@name="per_page"]/option[@selected]/@value)' ) );
		$this->assertCount( 0, $x->query( '//*[@name="before" or @onchange] | //form//table' ) );
	}
}
