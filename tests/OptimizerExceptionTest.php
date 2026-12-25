<?php
/**
 * When the HTML optimizer goes wrong, the visitor still gets a whole page and the cache never saves a
 * broken one.
 */
class OptimizerExceptionTest extends SLC_TestCase {

	private function page( $extra = '' ) {
		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Test</title>'
			. '<link rel="stylesheet" href="http://example.test/wp-content/themes/t/style.css">'
			. '<script src="http://example.test/wp-content/themes/t/app.js"></script></head><body>'
			. '<h1>Hello</h1><img src="http://example.test/a.jpg" alt=""><p>' . str_repeat( 'Some text. ', 40 ) . $extra . '</p></body></html>';
	}

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
	}

	/* ---------------------------------------------------------------- optimize_html() */

	public function test_a_good_result_is_used() {
		$html = $this->page();
		$out  = SLC_Cache::optimize_html( $html, function ( $h ) {
			return str_replace( 'Hello', 'Hi', $h );
		} );
		$this->assertStringContainsString( 'Hi', $out );
		$this->assertStringNotContainsString( 'Hello', $out );
	}

	public function test_an_exception_gives_back_the_untouched_page() {
		$html = $this->page();
		$out  = SLC_Cache::optimize_html( $html, function () {
			throw new RuntimeException( 'boom' );
		} );
		$this->assertSame( $html, $out );
	}

	public function test_a_php_error_gives_back_the_untouched_page() {
		$html = $this->page();
		$out  = SLC_Cache::optimize_html( $html, function ( $h ) {
			return intdiv( 1, 0 ); // A PHP Error (DivisionByZeroError), not an Exception.
		} );
		$this->assertSame( $html, $out );
	}

	public function test_a_type_error_gives_back_the_untouched_page() {
		$html = $this->page();
		$out  = SLC_Cache::optimize_html( $html, function ( array $h ) {
			return $h;
		} );
		$this->assertSame( $html, $out );
	}

	/** @dataProvider broken_results */
	public function test_a_result_that_is_not_a_whole_page_is_never_used( $broken ) {
		$html = $this->page();
		$out  = SLC_Cache::optimize_html( $html, function () use ( $broken ) {
			return $broken;
		} );
		$this->assertSame( $html, $out );
	}

	public function broken_results() {
		return array(
			'null (a failed regular expression)' => array( null ),
			'false'                              => array( false ),
			'empty string'                       => array( '' ),
			'an array'                           => array( array( 'x' ) ),
			'a number'                           => array( 42 ),
			'too short'                          => array( '<html></html>' ),
			'cut off before the end'             => array( '<html><head><title>x</title></head><body>' . str_repeat( 'x', 400 ) ),
		);
	}

	public function test_a_closing_tag_in_capitals_is_fine() {
		$html = $this->page();
		$out  = SLC_Cache::optimize_html( $html, function ( $h ) {
			return str_ireplace( '</html>', '</HTML>', $h ) . ' ';
		} );
		$this->assertStringContainsString( '</HTML>', $out );
	}

	public function test_the_optimizer_gets_the_page_as_it_was_built() {
		$seen = null;
		SLC_Cache::optimize_html( $this->page(), function ( $h ) use ( &$seen ) {
			$seen = $h;
			return $h;
		} );
		$this->assertSame( $this->page(), $seen );
	}

	/* ---------------------------------------------------------------- the real optimizer */

	public function test_safe_mode_leaves_the_page_exactly_as_it_is() {
		$this->settings( array( 'safe_mode' => 1 ) );
		$html = $this->page();
		$this->assertSame( $html, SLC_Optimizer::process( $html ) );
	}

	public function test_text_that_is_not_a_page_is_left_alone() {
		foreach ( array( '{"json":true}', 'plain text', '<p>fragment</p>', '' ) as $text ) {
			$this->assertSame( $text, SLC_Optimizer::process( $text ) );
		}
	}

	public function test_the_real_optimizer_never_hands_back_less_than_a_page_when_regular_expressions_fail() {
		// With a tiny backtrack limit every preg_*() call that has to work hard returns null.
		$old = ini_set( 'pcre.backtrack_limit', '20' );
		try {
			$html = $this->page( str_repeat( '<a href="x">link</a> ', 50 ) );
			$out  = SLC_Cache::optimize_html( $html );
		} finally {
			ini_set( 'pcre.backtrack_limit', $old );
		}
		$this->assertIsString( $out );
		$this->assertGreaterThanOrEqual( 255, strlen( $out ) );
		$this->assertNotFalse( stripos( $out, '</html>' ) );
	}

	public function test_the_real_optimizer_result_is_a_whole_page_with_the_default_settings() {
		$out = SLC_Cache::optimize_html( $this->page() );
		$this->assertNotFalse( stripos( $out, '</html>' ) );
		$this->assertStringContainsString( '<h1>', $out );
	}

	/* ---------------------------------------------------------------- the output-buffer callback */

	public function test_buffer_callback_returns_a_short_response_unchanged() {
		$this->assertSame( 'tiny', SLC_Cache::buffer_callback( 'tiny' ) );
	}

	public function test_buffer_callback_returns_a_non_html_response_unchanged() {
		$json = json_encode( array( 'items' => array_fill( 0, 60, 'value' ) ) );
		$this->assertSame( $json, SLC_Cache::buffer_callback( $json ) );
	}

	public function test_buffer_callback_hands_the_page_back_even_if_handling_it_throws() {
		// An exception thrown inside an output-buffer callback is fatal and the whole page is lost.
		$GLOBALS['slc_throw_in_build'] = true;
		$html                          = $this->page();
		$this->assertSame( $html, SLC_Cache::buffer_callback( $html ) );
	}

	public function test_buffer_callback_lets_go_of_the_build_lock_when_it_throws() {
		$GLOBALS['slc_throw_in_build'] = true;
		SLC_Cache::buffer_callback( $this->page() );
		$GLOBALS['slc_throw_in_build'] = false;
		$this->assertSame( 'tiny', SLC_Cache::buffer_callback( 'tiny' ), 'the next call works as usual' );
	}
}
