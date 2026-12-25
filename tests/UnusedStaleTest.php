<?php
/**
 * An unused CSS result that no longer fits its page is remembered, and forgotten once it fits again.
 */
class UnusedStaleTest extends SLC_TestCase {

	public function test_stale_flag_follows_the_page() {
		update_option( 'home', 'http://example.test' );
		SLC_Cache::reset_runtime();
		SLC_Settings::override( array() );
		if ( ! is_dir( SLC_UNUSED_DIR ) ) {
			mkdir( SLC_UNUSED_DIR, 0777, true );
		}
		$part = array( 'href' => '//example.test/a.css?ver=1', 'css' => 'p{color:red}' );
		file_put_contents( SLC_UNUSED_DIR . '/' . SLC_Critical::key( 'example.test', '/' ) . '.json', json_encode( array( 'url' => 'http://example.test/', 'parts' => array( $part ) ) ) );

		SLC_Unused::apply( '<html><head><link rel="stylesheet" href="http://example.test/a.css?ver=2"></head></html>' );
		$this->assertSame( array( 'http://example.test/' ), array_values( SLC_Unused::stale() ) );

		SLC_Unused::apply( '<html><head><link rel="stylesheet" href="http://example.test/a.css?ver=1"></head></html>' );
		$this->assertTrue( SLC_Unused::applied() );
		$this->assertSame( array(), SLC_Unused::stale() );
	}

	/** Write a stored result for the home page of the test site. */
	private function store( array $parts ) {
		update_option( 'home', 'http://example.test' );
		SLC_Cache::reset_runtime();
		SLC_Settings::override( array() );
		if ( ! is_dir( SLC_UNUSED_DIR ) ) {
			mkdir( SLC_UNUSED_DIR, 0777, true );
		}
		file_put_contents( SLC_UNUSED_DIR . '/' . SLC_Critical::key( 'example.test', '/' ) . '.json', json_encode( array( 'url' => 'http://example.test/', 'parts' => $parts ) ) );
	}

	private function part( $name, $ver, $css ) {
		return array( 'href' => '//example.test/' . $name . '.css?ver=' . $ver, 'css' => $css );
	}

	private function link( $name, $ver, $id = '' ) {
		return '<link rel="stylesheet"' . ( $id ? ' id="' . $id . '"' : '' ) . ' href="http://example.test/' . $name . '.css?ver=' . $ver . '">';
	}

	public function test_changed_stylesheet_loads_in_full_and_the_others_keep_their_result() {
		$this->store( array( $this->part( 'a', 1, 'a{x:1}' ), $this->part( 'b', 1, 'b{x:1}' ), $this->part( 'c', 1, 'c{x:1}' ) ) );

		$out = SLC_Unused::apply( '<html><head>' . $this->link( 'a', 1, 'a-css' ) . $this->link( 'b', 2, 'b-css' ) . $this->link( 'c', 1, 'c-css' ) . '</head></html>' );

		$this->assertTrue( SLC_Unused::applied() );
		$this->assertSame( array( 'http://example.test/' ), array_values( SLC_Unused::stale() ) );
		// Same three places, same order: reduced, full (new version), reduced.
		$this->assertSame(
			'<html><head><style id="a-css" data-slc-used="1">a{x:1}</style>' . $this->link( 'b', 2, 'b-css' ) . '<style id="c-css" data-slc-used="1">c{x:1}</style></head></html>',
			$out
		);
	}

	public function test_several_changed_stylesheets_do_not_discard_the_rest() {
		$parts = array();
		$html  = '';
		foreach ( array( 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h' ) as $n ) {
			$parts[] = $this->part( $n, 1, $n . '{x:1}' );
			$html   .= $this->link( $n, in_array( $n, array( 'b', 'c', 'd', 'e', 'f', 'g' ), true ) ? 2 : 1 );
		}
		$this->store( $parts );

		$out = SLC_Unused::apply( '<head>' . $html . '</head>' );

		$this->assertTrue( SLC_Unused::applied() );
		$this->assertSame( 2, substr_count( $out, 'data-slc-used="1"' ) );
		$this->assertSame( 6, substr_count( $out, '<link rel="stylesheet"' ) );
		// Whatever is reduced and whatever is full stays in the order the tags had.
		preg_match_all( '#<style[^>]*>(\\w)\\{|/(\\w)\\.css#', $out, $m, PREG_SET_ORDER );
		$order = array();
		foreach ( $m as $x ) {
			$order[] = '' !== $x[1] ? $x[1] : $x[2];
		}
		$this->assertSame( array( 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h' ), $order );
	}

	public function test_a_stylesheet_that_is_not_in_the_result_stays_where_it_is() {
		$this->store( array( $this->part( 'a', 1, 'a{x:1}' ), $this->part( 'c', 1, 'c{x:1}' ) ) );

		$out = SLC_Unused::apply( '<head>' . $this->link( 'a', 1 ) . $this->link( 'new', 1 ) . $this->link( 'c', 1 ) . '</head>' );

		$this->assertTrue( SLC_Unused::applied() );
		$this->assertSame( '<head><style data-slc-used="1">a{x:1}</style>' . $this->link( 'new', 1 ) . '<style data-slc-used="1">c{x:1}</style></head>', $out );
		$this->assertSame( array(), SLC_Unused::stale() ); // Nothing stored is gone, so nothing to flag.
	}

	public function test_counts_say_how_many_stylesheets_still_use_the_result() {
		$this->store( array( $this->part( 'a', 1, 'a{x:1}' ), $this->part( 'b', 1, 'b{x:1}' ), $this->part( 'c', 1, 'c{x:1}' ) ) );

		SLC_Unused::apply( '<head>' . $this->link( 'a', 1 ) . $this->link( 'b', 2 ) . $this->link( 'c', 1 ) . '</head>' );
		$this->assertSame( array( '/: 2 of 3 stylesheets still use the result' ), SLC_Unused::stale_lines() );

		// A later change updates the numbers.
		SLC_Unused::apply( '<head>' . $this->link( 'a', 1 ) . $this->link( 'b', 2 ) . $this->link( 'c', 2 ) . '</head>' );
		$this->assertSame( array( '/: 1 of 3 stylesheets still uses the result' ), SLC_Unused::stale_lines() );
	}

	public function test_an_entry_from_an_older_version_still_reads() {
		update_option( SLC_Unused::STALE, array( 'k' => 'http://example.test/shop/' ) );

		$this->assertSame( array( 'k' => 'http://example.test/shop/' ), SLC_Unused::stale() );
		$this->assertSame( array( '/shop/: not counted yet (counted when the page is next rebuilt)' ), SLC_Unused::stale_lines() );
	}

	public function test_nothing_is_changed_when_no_stylesheet_matches() {
		$this->store( array( $this->part( 'a', 1, 'a{x:1}' ), $this->part( 'b', 1, 'b{x:1}' ) ) );
		$html = '<head>' . $this->link( 'a', 2 ) . $this->link( 'b', 2 ) . '</head>';

		$this->assertSame( $html, SLC_Unused::apply( $html ) );
		$this->assertFalse( SLC_Unused::applied() );
	}
}

