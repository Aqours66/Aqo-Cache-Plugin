<?php
/**
 * Unusual HTML. The rule for all of it: never break the page.
 */
class OptimizerHtmlTest extends SLC_TestCase {

	/** Process a page with every setting off except the ones given. */
	private function process( $body, array $on ) {
		$off = array();
		foreach ( SLC_Settings::schema() as $key => $def ) {
			if ( 'bool' === $def[0] ) {
				$off[ $key ] = 0;
			}
		}
		$this->settings( array_merge( $off, array( 'preconnect_hosts' => '', 'dns_prefetch_hosts' => '' ), $on ) );
		return SLC_Optimizer::process( '<!DOCTYPE html><html><head><title>t</title></head><body>' . $body . '</body></html>' );
	}

	/** @dataProvider not_pages */
	public function test_things_that_are_not_pages_are_left_alone( $text ) {
		$this->assertSame( $text, SLC_Optimizer::process( $text ) );
	}

	public function not_pages() {
		return array(
			'empty'       => array( '' ),
			'JSON'        => array( '{"a":"<img src=x>"}' ),
			'a feed'      => array( '<?xml version="1.0"?><rss><channel></channel></rss>' ),
			'a fragment'  => array( '<div><!-- x -->   <img src="a.jpg"></div>' ),
			'cut off'     => array( '<html><head><title>t' ),
		);
	}

	/** @dataProvider kept_exactly */
	public function test_minify_keeps_content_where_spaces_matter( $piece ) {
		$this->assertStringContainsString( $piece, $this->process( $piece, array( 'minify_html' => 1 ) ) );
	}

	public function kept_exactly() {
		return array(
			'pre'                     => array( "<pre>a\n    b\n\n</pre>" ),
			'textarea'                => array( "<textarea>  one\n  two  </textarea>" ),
			'upper case tags'         => array( "<PRE>x   y</PRE>" ),
			'markup inside a script'  => array( "<script>var s = '</div>   <!-- no -->';</script>" ),
			'spaces in an attribute'  => array( '<div title="a  >  b" data-x=\'<!-- c -->\'></div>' ),
			'a conditional comment'   => array( '<!--[if IE]>  <p>old</p>  <![endif]-->' ),
			'a bare less-than sign'   => array( '<p>1 < 2</p>' ),
		);
	}

	public function test_minify_removes_comments_and_extra_space() {
		$out = $this->process( "<p>a\n\n     b</p><!-- gone -->", array( 'minify_html' => 1 ) );
		$this->assertStringContainsString( '<p>a b</p>', $out );
		$this->assertStringNotContainsString( 'gone', $out );
	}

	public function test_minify_survives_broken_markup_and_bytes() {
		foreach ( array( '<div><p>never closed', '<!-- never closed', '<pre>never closed', '<div title="open>x</div>', "<p>bad \xC3\x28 byte</p>" ) as $piece ) {
			$out = $this->process( $piece, array( 'minify_html' => 1 ) );
			$this->assertStringContainsString( '</html>', $out, $piece );
			$this->assertGreaterThanOrEqual( 60, strlen( $out ), $piece );
		}
	}

	public function test_a_very_large_inline_script_is_not_lost() {
		$script = '<script>var d="' . str_repeat( 'a', 1500000 ) . '";</script>';
		$out    = $this->process( $script, array( 'minify_html' => 1, 'lazy_images' => 1, 'defer_js' => 1 ) );
		$this->assertStringContainsString( $script, $out );
	}

	public function test_images_inside_scripts_and_comments_are_not_rewritten() {
		$body = '<script>x="<img src=\'a.jpg\'>";</script><!-- <img src="b.jpg"> --><noscript><img src="c.jpg"></noscript>';
		$this->assertStringContainsString( $body, $this->process( $body, array( 'lazy_images' => 1, 'lazy_skip_first' => 0 ) ) );
	}

	public function test_an_ordinary_image_is_still_made_lazy() {
		// The control for the test above: without it, that one would also pass if lazy loading did nothing at all.
		$out = $this->process( '<img src="d.jpg">', array( 'lazy_images' => 1, 'lazy_skip_first' => 0 ) );
		$this->assertStringContainsString( 'loading="lazy"', $out );
	}

	public function test_safe_mode_changes_nothing() {
		$body = "<!-- c -->   <img src=a.jpg>";
		$this->assertStringContainsString( $body, $this->process( $body, array( 'safe_mode' => 1, 'minify_html' => 1, 'lazy_images' => 1 ) ) );
	}
}
