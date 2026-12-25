<?php
/**
 * The Simple view lists (includes/data/simple.php) must only name real settings that really sit on that tab,
 * or a typo would silently hide a setting from beginners.
 */
use PHPUnit\Framework\TestCase;

class SimpleViewDataTest extends TestCase {

	/** tab-fields.php is loaded from inside SLC_Admin and calls this; the text does not matter here. */
	private static function precompress_help() {
		return '';
	}

	private function data( $name ) {
		return include dirname( __DIR__ ) . '/includes/data/' . $name . '.php';
	}

	public function test_every_simple_key_is_a_real_setting_on_its_own_tab() {
		$simple = $this->data( 'simple' );
		$fields = $this->data( 'tab-fields' );
		$schema = SLC_Settings::schema();

		foreach ( $simple as $tab => $keys ) {
			$this->assertArrayHasKey( $tab, $fields, "Simple view names a tab that has no settings: $tab" );
			$on_tab = array();
			foreach ( $fields[ $tab ] as $f ) {
				$on_tab[] = $f[0];
			}
			foreach ( $keys as $key ) {
				$this->assertArrayHasKey( $key, $schema, "Unknown setting in the Simple view: $key" );
				$this->assertContains( $key, $on_tab, "$key is listed for the $tab tab but is not on it" );
			}
		}
	}
}
