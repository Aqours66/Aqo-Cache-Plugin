<?php
/**
 * The Test tab explains, for every stored stylesheet, whether the page reduces it, leaves it alone on purpose,
 * has a new version of it, or no longer has it.
 */
class UnusedExplainTest extends SLC_TestCase {

	private function h( $name, $ver ) {
		return '//example.test/' . $name . '.css?ver=' . $ver;
	}

	private function explain( $html, array $hrefs ) {
		update_option( 'home', 'http://example.test' );
		return SLC_Unused::explain( $html, $hrefs );
	}

	public function test_each_kind_is_named() {
		$html = '<head>'
			. '<link rel="stylesheet" href="http://example.test/a.css?ver=1">'
			. '<link rel="stylesheet" href="http://example.test/b.css?ver=2">'
			. '<link rel="stylesheet" href="http://example.test/p.css?ver=1" media="print">'
			. '<link rel="stylesheet" href="http://example.test/o.css?ver=1" onload="x()">'
			. '<link rel="stylesheet" href="http://example.test/s.css?ver=1" data-slc-skip>'
			. '</head>';

		$r = $this->explain( $html, array( $this->h( 'a', 1 ), $this->h( 'b', 1 ), $this->h( 'gone', 1 ), $this->h( 'p', 1 ), $this->h( 'o', 1 ), $this->h( 's', 1 ) ) );

		$this->assertSame( array( 'reduced', '' ), $r[ $this->h( 'a', 1 ) ] );
		$this->assertSame( array( 'version', $this->h( 'b', 2 ) ), $r[ $this->h( 'b', 1 ) ] );
		$this->assertSame( array( 'absent', '' ), $r[ $this->h( 'gone', 1 ) ] );
		$this->assertSame( 'skipped', $r[ $this->h( 'p', 1 ) ][0] );
		$this->assertStringContainsString( 'print', $r[ $this->h( 'p', 1 ) ][1] );
		$this->assertSame( 'skipped', $r[ $this->h( 'o', 1 ) ][0] );
		$this->assertStringContainsString( 'onload', $r[ $this->h( 'o', 1 ) ][1] );
		$this->assertSame( 'skipped', $r[ $this->h( 's', 1 ) ][0] );
		$this->assertStringContainsString( 'data-slc-skip', $r[ $this->h( 's', 1 ) ][1] );
	}

	public function test_links_inside_noscript_and_comments_do_not_count() {
		$html = '<noscript><link rel="stylesheet" href="http://example.test/a.css?ver=1"></noscript><!-- <link rel="stylesheet" href="http://example.test/b.css?ver=1"> -->';

		$r = $this->explain( $html, array( $this->h( 'a', 1 ), $this->h( 'b', 1 ) ) );

		$this->assertSame( 'absent', $r[ $this->h( 'a', 1 ) ][0] );
		$this->assertSame( 'absent', $r[ $this->h( 'b', 1 ) ][0] );
	}

	public function test_a_later_plain_copy_of_a_skipped_file_is_still_reduced() {
		// apply() skips the print copy and reduces the next one, so the explanation must agree.
		$html = '<link rel="stylesheet" href="http://example.test/a.css?ver=1" media="print"><link rel="stylesheet" href="http://example.test/a.css?ver=1">';

		$r = $this->explain( $html, array( $this->h( 'a', 1 ) ) );

		$this->assertSame( array( 'reduced', '' ), $r[ $this->h( 'a', 1 ) ] );
	}

	public function test_explanation_agrees_with_apply() {
		update_option( 'home', 'http://example.test' );
		SLC_Cache::reset_runtime();
		SLC_Settings::override( array() );
		if ( ! is_dir( SLC_UNUSED_DIR ) ) {
			mkdir( SLC_UNUSED_DIR, 0777, true );
		}
		$names = array( 'a', 'p', 'o', 'b' );
		$parts = array();
		foreach ( $names as $n ) {
			$parts[] = array( 'href' => $this->h( $n, 1 ), 'css' => $n . '{x:1}' );
		}
		file_put_contents( SLC_UNUSED_DIR . '/' . SLC_Critical::key( 'example.test', '/' ) . '.json', json_encode( array( 'url' => 'http://example.test/', 'parts' => $parts ) ) );
		$html = '<head><link rel="stylesheet" href="http://example.test/a.css?ver=1"><link rel="stylesheet" href="http://example.test/p.css?ver=1" media="print"><link rel="stylesheet" href="http://example.test/o.css?ver=1" onload="x()"><link rel="stylesheet" href="http://example.test/b.css?ver=2"></head>';

		$out  = SLC_Unused::apply( $html );
		$plan = SLC_Unused::explain( $html, array_map( array( $this, 'h_one' ), $names ) );

		$reduced = 0;
		foreach ( $plan as $p ) {
			if ( 'reduced' === $p[0] ) {
				++$reduced;
			}
		}
		$this->assertSame( $reduced, substr_count( $out, 'data-slc-used="1"' ) );
	}

	public function h_one( $n ) {
		return $this->h( $n, 1 );
	}
}
