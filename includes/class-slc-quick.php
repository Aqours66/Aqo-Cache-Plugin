<?php
defined( 'ABSPATH' ) || exit;

/**
 * Quick setup: three ready-made groups of settings (Basic, Recommended, Advanced), one click each,
 * with an undo. The groups adapt to the site: an Elementor site also gets Elementor's asset loading handled, and a
 * WooCommerce shop keeps prices and stock fresh and never gets the settings that can disturb the cart and checkout. Only the settings listed in levels() are changed. Everything else (never-cache
 * lists, Cloudflare, CDN, Delay JavaScript, Merge files, Critical and Unused CSS ...) stays as it is.
 */
class SLC_Quick {

	const BACKUP = 'slc_quick_backup';

	/** What Quick setup adapts to: which of the plugins it knows are active. */
	public static function site() {
		return array(
			'elementor'   => defined( 'ELEMENTOR_VERSION' ),
			'woocommerce' => class_exists( 'WooCommerce' ),
		);
	}

	/**
	 * The groups. Each level lists every setting Quick setup manages, so choosing one always gives the same result.
	 * $site_aware false gives the plain groups without the Elementor / WooCommerce additions (the site-type presets
	 * build on those).
	 */
	public static function levels( $site_aware = true ) {
		static $cache = array();
		$ck = $site_aware ? 'site' : 'plain';
		if ( isset( $cache[ $ck ] ) ) {
			return $cache[ $ck ];
		}
		$site = self::site();
		$el   = $site_aware && $site['elementor'];
		$woo  = $site_aware && $site['woocommerce'];

		$basic = array(
			'cache_enabled'      => 1,
			'cache_lock'         => 1,
			'cache_preload'      => 1,
			'preload_sitemap'    => 1,
			'browser_cache'      => 1,
			'gzip'               => 1,
			'precompress'        => 1,
			'guard_enabled'      => 1,
			'guard_auto'         => 0,
			'lazy_images'        => 1,
			'lazy_iframes'       => 1,
			'lcp_preload'        => 1,
			// Off at this level.
			'minify_css'         => 0,
			'minify_js'          => 0,
			'minify_html'        => 0,
			'img_dimensions'     => 0,
			'font_display'       => 0,
			'disable_emojis'     => 0,
			'defer_js'           => 0,
			'lazy_bg'            => 0,
			'lazy_render'        => 0,
			'video_facade'       => 0,
			'img_webp'           => 0,
			'local_google_fonts' => 0,
			'preload_fonts_auto' => 0,
			'speculation_rules'  => 0,
		);

		$rec_plus = array(
			'minify_css'     => 1,
			'minify_js'      => 1,
			'minify_html'    => 1,
			'img_dimensions' => 1,
			'font_display'   => 1,
			'disable_emojis' => 1,
		);
		$adv_plus = array(
			'defer_js'           => 1,
			'lazy_bg'            => 1,
			'lazy_render'        => 1,
			'video_facade'       => 1,
			'img_webp'           => 1,
			'local_google_fonts' => 1,
			'preload_fonts_auto' => 1,
			'speculation_rules'  => 1,
		);

		$items_basic = array(
			__( 'Saves a ready-made copy of every page', 'speedlane-cache' ),
			__( 'Prepares your pages in advance, including the ones in your sitemap', 'speedlane-cache' ),
			__( 'Compresses pages and lets browsers remember files', 'speedlane-cache' ),
			__( 'Loads images and videos only when needed', 'speedlane-cache' ),
			__( 'Safety net on: warns you when an optimization seems to break a page', 'speedlane-cache' ),
		);
		$items_rec   = array(
			__( 'Everything in Basic', 'speedlane-cache' ),
			__( 'Makes CSS, JavaScript and HTML files smaller (minify)', 'speedlane-cache' ),
			__( 'Adds missing image sizes, so the page does not jump while loading', 'speedlane-cache' ),
			__( 'Shows text right away while fonts load', 'speedlane-cache' ),
			__( 'Removes the WordPress emoji script', 'speedlane-cache' ),
		);
		$items_adv   = array(
			__( 'Everything in Recommended', 'speedlane-cache' ),
			__( 'Loads scripts after the page (defer JavaScript)', 'speedlane-cache' ),
			__( 'Loads CSS background images and lower sections later', 'speedlane-cache' ),
			__( 'Shows YouTube and Vimeo as a picture until clicked', 'speedlane-cache' ),
			__( 'Makes smaller WebP copies of your images', 'speedlane-cache' ),
			__( 'Hosts Google Fonts on your own site and loads the main fonts early', 'speedlane-cache' ),
			__( 'Opens the next page almost instantly in Chrome and Edge', 'speedlane-cache' ),
		);
		$adjusted    = array();
		$rec_site    = array();
		$adv_site    = array();

		if ( $el ) {
			$adjusted[]  = 'Elementor';
			$basic      += array( 'el_assets' => 0, 'captcha_delay' => 0, 'map_facade' => 0 );
			$rec_site   += array( 'el_assets' => 1, 'captcha_delay' => 1 );
			$adv_site   += array( 'el_assets' => 1, 'captcha_delay' => 1, 'map_facade' => 1 );
			$items_rec[] = __( 'Elementor: leaves out icon, slider and animation files on pages that do not use them', 'speedlane-cache' );
			$items_rec[] = __( 'Elementor: loads the reCAPTCHA script only when a form is used', 'speedlane-cache' );
			$items_adv[] = __( 'Elementor: shows Google Maps as a button until clicked', 'speedlane-cache' );
		}
		if ( $woo ) {
			$adjusted[]  = 'WooCommerce';
			// Protective, so they are on at every level: fresher pages, and a purge when a product, its stock status or the shop settings change.
			$basic      += array(
				'cache_lifespan'         => 6,
				'woo_purge_update'       => 1,
				'woo_purge_stock_status' => 1,
				'woo_purge_settings'     => 1,
				'woo_trim_blog'          => 0,
			);
			$rec_site   += array( 'woo_trim_blog' => 1 );
			// The settings that can disturb the cart and the checkout stay off, even at Advanced.
			$adv_site   += array( 'woo_trim_blog' => 1, 'defer_js' => 0, 'lazy_render' => 0, 'speculation_rules' => 0 );
			$items_basic[] = __( 'Shop: saved pages are renewed every 6 hours and when a product, its stock status or the shop settings change', 'speedlane-cache' );
			$items_rec[]   = __( 'Shop: keeps WooCommerce files off blog and other non-shop pages', 'speedlane-cache' );
			$items_adv[]   = __( 'Shop: still leaves scripts alone and does not prepare next pages in advance, so the cart and checkout are not disturbed', 'speedlane-cache' );
		}

		$recommended = array_merge( $basic, $rec_plus, $rec_site );
		$advanced    = array_merge( $recommended, $adv_plus, $adv_site );

		$levels = array(
			'basic'       => array(
				'title'    => __( 'Basic', 'speedlane-cache' ),
				'badge'    => __( 'Safest', 'speedlane-cache' ),
				'for'      => __( 'Start here if you just want it to work. Your pages are saved and served fast, and your CSS, JavaScript and HTML are left exactly as they are.', 'speedlane-cache' ),
				'items'    => $items_basic,
				'adjusted' => $adjusted,
				'values'   => $basic,
			),
			'recommended' => array(
				'title'    => __( 'Recommended', 'speedlane-cache' ),
				'badge'    => __( 'Best for most sites', 'speedlane-cache' ),
				'for'      => __( 'Everything in Basic, plus smaller files and a steadier page while it loads. Very rarely causes a problem.', 'speedlane-cache' ),
				'items'    => $items_rec,
				'adjusted' => $adjusted,
				'values'   => $recommended,
			),
			'advanced'    => array(
				'title'    => __( 'Advanced', 'speedlane-cache' ),
				'badge'    => __( 'Check your site after', 'speedlane-cache' ),
				'for'      => __( 'The fastest setup. It changes more of how pages load, so open your main pages afterwards (menu, forms, sliders, checkout) to check they work.', 'speedlane-cache' ),
				'items'    => $items_adv,
				'adjusted' => $adjusted,
				'values'   => $advanced,
			),
		);
		$cache[ $ck ] = $levels;
		return $levels;
	}

	/** Names of every setting Quick setup manages. */
	public static function managed_keys() {
		$levels = self::levels();
		return array_keys( $levels['advanced']['values'] );
	}

	/** basic | recommended | advanced when the settings match a level exactly, otherwise custom. */
	public static function current_level() {
		$all = SLC_Settings::all();
		foreach ( self::levels() as $id => $level ) {
			foreach ( $level['values'] as $key => $value ) {
				if ( ! isset( $all[ $key ] ) || (int) $all[ $key ] !== (int) $value ) {
					continue 2;
				}
			}
			return $id;
		}
		return 'custom';
	}

	/** The saved copy of the settings from before the last Quick setup, or an empty array. */
	public static function backup() {
		$b = get_option( self::BACKUP );
		return is_array( $b ) && ! empty( $b['values'] ) && is_array( $b['values'] ) ? $b : array();
	}

	/** Apply a level. Keeps the settings it replaces so they can be put back. */
	public static function apply( $id ) {
		$levels = self::levels();
		if ( ! isset( $levels[ $id ] ) ) {
			return false;
		}
		$all    = SLC_Settings::all();
		$before = array();
		foreach ( self::managed_keys() as $key ) {
			$before[ $key ] = isset( $all[ $key ] ) ? (int) $all[ $key ] : 0;
		}
		update_option(
			self::BACKUP,
			array(
				'values' => $before,
				'level'  => self::current_level(),
				'time'   => time(),
			),
			false
		);
		SLC_Settings::update_all( $levels[ $id ]['values'] );
		self::after_change();
		return true;
	}

	/** Put back the settings from before the last Quick setup. */
	public static function undo() {
		$b = self::backup();
		if ( ! $b ) {
			return false;
		}
		SLC_Settings::update_all( $b['values'] );
		delete_option( self::BACKUP );
		self::after_change();
		return true;
	}

	/** Same follow-up as saving a settings tab. */
	public static function after_change() {
		SLC_Htaccess::write();
		SLC_Cache::clear_pages();
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::start();
		}
	}

	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( $action );
	}

	public static function handle_apply() {
		self::guard( 'slc_quick_apply' );
		$id  = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		$ok  = self::apply( $id );
		wp_safe_redirect( SLC_Admin::page_url( 'dashboard', array( 'slc_msg' => $ok ? 'quick_' . $id : 'quick_bad' ) ) );
		exit;
	}

	public static function handle_undo() {
		self::guard( 'slc_quick_undo' );
		$ok = self::undo();
		wp_safe_redirect( SLC_Admin::page_url( 'dashboard', array( 'slc_msg' => $ok ? 'quick_undone' : 'quick_bad' ) ) );
		exit;
	}
}
