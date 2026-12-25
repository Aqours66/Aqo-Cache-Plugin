<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optimizer safety.
 *
 * 1. One-click "turn this optimization off for this page" (admin bar, front end). Pages that have a post use the
 *    same post meta as the meta box; archives, the home page and other pages without a post are stored here.
 * 2. Auto-fallback. Optimized pages carry a tiny script that reports, to POST /wp-json/speedlane/v1/guard:
 *      - a Speedlane file (merged / minified CSS or JS) that did not load,
 *      - a JavaScript error thrown by a Speedlane file,
 *      - any other JavaScript error from this site's own scripts.
 *    When enough different visitors report the same problem on one page, the next optimization on a short list is
 *    turned off for that page only (the page is cached again without it): first "Minify and combine" or
 *    "Defer and delay JavaScript" (which one first depends on where the error came from), then the other.
 *    Every step starts a new count. If the problem is still there with both off, it did not come from Speedlane:
 *    everything is switched back on and the page's unattributed errors are ignored for a week.
 *    A merged file that is missing from disk is fixed first by building the page again (once an hour per page).
 *
 * Reports are never trusted blindly: the file check is done on the server (a "file did not load" report only counts
 * when that file really is missing from disk), a report only counts when it comes from a page that is cached right
 * now, from a page built in the same state, once per visitor, and a visitor can only send a few per ten minutes.
 * A visitor is told apart by network address only (the whole address for IPv4, the /64 block for IPv6), never by
 * User-Agent, which anyone can change at will.
 *
 * A step taken by the safety net does not last for ever: after AUTO_DAYS days the page gets everything back and the
 * count starts again (a page that is still broken is turned off again within the hour). At most MAX_AUTO_PER_HOUR
 * automatic steps are taken per hour for the whole site; beyond that the problem is only listed.
 */
class SLC_Guard {

	const OPTION    = 'slc_guard';
	const EVENTS    = 'slc_guard_events';
	const MAX_PAGES = 200;
	const MAX_EVENT = 100;
	const WINDOW    = 3600;   // Reports older than this no longer count.
	const MUTE_DAYS = 7;      // How long a page's unattributed errors are ignored after "not our fault".
	const LADDER    = array( 'minify', 'js' );
	const AUTO_DAYS = 7;      // How long a step taken by the safety net lasts before the page gets everything back (filter slc_guard_auto_days).
	const MAX_AUTO_PER_HOUR = 3; // Automatic steps for the whole site per hour (filter slc_guard_max_auto_per_hour).
	const BUDGET    = 'slc_guard_budget';

	/** Settings that make a page worth watching. */
	const WATCHED = array( 'minify_css', 'minify_js', 'combine_css', 'combine_js', 'defer_js', 'delay_js' );

	public static function boot() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'slc_expire', array( __CLASS__, 'expire_due' ), 40 );
	}

	/* ------------------------------------------------------------------
	 * Page keys and stored switches
	 * ------------------------------------------------------------------ */

	/** "https://x.com/a/b?c=1" or "/a/b" -> "/a/b/" (the key of a page), or '' when it is not a cacheable path. */
	public static function key( $url_or_path ) {
		$url_or_path = (string) $url_or_path;
		$path        = 0 === strpos( $url_or_path, '/' ) && 0 !== strpos( $url_or_path, '//' ) ? $url_or_path : wp_parse_url( $url_or_path, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path ) {
			return '';
		}
		$path = SLC_Cache::normalize_path( strtok( $path, '?' ) );
		return is_string( $path ) ? $path : '';
	}

	private static function all() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	private static function blank() {
		return array(
			'manual' => array(),  // Feature keys the administrator turned off (pages without a post).
			'auto'   => array(),  // Feature keys turned off by the safety net, in order.
			'at'     => 0,        // When 'auto' last changed.
			'mute'   => 0,        // Until when unattributed JavaScript errors are ignored.
			'heal'   => 0,        // When a missing file last made us build the page again.
			'note'   => '',       // Why the last step was taken.
			'alert'  => '',       // A problem found while automatic fallback is off.
		);
	}

	public static function entry( $key ) {
		$all = self::all();
		return ( isset( $all[ $key ] ) && is_array( $all[ $key ] ) ) ? array_merge( self::blank(), $all[ $key ] ) : self::blank();
	}

	private static function save( $key, $entry ) {
		$all = self::all();
		$entry['manual'] = array_values( array_intersect( array_keys( SLC_Page_Exclude::features() ), (array) $entry['manual'] ) );
		$entry['auto']   = array_values( array_intersect( array_keys( SLC_Page_Exclude::features() ), (array) $entry['auto'] ) );
		// Nothing to show and no recent file repair to remember: forget the page.
		if ( self::idle( $entry ) && (int) $entry['heal'] <= time() - self::WINDOW ) {
			unset( $all[ $key ] );
		} else {
			$all[ $key ] = $entry;
		}
		if ( count( $all ) > self::MAX_PAGES ) {
			uasort(
				$all,
				function ( $a, $b ) {
					// The administrator's switches are kept first, then whatever the safety net touched last.
					$hand = (int) ! empty( $b['manual'] ) - (int) ! empty( $a['manual'] );
					return $hand ? $hand : max( (int) ( $b['at'] ?? 0 ), (int) ( $b['heal'] ?? 0 ) ) - max( (int) ( $a['at'] ?? 0 ), (int) ( $a['heal'] ?? 0 ) );
				}
			);
			$all = array_slice( $all, 0, self::MAX_PAGES, true );
		}
		update_option( self::OPTION, $all, false );
	}

	/** Feature keys switched off for a page by the administrator (URL list) or the safety net. */
	public static function skips( $key ) {
		if ( '' === (string) $key ) {
			return array();
		}
		$e = self::entry( $key );
		return array_values( array_unique( array_merge( $e['manual'], $e['auto'] ) ) );
	}

	public static function auto_steps( $key ) {
		$e = self::entry( $key );
		return $e['auto'];
	}

	/** An entry that switches nothing off, has no alert and no mute. */
	private static function idle( $e ) {
		return ! $e['manual'] && ! $e['auto'] && (int) $e['mute'] <= time() && '' === (string) $e['alert'];
	}

	/** Pages that have a switch, a muted state or an alert: key => entry. */
	public static function pages() {
		$out = array();
		foreach ( self::all() as $key => $e ) {
			if ( is_array( $e ) ) {
				$e = array_merge( self::blank(), $e );
				if ( ! self::idle( $e ) ) {
					$out[ $key ] = $e;
				}
			}
		}
		return $out;
	}

	/** Turn one feature off (or back on) for a page without a post. */
	public static function set_manual( $key, $feature, $off ) {
		if ( '' === (string) $key || ! isset( SLC_Page_Exclude::features()[ $feature ] ) ) {
			return false;
		}
		$e = self::entry( $key );
		$m = array_diff( $e['manual'], array( $feature ) );
		if ( $off ) {
			$m[] = $feature;
		}
		$e['manual'] = $m;
		self::save( $key, $e );
		return true;
	}

	/**
	 * Give the safety net's steps for a page back to the optimizer (all of them, or one feature).
	 * Also clears the alert and the "not our fault" mute, and starts a new count.
	 */
	public static function reset( $key, $feature = null ) {
		$e = self::entry( $key );
		if ( null === $feature ) {
			$e['auto'] = array();
		} else {
			$e['auto'] = array_diff( $e['auto'], array( $feature ) );
		}
		$e['at']    = time();
		$e['mute']  = 0;
		$e['alert'] = '';
		$e['note']  = '';
		self::save( $key, $e );
		delete_transient( self::bucket_name( $key ) );
	}

	public static function reset_all() {
		delete_option( self::OPTION );
	}

	/* ------------------------------------------------------------------
	 * The script in the page
	 * ------------------------------------------------------------------ */

	/** Is the safety net on, and does this page use something it can watch? $settings are the page's effective settings. */
	public static function wanted( $settings, $key ) {
		if ( ! SLC_Settings::get( 'guard_enabled' ) || '' === (string) $key ) {
			return false;
		}
		if ( self::auto_steps( $key ) ) {
			return true; // Stay on while a step is being checked.
		}
		foreach ( self::WATCHED as $name ) {
			if ( ! empty( $settings[ $name ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** State of a page as the script reports it: the safety net's steps joined with commas, "" when none. */
	public static function signature( $key ) {
		return implode( ',', self::auto_steps( $key ) );
	}

	/** The inline <script> for the page with this key. */
	public static function snippet( $key ) {
		$cfg = array(
			'u' => rest_url( SLC_API::NS . '/guard' ),
			'p' => $key,
			's' => self::signature( $key ),
		);
		$js  = '(function(w){var C=' . wp_json_encode( $cfg, JSON_UNESCAPED_SLASHES ) . ',q=[],sent=0,tm;'
			. 'function send(){if(sent||!q.length)return;sent=1;var b=JSON.stringify({p:C.p,s:C.s,r:q});'
			. 'try{if(navigator.sendBeacon&&navigator.sendBeacon(C.u,b))return}catch(e){}'
			. 'try{fetch(C.u,{method:"POST",body:b,keepalive:true,credentials:"omit",headers:{"Content-Type":"text/plain"}})}catch(e){}}'
			. 'function add(t,s,m){if(sent||q.length>=3)return;q.push({t:t,s:String(s||"").slice(0,300),m:String(m||"").slice(0,150)});clearTimeout(tm);tm=setTimeout(send,3000)}'
			. 'w.addEventListener("error",function(e){var t=e.target;'
			. 'if(t&&t!==w&&t.tagName){if(t.tagName==="LINK"||t.tagName==="SCRIPT"){var u=t.href||t.src;if(typeof u==="string"&&u.indexOf("cache/speedlane/min/")>-1)add("asset",u,"")}return}'
			. 'add("error",e.filename,e.message)},true);'
			. 'w.addEventListener("pagehide",send)})(window);';
		return '<script id="slc-guard" data-slc-skip>' . $js . '</script>';
	}

	/* ------------------------------------------------------------------
	 * Reports from browsers
	 * ------------------------------------------------------------------ */

	public static function routes() {
		register_rest_route(
			SLC_API::NS,
			'/guard',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_report' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function rest_report( $request ) {
		try {
			if ( SLC_Settings::get( 'guard_enabled' ) ) {
				$body = (string) $request->get_body();
				if ( strlen( $body ) <= 4096 ) {
					self::handle_report( json_decode( $body, true ), self::client_id() );
				}
			}
		} catch ( \Throwable $e ) {
			SLC_Debug::log( 'error', 'Guard report failed: ' . $e->getMessage() );
		}
		return new WP_REST_Response( null, 204 );
	}

	/**
	 * One short, anonymous id per visitor (not stored beyond the last hour). It comes from the network address only:
	 * the User-Agent is not used because anyone can change it per request and so pose as many visitors. An IPv6
	 * address counts as its /64 block, because one connection usually owns a whole block.
	 */
	public static function client_id() {
		$ip = self::network( SLC_Cache::client_ip() );
		return substr( md5( $ip . '|' . ( defined( 'AUTH_SALT' ) ? AUTH_SALT : 'slc' ) ), 0, 10 );
	}

	/** An IPv4 address as it is; an IPv6 address cut to its first 64 bits; '' when it is not an address. */
	public static function network( $ip ) {
		$ip = (string) $ip;
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return ( is_string( $bin ) && 16 === strlen( $bin ) ) ? bin2hex( substr( $bin, 0, 8 ) ) . '::/64' : $ip;
		}
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/** A visitor may send 10 reports per 10 minutes, the whole site 300. Returns false when over a limit. */
	private static function allow( $client ) {
		foreach ( array( 'slc_gr_' . $client => 10, 'slc_gr_all' => 300 ) as $name => $max ) {
			$n = (int) get_transient( $name );
			if ( $n >= $max ) {
				return false;
			}
			set_transient( $name, $n + 1, 10 * MINUTE_IN_SECONDS );
		}
		return true;
	}

	/** Host of a script address is this site (or its CDN)? An empty address (masked cross-origin error) counts. */
	private static function own_source( $src ) {
		if ( '' === $src ) {
			return true;
		}
		$host = strtolower( (string) wp_parse_url( 0 === strpos( $src, '//' ) ? 'https:' . $src : $src, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return true; // A relative address or "inline".
		}
		if ( in_array( $host, SLC_Cache::allowed_hosts(), true ) ) {
			return true;
		}
		$cdn = (string) wp_parse_url( 0 === strpos( (string) SLC_Settings::get( 'cdn_url' ), '//' ) ? 'https:' . SLC_Settings::get( 'cdn_url' ) : (string) SLC_Settings::get( 'cdn_url' ), PHP_URL_HOST );
		return '' !== $cdn && strtolower( $cdn ) === $host;
	}

	/** Name of a merged / minified file in a URL, or ''. */
	public static function min_file( $url ) {
		$pos = strpos( $url, 'cache/speedlane/min/' );
		if ( false === $pos ) {
			return '';
		}
		$name = substr( $url, $pos + strlen( 'cache/speedlane/min/' ) );
		$name = strtok( $name, '?#' );
		return ( is_string( $name ) && 1 === preg_match( '/^[A-Za-z0-9._-]{1,120}\.(?:css|js)$/', $name ) ) ? $name : '';
	}

	/** Is a page of this key in the cache right now (any variant)? Only such pages are watched. */
	private static function is_cached( $key ) {
		$home = wp_parse_url( home_url( '/' ) );
		if ( empty( $home['host'] ) ) {
			return false;
		}
		foreach ( SLC_Cache::allowed_hosts() as $host ) {
			if ( glob( SLC_PAGES_DIR . '/' . $host . rtrim( $key, '/' ) . '/index*.html' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Take in one beacon. $data is the decoded JSON: { p: path, s: signature, r: [ { t, s, m } ] }.
	 * Public so the tests can call it without a request.
	 */
	public static function handle_report( $data, $client ) {
		if ( ! is_array( $data ) || empty( $data['p'] ) || ! is_string( $data['p'] ) || empty( $data['r'] ) || ! is_array( $data['r'] ) ) {
			return;
		}
		$key = self::key( $data['p'] );
		if ( '' === $key || ! self::is_cached( $key ) ) {
			return;
		}
		$e = self::entry( $key );
		if ( ( isset( $data['s'] ) ? (string) $data['s'] : '' ) !== implode( ',', $e['auto'] ) ) {
			return; // A copy built before the last step (browser or CDN cache): it says nothing about the current page.
		}
		if ( ! self::allow( $client ) ) {
			return;
		}

		$classes = array();
		$missing = false;
		foreach ( array_slice( $data['r'], 0, 3 ) as $r ) {
			if ( ! is_array( $r ) || empty( $r['t'] ) ) {
				continue;
			}
			$src = isset( $r['s'] ) && is_string( $r['s'] ) ? $r['s'] : '';
			if ( 'asset' === $r['t'] ) {
				$file = self::min_file( $src );
				if ( '' === $file ) {
					continue;
				}
				if ( is_file( SLC_MIN_DIR . '/' . $file ) ) {
					continue; // The server can see the file is there, so "it did not load" proves nothing (anyone could send this).
				}
				$missing         = true;
				$classes['file'] = true;
			} elseif ( 'error' === $r['t'] ) {
				$msg = isset( $r['m'] ) && is_string( $r['m'] ) ? $r['m'] : '';
				if ( false !== stripos( $msg, 'ResizeObserver' ) || ! self::own_source( $src ) ) {
					continue; // Browser noise, or a script that belongs to somebody else.
				}
				$classes[ '' !== self::min_file( $src ) ? 'min' : 'other' ] = true;
			}
		}
		if ( ! $classes ) {
			return;
		}
		if ( ! empty( $classes['other'] ) && (int) $e['mute'] > time() ) {
			unset( $classes['other'] );
			if ( ! $classes ) {
				return;
			}
		}

		if ( $missing && time() - (int) $e['heal'] > self::WINDOW ) {
			// First answer to a missing merged file: build the page again, which writes the file again.
			$e['heal'] = time();
			self::save( $key, $e );
			self::rebuild( $key );
			self::event( 'heal', $key, 'A merged file was missing; the page is built again.' );
		}

		$name   = self::bucket_name( $key );
		$bucket = get_transient( $name );
		$bucket = is_array( $bucket ) ? $bucket : array();
		$now    = time();
		$bucket = array_values(
			array_filter(
				$bucket,
				function ( $row ) use ( $now ) {
					return is_array( $row ) && $now - (int) $row[0] <= SLC_Guard::WINDOW;
				}
			)
		);
		foreach ( array_keys( $classes ) as $class ) {
			$bucket[] = array( $now, $client, $class );
		}
		$bucket = array_slice( $bucket, -60 );
		set_transient( $name, $bucket, 2 * HOUR_IN_SECONDS );

		$verdict = self::verdict( $bucket );
		if ( $verdict ) {
			self::act( $key, $verdict );
		}
	}

	private static function bucket_name( $key ) {
		return 'slc_g_' . substr( md5( $key ), 0, 16 );
	}

	/**
	 * Enough different visitors with the same kind of problem? Returns array( 'attributed' => bool, 'why' => text ) or false.
	 * "attributed" means the problem points at a Speedlane file; otherwise it is a JavaScript error from the site's own scripts.
	 */
	public static function verdict( $bucket ) {
		$need   = max( 2, (int) SLC_Settings::get( 'guard_threshold' ) );
		$people = array( 'file' => array(), 'min' => array(), 'other' => array() );
		foreach ( $bucket as $row ) {
			if ( isset( $people[ $row[2] ] ) ) {
				$people[ $row[2] ][ $row[1] ] = true;
			}
		}
		$attributed = array_keys( $people['file'] + $people['min'] );
		if ( count( $attributed ) >= $need ) {
			return array(
				'attributed' => true,
				'why'        => sprintf( 'a merged or minified file failed or threw an error for %d visitors', count( $attributed ) ),
			);
		}
		if ( count( $people['other'] ) >= $need ) {
			return array(
				'attributed' => false,
				'why'        => sprintf( 'JavaScript errors from the site for %d visitors', count( $people['other'] ) ),
			);
		}
		return false;
	}

	/** Features the safety net may still turn off, best guess first, only those that are on in Settings. */
	public static function ladder( $attributed, $already ) {
		$order = $attributed ? self::LADDER : array_reverse( self::LADDER );
		$out   = array();
		foreach ( $order as $feature ) {
			if ( in_array( $feature, (array) $already, true ) ) {
				continue;
			}
			foreach ( SLC_Page_Exclude::features()[ $feature ][1] as $setting ) {
				if ( SLC_Settings::get( $setting ) ) {
					$out[] = $feature;
					break;
				}
			}
		}
		return $out;
	}

	private static function act( $key, $verdict ) {
		$e    = self::entry( $key );
		$next = self::ladder( $verdict['attributed'], $e['auto'] );
		$why  = $verdict['why'];

		// An error from the site's own scripts is weak proof (anyone can send one): on its own it is only listed for
		// the administrator. After a step was already taken, it may still continue, so that step can be undone.
		if ( ! SLC_Settings::get( 'guard_auto' ) || ( ! $verdict['attributed'] && ! $e['auto'] ) ) {
			$e['alert'] = $why . '. ' . ( $next ? 'Suggested: turn off ' . SLC_Page_Exclude::short_labels()[ $next[0] ] . ' for this page.' : '' );
			self::save( $key, $e );
			delete_transient( self::bucket_name( $key ) );
			self::event( 'alert', $key, $why );
			return;
		}

		if ( $next && ! self::budget_left() ) {
			// Too many automatic steps this hour for the whole site: list the problem, change nothing.
			$e['alert'] = $why . '. ' . 'Too many pages were changed automatically in the last hour, so nothing was switched off. Suggested: turn off ' . SLC_Page_Exclude::short_labels()[ $next[0] ] . ' for this page.';
			self::save( $key, $e );
			delete_transient( self::bucket_name( $key ) );
			self::event( 'alert', $key, $why . ' (hourly limit of automatic steps reached)' );
			return;
		}

		if ( $next ) {
			self::spend_budget();
			$e['auto'][] = $next[0];
			$e['at']     = time();
			$e['note']   = 'Turned off ' . SLC_Page_Exclude::short_labels()[ $next[0] ] . ': ' . $why . '.';
			$e['alert']  = '';
			self::save( $key, $e );
			delete_transient( self::bucket_name( $key ) );
			self::rebuild( $key );
			self::event( 'off', $key, $e['note'] );
			return;
		}

		if ( $e['auto'] ) {
			// Still failing with everything on the list turned off: Speedlane is not the cause. Put it all back.
			$e['auto']  = array();
			$e['at']    = time();
			$e['mute']  = time() + self::MUTE_DAYS * DAY_IN_SECONDS;
			$e['note']  = 'Errors continued with the optimizations off, so they do not come from Speedlane. Everything was switched back on; this page\'s script errors are ignored for ' . self::MUTE_DAYS . ' days.';
			self::save( $key, $e );
			delete_transient( self::bucket_name( $key ) );
			self::rebuild( $key );
			self::event( 'restored', $key, $e['note'] );
			return;
		}

		// Nothing on the list is on in Settings (or the problem is a missing file that building again did not fix).
		$e['alert'] = $why . '. Nothing is left to turn off automatically for this page.';
		self::save( $key, $e );
		delete_transient( self::bucket_name( $key ) );
		self::event( 'alert', $key, $why );
	}

	/** May the safety net still take an automatic step this hour (whole site)? */
	private static function budget_left() {
		$max = max( 1, (int) apply_filters( 'slc_guard_max_auto_per_hour', self::MAX_AUTO_PER_HOUR ) );
		return (int) get_transient( self::BUDGET ) < $max;
	}

	private static function spend_budget() {
		set_transient( self::BUDGET, (int) get_transient( self::BUDGET ) + 1, HOUR_IN_SECONDS );
	}

	/**
	 * Hourly job: a page whose automatic step is older than AUTO_DAYS days gets everything back and is built again.
	 * If the page really is broken, the visitors' reports turn the step on again. Nothing is kept for ever on the
	 * strength of reports that anyone could have sent.
	 */
	public static function expire_due() {
		$days = max( 1, (int) apply_filters( 'slc_guard_auto_days', self::AUTO_DAYS ) );
		$old  = time() - $days * DAY_IN_SECONDS;
		$done = 0;
		foreach ( self::all() as $key => $e ) {
			if ( ! is_array( $e ) ) {
				continue;
			}
			$e = array_merge( self::blank(), $e );
			if ( ! $e['auto'] || (int) $e['at'] > $old ) {
				continue;
			}
			$e['auto']  = array();
			$e['at']    = time();
			$e['alert'] = '';
			$e['note']  = 'The automatic change was ' . $days . ' days old and was removed; everything is back on.';
			self::save( $key, $e );
			delete_transient( self::bucket_name( $key ) );
			self::rebuild( $key );
			self::event( 'expired', $key, $e['note'] );
			if ( ++$done >= 20 ) {
				break; // The rest follows in the next hourly run.
			}
		}
	}

	/** Delete the cached copy of a page and warm it again. */
	public static function rebuild( $key ) {
		$home = wp_parse_url( home_url( '/' ) );
		if ( empty( $home['host'] ) ) {
			return;
		}
		$url = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $key;
		SLC_Cache::delete_url( $url );
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::enqueue( array( $url ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Event list (kept even when debug logging is off)
	 * ------------------------------------------------------------------ */

	public static function event( $type, $key, $text ) {
		$log   = get_option( self::EVENTS, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = array( gmdate( 'Y-m-d H:i:s' ), (string) $type, (string) $key, substr( (string) $text, 0, 300 ) );
		update_option( self::EVENTS, array_slice( $log, -self::MAX_EVENT ), false );
		SLC_Debug::log( 'guard', $type . ' ' . $key . ': ' . $text );
	}

	public static function events() {
		$log = get_option( self::EVENTS, array() );
		return is_array( $log ) ? array_reverse( $log ) : array();
	}
}
