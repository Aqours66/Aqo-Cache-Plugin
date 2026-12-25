<?php
/**
 * The nonce script is told where the codes are, so it changes nothing else.
 */
class NonceTest extends SLC_TestCase {

	public function test_snippet_lists_only_the_places_that_hold_a_code() {
		SLC_Nonce::record( 0, 'add-to-cart' );
		$html = '<form data-settings=\'{"a":">","n":"test-nonce"}\'><input type="hidden" value="test-nonce" name="_n"></form>'
			. '<a href="/?_wpnonce=test-nonce" class="x">go</a>'
			. '<script>var shop_params = {"nonce":"test-nonce"};</script>'
			. '<script>window["quoted"] = "test-nonce"; window.dotted = 1;</script>'
			. '<script>var unrelated = {"a":1};</script>';

		$out = SLC_Nonce::snippet( $html );
		$this->assertSame( 1, preg_match( '/\)\((\{.*\})\);<\/script>$/', $out, $m ) );
		$data = json_decode( $m[1], true );

		$this->assertEqualsCanonicalizing( array( 'data-settings', 'value', 'href' ), $data['s'] );
		$this->assertEqualsCanonicalizing( array( 'shop_params', 'quoted', 'dotted' ), $data['g'] );
	}
}
