<?php
defined( 'ABSPATH' ) || exit;

/**
 * Critical CSS.
 *
 * Generation happens in the administrator's own browser (no external service, no headless browser on the
 * server): the Critical CSS tab loads each page in a hidden frame at a desktop and a phone size, keeps the
 * CSS rules that match elements above the fold and posts the result here. One file per URL is stored in
 * wp-content/cache/speedlane/critical/. When a page is cached, SLC_Optimizer inlines that CSS and loads the
 * normal stylesheets without blocking the first paint.
 *
 * A page without a generated file is left exactly as it was (unless a fallback CSS is configured).
 *
 * With "Keep a separate saved copy for phones" on, the generator also saves one file for the desktop frame
 * alone and one for the phone frame alone (<key>.desktop.css and <key>.mobile.css). A phone copy of a page
 * then inlines only what a phone shows above the fold, and a desktop copy only what a desktop shows. The
 * merged file (<key>.css, both sizes together) is always saved too: it is used when a device file is
 * missing and whenever the separate copies are off.
 *
 * The same generator script has a second mode, unused CSS removal: see SLC_Unused.
 */
class SLC_Critical {

	const INDEX = 'slc_critical_index';
	const MAX   = 400000; // Bytes. A bigger result almost always means the extraction went wrong.

	public static function boot() {
		// Generation requests (?slc_cc=1) are rendered as a logged-out visitor, so the admin bar and
		// admin-only styles do not end up in the critical CSS. The URL has a query string, so it is never cached.
		if ( isset( $_GET['slc_cc'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			add_filter( 'determine_current_user', '__return_zero', 99999 );
			add_action( 'send_headers', 'nocache_headers' );
			// The phone frame of the generator runs in the administrator's desktop browser, so the page would be built
			// for a desktop. With a separate phone copy, ?slc_dev=mobile makes this one request look like a phone to
			// the site, so server-side differences (a phone-only menu, wp_is_mobile() in a theme) end up in the phone CSS.
			if ( isset( $_GET['slc_dev'] ) && 'mobile' === $_GET['slc_dev'] && SLC_Cache::mobile_enabled() ) { // phpcs:ignore WordPress.Security.NonceVerification
				$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1 SpeedlanePreload-Mobile/1.0';
				SLC_Cache::reset_runtime();
			}
		}

		add_action( 'wp_ajax_slc_critical_save', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_slc_critical_delete', array( __CLASS__, 'ajax_delete' ) );
		add_action( 'wp_ajax_slc_critical_clear', array( __CLASS__, 'ajax_clear' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/* ------------------------------------------------------------------
	 * Storage
	 * ------------------------------------------------------------------ */

	public static function dir() {
		return SLC_CRITICAL_DIR;
	}

	public static function key( $host, $path ) {
		return md5( strtolower( $host ) . '|' . rtrim( $path, '/' ) );
	}

	private static function file_for_key( $key, $device = '' ) {
		return self::dir() . '/' . $key . ( in_array( $device, array( 'desktop', 'mobile' ), true ) ? '.' . $device : '' ) . '.css';
	}

	/** The file to read for the page being built: the device file when copies are split and it exists, else the merged one. */
	private static function request_file( $key ) {
		if ( SLC_Cache::mobile_enabled() ) {
			$dev  = SLC_Cache::is_mobile_request() ? 'mobile' : 'desktop';
			$file = self::file_for_key( $key, $dev );
			if ( is_file( $file ) ) {
				return $file;
			}
		}
		return self::file_for_key( $key );
	}

	/** array( host, path ) for a page URL on this site, or WP_Error. */
	public static function parse_url( $url ) {
		$url = esc_url_raw( trim( (string) $url ) );
		$p   = wp_parse_url( $url );
		if ( empty( $p['host'] ) ) {
			return new WP_Error( 'slc_url', 'Not a valid URL.' );
		}
		$home = wp_parse_url( home_url( '/' ) );
		if ( empty( $home['host'] ) || strtolower( $p['host'] ) !== strtolower( $home['host'] ) ) {
			return new WP_Error( 'slc_url', 'The URL is not on this site.' );
		}
		if ( ! empty( $p['query'] ) ) {
			return new WP_Error( 'slc_url', 'URLs with a query string are never cached, so they get no critical CSS.' );
		}
		$path = SLC_Cache::normalize_path( isset( $p['path'] ) ? $p['path'] : '/' );
		if ( false === $path ) {
			return new WP_Error( 'slc_url', 'This URL cannot be cached (file-like or unsupported characters).' );
		}
		$host = strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		return array( $host, $path, $url );
	}

	/**
	 * A generated critical CSS file exists for the page a Per-URL statistics key stands for ("host/path/", with
	 * "?options" when the copy was made for link options: those share the page's critical CSS).
	 */
	public static function exists_for_stats_key( $stats_key ) {
		$stats_key = (string) $stats_key;
		$q         = strpos( $stats_key, '?' );
		if ( false !== $q ) {
			$stats_key = substr( $stats_key, 0, $q );
		}
		$slash = strpos( $stats_key, '/' );
		if ( false === $slash || 0 === $slash ) {
			return false;
		}
		return is_file( self::file_for_key( self::key( substr( $stats_key, 0, $slash ), substr( $stats_key, $slash ) ) ) );
	}

	public static function index() {
		$idx = get_option( self::INDEX, array() );
		return is_array( $idx ) ? $idx : array();
	}

	public static function count() {
		return count( self::index() );
	}

	/** Critical CSS for the page being built right now (generated file, else the fallback), or ''. */
	public static function css_for_request() {
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$css  = '';
		$host = SLC_Cache::request_host();
		$path = SLC_Cache::request_path();
		if ( $host && false !== $path ) {
			$file = self::request_file( self::key( $host, $path ) );
			if ( is_file( $file ) ) {
				$read = file_get_contents( $file );
				$css  = false === $read ? '' : trim( $read );
			}
		}
		if ( '' === $css ) {
			$css = trim( (string) SLC_Settings::get( 'critical_fallback' ) );
		}
		$memo = (string) apply_filters( 'slc_critical_css', $css, $host, $path );
		return $memo;
	}

	/** The saved critical CSS of a page (read only), or ''. $device is '', 'desktop' or 'mobile'. For the Test tab. */
	public static function stored_css( $url, $device = '' ) {
		$parsed = self::parse_url( $url );
		if ( is_wp_error( $parsed ) ) {
			return '';
		}
		$file = self::file_for_key( self::key( $parsed[0], $parsed[1] ), $device );
		if ( ! is_file( $file ) ) {
			return '';
		}
		$read = file_get_contents( $file );
		return false === $read ? '' : trim( $read );
	}

	/** Make a CSS string safe to place inside <style>. */
	public static function sanitize( $css ) {
		$css = wp_check_invalid_utf8( (string) $css );
		$css = str_replace( "\0", '', $css );
		$css = SLC_Optimizer::compress_css( $css );
		if ( null === $css ) {
			return '';
		}
		// "<" can only appear inside CSS strings; the escape keeps the value and can never close the tag.
		return str_replace( '<', '\\3C ', $css );
	}

	/**
	 * Save the critical CSS of one page. $css is both sizes together; $devices may hold 'desktop' and 'mobile'
	 * (CSS found at that size alone). Returns the index entry or WP_Error.
	 */
	public static function save( $url, $css, $devices = array() ) {
		$parsed = self::parse_url( $url );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		list( $host, $path, $clean_url ) = $parsed;

		$css = self::sanitize( $css );
		if ( '' === $css ) {
			return new WP_Error( 'slc_empty', 'No CSS was found above the fold. Is the page empty or are all stylesheets blocked?' );
		}
		if ( strlen( $css ) > self::MAX ) {
			return new WP_Error( 'slc_big', 'The result is ' . size_format( strlen( $css ) ) . ', which is too big to be useful as critical CSS.' );
		}
		if ( ! wp_mkdir_p( self::dir() ) ) {
			return new WP_Error( 'slc_dir', 'Cannot create ' . self::dir() );
		}
		SLC_Cache::ensure_dirs();

		$key = self::key( $host, $path );
		if ( ! self::write_css( self::file_for_key( $key ), $css ) ) {
			return new WP_Error( 'slc_write', 'Cannot write the critical CSS file.' );
		}

		// The two device files. Both or neither: a half-split page would give a phone and a desktop different rules by accident.
		$split = array();
		foreach ( array( 'desktop', 'mobile' ) as $dev ) {
			$dcss = isset( $devices[ $dev ] ) ? self::sanitize( $devices[ $dev ] ) : '';
			if ( '' !== $dcss && strlen( $dcss ) <= self::MAX ) {
				$split[ $dev ] = $dcss;
			}
		}
		if ( 2 === count( $split ) ) {
			foreach ( $split as $dev => $dcss ) {
				if ( ! self::write_css( self::file_for_key( $key, $dev ), $dcss ) ) {
					return new WP_Error( 'slc_write', 'Cannot write the critical CSS file for ' . $dev . '.' );
				}
			}
		} else {
			$split = array();
			@unlink( self::file_for_key( $key, 'desktop' ) );
			@unlink( self::file_for_key( $key, 'mobile' ) );
		}

		$idx         = self::index();
		$idx[ $key ] = array(
			'url'   => $clean_url,
			'time'  => time(),
			'bytes' => strlen( $css ),
		);
		if ( $split ) {
			$idx[ $key ]['split']  = 1;
			$idx[ $key ]['dbytes'] = strlen( $split['desktop'] );
			$idx[ $key ]['mbytes'] = strlen( $split['mobile'] );
		}
		update_option( self::INDEX, $idx, false );
		SLC_Debug::log( 'critical', 'saved critical CSS for ' . $path . ' (' . strlen( $css ) . ' bytes)' );

		// Rebuild the cached page so it picks the new CSS up.
		SLC_Cache::delete_url( $clean_url );
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::enqueue( array( $clean_url ) );
		}
		return $idx[ $key ];
	}

	/** Write one CSS file through a temporary file, so a visitor never reads half of it. */
	private static function write_css( $file, $css ) {
		$tmp = $file . '.' . wp_generate_password( 6, false ) . '.tmp';
		if ( false === file_put_contents( $tmp, $css, LOCK_EX ) ) {
			return false;
		}
		@chmod( $tmp, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
		if ( ! @rename( $tmp, $file ) ) {
			@unlink( $tmp );
			return false;
		}
		return true;
	}

	public static function delete( $url ) {
		$parsed = self::parse_url( $url );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		list( $host, $path, $clean_url ) = $parsed;
		$key = self::key( $host, $path );
		@unlink( self::file_for_key( $key ) );
		@unlink( self::file_for_key( $key, 'desktop' ) );
		@unlink( self::file_for_key( $key, 'mobile' ) );
		$idx = self::index();
		unset( $idx[ $key ] );
		update_option( self::INDEX, $idx, false );
		SLC_Cache::delete_url( $clean_url );
		return true;
	}

	public static function delete_all() {
		SLC_Cache::rrmdir( self::dir() );
		delete_option( self::INDEX );
		SLC_Cache::clear_pages();
	}

	/* ------------------------------------------------------------------
	 * AJAX (administrators only)
	 * ------------------------------------------------------------------ */

	private static function ajax_guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		check_ajax_referer( 'slc_critical', 'nonce' );
	}

	private static function row_data( $info ) {
		$out = array(
			'time'  => (int) $info['time'],
			'ago'   => human_time_diff( (int) $info['time'] ) . ' ago',
			'bytes' => (int) $info['bytes'],
			'size'  => size_format( (int) $info['bytes'] ),
		);
		if ( ! empty( $info['split'] ) ) {
			$out['split'] = 1;
			$out['size']  = size_format( (int) $info['bytes'] ) . ' (' . size_format( (int) $info['dbytes'] ) . ' desktop, ' . size_format( (int) $info['mbytes'] ) . ' phone)';
		}
		return $out;
	}

	public static function ajax_save() {
		self::ajax_guard();
		$url = isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : ''; // phpcs:ignore WordPress.Security
		$css = isset( $_POST['css'] ) ? wp_unslash( $_POST['css'] ) : ''; // phpcs:ignore WordPress.Security
		$dev = array();
		foreach ( array( 'desktop', 'mobile' ) as $d ) {
			$dev[ $d ] = isset( $_POST[ 'css_' . $d ] ) ? wp_unslash( $_POST[ 'css_' . $d ] ) : ''; // phpcs:ignore WordPress.Security
		}
		$res = self::save( $url, $css, SLC_Cache::mobile_enabled() ? $dev : array() );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( self::row_data( $res ) );
	}

	public static function ajax_delete() {
		self::ajax_guard();
		$url = isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : ''; // phpcs:ignore WordPress.Security
		$res = self::delete( $url );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success();
	}

	public static function ajax_clear() {
		self::ajax_guard();
		self::delete_all();
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Admin screen
	 * ------------------------------------------------------------------ */

	private static function on_screen() {
		return is_admin()
			&& isset( $_GET['page'], $_GET['tab'] ) // phpcs:ignore WordPress.Security.NonceVerification
			&& SLC_Admin::PAGE === $_GET['page'] // phpcs:ignore WordPress.Security.NonceVerification
			&& 'critical' === $_GET['tab']; // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function enqueue() {
		if ( ! self::on_screen() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_enqueue_script( 'slc-critical', plugins_url( 'assets/slc-critical.js', SLC_FILE ), array(), SLC_VERSION . '.' . (int) @filemtime( dirname( SLC_FILE ) . '/assets/slc-critical.js' ), true );
		wp_localize_script(
			'slc-critical',
			'SLC_CC',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'slc_critical' ),
				'param' => 'slc_cc',
				'split' => SLC_Cache::mobile_enabled() ? 1 : 0, // Also save the desktop and the phone CSS apart.
				'unused' => array( 'builtin' => SLC_Unused::builtin_safelist() ),
			)
		);
	}

	/** Pages shown in the table: the preload list plus everything that already has critical CSS. */
	private static function page_list() {
		$idx   = self::index();
		$known = array();
		foreach ( $idx as $info ) {
			$known[ $info['url'] ] = $info;
		}
		$urls = SLC_Preload::build_urls();
		foreach ( array_keys( $known ) as $u ) {
			if ( ! in_array( $u, $urls, true ) ) {
				$urls[] = $u;
			}
		}
		$urls = array_slice( $urls, 0, 300 );
		$rows = array();
		foreach ( $urls as $u ) {
			$rows[] = array( $u, isset( $known[ $u ] ) ? $known[ $u ] : null );
		}
		return $rows;
	}

	public static function render_panel() {
		$enabled = (bool) SLC_Settings::get( 'critical_css' );
		echo '<hr><h2>Generate critical CSS</h2>';
		if ( ! $enabled ) {
			echo '<div class="notice notice-warning inline"><p>The feature is switched off above. You can generate files now; they are used as soon as you turn it on.</p></div>';
		}
		echo '<p class="description slc-maxw-800">Each page is loaded in a hidden frame inside <em>this browser tab</em> (as a logged-out visitor, at a desktop and a phone size). Rules that style what is visible without scrolling are saved for that page; the rest of the CSS then loads without blocking the first paint. Keep this tab open and in front while it runs. Open the admin on the same address as the site (same <code>www</code> and <code>https</code>), otherwise the browser cannot read the page.</p>';
		echo '<p class="description slc-maxw-800">Generate again after changing the design, the theme or the Elementor global styles. A page without a generated file is not changed at all.</p>';
		if ( SLC_Cache::mobile_enabled() ) {
			echo '<p class="description slc-maxw-800"><strong>Separate phone copy is on:</strong> each page gets one critical CSS file for desktop visitors and one for phone visitors, so a phone never loads rules that only matter on a wide screen, and the other way round. Pages generated before you turned it on show “not split by device yet”: press <em>Generate missing</em> to redo them. Until then they use the combined file.</p>';
		}

		echo '<p>';
		echo '<button type="button" class="button button-primary" id="slc-cc-missing">Generate missing</button> ';
		echo '<button type="button" class="button" id="slc-cc-all">Regenerate all</button> ';
		echo '<button type="button" class="button" id="slc-cc-stop" disabled>Stop</button> ';
		echo '<button type="button" class="button" id="slc-cc-clear">Delete all</button>';
		echo '</p>';
		echo '<p><input type="url" class="regular-text" id="slc-cc-url" placeholder="' . esc_attr( home_url( '/some-page/' ) ) . '"> <button type="button" class="button" id="slc-cc-add">Generate this URL</button></p>';
		echo '<p id="slc-cc-progress" class="slc-progress-line"></p>';

		echo '<table class="widefat striped slc-maxw-900" id="slc-cc-table"><thead><tr><th>Page</th><th class="slc-w-170">Status</th><th class="slc-w-80">Size</th><th class="slc-w-150"></th></tr></thead><tbody>';
		foreach ( self::page_list() as $row ) {
			list( $u, $info ) = $row;
			$data = $info ? self::row_data( $info ) : null;
			$done = $info && ( ! SLC_Cache::mobile_enabled() || ! empty( $info['split'] ) );
			echo '<tr data-url="' . esc_attr( $u ) . '" data-done="' . ( $done ? '1' : '0' ) . '">';
			echo '<td><a href="' . esc_url( $u ) . '" target="_blank" rel="noopener">' . esc_html( wp_parse_url( $u, PHP_URL_PATH ) ?: '/' ) . '</a></td>';
			$status = $data ? 'Generated ' . esc_html( $data['ago'] ) : 'Not generated';
			if ( $data && SLC_Cache::mobile_enabled() && empty( $data['split'] ) ) {
				$status .= ', not split by device yet';
			}
			echo '<td class="slc-cc-status">' . $status . '</td>';
			echo '<td class="slc-cc-size">' . ( $data ? esc_html( $data['size'] ) : '' ) . '</td>';
			echo '<td><button type="button" class="button-link" data-act="gen">Generate</button> &nbsp; <button type="button" class="button-link" data-act="del">Delete</button></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
}
