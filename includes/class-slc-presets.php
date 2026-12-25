<?php
defined( 'ABSPATH' ) || exit;

/**
 * Site-type presets: "what kind of site is this?" in one click.
 *
 * Quick setup picks a LEVEL (Basic, Recommended, Advanced). A preset picks a KIND OF SITE: it starts from
 * the Recommended level and then sets what that kind of site needs (Elementor asset unloading and lazy
 * backgrounds for an Elementor site, shorter page lifetimes and extra never-cache pages for a shop, ...).
 * Only the settings listed here are touched. Never-cache lists are ADDED to, never replaced. Delay JavaScript,
 * Merge files, Critical and Unused CSS, Cloudflare, the CDN and everything else stay as the person set them.
 * The settings it replaces are kept, so "Undo" puts them back.
 */
class SLC_Presets {

	const BACKUP = 'slc_preset_backup';

	private static function elementor_active() {
		return defined( 'ELEMENTOR_VERSION' );
	}

	private static function woo_active() {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * The presets: id => title, badge, for, items, detected, values (settings to set), add (never-cache lines to add).
	 * Built on every call because it depends on what is installed.
	 */
	public static function presets() {
		$rec = SLC_Quick::levels( false ); // The plain Recommended group: each preset adds what its kind of site needs.
		$rec = $rec['recommended']['values'];
		$el  = self::elementor_active();

		$elementor = array(
			'el_assets'          => 1,
			'lazy_bg'            => 1,
			'video_facade'       => 1,
			'map_facade'         => 1,
			'captcha_delay'      => 1,
			'remove_block_css'   => 1,
			'disable_embeds'     => 1,
			'img_webp'           => 1,
			'local_google_fonts' => 1,
			'preload_fonts_auto' => 1,
			'speculation_rules'  => 1,
		);

		$woo = array(
			'cache_lifespan'        => 6,
			'woo_purge_update'      => 1,
			'woo_purge_stock_status' => 1,
			'woo_purge_settings'    => 1,
			'woo_trim_blog'         => 1,
			'img_webp'              => 1,
			'defer_js'              => 0,
			'speculation_rules'     => 0,
			'lazy_render'           => 0,
		);
		if ( $el ) {
			$woo['el_assets']        = 1;
			$woo['remove_block_css'] = 1;
		}

		$blog = array(
			'cache_lifespan'     => 24,
			'defer_js'           => 1,
			'lazy_bg'            => 1,
			'disable_embeds'     => 1,
			'img_webp'           => 1,
			'local_google_fonts' => 1,
			'preload_fonts_auto' => 1,
			'speculation_rules'  => 1,
		);

		return array(
			'elementor'   => array(
				'title'    => __( 'Elementor site', 'speedlane-cache' ),
				'badge'    => __( 'Business or brochure site', 'speedlane-cache' ),
				'detected' => $el,
				'for'      => __( 'For a company, agency or portfolio site built with Elementor: mostly pages, some forms, a map and a few videos.', 'speedlane-cache' ),
				'items'    => array(
					__( 'Everything in Recommended', 'speedlane-cache' ),
					__( 'Leaves out Elementor icon, slider and animation files on pages that do not use them', 'speedlane-cache' ),
					__( 'Loads section background pictures later', 'speedlane-cache' ),
					__( 'Shows Google Maps and videos as a button or picture until clicked', 'speedlane-cache' ),
					__( 'Loads the reCAPTCHA script only when a form is used', 'speedlane-cache' ),
					__( 'Hosts Google Fonts on your site, makes WebP copies, opens the next page almost instantly', 'speedlane-cache' ),
				),
				'values'   => array_merge( $rec, $elementor ),
				'add'      => array(),
				'ask'      => __( 'Apply the Elementor site setup? It changes how Elementor files, maps and forms load, so open your main pages afterwards (menu, forms, sliders, map). The cache is cleared. You can undo it.', 'speedlane-cache' ),
			),
			'woocommerce' => array(
				'title'    => __( 'WooCommerce shop', 'speedlane-cache' ),
				'badge'    => __( 'Prices and stock stay correct', 'speedlane-cache' ),
				'detected' => self::woo_active(),
				'for'      => __( 'For an online shop. Careful with anything that touches the cart or checkout, and keeps prices and stock fresh.', 'speedlane-cache' ),
				'items'    => array(
					__( 'Everything in Recommended', 'speedlane-cache' ),
					__( 'Saved pages are renewed every 6 hours, and when a product, its stock status or the shop settings change', 'speedlane-cache' ),
					__( 'Never saves the cart, checkout, account, wishlist and compare pages', 'speedlane-cache' ),
					__( 'Keeps WooCommerce files off blog and other non-shop pages', 'speedlane-cache' ),
					__( 'Leaves scripts alone (no deferring) and does not prepare next pages in advance, so the cart and checkout are not disturbed', 'speedlane-cache' ),
					__( 'Makes WebP copies of your product pictures', 'speedlane-cache' ),
				),
				'values'   => array_merge( $rec, $woo ),
				'add'      => array(
					'cache_exclude_urls'    => array( '/cart/', '/checkout/', '/my-account/', '/wishlist/', '/compare/' ),
					'cache_exclude_cookies' => array( 'woocommerce_cart_hash' ),
				),
				'ask'      => __( 'Apply the WooCommerce shop setup? Your current optimization settings are replaced, cart and account pages are added to the never-cache list, and the cache is cleared. Test adding a product to the cart afterwards. You can undo it.', 'speedlane-cache' ),
			),
			'blog'        => array(
				'title'    => __( 'Blog or news site', 'speedlane-cache' ),
				'badge'    => __( 'Mostly reading', 'speedlane-cache' ),
				'detected' => false,
				'for'      => __( 'For a site that is mainly articles. Pages change rarely, so they are kept longer and more is loaded later.', 'speedlane-cache' ),
				'items'    => array(
					__( 'Everything in Recommended', 'speedlane-cache' ),
					__( 'Saved pages are kept for a day', 'speedlane-cache' ),
					__( 'Loads scripts after the page (defer JavaScript)', 'speedlane-cache' ),
					__( 'Loads background pictures later and removes the embed script', 'speedlane-cache' ),
					__( 'Hosts Google Fonts on your site, makes WebP copies, opens the next page almost instantly', 'speedlane-cache' ),
				),
				'values'   => array_merge( $rec, $blog ),
				'add'      => array(),
				'ask'      => __( 'Apply the Blog or news setup? It changes how scripts and images load, so open a few articles afterwards. The cache is cleared. You can undo it.', 'speedlane-cache' ),
			),
		);
	}

	/** The setting values a preset would write, with its never-cache lines merged into what is saved now. */
	private static function target( array $preset, array $all ) {
		$out = $preset['values'];
		foreach ( $preset['add'] as $key => $lines ) {
			$have = array();
			foreach ( preg_split( '/\R/', isset( $all[ $key ] ) ? (string) $all[ $key ] : '' ) as $l ) {
				$l = trim( $l );
				if ( '' !== $l ) {
					$have[] = $l;
				}
			}
			foreach ( $lines as $l ) {
				if ( ! in_array( $l, $have, true ) ) {
					$have[] = $l;
				}
			}
			$out[ $key ] = implode( "\n", $have );
		}
		return $out;
	}

	/** The id of the preset the settings match right now, or ''. */
	public static function current() {
		$all = SLC_Settings::all();
		foreach ( self::presets() as $id => $p ) {
			foreach ( self::target( $p, $all ) as $key => $value ) {
				if ( ! array_key_exists( $key, $all ) || (string) $all[ $key ] !== (string) $value ) {
					continue 2;
				}
			}
			return $id;
		}
		return '';
	}

	public static function backup() {
		$b = get_option( self::BACKUP );
		return is_array( $b ) && ! empty( $b['values'] ) && is_array( $b['values'] ) ? $b : array();
	}

	public static function apply( $id ) {
		$presets = self::presets();
		if ( ! isset( $presets[ $id ] ) ) {
			return false;
		}
		if ( self::current() === $id ) {
			return true; // Already in use: nothing to change, and the saved "before" settings stay the real ones.
		}
		$all    = SLC_Settings::all();
		$target = self::target( $presets[ $id ], $all );
		$before = array();
		foreach ( array_keys( $target ) as $key ) {
			$before[ $key ] = isset( $all[ $key ] ) ? $all[ $key ] : '';
		}
		update_option(
			self::BACKUP,
			array(
				'values' => $before,
				'preset' => $id,
				'time'   => time(),
			),
			false
		);
		SLC_Settings::update_all( $target );
		SLC_Quick::after_change();
		return true;
	}

	public static function undo() {
		$b = self::backup();
		if ( ! $b ) {
			return false;
		}
		SLC_Settings::update_all( $b['values'] );
		delete_option( self::BACKUP );
		SLC_Quick::after_change();
		return true;
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( $action );
	}

	public static function handle_apply() {
		self::guard( 'slc_preset_apply' );
		$id = isset( $_GET['preset'] ) ? sanitize_key( wp_unslash( $_GET['preset'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		$ok = self::apply( $id );
		wp_safe_redirect( SLC_Admin::page_url( 'dashboard', array( 'slc_msg' => $ok ? 'preset_applied' : 'preset_bad' ) ) );
		exit;
	}

	public static function handle_undo() {
		self::guard( 'slc_preset_undo' );
		$ok = self::undo();
		wp_safe_redirect( SLC_Admin::page_url( 'dashboard', array( 'slc_msg' => $ok ? 'preset_undone' : 'preset_bad' ) ) );
		exit;
	}
}
