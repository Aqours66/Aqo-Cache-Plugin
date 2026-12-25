<?php
/**
 * The Test tab's script order check: nothing may run before what it depends on.
 */
require_once dirname( __DIR__ ) . '/includes/class-slc-tests.php';

class ScriptOrderTest extends SLC_TestCase {

	private $deps = array(
		'wp-i18n'  => array( 'wp-hooks' ),
		'wp-hooks' => array(),
		'app'      => array( 'wp-i18n' ),
	);

	private function problems( $html ) {
		$r = SLC_Tests::order_problems( $html, $this->deps );
		return $r[0];
	}

	public function test_deferred_dependency_of_an_immediate_script_is_reported() {
		$html = '<script src="h.js" id="wp-hooks-js" defer></script><script src="i.js" id="wp-i18n-js"></script>';

		$this->assertSame( array( array( 'wp-i18n', 'wp-hooks', 1 ) ), $this->problems( $html ) );
	}

	public function test_inline_after_code_of_a_deferred_file_is_reported() {
		$html = '<script src="a.js" id="app-js" defer></script><script id="app-js-after">x();</script>';

		$this->assertSame( array( array( 'app', 'app', 1 ) ), $this->problems( $html ) );
	}

	public function test_delayed_dependency_and_merged_files_are_understood() {
		$html = '<script type="slc/delay" data-slc-src="h.js" id="wp-hooks-js"></script><script src="c.js" id="slc-combined-js-1" data-slc-ids="wp-i18n app" defer></script>';

		$this->assertSame( array( array( 'wp-i18n', 'wp-hooks', 2 ), array( 'app', 'wp-hooks', 2 ) ), $this->problems( $html ) );
	}

	public function test_correct_order_has_no_problems() {
		$html = '<script src="h.js" id="wp-hooks-js"></script><script src="i.js" id="wp-i18n-js"></script><script id="wp-i18n-js-after">x();</script><script src="a.js" id="app-js" defer></script>';

		$this->assertSame( array(), $this->problems( $html ) );
	}
}
