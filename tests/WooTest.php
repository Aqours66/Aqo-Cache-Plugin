<?php
/**
 * WooCommerce extras, with a stand-in shop.
 */
class WooTest extends SLC_TestCase {

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		$this->woo();
		$this->reset_statics( 'SLC_Purge', array( 'all_pending' => false, 'done' => array(), 'always_done' => false ) );
	}

	private function woo( array $over = array() ) {
		$this->settings( array_merge( array( 'cache_preload' => 0, 'safe_mode' => 0, 'woo_trim_fragments' => 1, 'woo_trim_blog' => 1, 'woo_purge_update' => 1, 'woo_purge_stock_status' => 1, 'woo_purge_stock_qty' => 0, 'woo_purge_settings' => 1 ), $over ) );
	}

	public function test_only_the_switched_on_hooks_are_added() {
		if ( ! class_exists( 'WooCommerce', false ) ) {
			eval( 'class WooCommerce {}' );
		}
		SLC_Woo::hooks();

		$this->assertArrayHasKey( 'woocommerce_update_product', $GLOBALS['slc_hooks'] );
		$this->assertArrayHasKey( 'woocommerce_product_set_stock_status', $GLOBALS['slc_hooks'] );
		$this->assertArrayNotHasKey( 'woocommerce_product_set_stock', $GLOBALS['slc_hooks'] );
	}

	public function test_a_variation_clears_its_parent_product() {
		$this->fake_post( 10, array( 'post_type' => 'product' ) );
		$this->fake_post( 11, array( 'post_type' => 'product_variation', 'post_parent' => 10 ) );
		$product = $this->make_page( 'example.test', '/post-10/', '' );
		$shop    = $this->make_page( 'example.test', '/shop/', '' );
		$other   = $this->make_page( 'example.test', '/about/', '' );

		SLC_Woo::purge_product( 11 );

		$this->assertFileDoesNotExist( $product );
		$this->assertFileDoesNotExist( $shop );
		$this->assertFileExists( $other );
	}

	public function test_bad_product_values_are_ignored() {
		$page = $this->make_page( 'example.test', '/', '' );
		SLC_Woo::purge_product( 0 );
		SLC_Woo::purge_product( 999 );
		SLC_Woo::purge_product_obj( null );
		SLC_Woo::purge_product_obj( new stdClass() );
		$this->assertFileExists( $page );
	}

	public function test_cart_fragments_are_removed_away_from_the_shop_only() {
		foreach ( array( 'is_woocommerce', 'is_cart', 'is_checkout', 'is_account_page' ) as $page ) {
			$GLOBALS['slc_is'] = array( $page => true );
			SLC_Woo::trim_fragments();
			$this->assertSame( array(), $GLOBALS['slc_dequeued'], $page );
		}
		$GLOBALS['slc_is'] = array();
		SLC_Woo::trim_fragments();
		$this->assertSame( array( 'wc-cart-fragments' ), $GLOBALS['slc_dequeued']['script'] );
	}

	public function test_shop_files_are_removed_on_the_blog_only() {
		SLC_Woo::trim_assets();
		$this->assertSame( array(), $GLOBALS['slc_dequeued'], 'an ordinary page keeps them' );

		$GLOBALS['slc_is'] = array( 'is_category' => true );
		SLC_Woo::trim_assets();
		$this->assertContains( 'woocommerce-general', $GLOBALS['slc_dequeued']['style'] );
	}

	public function test_safe_mode_removes_nothing() {
		$this->woo( array( 'safe_mode' => 1 ) );
		$GLOBALS['slc_is'] = array( 'is_home' => true );
		SLC_Woo::trim_assets();
		SLC_Woo::trim_fragments();
		$this->assertSame( array(), $GLOBALS['slc_dequeued'] );
	}
}
