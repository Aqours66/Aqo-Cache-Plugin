<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/cache/trait-slc-cache-net.php';
require_once __DIR__ . '/cache/trait-slc-cache-keys.php';
require_once __DIR__ . '/cache/trait-slc-cache-roles.php';
require_once __DIR__ . '/cache/trait-slc-cache-freshness.php';
require_once __DIR__ . '/cache/trait-slc-cache-files.php';
require_once __DIR__ . '/cache/trait-slc-cache-maintenance.php';

/**
 * Page cache: writes full HTML pages to wp-content/cache/speedlane/pages/{host}/{path}/index{-https}.html
 * Files are served by Apache (.htaccess) or by the PHP fallback in maybe_serve().
 */
class SLC_Cache {

	use SLC_Cache_Net,
		SLC_Cache_Keys,
		SLC_Cache_Roles,
		SLC_Cache_Freshness,
		SLC_Cache_Files,
		SLC_Cache_Maintenance;

	const MOBILE_SUFFIX = '.mobile';
	/** @var bool|null Is this request a phone? Null = not decided yet. */
	private static $mobile = null;
	private static $hosts_cache = null;
	private static $vary = null;
	private static $role = null;
	/** @var array|null Parsed rules: array( array( regex, seconds, original line ), ... ). */
	private static $life_rules = null;
	private static $lock      = null;
	private static $lock_name = ''; // Lock path without the extension (the .skip marker sits next to it).
	const FILE_ERRORS      = 'slc_file_errors';
	const FILE_ERRORS_DAYS = 0.25; // A warning goes away by itself when nothing failed for 6 hours.
	const CAP_LAST = 'slc_cap_last';

	public static function boot() {
		add_action( 'template_redirect', array( __CLASS__, 'start_buffer' ), 0 );
		add_action( 'slc_expire', array( __CLASS__, 'cron_expire' ) );
		add_action( 'slc_enforce_cap', array( __CLASS__, 'enforce_size_cap' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_cron' ) );
		add_action( 'shutdown', array( __CLASS__, 'maybe_expire_inline' ), 50 );
		// Logged-in roles that may get a cached copy (see role_rules()).
		add_action( 'init', array( __CLASS__, 'maybe_serve_role' ), 1 );
		add_filter( 'show_admin_bar', array( __CLASS__, 'hide_admin_bar_for_cached_roles' ), 99 );
		add_filter( 'wp_headers', array( __CLASS__, 'role_headers' ), 99 );
		if ( self::is_bypassed() ) {
			add_action( 'send_headers', array( __CLASS__, 'bypass_headers' ) );
		}
	}

	/**
	 * "?noslc" on any URL: show the page as WordPress and the theme render it, without Speedlane.
	 * Not served from or written to the cache, nothing optimized, Extras and the WooCommerce
	 * trim are off. For finding out whether a problem comes from this plugin or from the site.
	 */
	public static function is_bypassed() {
		static $bypassed = null;
		if ( null === $bypassed ) {
			$bypassed = isset( $_GET['noslc'] ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		return $bypassed;
	}

	public static function bypass_headers() {
		nocache_headers();
		header( 'X-Speedlane-Cache: BYPASS (noslc)' );
	}

	/* ------------------------------------------------------------------
	 * Serving (PHP fallback)
	 * ------------------------------------------------------------------ */

	public static function maybe_serve() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) || ! self::basic_ok() ) {
			return;
		}
		$path = self::request_path();
		if ( false === $path || self::url_excluded( $path ) ) {
			return;
		}
		if ( self::is_refresh_request() ) {
			return; // Speedlane's own background refresh: build the page again instead of serving the old copy.
		}
		$file = self::current_file();
		if ( ! $file ) {
			return;
		}
		if ( self::is_fresh( $file ) ) {
			self::serve( $file, 'HIT (php)' );
		}
		if ( self::swr_usable( $file ) ) {
			self::schedule_refresh( $file );
			self::serve( $file, 'STALE (php)' );
		}
	}

	/**
	 * Server-Timing header (setting "server_timing"): "slc;desc=HIT (php);dur=3.1". Shows in the browser's
	 * developer tools (Network > Timing). dur is the time since the request started, in milliseconds,
	 * so for a MISS it is the time WordPress needed to build the page. Never fails loudly.
	 */
	public static function server_timing( $state, $ms = null ) {
		try {
			if ( headers_sent() || ! SLC_Settings::get( 'server_timing' ) ) {
				return;
			}
			if ( null === $ms ) {
				$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0;
				$ms    = $start > 0 ? ( microtime( true ) - $start ) * 1000 : 0;
			}
			$state = trim( substr( preg_replace( '/[^A-Za-z0-9 ().,:_\/-]+/', '', (string) $state ), 0, 120 ) );
			header( 'Server-Timing: slc;desc="' . $state . '";dur=' . number_format( max( 0, (float) $ms ), 1, '.', '' ), false );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	private static function serve( $file, $label, $private = false ) {
		SLC_URL_Stats::hit();
		header( 'Content-Type: text/html; charset=UTF-8' );
		if ( $private ) {
			header( 'Cache-Control: private, max-age=0, must-revalidate' );
			header( 'Vary: Cookie' );
		}
		header( 'X-Speedlane-Cache: ' . $label );
		if ( ! $private ) {
			SLC_Tags::send_for_file( $file ); // Cache-Tag, read back from the end of the saved page.
		}
		self::server_timing( $label );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', filemtime( $file ) ) . ' GMT' );
		if ( self::precompress_enabled() ) {
			header( 'Vary: Accept-Encoding', false ); // The same URL answers differently per Accept-Encoding.
		}
		if ( self::mobile_enabled() ) {
			header( 'Vary: User-Agent', false ); // Phones and computers get different copies of the same URL.
		}
		if ( ! $private && isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) && is_string( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
			$since = strtotime( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
			if ( false !== $since && $since >= filemtime( $file ) ) {
				status_header( 304 ); // The visitor already has this copy: send no body.
				exit;
			}
		}
		$alt = self::companion_for_request( $file );
		if ( $alt ) {
			header( 'Content-Encoding: ' . $alt[1] );
			header( 'Content-Length: ' . filesize( $alt[0] ) );
			readfile( $alt[0] );
			exit;
		}
		readfile( $file );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Generating
	 * ------------------------------------------------------------------ */

	private static function should_cache_now() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) || ! self::basic_ok() ) {
			return false;
		}
		if ( defined( 'DONOTCACHEPAGE' ) || defined( 'DOING_AJAX' ) || defined( 'DOING_CRON' ) || defined( 'REST_REQUEST' ) || defined( 'XMLRPC_REQUEST' ) ) {
			return false;
		}
		$path = self::request_path();
		if ( false === $path ) {
			return false;
		}
		if ( ! self::request_host() ) {
			$raw = isset( $_SERVER['HTTP_HOST'] ) ? substr( preg_replace( '/[^a-z0-9.:\-]/i', '', (string) $_SERVER['HTTP_HOST'] ), 0, 80 ) : '';
			return self::skip( 'host "' . $raw . '" is not one of this site\'s hostnames (Cache tab > Extra hostnames, or the slc_allowed_hosts filter)' );
		}
		if ( self::url_excluded( $path ) ) {
			return self::skip( 'URL matches the exclude list' );
		}
		if ( ( is_user_logged_in() && '' === self::request_role_key() ) || is_admin() || is_feed() || is_trackback() || is_robots() ) {
			return false;
		}
		if ( is_search() || is_404() || is_preview() || is_customize_preview() || is_embed() ) {
			return self::skip( 'search, 404, preview or embed page' );
		}
		if ( is_singular() && post_password_required() ) {
			return self::skip( 'password-protected post' );
		}
		$qid = SLC_Page_Exclude::current_id();
		if ( $qid && SLC_Page_Exclude::is_excluded( $qid ) ) {
			return self::skip( 'excluded on this page ("Don\'t cache this page" is on)' );
		}
		if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
			return self::skip( 'WooCommerce cart, checkout or account page' );
		}
		// Elementor: never cache maintenance mode or editor/preview output.
		if ( get_option( 'elementor_maintenance_mode_mode' ) ) {
			return self::skip( 'Elementor maintenance mode is on' );
		}
		if ( class_exists( 'Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance->preview ) && \Elementor\Plugin::$instance->preview->is_preview_mode() ) {
			return self::skip( 'Elementor preview' );
		}
		if ( ! apply_filters( 'slc_should_cache', true ) ) {
			return self::skip( 'vetoed by the slc_should_cache filter' );
		}
		return true;
	}

	/** Log why a page is not cached (only while debug logging is on). */
	private static function skip( $reason ) {
		SLC_Debug::log( 'skip', $reason . ' [' . self::request_path() . ']' );
		return false;
	}

	private static function skipped( $html, $reason ) {
		self::skip( $reason );
		// Only administrators get to see why; everyone else just sees that it was not saved.
		self::server_timing( 'NOT CACHED' . ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ? ': ' . $reason : '' ) );
		if ( self::$lock_name ) {
			// Tell the requests that are queued behind this one that waiting is pointless: this page is not saved.
			@touch( self::$lock_name . '.skip' );
		}
		return $html;
	}

	public static function start_buffer() {
		if ( ! self::should_cache_now() ) {
			return;
		}
		self::lock_or_wait();
		if ( ! headers_sent() ) {
			header( 'X-Speedlane-Cache: MISS' );
			if ( self::mobile_enabled() ) {
				header( 'Vary: User-Agent', false );
			}
		}
		SLC_Tags::start(); // Cache-Tag header (when switched on); the tags are also saved inside the page file.
		ob_start( array( __CLASS__, 'buffer_callback' ) );
	}

	/**
	 * Stampede protection. Only one request builds a page that is not cached yet; the others
	 * wait (up to 3 s) and then receive the finished copy instead of rendering WordPress again.
	 * Uses flock(), so the lock disappears by itself if the building request dies.
	 */

	/** Did a request that held this lock decide, at or after $since, that the page cannot be saved? */
	private static function lock_skip_since( $name, $since ) {
		$marker = $name . '.skip';
		if ( ! is_file( $marker ) ) {
			return false;
		}
		clearstatcache( true, $marker );
		return filemtime( $marker ) >= (int) $since;
	}

	private static function lock_or_wait() {
		if ( ! SLC_Settings::get( 'cache_lock' ) ) {
			return;
		}
		$file = self::current_file();
		if ( ! $file || ! wp_mkdir_p( SLC_LOCK_DIR ) ) {
			return;
		}
		$name    = SLC_LOCK_DIR . '/' . md5( $file );
		$refresh = self::is_refresh_request(); // Our own background rebuild exists to replace the copy, so it never serves it.
		// A page that could not be saved a moment ago (cookie, short answer ...) will not appear however long we wait:
		// do not queue behind its builder, or every visitor of that URL waits for the one before.
		if ( ! $refresh && self::lock_skip_since( $name, time() - 60 ) ) {
			return;
		}
		$fp = @fopen( $name . '.lock', 'c' );
		if ( ! $fp ) {
			return;
		}
		$limit  = max( 0, (int) apply_filters( 'slc_lock_wait_ms', 3000 ) );
		$start  = microtime( true );
		$waited = false;
		while ( true ) {
			$blocked = 0;
			if ( @flock( $fp, LOCK_EX | LOCK_NB, $blocked ) ) {
				if ( ! $refresh && self::is_fresh( $file ) ) {
					// Someone else finished the page while we were waiting.
					@flock( $fp, LOCK_UN );
					fclose( $fp );
					SLC_Debug::log( 'lock', 'served finished copy of ' . self::request_path() . ' after waiting ' . (int) ( ( microtime( true ) - $start ) * 1000 ) . ' ms' );
					self::serve( $file, 'HIT (php, waited)' );
				}
				if ( $waited && ! $refresh && self::lock_skip_since( $name, $start ) ) {
					// The builder in front of us could not save the page, so there is nothing to wait for: build without holding the others up.
					@flock( $fp, LOCK_UN );
					fclose( $fp );
					return;
				}
				@touch( $name . '.lock' ); // In use: housekeeping must not remove it.
				self::$lock      = $fp;
				self::$lock_name = $name;
				return;
			}
			if ( ! $blocked ) {
				// Locking is not supported here (some network drives): build without a lock.
				fclose( $fp );
				return;
			}
			$waited = true;
			if ( ( microtime( true ) - $start ) * 1000 >= $limit ) {
				fclose( $fp );
				SLC_Debug::log( 'lock', 'gave up waiting for ' . self::request_path() . ', building it anyway' );
				return;
			}
			usleep( 100000 );
			if ( ! $refresh && self::is_fresh( $file ) ) {
				fclose( $fp );
				SLC_Debug::log( 'lock', 'served finished copy of ' . self::request_path() . ' after waiting ' . (int) ( ( microtime( true ) - $start ) * 1000 ) . ' ms' );
				self::serve( $file, 'HIT (php, waited)' );
			}
		}
	}

	private static function release_lock() {
		if ( self::$lock ) {
			@flock( self::$lock, LOCK_UN );
			@fclose( self::$lock );
			self::$lock = null;
		}
		self::$lock_name = '';
	}

	public static function buffer_callback( $html ) {
		// An exception thrown inside an output-buffer callback is fatal and the page is lost: whatever goes
		// wrong while saving, the visitor still gets the page WordPress built.
		try {
			$out = self::build( $html );
		} catch ( \Throwable $e ) {
			SLC_Debug::log( 'error', 'Saving the page failed, page sent untouched: ' . $e->getMessage() );
			$out = $html;
		}
		self::release_lock();
		return $out;
	}

	/**
	 * Run the optimizer and return its result, or the untouched page when it throws or hands back
	 * something that is not a whole page (a failed regular expression returns null: caching that would
	 * serve an empty page to everyone). $callback is only for the tests.
	 */
	public static function optimize_html( $html, $callback = null ) {
		$callback = $callback ? $callback : array( 'SLC_Optimizer', 'process' );
		try {
			$out = call_user_func( $callback, $html );
		} catch ( \Throwable $e ) {
			SLC_Debug::log( 'error', 'Optimizer failed, page cached untouched: ' . $e->getMessage() );
			return $html;
		}
		if ( ! is_string( $out ) || strlen( $out ) < 255 || false === stripos( $out, '</html>' ) ) {
			SLC_Debug::log( 'error', 'Optimizer returned ' . ( is_string( $out ) ? 'a cut-off page (' . strlen( $out ) . ' bytes)' : gettype( $out ) ) . ', page cached untouched' );
			return $html;
		}
		return $out;
	}

	private static function build( $html ) {
		if ( ! is_string( $html ) || strlen( $html ) < 255 || false === stripos( $html, '</html>' ) ) {
			return self::skipped( $html, 'response is too short or has no </html>' );
		}
		if ( 200 !== http_response_code() || defined( 'DONOTCACHEPAGE' ) ) {
			return self::skipped( $html, 'HTTP status ' . http_response_code() . ' or DONOTCACHEPAGE is set' );
		}
		foreach ( headers_list() as $header ) {
			if ( preg_match( '/^Set-Cookie:\s*([^=;\s]+)/i', $header, $cm ) ) {
				return self::skipped( $html, 'response sets the cookie "' . $cm[1] . '"' );
			}
			if ( preg_match( '/^Cache-Control:.*(no-store|private|no-cache)/i', $header ) ) {
				return self::skipped( $html, 'response sends a no-cache header (' . trim( $header ) . ')' );
			}
			if ( preg_match( '/^Content-Type:/i', $header ) && false === stripos( $header, 'text/html' ) ) {
				return self::skipped( $html, 'content type is not HTML' );
			}
		}

		if ( self::is_member_request() ) {
			$why = self::member_page_problem( $html );
			if ( '' !== $why ) {
				return self::skipped( $html, $why );
			}
		}

		$html = self::optimize_html( $html ); // Falls back to the untouched page if optimization fails.

		$stamp = "\n<!-- Cached by Speedlane Cache - " . gmdate( 'Y-m-d H:i:s' ) . " UTC -->";
		try {
			$ok = self::write( $html . $stamp . SLC_Tags::comment() );
		} catch ( \Throwable $e ) {
			SLC_Debug::log( 'error', 'Saving the page failed: ' . $e->getMessage() );
			$ok = false;
		}
		SLC_Debug::log( 'cache', ( $ok ? 'cached ' : 'FAILED to write cache file for ' ) . self::request_path() . ' (' . strlen( $html ) . ' bytes)' );
		self::server_timing( $ok ? 'MISS' : 'MISS (could not be saved)' );
		if ( $ok ) {
			SLC_URL_Stats::built( SLC_URL_Stats::elapsed_ms() );
		}
		return $html;
	}

	private static function write( $html ) {
		$file = self::current_file();
		return $file ? self::store( $file, $html ) : false;
	}

	/** Save one page file and, when switched on, its pre-compressed copies. Public so the tests can call it without a request. */
	public static function store( $file, $html ) {
		$html = (string) $html;
		if ( '' === $html ) {
			return false; // Never save an empty page.
		}
		if ( ! wp_mkdir_p( dirname( $file ) ) ) {
			self::fs_fail( 'create folder', dirname( $file ), array() );
			return false;
		}
		// Old pre-compressed copies go first, always (even with the feature off), so a copy of the
		// previous page can never sit next to the new one. Until the new copies exist, Apache and
		// PHP simply send the plain page.
		self::remove_companions( $file );
		if ( ! self::put_file( $file, $html ) ) {
			return false;
		}
		if ( self::precompress_enabled() ) {
			self::write_companions( $file, $html );
		}
		self::maybe_check_cap();
		return true;
	}
}
