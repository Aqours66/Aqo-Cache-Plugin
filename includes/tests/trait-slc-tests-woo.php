<?php
defined( 'ABSPATH' ) || exit;

/**
 * Test tab, WooCommerce: purging and trimming. Used by SLC_Tests.
 */
trait SLC_Tests_Woo {

	/** Deletes the temporary product of the WooCommerce purge test. Also runs when PHP stops half way. */
	public static function delete_temp_products() {
		$ids = get_posts( array( 'post_type' => 'product', 'post_status' => 'any', 'meta_key' => self::TEMP_META, 'numberposts' => 20, 'fields' => 'ids', 'suppress_filters' => true ) );
		foreach ( $ids as $id ) {
			SLC_Purge::forget_done( $id );
			wp_delete_post( $id, true );
		}
	}

	private static function woo_purge_changes() {
		if ( ! SLC_Woo::active() || ! class_exists( 'WC_Product_Simple' ) || ! function_exists( 'wc_get_product' ) ) {
			return array( 'skip', 'WooCommerce is not active.' );
		}
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		$steps = array(
			'price'  => array( 'a price change', 'woo_purge_update', 'woocommerce_update_product' ),
			'qty'    => array( 'a stock number change (a sale)', 'woo_purge_stock_qty', 'woocommerce_product_set_stock' ),
			'status' => array( 'stock running out', 'woo_purge_stock_status', 'woocommerce_product_set_stock_status' ),
		);
		$active = array();
		foreach ( $steps as $k => $s ) {
			if ( SLC_Settings::get( $s[1] ) ) {
				$active[] = $k;
			}
		}
		if ( ! $active ) {
			return array( 'skip', 'All three "Refresh pages when ..." switches for products are off.' );
		}
		self::delete_temp_products();
		register_shutdown_function( array( __CLASS__, 'delete_temp_products' ) );

		$product = new WC_Product_Simple();
		$product->set_name( 'Speedlane purge test ' . wp_rand( 100000, 999999 ) );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'hidden' );
		$product->set_regular_price( '7.77' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->add_meta_data( self::TEMP_META, 1, true );
		$id = $product->save();
		if ( ! $id ) {
			return array( 'warn', 'The temporary product could not be created.' );
		}
		$url   = get_permalink( $id );
		$file  = SLC_Cache::file_for_url( $url );
		$proof = array( 'Temporary hidden product: ' . $url );
		// The hooks are taken apart one by one, so each switch is judged on its own.
		$hooks   = array(
			'woocommerce_update_product'          => array( 'SLC_Woo', 'purge_product' ),
			'woocommerce_product_set_stock'       => array( 'SLC_Woo', 'purge_product_obj' ),
			'woocommerce_product_set_stock_status' => array( 'SLC_Woo', 'purge_product' ),
		);
		$removed = array();
		try {
			if ( ! $file ) {
				return array( 'skip', 'Addresses like ' . $url . ' are never cached (plain permalinks).' );
			}
			$results = array();
			foreach ( $steps as $k => $s ) {
				if ( ! in_array( $k, $active, true ) ) {
					$proof[] = ucfirst( $s[0] ) . ': switch is off, not tested.';
					continue;
				}
				if ( false === has_action( $s[2], $hooks[ $s[2] ] ) ) {
					$proof[] = ucfirst( $s[0] ) . ': the switch is on but its hook is not connected.';
					$results[] = array( 'fail', ucfirst( $s[0] ) . ' is not connected to the purge although the switch is on.' );
					continue;
				}
				// A cached copy to clear.
				self::visit( $url );
				$hit = self::visit( $url );
				clearstatcache( true, $file );
				if ( isset( $hit['error'] ) || ! is_file( $file ) ) {
					return array( 'warn', 'The temporary product page was not saved by the cache, so there is nothing to clear. Run the Page cache test.', $proof );
				}
				// Only this step's hook may act.
				foreach ( $hooks as $name => $cb ) {
					if ( $name !== $s[2] && false !== has_action( $name, $cb ) ) {
						$prio = has_action( $name, $cb );
						remove_action( $name, $cb, $prio );
						$removed[] = array( $name, $cb, $prio );
					}
				}
				sleep( 1 ); // File times are whole seconds.
				$t = time();
				SLC_Purge::forget_done( $id );
				$p = wc_get_product( $id );
				if ( 'price' === $k ) {
					$p->set_regular_price( '8.88' );
				} elseif ( 'qty' === $k ) {
					$p->set_stock_quantity( 5 );
				} else {
					$p->set_stock_quantity( 0 );
				}
				$p->save();
				$state   = self::copy_state( $file, $t );
				$proof[] = ucfirst( $s[0] ) . ': saved copy afterwards: ' . ( 'old' === $state ? 'still the old one' : $state );
				$results[] = 'old' === $state ? array( 'fail', ucfirst( $s[0] ) . ' did not clear the product page.' ) : array( 'pass', '' );
				foreach ( array_reverse( $removed ) as $r ) {
					add_action( $r[0], $r[1], $r[2] );
				}
				$removed = array();
			}
			$bad = array();
			foreach ( $results as $r ) {
				if ( 'fail' === $r[0] ) {
					$bad[] = $r[1];
				}
			}
			if ( $bad ) {
				return array( 'fail', implode( ' ', $bad ), $proof );
			}
			return array( 'pass', 'Each switched-on change (' . implode( ', ', array_map( function ( $k ) use ( $steps ) {
				return $steps[ $k ][0];
			}, $active ) ) . ') cleared the saved copy of the product page.', $proof );
		} finally {
			foreach ( array_reverse( $removed ) as $r ) {
				add_action( $r[0], $r[1], $r[2] );
			}
			self::delete_temp_products();
			if ( $file ) {
				self::drop_test_page( $file );
			}
		}
	}

	private static function woo_trim() {
		if ( ! SLC_Woo::active() ) {
			return array( 'skip', 'WooCommerce is not active.' );
		}
		$blog_on = (bool) SLC_Settings::get( 'woo_trim_blog' );
		$frag_on = (bool) SLC_Settings::get( 'woo_trim_fragments' );
		if ( ! $blog_on && ! $frag_on ) {
			return array( 'skip', 'Both trimming switches (WooCommerce files on blog pages, mini-cart refresh outside the shop) are off.' );
		}
		if ( SLC_Settings::get( 'safe_mode' ) ) {
			return array( 'skip', 'Safe mode is on, so nothing is trimmed.' );
		}
		$frag = '#wc-cart-fragments|cart-fragments(?:\.min)?\.js#i';
		$blog = '#\bid\s*=\s*["\'](?:woocommerce-(?:general|layout|smallscreen)-css|wc-add-to-cart-js|woocommerce-js|jquery-blockui-js)|assets/css/woocommerce(?:-layout|-smallscreen)?(?:\.min)?\.css|assets/js/frontend/(?:add-to-cart|woocommerce)(?:\.min)?\.js#i';
		// A page and the same page with Speedlane off: the difference is the trimming.
		$pair = function ( $url ) {
			$a = self::visit( $url );
			$b = self::visit( add_query_arg( 'noslc', '1', $url ) );
			return ( isset( $a['error'] ) || isset( $b['error'] ) || 200 !== $a['code'] || 200 !== $b['code'] ) ? null : array( $a['body'], $b['body'] );
		};
		$proof = array();
		$parts = array();

		if ( $blog_on ) {
			$posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'suppress_filters' => true ) );
			if ( ! $posts ) {
				$parts[] = array( 'warn', 'There is no published blog post to look at.' );
			} else {
				$url = get_permalink( (int) $posts[0] );
				$two = $pair( $url );
				if ( ! $two ) {
					$parts[] = array( 'warn', 'The blog post could not be requested.' );
				} else {
					$native  = preg_match_all( $blog, $two[1] );
					$trimmed = preg_match_all( $blog, $two[0] );
					$proof[] = 'Blog post ' . $url . ': WooCommerce style / script tags with Speedlane off: ' . $native . ', with Speedlane: ' . $trimmed;
					if ( ! $native ) {
						$parts[] = array( 'warn', 'WooCommerce adds nothing to this blog post anyway (the theme or another plugin already removed it), so there was nothing to trim.' );
					} elseif ( $trimmed ) {
						$parts[] = array( 'fail', 'WooCommerce files are still on the blog post (' . $trimmed . ' of ' . $native . '). Clear the cache if you switched the option on recently.' );
					} else {
						$parts[] = array( 'pass', 'The ' . $native . ' WooCommerce style / script tag(s) are gone from the blog post.' );
					}
				}
			}
		} else {
			$proof[] = 'Blog trimming: switch is off, not tested.';
		}

		if ( $frag_on ) {
			$skip  = array();
			foreach ( array( 'cart', 'checkout', 'myaccount', 'shop', 'terms' ) as $pg ) {
				$skip[] = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( $pg ) : 0;
			}
			$pages = get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'exclude' => array_filter( $skip ), 'suppress_filters' => true ) );
			$url   = $pages ? get_permalink( (int) $pages[0] ) : home_url( '/' );
			$two   = $pair( $url );
			$shop  = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : '';
			if ( ! $two ) {
				$parts[] = array( 'warn', 'A page outside the shop could not be requested.' );
			} else {
				$native  = (bool) preg_match( $frag, $two[1] );
				$trimmed = (bool) preg_match( $frag, $two[0] );
				$proof[] = 'Page outside the shop ' . $url . ': mini-cart refresh script with Speedlane off: ' . ( $native ? 'yes' : 'no' ) . ', with Speedlane: ' . ( $trimmed ? 'yes' : 'no' );
				$shop2   = $shop ? $pair( $shop ) : null;
				$keeps   = $shop2 ? ( (bool) preg_match( $frag, $shop2[1] ) ? (bool) preg_match( $frag, $shop2[0] ) : null ) : null;
				$proof[] = 'Shop page ' . ( $shop ? $shop : '(none)' ) . ': the script is kept there: ' . ( null === $keeps ? 'not known (WooCommerce does not add it there either)' : ( $keeps ? 'yes' : 'no' ) );
				if ( ! $native ) {
					$parts[] = array( 'warn', 'The mini-cart refresh script is not added to a page outside the shop anyway, so there was nothing to stop.' );
				} elseif ( $trimmed ) {
					$parts[] = array( 'fail', 'The mini-cart refresh script is still on a page outside the shop.' );
				} elseif ( false === $keeps ) {
					$parts[] = array( 'fail', 'The mini-cart refresh script was removed from the shop page too, where the cart needs it.' );
				} else {
					$parts[] = array( 'pass', 'The mini-cart refresh script is removed outside the shop' . ( $keeps ? ' and kept on the shop page.' : '.' ) );
				}
			}
		} else {
			$proof[] = 'Mini-cart trimming: switch is off, not tested.';
		}
		$text = array();
		foreach ( $parts as $p ) {
			$text[] = $p[1];
		}
		return array( self::worst_state( $parts ), implode( ' ', $text ), $proof );
	}
}
