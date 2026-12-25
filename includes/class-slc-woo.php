<?php
defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce extras. Does nothing when WooCommerce is not active.
 */
class SLC_Woo {

	public static function boot() {
		add_action( 'plugins_loaded', array( __CLASS__, 'hooks' ), 30 );
	}

	public static function active() {
		return class_exists( 'WooCommerce' );
	}

	public static function hooks() {
		if ( ! self::active() ) {
			return;
		}
		// Product changes that do not fire save_post (price, sale, stock set by REST, import, cron).
		if ( SLC_Settings::get( 'woo_purge_update' ) ) {
			add_action( 'woocommerce_update_product', array( __CLASS__, 'purge_product' ), 20 );
			add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'purge_product' ), 20 );
		}
		if ( SLC_Settings::get( 'woo_purge_stock_status' ) ) {
			add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'purge_product' ), 20 );
			add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'purge_product' ), 20 );
		}
		if ( SLC_Settings::get( 'woo_purge_stock_qty' ) ) {
			add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'purge_product_obj' ), 20 );
			add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'purge_product_obj' ), 20 );
		}
		if ( SLC_Settings::get( 'woo_purge_settings' ) ) {
			add_action( 'woocommerce_settings_saved', array( 'SLC_Purge', 'queue_purge_all' ) );
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'trim_assets' ), 100 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'trim_fragments' ), 101 );
	}

	/** True on the pages that belong to the shop: shop, products, categories, cart, checkout and the account pages. */
	private static function is_shop_page() {
		return ( function_exists( 'is_woocommerce' ) && is_woocommerce() )
			|| ( function_exists( 'is_cart' ) && is_cart() )
			|| ( function_exists( 'is_checkout' ) && is_checkout() )
			|| ( function_exists( 'is_account_page' ) && is_account_page() );
	}

	/** Remove only the cart fragments script (the AJAX call that refreshes the mini cart) on pages that are not shop pages. */
	public static function trim_fragments() {
		if ( is_admin() || ! SLC_Settings::get( 'woo_trim_fragments' ) || SLC_Settings::get( 'safe_mode' ) || SLC_Cache::is_bypassed() ) {
			return;
		}
		if ( self::is_shop_page() || ! apply_filters( 'slc_woo_trim_fragments', true ) ) {
			return;
		}
		wp_dequeue_script( 'wc-cart-fragments' );
	}

	/** Purge a product (or the parent of a variation) and the pages that list it. */
	public static function purge_product( $id ) {
		$id = (int) $id;
		if ( $id <= 0 ) {
			return;
		}
		$parent = wp_get_post_parent_id( $id );
		if ( $parent && 'product_variation' === get_post_type( $id ) ) {
			$id = (int) $parent;
		}
		SLC_Purge::purge_post( $id );
	}

	public static function purge_product_obj( $product ) {
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			self::purge_product( $product->get_id() );
		}
	}

	/** Remove WooCommerce CSS/JS (incl. cart fragments) on blog posts and blog archives. */
	public static function trim_assets() {
		if ( is_admin() || ! SLC_Settings::get( 'woo_trim_blog' ) || SLC_Settings::get( 'safe_mode' ) || SLC_Cache::is_bypassed() ) {
			return;
		}
		$blog = is_singular( 'post' ) || is_home() || is_category() || is_tag() || is_author() || is_date();
		if ( ! $blog || ! apply_filters( 'slc_woo_trim_assets', true ) ) {
			return;
		}
		foreach ( array( 'woocommerce-general', 'woocommerce-layout', 'woocommerce-smallscreen', 'wc-blocks-style', 'wc-blocks-vendors-style' ) as $handle ) {
			wp_dequeue_style( $handle );
		}
		foreach ( array( 'wc-cart-fragments', 'woocommerce', 'wc-add-to-cart', 'jquery-blockui' ) as $handle ) {
			wp_dequeue_script( $handle );
		}
	}
}
