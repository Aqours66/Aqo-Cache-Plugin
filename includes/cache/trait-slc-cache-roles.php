<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Cache: saved pages for logged-in roles and members, bypass cookies and the URL exclusion rules.
 * Moved out of class-slc-cache.php in 1.46.0 without any change to the code.
 */
trait SLC_Cache_Roles {

	/* ------------------------------------------------------------------
	 * Logged-in visitors by role
	 *
	 * Off unless "Cache pages for logged-in roles" lists a role. Members of such a role share one
	 * cached copy per role (file suffix ".r-<role>"), served by PHP after WordPress has checked who
	 * is logged in, never by the cookie name alone. Roles that can edit content are never allowed.
	 * ------------------------------------------------------------------ */

	/** Role slugs from the setting that are safe to cache (no role that can edit posts). */
	public static function role_rules() {
		$out = array();
		foreach ( SLC_Settings::lines( 'cache_logged_in_roles' ) as $slug ) {
			if ( 1 !== preg_match( '/^[a-z0-9_\-]+$/', $slug ) ) {
				continue;
			}
			if ( function_exists( 'get_role' ) ) {
				$role = get_role( $slug );
				if ( ! $role || $role->has_cap( 'edit_posts' ) || $role->has_cap( 'manage_options' ) ) {
					continue;
				}
			}
			$out[] = $slug;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * "" for a visitor who is not logged in, the role key ("subscriber" or "customer+subscriber")
	 * for a logged-in member of allowed roles only, false for any other logged-in user.
	 */
	public static function request_role_key() {
		if ( null !== self::$role ) {
			return self::$role;
		}
		if ( ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'wp_get_current_user' ) ) {
			return ''; // Too early to know; the early PHP check still treats the login cookie as "never cache".
		}
		if ( ! is_user_logged_in() ) {
			return self::$role = '';
		}
		$allowed = self::role_rules();
		$user    = wp_get_current_user();
		$roles   = ( $user && ! empty( $user->roles ) ) ? array_values( (array) $user->roles ) : array();
		if ( ! $allowed || ! $roles ) {
			return self::$role = false;
		}
		foreach ( $roles as $r ) {
			if ( ! in_array( $r, $allowed, true ) ) {
				return self::$role = false;
			}
		}
		sort( $roles, SORT_STRING );
		$key  = implode( '+', $roles );
		$tier = self::member_tier_key( $user );
		if ( false === $tier ) {
			return self::$role = false; // The level could not be worked out, so this member gets a fresh page.
		}
		return self::$role = $key . ( '' !== $tier ? '~' . $tier : '' );
	}

	/** User field names from a setting: letters, digits, _ - . : only (anything else is dropped). */
	private static function meta_key_lines( $setting ) {
		$out = array();
		foreach ( SLC_Settings::lines( $setting ) as $k ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9_\-.:]+$/', $k ) ) {
				$out[] = $k;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** A user field value as plain text (arrays and objects as JSON), or "" when empty. */
	private static function meta_text( $value ) {
		if ( is_array( $value ) || is_object( $value ) ) {
			$value = function_exists( 'wp_json_encode' ) ? wp_json_encode( $value ) : json_encode( $value );
		}
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Extra part of the copy name that keeps membership levels apart when they share one role:
	 * "" when no level is set up, a short fingerprint of the member's level otherwise, false when
	 * the level cannot be read (the member then gets no saved copy).
	 * Fed by the "Give each membership level its own saved copy" setting and the
	 * slc_member_key_parts filter (array of strings; the filter receives the WP_User).
	 */
	private static function member_tier_key( $user ) {
		$parts = array();
		$keys  = self::meta_key_lines( 'cache_member_split' );
		if ( $keys ) {
			if ( ! function_exists( 'get_user_meta' ) || ! $user || empty( $user->ID ) ) {
				return false;
			}
			foreach ( $keys as $k ) {
				$parts[ $k ] = self::meta_text( get_user_meta( $user->ID, $k, true ) );
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			$extra = apply_filters( 'slc_member_key_parts', array(), $user );
			if ( ! is_array( $extra ) ) {
				return false;
			}
			foreach ( $extra as $i => $v ) {
				$parts[ 'f:' . $i ] = self::meta_text( $v );
			}
		}
		if ( ! $parts ) {
			return '';
		}
		ksort( $parts, SORT_STRING );
		return substr( md5( serialize( $parts ) ), 0, 10 );
	}

	private static function is_member_request() {
		$k = self::request_role_key();
		return is_string( $k ) && '' !== $k;
	}

	/** The admin bar shows the user's name and links, so it is switched off for cached roles. */
	public static function hide_admin_bar_for_cached_roles( $show ) {
		return self::is_member_request() ? false : $show;
	}

	/** WordPress sends no-cache headers to logged-in users; the cache would refuse such a page. */
	public static function role_headers( $headers ) {
		if ( self::is_member_request() && is_array( $headers ) ) {
			foreach ( array_keys( $headers ) as $name ) {
				if ( in_array( strtolower( (string) $name ), array( 'cache-control', 'expires', 'pragma' ), true ) ) {
					unset( $headers[ $name ] );
				}
			}
		}
		return $headers;
	}

	/** Serve the role copy once WordPress knows who is logged in. */
	public static function maybe_serve_role() {
		if ( is_admin() || ! SLC_Settings::get( 'cache_enabled' ) || ! self::is_member_request() || ! self::basic_ok() ) {
			return;
		}
		$path = self::request_path();
		if ( false === $path || self::url_excluded( $path ) ) {
			return;
		}
		$file = self::current_file();
		if ( $file && self::is_fresh( $file ) ) {
			self::serve( $file, 'HIT (php, role)', true );
		}
	}

	/**
	 * A page for members must not hold anything personal: nonces (tied to one user) or the user's
	 * own name or e-mail. Returns the reason to skip caching, or "".
	 */
	private static function member_page_problem( $html ) {
		if ( preg_match( '/_wpnonce|["\']nonce["\']\s*:|data-nonce\s*=/i', $html ) ) {
			return 'page for a cached role contains a nonce (it belongs to one user)';
		}
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		if ( $user && ! empty( $user->ID ) ) {
			// Exact text (login, display name, e-mail), also as it looks after HTML escaping.
			foreach ( array( 'user_login', 'display_name', 'user_email' ) as $field ) {
				$v = isset( $user->$field ) ? (string) $user->$field : '';
				if ( strlen( $v ) >= 3 && self::html_has( $html, $v ) ) {
					return 'page for a cached role contains the user\'s ' . $field;
				}
			}
			// Names a greeting is built from ("Hi Sam"). Matched as whole words so "Tom" is not found in "tomorrow".
			foreach ( array( 'first_name', 'last_name', 'nickname', 'user_nicename' ) as $field ) {
				$v = isset( $user->$field ) ? trim( (string) $user->$field ) : '';
				if ( strlen( $v ) >= 3 && self::html_has( $html, $v, true ) ) {
					return 'page for a cached role contains the user\'s ' . $field;
				}
			}
			// Values the site owner named (balance, points...), also written as money.
			if ( function_exists( 'get_user_meta' ) ) {
				foreach ( self::meta_key_lines( 'cache_member_block' ) as $k ) {
					$v = self::meta_text( get_user_meta( $user->ID, $k, true ) );
					if ( strlen( $v ) < 3 ) {
						continue;
					}
					$forms = array( $v );
					if ( is_numeric( $v ) ) {
						$forms[] = number_format( (float) $v, 2 );
						$forms[] = number_format( (float) $v, 2, ',', '.' );
						$forms[] = number_format( (float) $v, 0 );
						$forms[] = number_format( (float) $v, 0, ',', '.' );
					}
					foreach ( array_unique( $forms ) as $f ) {
						if ( strlen( $f ) >= 3 && self::html_has( $html, $f, true ) ) {
							return 'page for a cached role contains the user\'s value of "' . $k . '"';
						}
					}
				}
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			// A developer rule: return a reason (text) to keep the page out of the cache.
			$why = apply_filters( 'slc_member_page_problem', '', $html, $user );
			if ( is_string( $why ) && '' !== $why ) {
				return $why;
			}
		}
		return '';
	}

	/** True when the page holds the text, as typed or as HTML-escaped; $word = whole word only. */
	private static function html_has( $html, $needle, $word = false ) {
		$forms = array( $needle, htmlspecialchars( $needle, ENT_QUOTES, 'UTF-8' ), htmlspecialchars( $needle, ENT_NOQUOTES, 'UTF-8' ) );
		if ( function_exists( 'esc_html' ) ) {
			$forms[] = esc_html( $needle );
		}
		foreach ( array_unique( $forms ) as $f ) {
			if ( '' === $f ) {
				continue;
			}
			if ( ! $word ) {
				if ( false !== stripos( $html, $f ) ) {
					return true;
				}
			} elseif ( 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $f, '/' ) . '(?![\p{L}\p{N}])/iu', $html ) ) {
				return true;
			}
		}
		return false;
	}

	private static function has_bypass_cookie( $allow_login_cookie = false ) {
		if ( empty( $_COOKIE ) ) {
			return false;
		}
		$needles = array_merge(
			array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'woocommerce_items_in_cart', 'wp_woocommerce_session_' ),
			SLC_Settings::lines( 'cache_exclude_cookies' )
		);
		if ( $allow_login_cookie ) {
			// A logged-in member whose role may be cached (the role was checked by WordPress, not by the cookie name).
			$needles = array_diff( $needles, array( 'wordpress_logged_in_' ) );
		}
		foreach ( array_keys( $_COOKIE ) as $name ) {
			foreach ( $needles as $needle ) {
				if ( '' !== $needle && false !== strpos( (string) $name, $needle ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function url_excluded( $path ) {
		$paths = array( $path );
		$base  = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $base && 0 === strpos( $path, $base . '/' ) ) {
			$paths[] = substr( $path, strlen( $base ) );
		}
		foreach ( SLC_Settings::lines( 'cache_exclude_urls' ) as $pattern ) {
			$re = '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '#iu';
			foreach ( $paths as $candidate ) {
				if ( preg_match( $re, $candidate ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Checks that do not need WordPress conditional tags. */
	private static function basic_ok() {
		if ( 'cli' === php_sapi_name() ) {
			return false;
		}
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
			return false;
		}
		if ( self::is_bypassed() || SLC_Trial::active() ) {
			return false; // A trial page is never read from or saved to the cache.
		}
		$role = self::request_role_key();
		if ( false === $role || ! self::query_ok() || self::has_bypass_cookie( '' !== $role ) ) {
			return false;
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : '';
		foreach ( SLC_Settings::lines( 'cache_exclude_agents' ) as $agent ) {
			if ( false !== stripos( $ua, $agent ) ) {
				return false;
			}
		}
		return true;
	}
}
