<?php
/**
 * Part of SLC_Admin: form handlers: saving, clearing, preload, safe mode and page switches.
 * Moved out of class-slc-admin.php in 1.52.2 without any change to the code.
 */
defined( 'ABSPATH' ) || exit;

trait SLC_Admin_Actions {

	public static function handle_save() {
		self::guard( 'slc_save' );
		$tab = isset( $_POST['slc_tab'] ) ? sanitize_key( wp_unslash( $_POST['slc_tab'] ) ) : '';
		SLC_Settings::update_tab( $tab, wp_unslash( $_POST ) );
		SLC_Htaccess::write();
		SLC_Cache::clear_pages();
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::start();
		}
		self::back( 'saved', $tab );
	}

	public static function handle_clear_all() {
		self::guard( 'slc_clear_all' );
		$oc = SLC_ObjectCache::flush(); // Before the pages are built again, so they are built from fresh data.
		SLC_Cache::clear_all();
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::start();
		}
		self::back( 'flushed' === $oc ? 'cleared_oc' : ( 'failed' === $oc ? 'cleared_oc_failed' : 'cleared' ), 'dashboard', true );
	}

	public static function handle_usage_refresh() {
		self::guard( 'slc_usage_refresh' );
		SLC_Usage::measure( true );
		self::back( 'usage_refreshed', 'dashboard', true );
	}

	public static function handle_clear_pages() {
		self::guard( 'slc_clear_pages' );
		$rolling = SLC_Purge::stagger_enabled();
		if ( $rolling ) {
			SLC_Refresh::start( null, 0, true );
		} else {
			SLC_Cache::clear_pages();
		}
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::start();
		}
		self::back( $rolling ? 'pages_rolling' : 'pages_cleared', 'dashboard', true );
	}

	public static function handle_clear_min() {
		self::guard( 'slc_clear_min' );
		SLC_Cache::clear_min();
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::start();
		}
		self::back( 'min_cleared', 'dashboard', true );
	}

	public static function handle_reset_url_stats() {
		self::guard( 'slc_reset_url_stats' );
		SLC_URL_Stats::reset();
		self::back( 'url_stats_reset' );
	}

	public static function handle_clear_url() {
		self::guard( 'slc_clear_url' );
		$url  = isset( $_GET['url'] ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : '';
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( $url && $host && strtolower( $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			SLC_Cache::delete_url( $url );
		}
		self::back( 'page_cleared', 'dashboard', true );
	}

	/** Delete this page's cached copies and build the page again now (admin bar, front end). */
	public static function handle_refresh_url() {
		self::guard( 'slc_refresh_url' );
		$url  = isset( $_GET['url'] ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : '';
		$warm = $url ? SLC_Preload::warmable( $url ) : false; // Same host, no query string, not on the exclude list.
		if ( ! $warm || ! SLC_Settings::get( 'cache_enabled' ) ) {
			self::back( 'page_not_cacheable', 'dashboard', true );
		}
		self::back( SLC_Cache::rebuild_url( $warm ) ? 'page_refreshed' : 'page_refresh_failed', 'dashboard', true );
	}

	/** One-click "turn this optimization off (or back on) for this page" from the admin bar. */
	public static function handle_page_switch() {
		self::guard( 'slc_page_switch' );
		$feature  = isset( $_GET['feature'] ) ? sanitize_key( wp_unslash( $_GET['feature'] ) ) : '';
		$off      = ! empty( $_GET['off'] );
		$post_id  = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		$url      = isset( $_GET['url'] ) ? esc_url_raw( wp_unslash( $_GET['url'] ) ) : '';
		$features = SLC_Page_Exclude::features();
		if ( 'all' === $feature ) {
			$keys = $off ? SLC_Page_Exclude::active_features() : array_keys( $features );
		} else {
			$keys = isset( $features[ $feature ] ) ? array( $feature ) : array();
		}

		$link = '';
		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( $post && 'publish' === $post->post_status && current_user_can( 'edit_post', $post_id ) ) {
				$link = (string) get_permalink( $post );
			}
		}
		if ( '' === $link && $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( $host && in_array( $host, SLC_Cache::allowed_hosts(), true ) ) {
				$link    = $url;
				$post_id = 0;
			}
		}
		$key = '' !== $link ? SLC_Guard::key( $link ) : '';
		if ( '' === $key || ! $keys ) {
			self::back( 'page_switch_failed', 'dashboard', true );
		}

		foreach ( $keys as $k ) {
			if ( $post_id ) {
				SLC_Page_Exclude::set_skip( $post_id, $k, $off );
			} else {
				SLC_Guard::set_manual( $key, $k, $off );
			}
		}
		if ( ! $off ) {
			// Takes the safety net's step for these features back too.
			if ( 'all' === $feature ) {
				SLC_Guard::reset( $key );
			} else {
				SLC_Guard::reset( $key, $feature );
			}
		}
		SLC_Debug::log( 'purge', 'page switch ' . ( $off ? 'OFF' : 'ON' ) . ' ' . $feature . ' for ' . $key );
		SLC_Guard::rebuild( $key );

		$msg = $off ? 'page_switched_off' : 'page_switched_on';
		if ( ! $off && $post_id && array_intersect( $keys, SLC_Page_Exclude::skipped( $post_id ) ) ) {
			$msg = 'page_switch_elementor';
		}
		self::back( $msg, 'dashboard', true );
	}

	/** Overview: give a page's optimizations back (the safety net's steps, its alert and its mute). */
	public static function handle_guard_reset() {
		self::guard( 'slc_guard_reset' );
		$key = isset( $_GET['key'] ) ? SLC_Guard::key( sanitize_text_field( wp_unslash( $_GET['key'] ) ) ) : '';
		if ( '' === $key ) {
			self::back( 'page_switch_failed', 'dashboard' );
		}
		SLC_Guard::reset( $key );
		SLC_Guard::event( 'reset', $key, 'Turned back on by an administrator.' );
		SLC_Guard::rebuild( $key );
		self::back( 'guard_reset', 'dashboard' );
	}

	/* ------------------------------------------------------------------
	 * "Clear cache" link in the post and page lists
	 * ------------------------------------------------------------------ */

	public static function handle_preload() {
		self::guard( 'slc_preload' );
		SLC_Preload::start();
		self::back( 'preload', 'dashboard' );
	}

	public static function handle_safe_mode() {
		self::guard( 'slc_safe_mode' );
		$on = SLC_Settings::get( 'safe_mode' ) ? 0 : 1;
		SLC_Settings::update_all( array( 'safe_mode' => $on ) );
		SLC_Debug::log( 'purge', 'safe mode ' . ( $on ? 'ON' : 'OFF' ) );
		SLC_Cache::clear_pages();
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::start();
		}
		self::back( $on ? 'safe_on' : 'safe_off', 'dashboard', true );
	}

	/** "Test serving" from the Test tab: the same check as the button on the Images tab. */
	public static function handle_img_serving() {
		self::guard( 'slc_img_serving' );
		$r = SLC_Images::run_serving_test();
		self::back( isset( $r['error'] ) || ! $r['ok'] ? 'img_test_bad' : 'img_tested', 'test' );
	}

	public static function handle_nginx_test() {
		self::guard( 'slc_nginx_test' );
		SLC_Debug::run_test(); // Requests the home page twice and remembers whether the 2nd answer came without PHP.
		self::back( 'nginx_tested', 'nginx' );
	}

	public static function handle_rewrite() {
		self::guard( 'slc_rewrite' );
		SLC_Htaccess::write();
		self::back( 'rewritten', 'dashboard' );
	}

	public static function handle_reset() {
		self::guard( 'slc_reset' );
		SLC_Snapshots::take( __( 'Before resetting to defaults', 'speedlane-cache' ) );
		SLC_Settings::store( SLC_Settings::defaults() ); // Also starts the check of the pages (SLC_Postcheck), like every other save.
		SLC_DBClean::reschedule();
		SLC_Htaccess::write();
		SLC_Cache::clear_pages();
		self::back( 'reset', 'tools' );
	}

	public static function handle_ui_mode() {
		self::guard( 'slc_ui_mode' );
		$mode = isset( $_GET['mode'] ) && 'advanced' === sanitize_key( wp_unslash( $_GET['mode'] ) ) ? 'advanced' : 'simple'; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification
		update_user_meta( get_current_user_id(), 'slc_ui_mode', $mode );
		if ( 'simple' === $mode && in_array( $tab, self::simple_hidden_tabs(), true ) ) {
			$tab = 'dashboard';
		}
		wp_safe_redirect( self::page_url( $tab ) );
		exit;
	}

	public static function handle_next_skip() {
		self::guard( 'slc_next_skip' );
		$id = isset( $_GET['id'] ) ? sanitize_key( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- checked in guard().
		if ( 'reset' === $id ) {
			delete_user_meta( get_current_user_id(), 'slc_next_skipped' );
		} elseif ( '' !== $id ) {
			$list   = self::next_skipped();
			$list[] = $id;
			update_user_meta( get_current_user_id(), 'slc_next_skipped', array_values( array_unique( $list ) ) );
		}
		wp_safe_redirect( self::page_url( 'dashboard' ) );
		exit;
	}
}
