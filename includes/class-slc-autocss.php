<?php
defined( 'ABSPATH' ) || exit;

/**
 * Automatic critical CSS and unused CSS.
 *
 * Both need a real browser, and the server has none. So the work is handed out, one page at a time, to the browser
 * of any administrator who has a wp-admin screen open (assets/slc-auto.js). A page is "due" when it has no result,
 * when its result is older than the last theme / plugin / menu / design change, or older than css_auto_days.
 * Visitors are never asked to generate CSS: what a browser sends here ends up inside every page.
 */
class SLC_AutoCss {

	const SINCE = 'slc_css_auto_since'; // Results made before this moment are out of date.
	const FAIL  = 'slc_css_auto_fail';  // md5(url|mode) => array( attempts, time ).
	const LAST  = 'slc_css_auto_last';  // array( time, url, ok, message ).
	const LOCK  = 'slc_css_auto_lock';  // Token of the one tab that is working.
	const URLS  = 'slc_css_auto_urls';
	const TRIES = 3;

	public static function boot() {
		add_action( 'upgrader_process_complete', array( __CLASS__, 'on_upgrade' ), 20, 2 );
		foreach ( array( 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'elementor/core/files/clear_cache' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'mark' ) );
		}
		add_action( 'wp_ajax_slc_css_next', array( __CLASS__, 'ajax_next' ) );
		add_action( 'wp_ajax_slc_css_done', array( __CLASS__, 'ajax_done' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	public static function on_upgrade( $upgrader = null, $extra = array() ) {
		if ( ! isset( $extra['type'] ) || 'translation' !== $extra['type'] ) {
			self::mark();
		}
	}

	public static function mark() {
		update_option( self::SINCE, time(), false );
		delete_option( self::FAIL );
		delete_transient( self::URLS );
	}

	private static function modes() {
		$modes = array();
		if ( SLC_Settings::get( 'critical_css' ) ) {
			$modes[] = 'critical';
		}
		if ( SLC_Settings::get( 'unused_css' ) ) {
			$modes[] = 'unused';
		}
		return $modes;
	}

	public static function active() {
		return SLC_Settings::get( 'css_auto' ) && ! SLC_Settings::get( 'safe_mode' ) && SLC_Settings::get( 'cache_enabled' ) && self::modes();
	}

	/** Home page first, then "Pages to check", then the preload list. Kept short: each page costs a browser some seconds. */
	private static function urls() {
		$urls = get_transient( self::URLS );
		if ( is_array( $urls ) ) {
			return $urls;
		}
		$urls = array( home_url( '/' ) );
		foreach ( SLC_Settings::lines( 'postcheck_urls' ) as $u ) {
			$urls[] = 0 === strpos( $u, '/' ) ? home_url( $u ) : $u;
		}
		$urls = array_merge( $urls, SLC_Preload::build_urls() );
		$urls = array_slice( array_values( array_unique( $urls ) ), 0, max( 1, (int) apply_filters( 'slc_css_auto_pages', 25 ) ) );
		set_transient( self::URLS, $urls, 10 * MINUTE_IN_SECONDS );
		return $urls;
	}

	/** Every (url, mode) still to do, without those that failed too often in the last day. */
	public static function due() {
		$since = (int) get_option( self::SINCE, 0 );
		$days  = (int) SLC_Settings::get( 'css_auto_days' );
		if ( $days > 0 ) {
			$since = max( $since, time() - $days * DAY_IN_SECONDS );
		}
		$index = array( 'critical' => SLC_Critical::index(), 'unused' => SLC_Unused::index() );
		$fail  = (array) get_option( self::FAIL, array() );
		$split = SLC_Cache::mobile_enabled();
		$due   = array();
		foreach ( self::urls() as $url ) {
			$p = SLC_Critical::parse_url( $url );
			if ( is_wp_error( $p ) || SLC_Cache::url_excluded( $p[1] ) ) {
				continue;
			}
			$key = SLC_Critical::key( $p[0], $p[1] );
			foreach ( self::modes() as $mode ) {
				$have = isset( $index[ $mode ][ $key ] ) ? $index[ $mode ][ $key ] : null;
				if ( $have && (int) $have['time'] >= $since && ( 'critical' !== $mode || ! $split || ! empty( $have['split'] ) ) ) {
					continue;
				}
				$f = isset( $fail[ md5( $url . '|' . $mode ) ] ) ? $fail[ md5( $url . '|' . $mode ) ] : null;
				if ( $f && $f[0] >= self::TRIES && $f[1] > time() - DAY_IN_SECONDS ) {
					continue;
				}
				$due[] = array( 'url' => $url, 'mode' => $mode );
			}
		}
		return $due;
	}

	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		check_ajax_referer( 'slc_critical', 'nonce' );
		return isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function ajax_next() {
		$token = self::guard();
		$owner = get_transient( self::LOCK );
		$due   = ( self::active() && ( ! $owner || $owner === $token ) ) ? self::due() : array();
		if ( ! $due ) {
			wp_send_json_success( array( 'job' => null ) );
		}
		set_transient( self::LOCK, $token, 5 * MINUTE_IN_SECONDS );
		$mode              = $due[0]['mode'];
		$job               = $due[0];
		$job['safelist']   = SLC_Settings::lines( $mode . '_safelist' );
		if ( 'unused' === $mode ) {
			$job['safelist'] = array_merge( SLC_Unused::builtin_safelist(), $job['safelist'] );
		}
		wp_send_json_success( array( 'job' => $job ) );
	}

	public static function ajax_done() {
		$token = self::guard();
		if ( get_transient( self::LOCK ) === $token ) {
			delete_transient( self::LOCK );
		}
		// phpcs:disable WordPress.Security.NonceVerification -- checked in guard().
		$url  = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		$msg  = isset( $_POST['error'] ) ? sanitize_text_field( wp_unslash( $_POST['error'] ) ) : '';
		// phpcs:enable
		$fail = (array) get_option( self::FAIL, array() );
		$id   = md5( $url . '|' . $mode );
		if ( '' === $msg ) {
			unset( $fail[ $id ] );
		} else {
			$fail[ $id ] = array( isset( $fail[ $id ] ) && $fail[ $id ][1] > time() - DAY_IN_SECONDS ? $fail[ $id ][0] + 1 : 1, time() );
			SLC_Debug::log( 'critical', 'automatic ' . $mode . ' CSS failed for ' . $url . ': ' . $msg );
		}
		update_option( self::FAIL, $fail, false );
		update_option( self::LAST, array( 'time' => time(), 'url' => $url, 'ok' => '' === $msg, 'message' => $msg ), false );
		wp_send_json_success();
	}

	public static function enqueue() {
		if ( ! current_user_can( 'manage_options' ) || ! self::active() ) {
			return;
		}
		// Not while editing, and not on the tab with the manual buttons (two generators would compete).
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ( $screen && ( in_array( $screen->base, array( 'post', 'site-editor', 'customize', 'update', 'update-core' ), true ) || ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) ) )
			|| ( isset( $_GET['tab'] ) && 'critical' === $_GET['tab'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$v = SLC_VERSION;
		wp_enqueue_script( 'slc-critical', plugins_url( 'assets/slc-critical.js', SLC_FILE ), array(), $v, true );
		wp_enqueue_script( 'slc-auto', plugins_url( 'assets/slc-auto.js', SLC_FILE ), array( 'slc-critical' ), $v, true );
		wp_localize_script(
			'slc-auto',
			'SLC_AUTO',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'slc_critical' ),
				'split' => SLC_Cache::mobile_enabled() ? 1 : 0,
			)
		);
	}

	/** One line for the Critical & unused CSS tab. */
	public static function status_line() {
		if ( ! SLC_Settings::get( 'css_auto' ) ) {
			return;
		}
		$text = self::active() ? sprintf( 'Automatic generation: %d item(s) waiting. It runs while an administrator has another wp-admin screen open and visible.', count( self::due() ) ) : 'Automatic generation is paused (Safe mode or page cache off, or both CSS features are off).';
		$last = get_option( self::LAST );
		if ( is_array( $last ) ) {
			$text .= ' Last: ' . ( $last['ok'] ? 'done' : 'failed (' . $last['message'] . ')' ) . ' ' . human_time_diff( (int) $last['time'] ) . ' ago, ' . $last['url'];
		}
		echo '<p class="description slc-maxw-800">' . esc_html( $text ) . '</p>';
	}
}
