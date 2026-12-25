<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Cache: phone copies, request path and host, and which query strings get their own saved copy.
 * Moved out of class-slc-cache.php in 1.46.0 without any change to the code.
 */
trait SLC_Cache_Keys {

	/**
	 * Secret part of a member copy's file name, so its address cannot be guessed on a server that
	 * ignores the blocking rules (Nginx without them, AllowOverride None).
	 */
	private static function role_file_token( $role ) {
		return substr( hash_hmac( 'sha256', 'slc-role-file|' . $role, wp_salt( 'auth' ) ), 0, 20 );
	}

	public static function variant_suffix() {
		$role = self::request_role_key();
		return ( self::is_https() ? '-https' : '' ) . self::key_suffix( self::query_key() ) . ( is_string( $role ) && '' !== $role ? '.r-' . $role . '~' . self::role_file_token( $role ) : '' ) . ( self::is_mobile_request() ? self::MOBILE_SUFFIX : '' );
	}

	/* ------------------------------------------------------------------
	 * Separate cache for phones
	 *
	 * Off unless "Keep a separate saved copy for phones" is on. Then a visitor whose browser name
	 * contains one of the listed words (the user agent) gets "index.mobile.html" instead of
	 * "index.html". The Apache and Nginx rules use the very same word list (mobile_patterns()), so
	 * the web server and PHP always agree on which copy a visitor gets. Tablets are treated as
	 * phones or as desktops by the list, not by screen size (the server cannot know that).
	 * ------------------------------------------------------------------ */



	public static function mobile_enabled() {
		return (bool) SLC_Settings::get( 'cache_mobile' );
	}

	/**
	 * Words (plain text) that mark a browser as a phone: the "Phone browsers" list plus the names
	 * Speedlane's own preload and refresh requests use when they build the phone copy.
	 */
	public static function mobile_patterns() {
		$out = array();
		foreach ( SLC_Settings::lines( 'cache_mobile_agents' ) as $word ) {
			$word = trim( (string) $word );
			if ( '' !== $word && 1 === preg_match( '#^[A-Za-z0-9_\-./ ]{1,40}$#', $word ) ) {
				$out[] = $word;
			}
		}
		$out[] = 'SpeedlanePreload-Mobile';
		$out[] = 'SpeedlaneRefresh-Mobile';
		return array_slice( array_values( array_unique( $out ) ), 0, 40 );
	}

	/** True when the separate phone cache is on and this visitor's browser is on the phone list. */
	public static function is_mobile_request() {
		if ( null !== self::$mobile ) {
			return self::$mobile;
		}
		self::$mobile = false;
		if ( self::mobile_enabled() && ! empty( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ) {
			$ua = $_SERVER['HTTP_USER_AGENT'];
			foreach ( self::mobile_patterns() as $word ) {
				if ( false !== stripos( $ua, $word ) ) {
					self::$mobile = true;
					break;
				}
			}
		}
		return self::$mobile;
	}

	/** Is this cache file the phone copy of a page? */
	public static function is_mobile_file( $file ) {
		return 1 === preg_match( '/\.mobile\.html$/', (string) $file );
	}

	/** File name part for a query key from query_key(): "" or ".q-lang~fr+sort~asc". */
	public static function key_suffix( $key ) {
		if ( ! is_string( $key ) || '' === $key ) {
			return '';
		}
		return '.q-' . str_replace( array( '=', '&' ), array( '~', '+' ), $key );
	}

	private static function valid_path( $path ) {
		if ( false !== strpos( $path, '..' ) || false !== strpos( $path, '//' ) ) {
			return false;
		}
		return 1 === preg_match( '#^[\p{L}\p{N}\p{M}_\-./~]*$#u', $path );
	}

	/**
	 * Decoded request path that always ends with "/", or false when not cacheable.
	 */
	public static function request_path() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '';
		return self::normalize_path( wp_parse_url( $uri, PHP_URL_PATH ) );
	}

	/** Decoded URL path that always ends with "/", or false when it can not be cached. */
	public static function normalize_path( $path ) {
		if ( ! is_string( $path ) || '' === $path ) {
			return false;
		}
		$path = rawurldecode( $path );
		if ( '/' !== substr( $path, -1 ) ) {
			// "/foo.html" style URLs are not cached; "/foo" is treated as "/foo/".
			$last = substr( $path, strrpos( $path, '/' ) + 1 );
			if ( false !== strpos( $last, '.' ) ) {
				return false;
			}
			$path .= '/';
		}
		return self::valid_path( $path ) ? $path : false;
	}

	/** Raw, lower-cased Host header when it is syntactically valid, else false. */
	private static function raw_host() {
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( $_SERVER['HTTP_HOST'] ) : '';
		return preg_match( '/^[a-z0-9.\-]+(:\d+)?$/', $host ) ? $host : false;
	}

	/**
	 * Hosts this site may be cached under: the Home and Site URL hosts, their www / non-www twin,
	 * the "Extra hostnames" setting and the slc_allowed_hosts filter. A request for any other
	 * Host header is never cached, so nobody can fill the pages folder with made-up hostnames.
	 */

	public static function allowed_hosts() {
		if ( null !== self::$hosts_cache ) {
			return self::$hosts_cache;
		}
		$hosts = array();
		foreach ( array( 'home', 'siteurl' ) as $option ) {
			$p = wp_parse_url( (string) get_option( $option ) );
			if ( empty( $p['host'] ) ) {
				continue;
			}
			$h    = strtolower( $p['host'] );
			$twin = 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : 'www.' . $h;
			foreach ( array( $h, $twin ) as $name ) {
				$hosts[] = $name;
				if ( ! empty( $p['port'] ) ) {
					$hosts[] = $name . ':' . $p['port'];
				}
			}
		}
		$extra = array_map( 'strtolower', SLC_Settings::lines( 'cache_extra_hosts' ) );
		$hosts = array_merge( $hosts, $extra, array_map( 'strtolower', (array) apply_filters( 'slc_allowed_hosts', array() ) ) );
		$hosts = array_values(
			array_unique(
				array_filter(
					$hosts,
					function ( $h ) {
						return is_string( $h ) && 1 === preg_match( '/^[a-z0-9.\-]+(:\d+)?$/', $h );
					}
				)
			)
		);
		return self::$hosts_cache = $hosts;
	}

	/** The request's Host header when it belongs to this site, else false. */
	public static function request_host() {
		$host = self::raw_host();
		return ( $host && in_array( $host, self::allowed_hosts(), true ) ) ? $host : false;
	}

	/**
	 * Parsed "Cache these URL parameters" setting: parameter name => null (any safe value) or an
	 * array of the only values that get a cached copy. Lines look like "lang" or "lang=en,fr,de".
	 * Names are case-sensitive, because WordPress sees ?Lang= and ?lang= as different parameters.
	 */

	/** Forget the parsed rules and the request's role (used after settings change, and by the tests). */
	public static function reset_runtime() {
		self::$vary        = null;
		self::$role        = null;
		self::$mobile      = null;
		self::$hosts_cache = null;
	}

	public static function vary_rules() {
		if ( null !== self::$vary ) {
			return self::$vary;
		}
		$rules = array();
		foreach ( SLC_Settings::lines( 'cache_vary_params' ) as $line ) {
			$parts = explode( '=', $line, 2 );
			$name  = trim( $parts[0] );
			// "noslc" and "slc_*" are Speedlane's own switches and must never get a cached copy.
			if ( 1 !== preg_match( '/^[A-Za-z0-9_\-]+$/', $name ) || 'noslc' === strtolower( $name ) || 0 === stripos( $name, 'slc_' ) ) {
				continue;
			}
			if ( isset( $parts[1] ) && '' !== trim( $parts[1] ) ) {
				$values = array();
				foreach ( explode( ',', $parts[1] ) as $v ) {
					$v = trim( $v );
					if ( 1 === preg_match( '/^[A-Za-z0-9_.\-]{1,64}$/', $v ) ) {
						$values[] = $v;
					}
				}
				if ( ! $values ) {
					continue; // Only invalid values listed: do not turn it into "any value".
				}
				$rules[ $name ] = isset( $rules[ $name ] ) && is_array( $rules[ $name ] ) ? array_values( array_unique( array_merge( $rules[ $name ], $values ) ) ) : $values;
			} else {
				$rules[ $name ] = null;
			}
		}
		return self::$vary = $rules;
	}

	/**
	 * What the query string means for the cache:
	 *  - ""      empty, or only ignored (tracking) parameters: the normal cached copy is used;
	 *  - "a=b"   it holds "Cache these URL parameters": a separate copy per value (sorted, so
	 *            ?b=2&a=1 and ?a=1&b=2 share one file; ignored parameters are left out);
	 *  - false   any other parameter, or a value that is not allowed: never cached.
	 */
	public static function query_key( $qs = null ) {
		if ( null === $qs ) {
			$qs = isset( $_SERVER['QUERY_STRING'] ) ? $_SERVER['QUERY_STRING'] : '';
		}
		if ( '' === $qs ) {
			return '';
		}
		parse_str( $qs, $params );
		$ignore = array_map( 'strtolower', SLC_Settings::lines( 'cache_ignore_params' ) );
		$rules  = self::vary_rules();
		$key    = array();
		foreach ( $params as $name => $value ) {
			$name = (string) $name;
			if ( array_key_exists( $name, $rules ) ) {
				// Arrays (a[]=1), empty values and anything outside a safe character set are never cached.
				if ( ! is_string( $value ) || 1 !== preg_match( '/^[A-Za-z0-9_.\-]{1,64}$/', $value ) ) {
					return false;
				}
				if ( is_array( $rules[ $name ] ) && ! in_array( $value, $rules[ $name ], true ) ) {
					return false;
				}
				$key[ $name ] = $value;
			} elseif ( ! in_array( strtolower( $name ), $ignore, true ) ) {
				return false;
			}
		}
		if ( ! $key ) {
			return '';
		}
		ksort( $key, SORT_STRING );
		$out = array();
		foreach ( $key as $k => $v ) {
			$out[] = $k . '=' . $v;
		}
		$out = implode( '&', $out );
		return strlen( $out ) <= 150 ? $out : false;
	}

	/** True when the query string can be cached: empty, only ignored parameters, or chosen parameters. */
	public static function query_ok( $qs = null ) {
		return false !== self::query_key( $qs );
	}
}
