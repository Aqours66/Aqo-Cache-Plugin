<?php
/**
 * Defer JavaScript must not defer a file that an immediately loading script needs.
 */
if ( ! function_exists( 'wp_scripts' ) ) {
	function wp_scripts() {
		return (object) array( 'registered' => $GLOBALS['slc_registered_scripts'] ?? array() );
	}
}

class DeferDependencyTest extends SLC_TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['slc_registered_scripts'] );
		SLC_Settings::override( array() );
		parent::tearDown();
	}

	private function build( array $extra = array() ) {
		$GLOBALS['slc_registered_scripts'] = array();
		foreach ( array( 'base' => array(), 'wp-hooks' => array( 'base' ), 'wp-i18n' => array( 'wp-hooks' ), 'other' => array() ) as $handle => $deps ) {
			$GLOBALS['slc_registered_scripts'][ $handle ] = (object) array( 'deps' => $deps );
		}
		$off = array();
		foreach ( SLC_Settings::schema() as $key => $def ) {
			if ( 'bool' === $def[0] ) {
				$off[ $key ] = 0;
			}
		}
		SLC_Settings::override( array_merge( $off, array( 'defer_js' => 1, 'preconnect_hosts' => '', 'dns_prefetch_hosts' => '' ), $extra ) );

		$html = '<!DOCTYPE html><html><head><title>t</title></head><body>'
			. '<script src="http://example.test/base.js" id="base-js"></script>'
			. '<script src="http://example.test/hooks.js" id="wp-hooks-js"></script>'
			. '<script src="http://example.test/i18n.js" id="wp-i18n-js"></script>'
			. '<script id="wp-i18n-js-after">wp.i18n.setLocaleData({});</script>'
			. '<script src="http://example.test/other.js" id="other-js"></script>'
			. '</body></html>';
		return SLC_Optimizer::process( $html );
	}

	private function is_deferred( $html, $file ) {
		$this->assertSame( 1, preg_match( '#<script\b[^>]*' . preg_quote( $file, '#' ) . '[^>]*>#', $html, $m ), "$file is missing" );
		return false !== strpos( $m[0], ' defer' );
	}

	public function test_dependencies_of_a_script_with_after_code_are_not_deferred() {
		$html = $this->build();

		$this->assertFalse( $this->is_deferred( $html, 'i18n.js' ) );
		$this->assertFalse( $this->is_deferred( $html, 'hooks.js' ) );
		$this->assertFalse( $this->is_deferred( $html, 'base.js' ), 'A dependency of a dependency' );
		$this->assertTrue( $this->is_deferred( $html, 'other.js' ), 'Unrelated scripts are still deferred' );
	}

	public function test_dependencies_of_an_excluded_script_are_not_deferred() {
		$GLOBALS['slc_registered_scripts'] = array();
		$html                              = $this->build( array( 'defer_exclude' => 'hooks.js' ) );

		$this->assertFalse( $this->is_deferred( $html, 'base.js' ) );
	}
}
