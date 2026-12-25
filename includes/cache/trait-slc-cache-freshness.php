<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Cache: where a saved page lives, how long it stays fresh, and the stale-while-revalidate refresh.
 * Moved out of class-slc-cache.php in 1.46.0 without any change to the code.
 */
trait SLC_Cache_Freshness {

	/* ------------------------------------------------------------------
	 * File locations
	 * ------------------------------------------------------------------ */

	public static function file_for( $host, $path, $suffix ) {
		return SLC_PAGES_DIR . '/' . $host . rtrim( $path, '/' ) . '/index' . $suffix . '.html';
	}

	public static function current_file() {
		$host = self::request_host();
		$path = self::request_path();
		if ( ! $host || false === $path ) {
			return false;
		}
		return self::file_for( $host, $path, self::variant_suffix() );
	}

	/** Cache file for an absolute URL (used by the preloader and purger). */
	public static function file_for_url( $url, $with_query = false, $mobile = false ) {
		$p    = wp_parse_url( $url );
		$qsfx = '';
		if ( empty( $p['host'] ) ) {
			return false;
		}
		if ( ! empty( $p['query'] ) ) {
			// Only the "why is this URL (not) cached" check looks up copies made for chosen parameters.
			$key = $with_query ? self::query_key( $p['query'] ) : false;
			if ( false === $key ) {
				return false;
			}
			$qsfx = self::key_suffix( $key );
		}
		$host = strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$path = rawurldecode( isset( $p['path'] ) ? $p['path'] : '/' );
		if ( '/' !== substr( $path, -1 ) ) {
			$path .= '/';
		}
		if ( ! self::valid_path( $path ) ) {
			return false;
		}
		$suffix = ( isset( $p['scheme'] ) && 'https' === $p['scheme'] ? '-https' : '' ) . $qsfx . ( $mobile ? self::MOBILE_SUFFIX : '' );
		return self::file_for( $host, $path, $suffix );
	}

	public static function is_fresh( $file ) {
		if ( ! $file || ! is_file( $file ) ) {
			return false;
		}
		$life = self::lifespan_seconds( $file );
		return $life <= 0 || ( time() - filemtime( $file ) ) <= $life;
	}

	/* ------------------------------------------------------------------
	 * Lifespan per page
	 *
	 * Setting "cache_lifespan_rules": one rule per line, "address = time". The address works like
	 * the never-cache list (matches the beginning, * is a wildcard, a closing $ means "exactly
	 * this address", and the word home means the front page). The time is a number of hours, or
	 * a number followed by h (hours) or d (days). 0 means the page never expires. The first
	 * matching line wins; pages that match no line use the general lifespan.
	 * ------------------------------------------------------------------ */


	/** The rules from the settings, parsed once per request. Lines that cannot be read are skipped. */
	public static function lifespan_rules() {
		if ( null !== self::$life_rules ) {
			return self::$life_rules;
		}
		$rules = array();
		foreach ( SLC_Settings::lines( 'cache_lifespan_rules' ) as $line ) {
			if ( 1 !== preg_match( '/^(.*\S)\s*[=|]\s*(\d+)\s*([hd]?)$/iu', $line, $m ) ) {
				continue;
			}
			$pattern = trim( $m[1] );
			if ( 'home' === strtolower( $pattern ) ) {
				$pattern = '/$';
			}
			$exact = '$' === substr( $pattern, -1 );
			if ( $exact ) {
				$pattern = substr( $pattern, 0, -1 );
			}
			if ( '' === $pattern || '/' !== $pattern[0] ) {
				continue;
			}
			$unit    = strtolower( $m[3] );
			$seconds = (int) $m[2] * ( 'd' === $unit ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
			$rules[] = array( '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . ( $exact ? '$' : '' ) . '#iu', $seconds, $line );
		}
		self::$life_rules = $rules;
		return $rules;
	}

	/** Address path (with a closing slash) of a cache file, or false. Like url_for_file() without the host and query. */
	private static function path_for_file( $file ) {
		$base = wp_normalize_path( SLC_PAGES_DIR ) . '/';
		$file = wp_normalize_path( (string) $file );
		if ( 0 !== strpos( $file, $base ) || false !== strpos( $file, '.r-' ) ) {
			return false;
		}
		if ( 1 !== preg_match( '#^[^/]+(/.*)?/index(-https)?(\.q-[^/]+?)?(\.mobile)?\.html$#', substr( $file, strlen( $base ) ), $m ) ) {
			return false;
		}
		return ( isset( $m[1] ) ? $m[1] : '' ) . '/';
	}

	/**
	 * How long this page may be kept: array( seconds, matching rule line or "" ). 0 seconds means
	 * it never expires. Member copies and pages that match no rule use the general lifespan.
	 */
	public static function lifespan_info( $file ) {
		$general = (int) SLC_Settings::get( 'cache_lifespan' ) * HOUR_IN_SECONDS;
		$rules   = self::lifespan_rules();
		if ( ! $rules ) {
			return array( $general, '' );
		}
		$path = self::path_for_file( $file );
		if ( false === $path ) {
			return array( $general, '' );
		}
		$paths = array( $path );
		$base  = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $base && 0 === strpos( $path, $base . '/' ) ) {
			$paths[] = substr( $path, strlen( $base ) );
		}
		foreach ( $rules as $rule ) {
			foreach ( $paths as $candidate ) {
				if ( preg_match( $rule[0], $candidate ) ) {
					return array( $rule[1], $rule[2] );
				}
			}
		}
		return array( $general, '' );
	}

	/** Seconds this page may be kept (0 = never expires). */
	public static function lifespan_seconds( $file ) {
		$info = self::lifespan_info( $file );
		return $info[0];
	}

	/* ------------------------------------------------------------------
	 * Stale while revalidate
	 *
	 * With "Serve expired pages while refreshing" on, an expired page is not deleted. The hourly
	 * expiry job (and a PHP-served visit) asks the site for a fresh copy in the background, and
	 * the old copy keeps being served until the new one replaces it, so no visitor waits on a
	 * cold page. A page that could not be refreshed within the stale window is deleted as before.
	 * ------------------------------------------------------------------ */

	public static function swr_enabled() {
		return (bool) SLC_Settings::get( 'cache_swr' ) && ( (int) SLC_Settings::get( 'cache_lifespan' ) > 0 || (bool) self::lifespan_rules() );
	}

	public static function swr_window_seconds() {
		return max( 1, (int) SLC_Settings::get( 'cache_swr_window' ) ) * HOUR_IN_SECONDS;
	}

	/** Can this expired file still be served while it is refreshed? */
	public static function swr_usable( $file ) {
		if ( ! $file || ! self::swr_enabled() || ! is_file( $file ) || self::is_role_file( $file ) ) {
			return false;
		}
		$life = self::lifespan_seconds( $file );
		if ( $life <= 0 ) {
			return false;
		}
		$age = time() - filemtime( $file );
		return $age > $life && $age <= $life + self::swr_window_seconds();
	}

	/** Member copies need a logged-in request to be rebuilt, so they are never refreshed in the background. */
	public static function is_role_file( $file ) {
		return 1 === preg_match( '/\.r-[^\/]*\.html$/', (string) $file );
	}

	/** Secret sent with Speedlane's own refresh request. Created on first use. */
	public static function refresh_key() {
		$key = get_option( 'slc_refresh_key' );
		if ( ! is_string( $key ) || strlen( $key ) < 20 ) {
			$key = wp_generate_password( 32, false );
			update_option( 'slc_refresh_key', $key, true );
		}
		return $key;
	}

	public static function is_refresh_request() {
		if ( empty( $_SERVER['HTTP_X_SLC_REFRESH'] ) || ! is_string( $_SERVER['HTTP_X_SLC_REFRESH'] ) ) {
			return false;
		}
		$key = get_option( 'slc_refresh_key' );
		return is_string( $key ) && '' !== $key && hash_equals( $key, $_SERVER['HTTP_X_SLC_REFRESH'] );
	}

	/** Public URL that produces the given cache file, or false. Reverse of file_for_url(). */
	public static function url_for_file( $file ) {
		$base = wp_normalize_path( SLC_PAGES_DIR ) . '/';
		$file = wp_normalize_path( (string) $file );
		if ( 0 !== strpos( $file, $base ) ) {
			return false;
		}
		$rel = substr( $file, strlen( $base ) );
		if ( 1 !== preg_match( '#^([^/]+)(/.*)?/index(-https)?(\.q-[^/]+?)?(\.mobile)?\.html$#', $rel, $m ) ) {
			return false;
		}
		if ( false !== strpos( $rel, '.r-' ) ) {
			return false;
		}
		$host  = $m[1];
		$path  = isset( $m[2] ) ? $m[2] : '';
		$query = '';
		if ( ! empty( $m[4] ) ) {
			$key   = str_replace( array( '~', '+' ), array( '=', '&' ), substr( $m[4], 3 ) );
			$query = '?' . $key;
		}
		return ( ! empty( $m[3] ) ? 'https' : 'http' ) . '://' . $host . $path . '/' . $query;
	}

	/** Build the page again in the background (own request, secret header). True when the file was replaced. */
	public static function refresh_file( $file ) {
		$url = self::url_for_file( $file );
		if ( ! $url || ! is_file( $file ) ) {
			return false;
		}
		if ( 0 === stripos( $url, 'https:' ) && ! self::ssl_verify( $url ) && ! ( defined( 'SLC_SSL_VERIFY' ) && ! SLC_SSL_VERIFY ) ) {
			SLC_Debug::log( 'refresh', 'skipped ' . $url . ': its certificate is not being checked, so the refresh secret is not sent' );
			return false;
		}
		$before = filemtime( $file );
		$res    = self::http_get(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'user-agent'  => self::is_mobile_file( $file ) ? 'SpeedlaneRefresh-Mobile/1.0 (WordPress)' : 'SpeedlaneRefresh/1.0 (WordPress)',
				'headers'     => array( 'X-SLC-Refresh' => self::refresh_key() ),
			)
		);
		clearstatcache( true, $file );
		$ok = ! is_wp_error( $res ) && is_file( $file ) && filemtime( $file ) > $before;
		SLC_Debug::log( 'refresh', ( $ok ? 'refreshed ' : 'could not refresh ' ) . $url );
		return $ok;
	}

	/**
	 * Delete every cached copy of one page and build the plain (logged-out) copy again right now.
	 * Returns true when a fresh file exists afterwards. Used by the admin-bar "Refresh this page".
	 * Copies for parameters, roles and the other scheme are only deleted; the next visit rebuilds them.
	 */
	public static function rebuild_url( $url ) {
		$file = self::file_for_url( $url );
		if ( ! $file ) {
			return false;
		}
		self::delete_url( $url ); // Also purges the page at Cloudflare, through the slc_url_deleted action.
		$res = self::http_get(
			$url,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'user-agent'  => 'SpeedlaneRefresh/1.0 (WordPress)',
			)
		);
		clearstatcache( true, $file );
		$ok = ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) && is_file( $file );
		SLC_Debug::log( 'refresh', ( $ok ? 'rebuilt ' : 'could not rebuild ' ) . $url );
		return $ok;
	}

	/** Forget that a refresh of this page was started a moment ago, so the next stale visit starts one again (used by the Test tab). */
	public static function forget_refresh_lock( $file ) {
		delete_transient( 'slc_rf_' . md5( (string) $file ) );
	}

	/** After the visitor got the stale page: refresh it once (not again for 2 minutes). */
	private static function schedule_refresh( $file ) {
		$lock = 'slc_rf_' . md5( $file );
		if ( get_transient( $lock ) ) {
			return;
		}
		set_transient( $lock, 1, 2 * MINUTE_IN_SECONDS );
		register_shutdown_function(
			function () use ( $file ) {
				ignore_user_abort( true );
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				}
				SLC_Cache::refresh_file( $file );
			}
		);
	}
}
