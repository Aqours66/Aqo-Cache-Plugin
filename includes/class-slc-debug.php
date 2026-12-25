<?php
defined( 'ABSPATH' ) || exit;

/**
 * Debug tab: environment/status report, optional event log, one-click self-test and export.
 * The log is only written while "debug logging" is on (it switches itself off after 24 hours).
 */
class SLC_Debug {

	const LOG   = 'slc_debug_log';
	const UNTIL = 'slc_debug_until';
	const TEST  = 'slc_debug_test';
	const URLCHECK = 'slc_debug_urlcheck';
	const MAX   = 200;
	const HOURS = 24;

	private static $on     = null;
	private static $buffer = array();
	private static $hooked = false;

	public static function boot() {
		add_action( 'admin_post_slc_debug', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_post_slc_debug_export', array( __CLASS__, 'handle_export' ) );
	}

	/* ------------------------------------------------------------------
	 * Logging
	 * ------------------------------------------------------------------ */

	public static function enabled() {
		if ( null === self::$on ) {
			self::$on = (int) get_option( self::UNTIL, 0 ) > time();
		}
		return self::$on;
	}

	public static function log( $event, $message ) {
		if ( ! self::enabled() ) {
			return;
		}
		$message = (string) $message;
		$message = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 300 ) : substr( $message, 0, 300 );
		self::$buffer[] = array( gmdate( 'Y-m-d H:i:s' ), (string) $event, $message );
		if ( did_action( 'shutdown' ) ) {
			self::flush();
		} elseif ( ! self::$hooked ) {
			self::$hooked = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 999 );
		}
	}

	/** One database write per request, however many events happened. */
	public static function flush() {
		if ( ! self::$buffer ) {
			return;
		}
		$log = get_option( self::LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log          = array_merge( $log, self::$buffer );
		self::$buffer = array();
		if ( count( $log ) > self::MAX ) {
			$log = array_slice( $log, -self::MAX );
		}
		update_option( self::LOG, $log, false );
	}

	private static function set_enabled( $on ) {
		if ( ! $on ) {
			self::log( 'debug', 'Debug logging switched off' );
		}
		update_option( self::UNTIL, $on ? time() + self::HOURS * HOUR_IN_SECONDS : 0, true );
		self::$on = null;
		if ( $on ) {
			self::log( 'debug', 'Debug logging switched on for ' . self::HOURS . ' hours' );
		}
	}

	/* ------------------------------------------------------------------
	 * Self-test: request the home page twice and look at the cache header
	 * ------------------------------------------------------------------ */

	public static function run_test() {
		$url = home_url( '/' );
		$out = array(
			'url'      => $url,
			'time'     => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'requests' => array(),
		);
		for ( $i = 1; $i <= 2; $i++ ) {
			$r = self::probe( $url, $i );
			unset( $r['_reasons'] );
			$out['requests'][] = $r;
		}

		$second = isset( $out['requests'][1] ) ? $out['requests'][1] : array();
		if ( isset( $second['error'] ) || isset( $out['requests'][0]['error'] ) ) {
			$out['verdict'] = 'The site could not request itself (loopback problem). Preload and the .htaccess safety check may also fail.';
		} elseif ( ! empty( $second['status'] ) && 200 !== $second['status'] ) {
			$out['verdict'] = 'The home page answered with HTTP ' . $second['status'] . ' (a redirect or error is never cached). Check the home URL in Settings > General.';
		} elseif ( ! empty( $second['x-speedlane-cache'] ) && 0 === stripos( $second['x-speedlane-cache'], 'HIT' ) ) {
			$out['verdict'] = false !== stripos( $second['x-speedlane-cache'], 'php' )
				? 'Working. The 2nd request was a HIT served by PHP (' . ( SLC_Server::needs_manual_rules() ? 'the Nginx rules are not active, see the Nginx rules section' : 'the .htaccess rules are not serving pages, see the Status section' ) . ').'
				: 'Working. The 2nd request was a HIT served by ' . SLC_Server::label() . ' without PHP.';
		} else {
			$out['verdict'] = 'The 2nd request was not a HIT. Possible reasons: page cache is off, a cookie or no-cache header is sent, another cache plugin interferes, or the cache folder is not writable. Turn on debug logging and run the test again to see the reason.';
		}
		if ( ! isset( $second['error'] ) && ! isset( $out['requests'][0]['error'] ) ) {
			// Remember whether a saved page came without PHP (Nginx has no file to look at, so this is its proof).
			$header = isset( $second['x-speedlane-cache'] ) ? (string) $second['x-speedlane-cache'] : '';
			SLC_Server::remember_fast( 0 === stripos( $header, 'HIT' ) && false === stripos( $header, 'php' ) );
		}
		set_transient( self::TEST, $out, MONTH_IN_SECONDS );
		self::log( 'test', 'Self-test: ' . $out['verdict'] );
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Probing and URL check
	 * ------------------------------------------------------------------ */

	private static function hdr( $res, $name ) {
		return implode( ', ', array_filter( (array) wp_remote_retrieve_header( $res, $name ), 'strlen' ) );
	}

	/** Reasons the plugin would refuse to cache this HTTP response (mirrors SLC_Cache::build). */
	private static function response_reasons( $res, $body ) {
		$reasons = array();
		$code    = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			$loc       = self::hdr( $res, 'location' );
			$reasons[] = 'the page answers HTTP ' . $code . ( $loc ? ' (redirect to ' . $loc . ')' : '' ) . ', and only HTTP 200 is cached';
		}
		$names = array();
		foreach ( (array) wp_remote_retrieve_header( $res, 'set-cookie' ) as $cookie ) {
			if ( preg_match( '/^\s*([^=;\s]+)/', (string) $cookie, $m ) ) {
				$names[] = '"' . $m[1] . '"';
			}
		}
		if ( $names ) {
			$reasons[] = 'the response sets the cookie ' . implode( ', ', $names );
		}
		$cc = self::hdr( $res, 'cache-control' );
		if ( preg_match( '/no-store|private|no-cache/i', $cc ) ) {
			$reasons[] = 'the response sends Cache-Control: ' . $cc;
		}
		$ct = self::hdr( $res, 'content-type' );
		if ( '' !== $ct && false === stripos( $ct, 'text/html' ) ) {
			$reasons[] = 'the content type is ' . $ct . ', not HTML';
		}
		if ( 200 === $code && ( strlen( $body ) < 255 || false === stripos( $body, '</html>' ) ) ) {
			$reasons[] = 'the HTML is very short or has no closing </html> tag';
		}
		return $reasons;
	}

	/** One loopback request, reduced to the facts that matter for caching. */
	private static function probe( $url, $n, $bf = false ) {
		$t   = microtime( true );
		$res = SLC_Cache::http_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'user-agent'  => 'SpeedlaneDebug/1.0 (WordPress)',
			)
		);
		$ms  = (int) round( ( microtime( true ) - $t ) * 1000 );
		if ( is_wp_error( $res ) ) {
			return array(
				'request' => $n,
				'error'   => $res->get_error_message(),
				'ms'      => $ms,
			);
		}
		$body = (string) wp_remote_retrieve_body( $res );
		return array(
			'request'           => $n,
			'status'            => (int) wp_remote_retrieve_response_code( $res ),
			'x-speedlane-cache' => self::hdr( $res, 'x-speedlane-cache' ),
			'cache-control'     => self::hdr( $res, 'cache-control' ),
			'content-encoding'  => self::hdr( $res, 'content-encoding' ),
			'sets cookie'       => '' !== self::hdr( $res, 'set-cookie' ),
			'bytes'             => strlen( $body ),
			'has cache stamp'   => false !== strpos( $body, 'Cached by Speedlane Cache' ),
			'ms'                => $ms,
			'_reasons'          => self::response_reasons( $res, $body ),
		);
	}

	/** The folder WordPress lives in, without a trailing slash: "/demo" for https://example.com/demo, "" for a site at the domain root or on its own subdomain. */
	public static function home_path( $home = '' ) {
		$p = wp_parse_url( '' !== $home ? $home : home_url() );
		return isset( $p['path'] ) ? untrailingslashit( $p['path'] ) : '';
	}

	/**
	 * What a person typed in "Check this URL", as a full address. A full address is kept. A path such as /about/ is read
	 * from the site address, so on a site in a folder (https://example.com/demo) it becomes https://example.com/demo/about/.
	 * A path that already starts with the folder (/demo/about/) is kept as it is.
	 */
	public static function resolve_input( $input, $home ) {
		$input = trim( (string) $input );
		if ( false !== strpos( $input, '://' ) ) {
			return $input;
		}
		$h    = wp_parse_url( $home );
		$root = $h['scheme'] . '://' . $h['host'] . ( isset( $h['port'] ) ? ':' . $h['port'] : '' );
		$dir  = self::home_path( $home );
		$rel  = '/' . ltrim( $input, '/' );
		if ( '' !== $dir && 0 !== strpos( $rel . '/', $dir . '/' ) ) {
			$rel = $dir . $rel;
		}
		return $root . $rel;
	}

	/** True when the path of this address is inside the folder WordPress lives in (always true for a site at the root of its domain). */
	public static function inside_home( $url, $home ) {
		$dir = self::home_path( $home );
		if ( '' === $dir ) {
			return true;
		}
		$p = wp_parse_url( $url );
		return 0 === strpos( ( isset( $p['path'] ) ? $p['path'] : '/' ) . '/', $dir . '/' );
	}

	/**
	 * "Why is this URL (not) cached?" Checks the rules, looks at the cache file, requests the URL
	 * twice and reads the debug log for lines about it. Opening the URL also warms it.
	 */
	public static function check_url( $input ) {
		$input = trim( (string) $input );
		$home  = wp_parse_url( home_url() );
		$out   = array(
			'input'    => $input,
			'time'     => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'url'      => '',
			'verdict'  => '',
			'rows'     => array(),
			'requests' => array(),
			'log'      => array(),
		);

		if ( '' === $input ) {
			$out['verdict'] = 'Type a URL or a path such as /about/ first.';
			set_transient( self::URLCHECK, $out, MONTH_IN_SECONDS );
			return $out;
		}
		$input = self::resolve_input( $input, home_url() );
		$url   = esc_url_raw( $input );
		$p   = wp_parse_url( $url );
		if ( empty( $p['host'] ) || strtolower( $p['host'] ) !== strtolower( $home['host'] ) ) {
			$out['verdict'] = 'That URL is not on this site (' . $home['host'] . ').';
			set_transient( self::URLCHECK, $out, MONTH_IN_SECONDS );
			return $out;
		}
		$out['url'] = $url;
		if ( ! self::inside_home( $url, home_url() ) ) {
			$out['verdict'] = 'That address is outside the folder WordPress lives in (' . self::home_path() . '/), so Speedlane never handles it. This site\'s home page is ' . home_url( '/' ) . ' - type just / or a path such as /about/ and it is read from there.';
			set_transient( self::URLCHECK, $out, MONTH_IN_SECONDS );
			return $out;
		}

		$query  = isset( $p['query'] ) ? $p['query'] : '';
		$raw    = isset( $p['path'] ) ? $p['path'] : '/';
		$path   = SLC_Cache::normalize_path( $raw );
		$scheme = isset( $p['scheme'] ) ? $p['scheme'] : $home['scheme'];
		$add    = function ( $status, $label, $text ) use ( &$out ) {
			$out['rows'][] = array( $status, $label, $text );
		};

		// 1. Static rules.
		$add( SLC_Settings::get( 'cache_enabled' ) ? 'ok' : 'fail', 'Page cache', SLC_Settings::get( 'cache_enabled' ) ? 'Turned on.' : 'Page cache is turned off in Settings > Cache.' );

		if ( '' === $query ) {
			$add( 'ok', 'Query string', 'None.' );
		} elseif ( '' === SLC_Cache::query_key( $query ) ) {
			$add( 'info', 'Query string', 'Only ignored tracking parameters, so the normal cached copy is used.' );
		} elseif ( false !== SLC_Cache::query_key( $query ) ) {
			$add( 'info', 'Query string', 'Holds parameters from the "Cache these URL parameters" list, so this URL has its own cached copy (' . SLC_Cache::query_key( $query ) . ').' );
		} else {
			$add( 'fail', 'Query string', 'It has a parameter that is on neither the ignore list nor the "Cache these URL parameters" list (or a value that is not allowed there). URLs like this are never cached.' );
		}

		if ( false === $path ) {
			$add( 'fail', 'URL path', 'Looks like a file (it has an extension such as .html or .pdf) or has characters that are not cached.' );
		} else {
			$add( 'ok', 'URL path', $path );
			$excluded = SLC_Cache::url_excluded( $path );
			$add( $excluded ? 'fail' : 'ok', 'Exclude list', $excluded ? 'The path matches "Never cache these URLs" in Settings > Cache.' : 'Not excluded.' );
			$pid = url_to_postid( $url );
			if ( $pid ) {
				$pe = SLC_Page_Exclude::is_excluded( $pid );
				$add( $pe ? 'fail' : 'ok', 'Per-page setting', $pe ? '"Don\'t cache this page" is switched on for this page (ID ' . $pid . ').' : 'Not excluded on the page itself.' );
			}
		}

		// 2. The cache file.
		$static_ok = false !== $path && SLC_Cache::query_ok( $query );
		$qkey      = '' === $query ? '' : SLC_Cache::query_key( $query );
		if ( $static_ok ) {
			$base = $scheme . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . $raw;
			$file = SLC_Cache::file_for_url( '' === $qkey ? $base : $base . '?' . $query, true );
			if ( $file && is_file( $file ) ) {
				$age   = time() - filemtime( $file );
				$fresh = SLC_Cache::is_fresh( $file );
				$info  = SLC_Cache::lifespan_info( $file );
				$life  = $info[0];
				$text  = size_format( filesize( $file ) ) . ', built ' . human_time_diff( filemtime( $file ) ) . ' ago';
				if ( $fresh && $life > 0 ) {
					$text .= ', expires in ' . human_time_diff( time(), filemtime( $file ) + $life );
				}
				if ( '' !== $info[1] ) {
					$text .= ' (lifespan rule: ' . $info[1] . ')';
				}
				$add( $fresh ? 'ok' : 'warn', 'Cache file', $text . ( $fresh ? '.' : ( SLC_Cache::swr_usable( $file ) ? '. It has expired; it is still served while a fresh copy is built in the background.' : '. It has expired and is rebuilt on the next visit.' ) ) );
				if ( $fresh ) {
					if ( '' !== $qkey ) {
						$add( 'info', 'Served by', 'Slower but safe route (PHP). The .htaccess rules only match URLs without a query string or with ignored tracking parameters.' );
					} elseif ( SLC_Server::needs_manual_rules() ) {
						$add( SLC_Server::fast_rules_active() ? 'ok' : 'warn', 'Served by', SLC_Server::fast_rules_active() ? 'Nginx directly from the Nginx rules (no PHP), as the last self-test showed.' : 'Slower but safe route (PHP), unless the Nginx rules are added and tested: see the Nginx rules section.' );
					} elseif ( SLC_Htaccess::has_block() ) {
						$add( 'ok', 'Served by', SLC_Server::label() . ' directly from the .htaccess rules (no PHP).' );
					} else {
						$add( 'warn', 'Served by', 'Slower but safe route (PHP). The .htaccess block is missing; use "Rewrite .htaccess rules" on the Overview.' );
					}
				}
			} else {
				$add( 'warn', 'Cache file', 'Does not exist yet. It is created by the first visit.' );
			}
			if ( '' === $qkey && SLC_Cache::mobile_enabled() ) {
				$mfile = SLC_Cache::file_for_url( $base, false, true );
				if ( $mfile && is_file( $mfile ) ) {
					$add( SLC_Cache::is_fresh( $mfile ) ? 'ok' : 'warn', 'Phone copy', size_format( filesize( $mfile ) ) . ', built ' . human_time_diff( filemtime( $mfile ) ) . ' ago. The file above is the copy for everyone else.' );
				} else {
					$add( 'warn', 'Phone copy', 'Does not exist yet. It is created by the first visit from a phone (or by the preload). The file above is the copy for everyone else.' );
				}
			}
		}

		// 3. Live requests.
		$why = array();
		for ( $i = 1; $i <= 2; $i++ ) {
			$r                 = self::probe( $url, $i, 2 === $i );
			$out['requests'][] = $r;
			if ( ! empty( $r['_reasons'] ) ) {
				$why = array_merge( $why, $r['_reasons'] );
			}
		}
		$why  = array_values( array_unique( $why ) );
		$last = end( $out['requests'] );

		// 4. Log lines about this URL (only while logging is on).
		if ( self::enabled() && false !== $path ) {
			wp_cache_delete( self::LOG, 'options' );
			foreach ( self::log_lines() as $line ) {
				if ( false !== strpos( $line, '[' . $path . ']' ) || false !== strpos( $line, ' ' . $path . ' (' ) ) {
					$out['log'][] = $line;
				}
				if ( count( $out['log'] ) >= 8 ) {
					break;
				}
			}
		}

		// 5. Verdict.
		$fails = array();
		foreach ( $out['rows'] as $row ) {
			if ( 'fail' === $row[0] ) {
				$fails[] = $row[1] . ': ' . $row[2];
			}
		}
		$hit = ! empty( $last['x-speedlane-cache'] ) && 0 === stripos( $last['x-speedlane-cache'], 'HIT' );
		if ( isset( $last['error'] ) ) {
			$out['verdict'] = 'The site could not request this URL (' . $last['error'] . ').' . ( $fails ? ' Also: ' . implode( ' ', $fails ) : '' );
		} elseif ( $hit ) {
			$out['verdict'] = 'Cached. The 2nd request was served from cache (' . $last['x-speedlane-cache'] . ').';
		} elseif ( $fails || $why ) {
			$out['verdict'] = 'Not cached. ' . implode( ' ', $fails ) . ( $fails && $why ? ' Also: ' : '' ) . ( $why ? implode( '; ', $why ) . '.' : '' );
		} else {
			$out['verdict'] = 'Not served from cache, but no blocking rule was found.' . ( self::enabled() ? ' See the log lines below for the reason.' : ' Turn on debug logging, run this check again, and the exact reason will be listed here.' );
		}

		set_transient( self::URLCHECK, $out, MONTH_IN_SECONDS );
		self::log( 'check', 'URL check ' . $url . ': ' . $out['verdict'] );
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Report
	 * ------------------------------------------------------------------ */

	private static function fmt( $v ) {
		if ( is_bool( $v ) ) {
			return $v ? 'yes' : 'no';
		}
		if ( null === $v || '' === $v ) {
			return '-';
		}
		if ( is_array( $v ) ) {
			return implode( "\n", array_map( array( __CLASS__, 'fmt' ), $v ) );
		}
		return (string) $v;
	}

	public static function report() {
		global $wp_version, $wpdb;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$server  = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown';
		$mods    = function_exists( 'apache_get_modules' ) ? apache_get_modules() : null;
		$modrow  = array();
		foreach ( array( 'mod_rewrite', 'mod_headers', 'mod_expires', 'mod_deflate' ) as $mod ) {
			$modrow[ $mod ] = null === $mods ? 'unknown (PHP is not an Apache module, e.g. PHP-FPM or LiteSpeed)' : ( in_array( $mod, $mods, true ) ? 'loaded' : 'NOT loaded' );
		}

		$all     = get_plugins();
		$active  = (array) get_option( 'active_plugins', array() );
		$plugins = array();
		$suspect = array();
		foreach ( $active as $file ) {
			$name      = isset( $all[ $file ] ) ? $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'] : $file;
			$plugins[] = $name;
			if ( 0 !== strpos( $file, 'speedlane-cache/' ) && preg_match( '/cache|rocket|w3-total|litespeed|autoptimize|optimi[sz]|perfmatters|swift-performance|wp-fastest/i', $file ) ) {
				$suspect[] = $name;
			}
		}

		$theme = wp_get_theme();
		$stats = SLC_Cache::stats( true );

		// .htaccess.
		$ht_file   = SLC_Htaccess::file();
		$ht_exists = file_exists( $ht_file );
		$ht        = $ht_exists ? (string) @file_get_contents( $ht_file ) : '';
		$block     = '';
		if ( preg_match( '/' . preg_quote( SLC_Htaccess::BEGIN, '/' ) . '.*?' . preg_quote( SLC_Htaccess::END, '/' ) . '/s', $ht, $m ) ) {
			$block = $m[0];
		}
		$expected = SLC_Htaccess::build_block();

		$perms = is_dir( SLC_CACHE_DIR ) ? substr( sprintf( '%o', fileperms( SLC_CACHE_DIR ) ), -4 ) : '-';
		$free  = function_exists( 'disk_free_space' ) ? @disk_free_space( SLC_CACHE_DIR ) : false;

		$next_expire  = wp_next_scheduled( 'slc_expire' );
		$next_preload = wp_next_scheduled( SLC_Preload::HOOK );
		$last_purge   = (int) get_option( 'slc_last_purge' );
		$last_preload = (int) get_option( 'slc_last_preload' );

		$report = array(
			'Plugin'      => array(
				'Speedlane Cache version' => SLC_VERSION,
				'Page cache enabled'      => (bool) SLC_Settings::get( 'cache_enabled' ),
				'Cached pages'            => $stats['pages'] . ' (' . size_format( $stats['bytes'] ) . ')',
				'Minified files'          => $stats['min_files'] . ' (' . size_format( $stats['min_bytes'] ) . ')',
				'Pre-compressed copies'   => ( SLC_Cache::precompress_enabled() ? 'on (' . implode( ', ', SLC_Cache::available_encodings() ) . ')' : 'off' ) . ', ' . $stats['pre_files'] . ' files (' . size_format( $stats['pre_bytes'] ) . ')',
				'Local font stylesheets'  => $stats['fonts'],
				'Preload queue'           => SLC_Preload::remaining() . ' URLs waiting',
				'Preload order / load'    => ( SLC_Preload::by_traffic() ? 'most visited first' : 'recently modified first' ) . ', ' . SLC_Preload::batch_size() . ' pages per batch, ' . (int) SLC_Settings::get( 'preload_delay' ) . ' ms pause, ' . ( (int) SLC_Settings::get( 'preload_max_load' ) > 0 ? 'waits above ' . (int) SLC_Settings::get( 'preload_max_load' ) . '% of ' . SLC_Preload::cpu_cores() . ' CPU cores (load now ' . ( null === SLC_Preload::server_load() ? 'unknown' : number_format( SLC_Preload::server_load(), 2 ) ) . ')' : 'no load check' ),
				'Safety net'              => SLC_Settings::get( 'guard_enabled' ) ? ( SLC_Settings::get( 'guard_auto' ) ? 'on, turns off automatically' : 'on, notify only' ) . ', ' . (int) SLC_Settings::get( 'guard_threshold' ) . ' visitors needed; ' . count( SLC_Guard::pages() ) . ' pages have a switch' : 'off',
				'Last full purge'         => $last_purge ? gmdate( 'Y-m-d H:i:s', $last_purge ) . ' UTC' : 'never',
				'Last preload started'    => $last_preload ? gmdate( 'Y-m-d H:i:s', $last_preload ) . ' UTC' : 'never',
				'Next expiry job (cron)'  => $next_expire ? gmdate( 'Y-m-d H:i:s', $next_expire ) . ' UTC' : 'NOT scheduled',
				'Last expiry run'         => get_option( 'slc_last_expire' ) ? gmdate( 'Y-m-d H:i:s', (int) get_option( 'slc_last_expire' ) ) . ' UTC' : 'never',
				'Oldest cached page'      => ! empty( $stats['oldest'] ) ? gmdate( 'Y-m-d H:i:s', (int) $stats['oldest'] ) . ' UTC (lifespan ' . (int) SLC_Settings::get( 'cache_lifespan' ) . ' h)' : 'none',
				'Expiry health'           => SLC_Cache::expiry_health()[1],
				'Cacheable hostnames'     => implode( ', ', SLC_Cache::allowed_hosts() ),
				'Next preload batch'      => $next_preload ? gmdate( 'Y-m-d H:i:s', $next_preload ) . ' UTC' : 'none queued',
				'Last .htaccess error'    => (string) get_option( 'slc_htaccess_error' ),
				'Stampede protection'     => (bool) SLC_Settings::get( 'cache_lock' ),
				'Preload from sitemap'    => (bool) SLC_Settings::get( 'preload_sitemap' ),
				'Last sitemap preload'    => self::sitemap_status(),
			),
			'Site'        => array(
				'Home URL'          => home_url( '/' ),
				'Site URL'          => site_url( '/' ),
				'WordPress'         => $wp_version,
				'Locale'            => get_locale(),
				'Permalinks'        => get_option( 'permalink_structure' ) ? get_option( 'permalink_structure' ) : 'Plain (page cache will not work)',
				'HTTPS'             => SLC_Cache::is_https(),
				'X-Forwarded-Proto' => isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) : 'not sent',
				'Connecting address' => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown',
				'Visitor address (CF-Connecting-IP trusted)' => SLC_Cache::client_ip() ? SLC_Cache::client_ip() : 'unknown',
				'Proxy header trusted from any address' => SLC_Cache::trusts_forwarded_proto(),
				'SSL certificate check on own requests' => SLC_Cache::ssl_verify(),
				'Hosts with the certificate check off' => SLC_Cache::ssl_relaxed_hosts() ? implode( ', ', array_keys( SLC_Cache::ssl_relaxed_hosts() ) ) : 'none',
				'Theme'             => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) . ( $theme->parent() ? ' (child of ' . $theme->parent()->get( 'Name' ) . ')' : '' ),
				'Elementor'         => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : 'not detected',
				'WooCommerce'       => defined( 'WC_VERSION' ) ? WC_VERSION : 'not detected',
				'External object cache' => wp_using_ext_object_cache(),
				'Object cache engine' => SLC_ObjectCache::engine() ? SLC_ObjectCache::engine() : 'none',
				'Clear all also flushes it' => (bool) SLC_Settings::get( 'objcache_flush' ),
				'WP_DEBUG'          => defined( 'WP_DEBUG' ) && WP_DEBUG,
				'WP_CACHE constant' => defined( 'WP_CACHE' ) && WP_CACHE,
				'advanced-cache.php drop-in' => file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ),
				'DISABLE_WP_CRON'   => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
				'ALTERNATE_WP_CRON' => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
				'Multisite'         => is_multisite(),
			),
			'Server'      => array(
				'Web server'       => $server,
				'Detected as'      => SLC_Server::label() . ( SLC_Server::uses_htaccess() ? ' (uses .htaccess)' : ' (does not read .htaccess: Nginx rules needed)' ),
				'Fast path test'   => SLC_Server::last_test() ? ( SLC_Server::last_test()['ok'] ? 'last self-test: served without PHP' : 'last self-test: not served without PHP' ) . ', ' . gmdate( 'Y-m-d H:i:s', SLC_Server::last_test()['time'] ) . ' UTC' : 'no self-test yet',
				'PHP'              => PHP_VERSION . ' (' . php_sapi_name() . ')',
				'Database'         => $wpdb->db_version(),
				'Memory limit'     => ini_get( 'memory_limit' ),
				'Max execution'    => ini_get( 'max_execution_time' ) . ' s',
				'cURL'             => extension_loaded( 'curl' ),
				'mbstring'         => extension_loaded( 'mbstring' ),
				'DOCUMENT_ROOT'    => isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '-',
				'ABSPATH'          => ABSPATH,
			) + $modrow,
			'Cache files' => array(
				'Cache folder'               => SLC_CACHE_DIR,
				'Exists'                     => is_dir( SLC_CACHE_DIR ),
				'Writable'                   => is_dir( SLC_CACHE_DIR ) && wp_is_writable( SLC_CACHE_DIR ),
				'Permissions'                => $perms,
				'Free disk space'            => $free ? size_format( $free ) : 'unknown',
				'Pages folder inside docroot' => false !== SLC_Htaccess::pages_rel_path() ? SLC_Htaccess::pages_rel_path() : 'NO (only the slower but safe route can serve pages)',
			),
			'.htaccess'   => array(
				'File'                    => $ht_file,
				'Exists'                  => $ht_exists,
				'Writable'                => $ht_exists ? is_writable( $ht_file ) : is_writable( dirname( $ht_file ) ),
				'Backup exists (.slc-backup)' => file_exists( $ht_file . '.slc-backup' ),
				'Speedlane block present' => '' !== $block,
				'Block is at the top'     => '' !== $block && 0 === strpos( ltrim( $ht ), SLC_Htaccess::BEGIN ),
				'Block matches current settings' => '' !== $block && trim( $block ) === trim( $expected ),
				'Current block'           => '' !== $block ? $block : '(none)',
			),
			'Nginx rules' => SLC_Server::needs_manual_rules() ? array(
				'Generated rules' => SLC_Nginx::problem() ? SLC_Nginx::problem() : SLC_Nginx::pages_block(),
			) : array( 'Needed' => false ),
			'Refresh and Cloudflare rule' => array(
				'Refresh queue'      => SLC_Refresh::remaining() . ' URLs',
				'Cloudflare cache rule' => SLC_Cloudflare::rule_state() ? SLC_Cloudflare::rule_state() : 'not created or checked',
			),
			'Settings'    => SLC_Settings::all_safe(),
			'Possible conflicts' => array(
				'Other cache/optimizer plugins' => $suspect ? $suspect : 'none detected',
			),
			'Active plugins' => array(
				'Plugins' => $plugins,
			),
		);

		return apply_filters( 'slc_debug_report', $report );
	}

	private static function sitemap_status() {
		$st = get_option( SLC_Preload::SITEMAP_STATUS );
		if ( ! is_array( $st ) ) {
			return 'not run yet';
		}
		return gmdate( 'Y-m-d H:i:s', (int) $st['time'] ) . ' UTC: ' . (int) $st['urls'] . ' URLs' . ( $st['source'] ? ' from ' . $st['source'] : '' ) . ( $st['error'] ? ' (' . $st['error'] . ')' : '' );
	}

	private static function log_lines() {
		self::flush();
		$log = get_option( self::LOG, array() );
		$out = array();
		if ( is_array( $log ) ) {
			foreach ( array_reverse( $log ) as $row ) {
				if ( is_array( $row ) && 3 === count( $row ) ) {
					$out[] = $row[0] . ' [' . $row[1] . '] ' . $row[2];
				}
			}
		}
		return $out;
	}

	private static function full_report() {
		$until = (int) get_option( self::UNTIL, 0 );
		return array(
			'generated'      => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'debug_logging'  => self::enabled() ? 'on until ' . gmdate( 'Y-m-d H:i:s', $until ) . ' UTC' : 'off',
			'sections'       => self::report(),
			'self_test'      => get_transient( self::TEST ),
			'url_check'      => get_transient( self::URLCHECK ),
			'log_newest_first' => self::log_lines(),
		);
	}

	private static function to_text( $data ) {
		$t   = "Speedlane Cache debug report\nGenerated: " . $data['generated'] . "\nDebug logging: " . $data['debug_logging'] . "\n";
		$row = function ( $label, $value ) {
			$value = self::fmt( $value );
			return false !== strpos( $value, "\n" ) ? $label . ":\n    " . str_replace( "\n", "\n    ", $value ) . "\n" : $label . ': ' . $value . "\n";
		};
		foreach ( $data['sections'] as $title => $rows ) {
			$t .= "\n== " . $title . " ==\n";
			foreach ( $rows as $label => $value ) {
				$t .= $row( $label, $value );
			}
		}
		$t .= "\n== Self-test ==\n";
		if ( empty( $data['self_test'] ) ) {
			$t .= "not run yet\n";
		} else {
			$t .= 'Run: ' . $data['self_test']['time'] . "\nURL: " . $data['self_test']['url'] . "\nVerdict: " . $data['self_test']['verdict'] . "\n";
			foreach ( $data['self_test']['requests'] as $r ) {
				$parts = array();
				foreach ( $r as $k => $v ) {
					$parts[] = $k . '=' . self::fmt( $v );
				}
				$t .= '  ' . implode( ', ', $parts ) . "\n";
			}
		}
		$t .= "\n== URL check ==\n";
		if ( empty( $data['url_check'] ) ) {
			$t .= "not run yet\n";
		} else {
			$c  = $data['url_check'];
			$t .= 'Run: ' . $c['time'] . "\nURL: " . $c['url'] . "\nVerdict: " . $c['verdict'] . "\n";
			foreach ( $c['rows'] as $row ) {
				$t .= '  [' . $row[0] . '] ' . $row[1] . ': ' . $row[2] . "\n";
			}
			foreach ( $c['requests'] as $r ) {
				$parts = array();
				foreach ( $r as $k => $v ) {
					if ( 0 !== strpos( $k, '_' ) ) {
						$parts[] = $k . '=' . self::fmt( $v );
					}
				}
				$t .= '  request: ' . implode( ', ', $parts ) . "\n";
				if ( ! empty( $r['_reasons'] ) ) {
					$t .= '    reasons: ' . implode( '; ', $r['_reasons'] ) . "\n";
				}
			}
			foreach ( $c['log'] as $line ) {
				$t .= '  log: ' . $line . "\n";
			}
		}
		$t .= "\n== Log (newest first) ==\n" . ( $data['log_newest_first'] ? implode( "\n", $data['log_newest_first'] ) : '(empty)' ) . "\n";
		return $t;
	}

	/* ------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------ */

	public static function handle_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( 'slc_debug' );
		$do  = isset( $_POST['slc_do'] ) ? sanitize_key( wp_unslash( $_POST['slc_do'] ) ) : '';
		$msg = '';
		switch ( $do ) {
			case 'enable':
				self::set_enabled( true );
				$msg = 'debug_on';
				break;
			case 'disable':
				self::set_enabled( false );
				$msg = 'debug_off';
				break;
			case 'clear_log':
				self::$buffer = array();
				update_option( self::LOG, array(), false );
				$msg = 'debug_cleared';
				break;
			case 'test':
				self::run_test();
				$msg = 'debug_tested';
				break;
			case 'check_url':
				self::check_url( isset( $_POST['slc_url'] ) ? sanitize_text_field( wp_unslash( $_POST['slc_url'] ) ) : '' );
				$msg = 'debug_checked';
				break;
		}
		wp_safe_redirect( SLC_Admin::page_url( SLC_Admin::return_tab( 'debug' ), $msg ? array( 'slc_msg' => $msg ) : array() ) );
		exit;
	}

	public static function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( 'slc_debug_export' );
		$txt  = isset( $_GET['format'] ) && 'txt' === $_GET['format'];
		$data = self::full_report();
		$out  = $txt ? self::to_text( $data ) : wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		if ( ! empty( $_GET['redact'] ) ) {
			$hosts = array( wp_parse_url( home_url(), PHP_URL_HOST ), wp_parse_url( site_url(), PHP_URL_HOST ) );
			foreach ( SLC_Cache::allowed_hosts() as $allowed ) {
				$hosts[] = preg_replace( '/:\d+$/', '', $allowed ); // www twin and extra hostnames too.
			}
			$hosts = array_unique( array_filter( $hosts ) );
			usort(
				$hosts,
				function ( $a, $b ) {
					return strlen( $b ) - strlen( $a ); // Longest first, so www.x.com is replaced before x.com.
				}
			);
			foreach ( $hosts as $host ) {
				$out = str_ireplace( $host, 'example.com', $out );
			}
			// Every address that identifies you or the server: yours, the proxy's, and the server's own.
			$ips = array();
			foreach ( array( 'REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_TRUE_CLIENT_IP', 'SERVER_ADDR', 'LOCAL_ADDR' ) as $key ) {
				if ( empty( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
					continue;
				}
				foreach ( explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) ) as $one ) {
					$one = trim( $one );
					if ( false !== filter_var( $one, FILTER_VALIDATE_IP ) ) {
						$ips[] = $one;
					}
				}
			}
			$ips[] = SLC_Cache::client_ip();
			$ips   = array_unique( array_filter( $ips ) );
			usort(
				$ips,
				function ( $a, $b ) {
					return strlen( $b ) - strlen( $a ); // Longest first, so 10.0.0.12 goes before 10.0.0.1.
				}
			);
			foreach ( $ips as $ip ) {
				$out = str_replace( $ip, '[ip hidden]', $out );
				$out = str_replace( trim( (string) wp_json_encode( $ip ), '"' ), '[ip hidden]', $out ); // JSON-escaped form (IPv6, slashes).
			}
			$out = str_replace( untrailingslashit( ABSPATH ), '/path/to/site', $out );
			if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
				$out = str_replace( untrailingslashit( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ), '/path/to/docroot', $out );
			}
		}

		nocache_headers();
		header( 'Content-Type: ' . ( $txt ? 'text/plain' : 'application/json' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="speedlane-debug-' . gmdate( 'Ymd-His' ) . ( $txt ? '.txt' : '.json' ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $out; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/* ------------------------------------------------------------------
	 * Screen
	 * ------------------------------------------------------------------ */

	private static function action_form( $do, $label, $class = 'secondary' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="slc-form-inline-block">';
		echo '<input type="hidden" name="action" value="slc_debug"><input type="hidden" name="slc_do" value="' . esc_attr( $do ) . '">';
		wp_nonce_field( 'slc_debug' );
		self::return_field();
		submit_button( $label, $class, 'submit', false );
		echo '</form>';
	}

	/** Hidden field that brings the person back to the Test tab when the button is pressed there. */
	private static function return_field() {
		if ( isset( $_GET['tab'] ) && 'test' === $_GET['tab'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<input type="hidden" name="slc_return" value="test">';
		}
	}

	private static function cell( $value ) {
		$text = self::fmt( $value );
		if ( false !== strpos( $text, "\n" ) ) {
			return '<pre class="slc-pre-cell">' . esc_html( $text ) . '</pre>';
		}
		return esc_html( $text );
	}

	public static function render_self_test() {
		echo '<h2>Self-test</h2><p>Requests the home page twice as a logged-out visitor. The second request should be a cache HIT.</p>';
		self::action_form( 'test', 'Run self-test', 'primary' );
		$test = get_transient( self::TEST );
		if ( is_array( $test ) ) {
			echo '<p><strong>' . esc_html( $test['verdict'] ) . '</strong><br><span class="description">Run ' . esc_html( $test['time'] ) . ' &middot; ' . esc_html( $test['url'] ) . '</span></p>';
			echo '<table class="widefat striped slc-maxw-900"><tbody>';
			foreach ( $test['requests'] as $r ) {
				$parts = array();
				foreach ( $r as $k => $v ) {
					$parts[] = $k . ': ' . self::fmt( $v );
				}
				echo '<tr><td>' . esc_html( implode( '  |  ', $parts ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
	}

	public static function render_url_check() {
		$dir = self::home_path();
		echo '<h2>Check this URL</h2><p>Paste a URL or a path such as <code>/about/</code> to see whether it is cached and, if not, why. It requests the page twice, which also warms it.</p>';
		if ( '' !== $dir ) {
			echo '<p class="description">' . esc_html( 'This site lives in the folder ' . $dir . '/, so a path is read from there: /about/ checks ' . home_url( '/about/' ) . '. Type / for the home page.' ) . '</p>';
		}
		$check = get_transient( self::URLCHECK );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="slc_debug"><input type="hidden" name="slc_do" value="check_url">';
		wp_nonce_field( 'slc_debug' );
		self::return_field();
		echo '<input type="text" name="slc_url" class="regular-text slc-w-420" placeholder="' . esc_attr( '/about/ or ' . home_url( '/about/' ) ) . '" value="' . esc_attr( is_array( $check ) ? $check['input'] : '' ) . '"> ';
		submit_button( 'Check URL', 'primary', 'submit', false );
		echo '</form>';
		if ( is_array( $check ) ) {
			$icons = array(
				'ok'   => '<span class="slc-ico is-ok">&#10003;</span>',
				'fail' => '<span class="slc-ico is-bad">&#10007;</span>',
				'warn' => '<span class="slc-ico is-warn">!</span>',
				'info' => '<span class="slc-ico is-info">&bull;</span>',
			);
			echo '<p class="slc-mt-12"><strong>' . esc_html( $check['verdict'] ) . '</strong>';
			if ( $check['url'] ) {
				echo '<br><span class="description">' . esc_html( $check['url'] ) . ' &middot; ' . esc_html( $check['time'] ) . '</span>';
			}
			echo '</p>';
			if ( $check['rows'] ) {
				echo '<table class="widefat striped slc-maxw-900"><tbody>';
				foreach ( $check['rows'] as $row ) {
					echo '<tr><td class="slc-w-24">' . $icons[ $row[0] ] . '</td><th class="slc-w-160">' . esc_html( $row[1] ) . '</th><td>' . esc_html( $row[2] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
				}
				foreach ( $check['requests'] as $r ) {
					$parts = array();
					foreach ( $r as $k => $v ) {
						if ( 0 !== strpos( $k, '_' ) ) {
							$parts[] = $k . ': ' . self::fmt( $v );
						}
					}
					echo '<tr><td></td><th>Request ' . (int) $r['request'] . '</th><td>' . esc_html( implode( '  |  ', $parts ) ) . '</td></tr>';
				}
				echo '</tbody></table>';
			}
			if ( $check['log'] ) {
				echo '<p class="slc-mb-4"><strong>Log lines about this URL</strong></p><pre class="slc-pre-log">' . esc_html( implode( "\n", $check['log'] ) ) . '</pre>';
			}
		}
	}

	public static function render() {
		$until = (int) get_option( self::UNTIL, 0 );

		echo '<h2>Debug report</h2>';
		echo '<p>Download everything needed to diagnose a problem: environment, status, settings, the current <code>.htaccess</code> block, the last self-test and the debug log. Passwords and keys are never included.</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="slc_debug_export">';
		wp_nonce_field( 'slc_debug_export', '_wpnonce', false );
		echo '<select name="format"><option value="json">JSON (.json)</option><option value="txt">Text (.txt)</option></select> ';
		echo '<label class="slc-mx-8"><input type="checkbox" name="redact" value="1"> Hide domain name, server paths and IP addresses</label>';
		submit_button( 'Download report', 'primary', 'submit', false );
		echo '</form>';

		self::render_self_test();
		self::render_url_check();

		echo '<h2>Debug log</h2>';
		if ( self::enabled() ) {
			echo '<p><span class="slc-ico is-ok">&#9679;</span> Logging is <strong>on</strong> until ' . esc_html( gmdate( 'Y-m-d H:i', $until ) ) . ' UTC, then it switches itself off. It records purges, preloads, cached pages, .htaccess writes and the reason a page was <em>not</em> cached (cookies, no-cache headers, excluded URLs...).</p>';
			self::action_form( 'disable', 'Stop logging' );
		} else {
			echo '<p><span class="slc-ico is-off">&#9679;</span> Logging is <strong>off</strong>. Turn it on, browse the site in a private window, then come back here (or download the report).</p>';
			self::action_form( 'enable', 'Start logging for ' . self::HOURS . ' hours', 'primary' );
		}
		self::action_form( 'clear_log', 'Clear log' );
		$lines = self::log_lines();
		echo '<textarea readonly rows="14" class="large-text code slc-mt-6" onclick="this.select()" placeholder="No log entries yet.">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea>';
		echo '<p class="description">Newest first. Last ' . (int) self::MAX . ' entries are kept.</p>';

		foreach ( self::report() as $title => $rows ) {
			echo '<h2>' . esc_html( $title ) . '</h2><table class="widefat striped slc-maxw-900"><tbody>';
			foreach ( $rows as $label => $value ) {
				echo '<tr><th class="slc-w-260">' . esc_html( $label ) . '</th><td>' . self::cell( $value ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tbody></table>';
		}
	}
}
