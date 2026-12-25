<?php
defined( 'ABSPATH' ) || exit;

/**
 * Check after an update (1.44.0).
 *
 * The safety net (SLC_Guard) only reacts to visitors' browsers. After a plugin, theme or WordPress update nothing
 * asked the server for the home page and looked at the answer, so a white screen or a 500 after an update was
 * only noticed when someone saw it. This class does that one request itself.
 *
 * How it works:
 *  1. An update or install (upgrader_process_complete), or a change found outside WordPress (SLC_Health::check_outside()),
 *     calls schedule(). That only writes a "pending" note and sets one single WP-Cron event 45 seconds ahead, so the
 *     update request itself is not slowed down and the new code is fully in place. Several updates in a row are merged.
 *  2. run() asks for the home page as a visitor would (server side, own request). The address carries a parameter
 *     starting with "slc_", which the cache never saves and never serves, so the page is really built by PHP now.
 *     The request's name contains "Speedlane", so a saved page never answers for it.
 *  3. Judging: no answer, a status of 500 or more, a page that is empty or cut off before </html>, or a PHP fatal /
 *     parse error printed into a page with status 200, count as broken. A page that answers 401, 403 or 429, or
 *     503 with Retry-After (maintenance mode on purpose), proves nothing and is not reported.
 *  4. A broken answer is tried again up to RETRIES times (the site may still be in WordPress's own maintenance mode
 *     right after an update). Only the last one is reported. A site that is broken is checked once an hour (slc_expire)
 *     until it answers again, so the warning goes away by itself.
 *  5. When it is broken: one request with ?noslc tells whether it also fails with Speedlane switched off; the result is
 *     added to the message. The problem is kept in the Overview's Safety net card and event list, in the
 *     Health alerts (admin notice, Site Health) and mailed at once (not limited to once a day, but at most once an hour).
 *
 * The home page is always checked. More pages: the box "Pages to check" (setting postcheck_urls, 1.46.0) and the filter
 * slc_postcheck_urls (for example the shop page). At most MAX_EXTRA more pages, all on this site's own host.
 * Setting "postcheck_enabled" turns all of it off; "health_email" (the one switch for every alert e-mail) only the e-mail.
 *
 * Check after a settings change (1.46.0):
 *  The same test runs after Speedlane's own settings are saved (Save, Import, Reset, Restore, Quick setup, presets), when a
 *  setting that can change what visitors get was changed (see watches()). SLC_Settings::store() calls settings_saved(), which
 *  keeps the settings from before the change and sets one WP-Cron event 15 seconds ahead. run_change() asks for the pages
 *  like run() does (up to RETRIES tries). If they are broken and "postcheck_revert" is on, the old settings are put back
 *  (SLC_Snapshots::put_back) and the pages are asked for once more:
 *   - they work now: the change was the cause. The new settings are kept as a snapshot ("Before the automatic undo of a
 *     settings change") so nothing is lost, and the person is told (Overview, event list, e-mail).
 *   - they are still broken: the settings were not the cause. The new settings are put back as they were, and the failure is
 *     reported like any other.
 *  Nothing is undone when the site was already known to be broken, or when a check after an update is still open, because
 *  the settings would not be the proven cause then.
 */
class SLC_Postcheck {

	const OPTION   = 'slc_postcheck';  // array( 'pending' => array|null, 'last' => array|null ).
	const RETRIES  = 3;                // Tries before a broken answer is reported.
	const HOOK     = 'slc_postcheck';  // Single WP-Cron event, one argument: the try number.
	const DELAY    = 45;               // Seconds between the update and the first try.
	const WAITS    = array( 1 => 60, 2 => 120 ); // Seconds before the 2nd and the 3rd try.
	const MAX_BODY = 8388608;          // Bytes read from the page.
	const MAIL_GAP = 3600;             // At most one e-mail per hour.
	const LOG_MAX  = 40;               // Finished checks after an update that are remembered (for the Overview).
	const MAX_EXTRA     = 5;          // Pages besides the home page ("Pages to check" box and the filter together).
	const CHANGE_HOOK   = 'slc_postcheck_change'; // Single WP-Cron event after a settings change, one argument: the try number.
	const CHANGE_DELAY  = 15;         // Seconds between the settings save and the first try.
	const CHANGE_WAITS  = array( 1 => 20, 2 => 40 ); // Seconds before the 2nd and the 3rd try.
	const REVERT_SHOWN  = 604800;     // Seconds an "undone settings change" stays on the Overview (7 days).

	/** @var bool True while this class puts settings back, so that this very save is not checked again. */
	private static $reverting = false;

	public static function boot() {
		add_action( 'upgrader_process_complete', array( __CLASS__, 'on_upgrade' ), 30, 2 );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::CHANGE_HOOK, array( __CLASS__, 'run_change' ) );
		add_action( 'slc_expire', array( __CLASS__, 'hourly' ), 50 );
		add_action( 'admin_post_slc_postcheck_run', array( __CLASS__, 'handle_run' ) );
	}

	public static function enabled() {
		return (bool) SLC_Settings::get( 'postcheck_enabled' );
	}

	/* ------------------------------------------------------------------
	 * Stored state
	 * ------------------------------------------------------------------ */

	private static function state() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'pending' => ( isset( $s['pending'] ) && is_array( $s['pending'] ) ) ? $s['pending'] : null,
			'last'    => ( isset( $s['last'] ) && is_array( $s['last'] ) ) ? $s['last'] : null,
			'log'     => ( isset( $s['log'] ) && is_array( $s['log'] ) ) ? $s['log'] : array(),
			'change'   => ( isset( $s['change'] ) && is_array( $s['change'] ) ) ? $s['change'] : null,
			'reverted' => ( isset( $s['reverted'] ) && is_array( $s['reverted'] ) ) ? $s['reverted'] : null,
		);
	}

	/**
	 * The last settings change that was undone because it broke the page: array( 'time', 'keys' (setting names),
	 * 'labels' (what they are called in the admin), 'why', 'url' ), or null. Only for REVERT_SHOWN seconds (7 days).
	 */
	public static function reverted() {
		$s = self::state();
		$r = $s['reverted'];
		return ( $r && ! empty( $r['time'] ) && time() - (int) $r['time'] < self::REVERT_SHOWN ) ? $r : null;
	}

	/** Is a check after a settings change waiting to run? */
	public static function change_pending() {
		$s = self::state();
		return (bool) $s['change'];
	}

	/** Finished checks after an update: array( array( time, ok (bool), what ), ... ), oldest first. */
	public static function log() {
		$s = self::state();
		return $s['log'];
	}

	/** Remember one finished check after an update (not the button, the CLI or the hourly look). */
	private static function note( array &$s, $ok, $what ) {
		$s['log'][] = array( time(), (bool) $ok, self::cut( (string) $what, 120 ) );
		$s['log']   = array_slice( $s['log'], -self::LOG_MAX );
	}

	/** Is the check pending (an update was seen and the check has not finished)? */
	public static function pending() {
		$s = self::state();
		return (bool) $s['pending'];
	}

	private static function save( $state ) {
		update_option( self::OPTION, $state, false );
	}

	/** The last finished check: array( 'time', 'ok' (bool), 'why', 'what', 'url', 'plain' ) or null. */
	public static function last() {
		$s = self::state();
		return $s['last'];
	}

	/** The last check found the site broken (and nothing has shown it working since). */
	public static function problem() {
		$l = self::last();
		return ( $l && empty( $l['ok'] ) ) ? $l : null;
	}

	/* ------------------------------------------------------------------
	 * Starting a check
	 * ------------------------------------------------------------------ */

	/** WordPress finished an update or install. */
	public static function on_upgrade( $upgrader = null, $extra = array() ) {
		$extra = is_array( $extra ) ? $extra : array();
		$type  = isset( $extra['type'] ) ? (string) $extra['type'] : '';
		if ( 'translation' === $type || ! in_array( $type, array( 'plugin', 'theme', 'core' ), true ) ) {
			return; // Translation files cannot break a page.
		}
		$what = 'an update';
		if ( 'plugin' === $type ) {
			$files = isset( $extra['plugins'] ) ? (array) $extra['plugins'] : array();
			if ( ! empty( $extra['plugin'] ) ) {
				$files[] = $extra['plugin'];
			}
			$names = array();
			foreach ( $files as $file ) {
				if ( is_string( $file ) ) {
					$dir     = dirname( $file );
					$names[] = '.' === $dir ? basename( $file, '.php' ) : $dir;
				}
			}
			$what = $names ? 'plugin ' . implode( ', ', array_slice( $names, 0, 5 ) ) : 'a plugin';
		} elseif ( 'theme' === $type ) {
			$themes = isset( $extra['themes'] ) ? (array) $extra['themes'] : array();
			if ( ! empty( $extra['theme'] ) ) {
				$themes[] = $extra['theme'];
			}
			$themes = array_filter( array_map( 'strval', $themes ) );
			$what   = $themes ? 'theme ' . implode( ', ', array_slice( $themes, 0, 5 ) ) : 'a theme';
		} elseif ( 'core' === $type ) {
			$what = 'WordPress';
		}
		self::schedule( 'After ' . $what . ' was ' . ( isset( $extra['action'] ) && 'install' === $extra['action'] ? 'installed' : 'updated' ) );
	}

	/**
	 * Ask for a check soon. Calls close together are merged into one check that names all of them.
	 * Public so that SLC_Health::check_outside() can call it.
	 */
	public static function schedule( $what ) {
		if ( ! self::enabled() ) {
			return;
		}
		$s    = self::state();
		$what = self::cut( (string) $what, 160 );
		$p    = $s['pending'];
		if ( $p && ! empty( $p['what'] ) && false === strpos( (string) $p['what'], $what ) ) {
			$what = self::cut( $p['what'] . ' and ' . ( 0 === strpos( $what, 'After ' ) ? lcfirst( substr( $what, 6 ) ) : $what ), 240 );
		} elseif ( $p && ! empty( $p['what'] ) ) {
			$what = (string) $p['what'];
		}
		$s['pending'] = array(
			'what'    => $what,
			'due'     => time() + self::DELAY,
			'attempt' => 0,
		);
		self::save( $s );
		self::queue( 1, self::DELAY );
	}

	private static function queue( $attempt, $delay, $hook = self::HOOK ) {
		$args = array( (int) $attempt );
		$next = wp_next_scheduled( $hook, $args );
		if ( $next && $next <= time() + $delay ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, $hook, $args );
		}
		wp_schedule_single_event( time() + max( 5, (int) $delay ), $hook, $args );
	}

	/**
	 * Hourly (slc_expire): run a check that is due but whose WP-Cron event never ran (sites where WP-Cron runs rarely),
	 * and look again at a site that was found broken.
	 */
	public static function hourly() {
		if ( ! self::enabled() ) {
			return;
		}
		$s = self::state();
		if ( $s['change'] && (int) $s['change']['due'] <= time() ) {
			self::run_change( max( 1, (int) $s['change']['attempt'] + 1 ) ); // Its WP-Cron event never ran.
			$s = self::state();
		}
		if ( $s['pending'] ) {
			if ( (int) $s['pending']['due'] <= time() ) {
				self::run( max( 1, (int) $s['pending']['attempt'] + 1 ) );
			}
			return;
		}
		if ( $s['last'] && empty( $s['last']['ok'] ) && time() - (int) $s['last']['time'] >= 50 * MINUTE_IN_SECONDS ) {
			self::once( isset( $s['last']['what'] ) ? (string) $s['last']['what'] : '', 'hourly' );
		}
	}

	/* ------------------------------------------------------------------
	 * The check
	 * ------------------------------------------------------------------ */

	/** WP-Cron event: try number $attempt (1 to RETRIES). */
	public static function run( $attempt = 1 ) {
		if ( ! self::enabled() ) {
			return;
		}
		$attempt = max( 1, min( self::RETRIES, (int) $attempt ) );
		$s       = self::state();
		if ( ! $s['pending'] ) {
			return; // Already handled (cron and the hourly job can both come).
		}
		if ( get_transient( 'slc_postcheck_lock' ) ) {
			return;
		}
		set_transient( 'slc_postcheck_lock', 1, 2 * MINUTE_IN_SECONDS );

		$what   = isset( $s['pending']['what'] ) ? (string) $s['pending']['what'] : '';
		$result = self::probe();
		if ( 'unsure' === $result['state'] ) {
			// Behind a login, a bot shield or on purpose in maintenance mode: not a finding either way.
			$s['pending'] = null;
			self::save( $s );
			delete_transient( 'slc_postcheck_lock' );
			SLC_Debug::log( 'postcheck', 'inconclusive: ' . $result['why'] );
			return;
		}
		if ( 'ok' === $result['state'] ) {
			$was          = $s['last'] && empty( $s['last']['ok'] );
			$s['pending'] = null;
			$s['last']    = array( 'time' => time(), 'ok' => true, 'why' => '', 'what' => $what, 'url' => $result['url'], 'plain' => '' );
			self::note( $s, true, $what );
			self::save( $s );
			if ( $was ) {
				SLC_Health::compute();
				SLC_Guard::event( 'update-check', '/', 'The home page works again.' );
			}
			delete_transient( 'slc_postcheck_lock' );
			SLC_Debug::log( 'postcheck', 'ok after ' . ( '' !== $what ? $what : 'a change' ) );
			return;
		}

		// Broken. Maybe still inside WordPress's maintenance mode: try again a little later.
		if ( $attempt < self::RETRIES ) {
			$wait                 = self::WAITS[ $attempt ];
			$s['pending']['attempt'] = $attempt;
			$s['pending']['due']     = time() + $wait;
			self::save( $s );
			delete_transient( 'slc_postcheck_lock' );
			self::queue( $attempt + 1, $wait );
			return;
		}

		$s['pending'] = null;
		self::note( $s, false, $what );
		self::save( $s );
		delete_transient( 'slc_postcheck_lock' );
		self::report_failure( $what, $result, 'update' );
	}

	/**
	 * One check outside the update flow. $mode: 'manual' (button, CLI: shown to the person, no e-mail) or 'hourly'
	 * (the look at a site already known to be broken: nothing new is written unless the reason changed).
	 * Returns the stored result.
	 */
	public static function once( $what = '', $mode = 'manual' ) {
		$result = self::probe();
		if ( 'unsure' === $result['state'] ) {
			return array( 'time' => time(), 'ok' => null, 'why' => $result['why'], 'what' => $what, 'url' => $result['url'], 'plain' => '' );
		}
		$s = self::state();
		if ( 'ok' === $result['state'] ) {
			$was       = $s['last'] && empty( $s['last']['ok'] );
			$s['last'] = array( 'time' => time(), 'ok' => true, 'why' => '', 'what' => $what, 'url' => $result['url'], 'plain' => '' );
			self::save( $s );
			if ( $was ) {
				SLC_Health::compute(); // The problem is gone: take it off the Health list.
				SLC_Guard::event( 'update-check', '/', 'The home page works again.' );
			}
			return $s['last'];
		}
		return self::report_failure( $what, $result, $mode );
	}

	/**
	 * Request the pages and judge them. Returns array( 'state' => 'ok'|'broken'|'unsure', 'why' => text, 'url' => address ).
	 * The first broken or unsure address decides.
	 */
	public static function probe() {
		$shown = home_url( '/' );
		$urls  = array( add_query_arg( 'slc_postcheck', (string) wp_rand( 100000, 999999 ), $shown ) );
		$seen  = array( strtolower( trailingslashit( $shown ) ) );
		$more  = array_merge( SLC_Settings::lines( 'postcheck_urls' ), (array) apply_filters( 'slc_postcheck_urls', array() ) );
		foreach ( $more as $extra ) {
			if ( ! is_string( $extra ) || '' === trim( $extra ) || count( $urls ) > self::MAX_EXTRA ) {
				continue;
			}
			$extra = trim( $extra );
			$url   = self::to_url( $extra );
			if ( '' === $url || ! self::is_own( $url ) || in_array( strtolower( trailingslashit( $url ) ), $seen, true ) ) {
				continue;
			}
			$seen[] = strtolower( trailingslashit( $url ) );
			$urls[] = add_query_arg( 'slc_postcheck', (string) wp_rand( 100000, 999999 ), $url );
		}
		foreach ( $urls as $i => $url ) {
			$label = 0 === $i ? 'the home page' : 'the page ' . self::cut( (string) wp_parse_url( $url, PHP_URL_PATH ), 80 );
			$j     = self::judge( self::fetch( $url ), $label );
			if ( 'ok' !== $j[0] ) {
				return array( 'state' => $j[0], 'why' => $j[1], 'url' => remove_query_arg( 'slc_postcheck', $url ) );
			}
		}
		return array( 'state' => 'ok', 'why' => '', 'url' => $shown );
	}

	/** Is this address on this site's own host? Only such addresses are requested. */
	private static function is_own( $url ) {
		$a = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$b = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		return '' !== $a && $a === $b;
	}

	/** A line of the "Pages to check" box (a path like /shop/ or a full address) as a full address, or '' when unusable. */
	private static function to_url( $line ) {
		$line = trim( (string) $line );
		if ( '' === $line ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $line ) ) {
			return $line;
		}
		return 0 === strpos( $line, '/' ) ? home_url( $line ) : '';
	}

	/**
	 * Clean the lines of the "Pages to check" box before they are saved (called by SLC_Settings): only paths that start
	 * with a slash and addresses on this site's own host, the home page itself left out, at most MAX_EXTRA.
	 *
	 * @param string[] $lines Lines that are already trimmed, without quotes or tags.
	 * @return string[]
	 */
	public static function clean_urls( array $lines ) {
		$out = array();
		foreach ( $lines as $line ) {
			$url = self::to_url( $line );
			if ( '' === $url || ! self::is_own( $url ) ) {
				continue;
			}
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( '' === trim( $path, '/' ) && '' === (string) wp_parse_url( $url, PHP_URL_QUERY ) ) {
				continue; // The home page is always checked.
			}
			$out[] = $line;
			if ( count( $out ) >= self::MAX_EXTRA ) {
				break;
			}
		}
		return $out;
	}

	private static function fetch( $url, $extra = array() ) {
		return SLC_Cache::http_get(
			$url,
			array_merge(
				array(
					'timeout'             => 25,
					'redirection'         => 3,
					'user-agent'          => 'SpeedlanePostcheck/1.0 (WordPress)',
					'limit_response_size' => self::MAX_BODY,
					'headers'             => array(
						'Cache-Control' => 'no-cache',
						'Pragma'        => 'no-cache',
					),
				),
				$extra
			)
		);
	}

	/**
	 * Judge an answer: array( 'ok'|'broken'|'unsure', short reason ). Public so the tests can call it.
	 *
	 * @param array|WP_Error $res Result of wp_remote_get().
	 */
	public static function judge( $res, $label = 'the home page' ) {
		$label = (string) $label;
		if ( is_wp_error( $res ) ) {
			return array( 'broken', 'the site did not answer (' . self::cut( $res->get_error_message(), 120 ) . ')' );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( in_array( $code, array( 401, 403, 429 ), true ) ) {
			return array( 'unsure', 'the site answered ' . $code . ' to this request, so it could not be checked' );
		}
		if ( 503 === $code && '' !== (string) wp_remote_retrieve_header( $res, 'retry-after' ) ) {
			return array( 'unsure', 'the site is in maintenance mode on purpose (503 with Retry-After)' );
		}
		if ( $code >= 500 ) {
			return array( 'broken', $label . ' answers with error ' . $code );
		}
		if ( $code < 200 || $code >= 300 ) {
			return array( 'broken', $label . ' answers with status ' . ( $code ? $code : 'none' ) );
		}
		$body = (string) wp_remote_retrieve_body( $res );
		$trim = trim( $body );
		if ( '' === $trim ) {
			return array( 'broken', $label . ' is empty (a white screen)' );
		}
		if ( 1 === preg_match( '/There has been a critical error on this (?:website|site)/i', $body ) ) {
			return array( 'broken', 'WordPress shows its “critical error” page' );
		}
		// PHP names the place as "on line 12", or for an uncaught error as "in /path/file.php:12" ahead of a
		// stack trace that can be very long, so both forms count.
		if ( 1 === preg_match( '/(?:Fatal error|Parse error)(?:<\/b>)?:(?:.{0,400}?on line\s*(?:<b>)?\d+|.{0,1000}?\sin\s+[^<>\r\n]{1,300}?\.php:\d+)/is', substr( $body, 0, 200000 ) ) ) {
			return array( 'broken', 'a PHP error is printed on ' . $label );
		}
		$visible = trim( wp_strip_all_tags( preg_replace( '#<(script|style)\b.*?</\1>#is', '', $body ) ) );
		if ( strlen( $trim ) < 255 || '' === $visible ) {
			return array( 'broken', $label . ' has almost no content (' . strlen( $trim ) . ' bytes)' );
		}
		if ( strlen( $body ) < self::MAX_BODY - 1024 && false === stripos( substr( $body, -4096 ), '</html' ) ) {
			return array( 'broken', $label . ' stops before its end (the page was cut off, usually by a PHP error)' );
		}
		return array( 'ok', '' );
	}

	/* ------------------------------------------------------------------
	 * Check after a settings change (1.46.0)
	 * ------------------------------------------------------------------ */

	/**
	 * Called by SLC_Settings::store() right after the settings were written.
	 *
	 * @param array $before The saved option as it was before (may be empty: never saved, so every setting was at its default).
	 * @param array $after  The saved option as it is now.
	 */
	public static function settings_saved( array $before, array $after ) {
		if ( self::$reverting || ! self::enabled() ) {
			return;
		}
		$changed = self::watched_changes( $before, $after );
		if ( ! $changed ) {
			return; // Nothing that can change what a visitor gets (alerts, preload speed, Cloudflare keys and so on).
		}
		$s = self::state();
		if ( $s['pending'] || self::problem() ) {
			// A check after an update is still open, or the site was already broken before this change: the settings
			// would not be the proven cause of a failure, so nothing is undone and nothing new is started.
			return;
		}
		$known = ( $s['change'] && isset( $s['change']['before'] ) && is_array( $s['change']['before'] ) ) ? $s['change']['before'] : self::values( $before );
		$keys  = $changed;
		if ( $s['change'] && ! empty( $s['change']['keys'] ) && is_array( $s['change']['keys'] ) ) {
			$keys = array_values( array_unique( array_merge( $s['change']['keys'], $changed ) ) );
		}
		$s['change'] = array(
			'before'  => $known, // The oldest settings that were not yet tested: several quick saves are merged into one check.
			'keys'    => array_slice( $keys, 0, 12 ),
			'due'     => time() + self::CHANGE_DELAY,
			'attempt' => 0,
			'time'    => ( $s['change'] && ! empty( $s['change']['time'] ) ) ? (int) $s['change']['time'] : time(),
		);
		self::save( $s );
		self::queue( 1, self::CHANGE_DELAY, self::CHANGE_HOOK );
	}

	/** The saved settings without credentials: what is kept to put back. */
	private static function values( array $saved ) {
		return array_diff_key( $saved, array_flip( SLC_Settings::secret_keys() ) );
	}

	/** Names of the settings that differ between two saved options and can change what visitors get. */
	private static function watched_changes( array $before, array $after ) {
		$defaults = SLC_Settings::defaults();
		$b        = array_merge( $defaults, $before );
		$a        = array_merge( $defaults, $after );
		$out      = array();
		foreach ( SLC_Settings::schema() as $key => $def ) {
			if ( 'secret' === $def[0] || ! isset( $a[ $key ] ) || ! isset( $b[ $key ] ) ) {
				continue;
			}
			if ( (string) $a[ $key ] === (string) $b[ $key ] || ! self::watches( $key, (string) $def[2] ) ) {
				continue;
			}
			$out[] = $key;
		}
		return $out;
	}

	/**
	 * Can this setting change what a visitor gets, or write rules the server reads? Alerts, preload speed, purge options,
	 * the Cloudflare and database tabs and the size and lifetime of saved pages cannot, so changing
	 * them starts no check. Filter slc_postcheck_watch_setting( bool, key ) changes the answer.
	 */
	public static function watches( $key, $tab = '' ) {
		$watch = ! in_array( $tab, array( 'cloudflare', 'database' ), true )
			&& 1 !== preg_match( '/^(?:health_|postcheck_|preload_|purge_|url_stats$|server_timing$|objcache_flush$|cache_lifespan|cache_max_mb$|cache_lock$|cache_swr|cache_preload$)/', (string) $key );
		return (bool) apply_filters( 'slc_postcheck_watch_setting', $watch, (string) $key );
	}

	/** WP-Cron event: try number $attempt (1 to RETRIES) of the check after a settings change. */
	public static function run_change( $attempt = 1 ) {
		if ( ! self::enabled() ) {
			return;
		}
		$attempt = max( 1, min( self::RETRIES, (int) $attempt ) );
		$s       = self::state();
		if ( ! $s['change'] ) {
			return; // Already handled (cron and the hourly job can both come).
		}
		if ( get_transient( 'slc_postcheck_change_lock' ) ) {
			return;
		}
		set_transient( 'slc_postcheck_change_lock', 1, 2 * MINUTE_IN_SECONDS );

		$c      = $s['change'];
		$keys   = ( ! empty( $c['keys'] ) && is_array( $c['keys'] ) ) ? $c['keys'] : array();
		$what   = self::change_text( $keys );
		$result = self::probe();

		if ( 'unsure' === $result['state'] || 'ok' === $result['state'] ) {
			$s['change'] = null;
			if ( 'ok' === $result['state'] ) {
				self::note( $s, true, $what );
			}
			self::save( $s );
			delete_transient( 'slc_postcheck_change_lock' );
			SLC_Debug::log( 'postcheck', ( 'ok' === $result['state'] ? 'ok after ' : 'inconclusive after ' ) . $what . ( 'ok' === $result['state'] ? '' : ': ' . $result['why'] ) );
			return;
		}

		// Broken. Give it a little time (the pages are rebuilt after a save, the server may be busy), then ask again.
		if ( $attempt < self::RETRIES ) {
			$wait                    = self::CHANGE_WAITS[ $attempt ];
			$s['change']['attempt'] = $attempt;
			$s['change']['due']     = time() + $wait;
			self::save( $s );
			delete_transient( 'slc_postcheck_change_lock' );
			self::queue( $attempt + 1, $wait, self::CHANGE_HOOK );
			return;
		}

		$s['change'] = null;
		self::save( $s );
		delete_transient( 'slc_postcheck_change_lock' );
		self::handle_broken_change( $c, $keys, $what, $result );
	}

	/** "After the settings were changed (Minify CSS, Combine JavaScript)": what the change was, for messages. */
	private static function change_text( array $keys ) {
		$names = self::labels( $keys );
		$shown = array_slice( $names, 0, 3 );
		return 'After the settings were changed' . ( $shown ? ' (' . implode( ', ', $shown ) . ( count( $names ) > 3 ? ' and ' . ( count( $names ) - 3 ) . ' more' : '' ) . ')' : '' );
	}

	/** Setting names as the admin shows them; the key itself when no label is known. */
	private static function labels( array $keys ) {
		$out = array();
		foreach ( $keys as $key ) {
			$label = is_string( $key ) ? SLC_Admin::setting_label( $key ) : '';
			$out[] = '' !== $label ? $label : str_replace( '_', ' ', (string) $key );
		}
		return $out;
	}

	/**
	 * The pages are still broken some minutes after a settings change. With "postcheck_revert" on the old settings are put back
	 * and the pages are asked for again: only when they work then is the change blamed. Otherwise the new settings stay.
	 */
	private static function handle_broken_change( array $c, array $keys, $what, array $result ) {
		if ( ! SLC_Settings::get( 'postcheck_revert' ) || ! isset( $c['before'] ) || ! is_array( $c['before'] ) ) {
			self::report_failure( $what, $result, 'update' );
			return;
		}

		$mine = self::values( (array) get_option( SLC_Settings::OPTION, array() ) ); // Kept, to put back when the change was not the cause.
		self::$reverting = true;
		try {
			SLC_Snapshots::take( __( 'Before the automatic undo of a settings change', 'speedlane-cache' ), 'auto' ); // The person can still get the new settings back.
			SLC_Snapshots::put_back( $c['before'] );
		} catch ( \Throwable $e ) {
			self::$reverting = false;
			SLC_Debug::log( 'postcheck', 'could not put the settings back: ' . $e->getMessage() );
			self::report_failure( $what, $result, 'update' );
			return;
		}
		self::$reverting = false;

		$again = self::probe(); // The saved pages were cleared by put_back(), so PHP builds the page now.
		if ( 'ok' === $again['state'] ) {
			$labels = self::labels( $keys );
			$s      = self::state();
			$s['reverted'] = array(
				'time'   => time(),
				'keys'   => array_slice( $keys, 0, 12 ),
				'labels' => array_slice( $labels, 0, 12 ),
				'why'    => (string) $result['why'],
				'url'    => (string) $result['url'],
			);
			$s['last'] = array( 'time' => time(), 'ok' => true, 'why' => '', 'what' => $what, 'url' => $again['url'], 'plain' => '' );
			self::note( $s, false, $what . ': undone' );
			self::save( $s );
			$text = ucfirst( (string) $result['why'] ) . '. Speedlane put the settings from before the change back, and the page works again. The settings you saved are kept under Tools > Snapshots.';
			SLC_Guard::event( 'update-check', '/', $what . ': ' . $text );
			SLC_Debug::log( 'postcheck', 'settings change undone: ' . implode( ', ', $keys ) );
			SLC_Health::compute();
			self::email(
				implode( ', ', array_slice( $labels, 0, 6 ) ) . ( count( $labels ) > 6 ? ' and ' . ( count( $labels ) - 6 ) . ' more' : '' ),
				$text,
				(string) $result['url'],
				'Your site broke after a settings change, and Speedlane undid it',
				"Speedlane Cache asked for %1\$s after Speedlane's settings were changed and it was not working.\nSettings that were changed: %2\$s",
				'slc_postcheck_mailed_change'
			);
			return;
		}

		// Still broken with the old settings: they were not the cause. Put the new settings back as the person saved them.
		self::$reverting = true;
		try {
			SLC_Snapshots::put_back( $mine );
		} catch ( \Throwable $e ) {
			SLC_Debug::log( 'postcheck', 'could not put the new settings back: ' . $e->getMessage() );
		}
		self::$reverting = false;
		self::report_failure( $what . ' (the old settings do not fix it)', $result, 'update' );
	}

	/* ------------------------------------------------------------------
	 * A broken site
	 * ------------------------------------------------------------------ */

	/**
	 * Remember it, say it, mail it. $mode 'update': event list and e-mail. 'manual': event list only. 'hourly': the look
	 * at a site already known to be broken, so nothing is written or mailed again unless the reason changed.
	 */
	private static function report_failure( $what, $result, $mode ) {
		$s      = self::state();
		$prev   = $s['last'];
		$plain  = self::without_speedlane();
		$why    = (string) $result['why'];
		$text   = ucfirst( $why ) . ( '' !== $plain ? '. ' . $plain : '.' );
		$same   = $prev && empty( $prev['ok'] ) && isset( $prev['why'] ) && $prev['why'] === $why && isset( $prev['plain'] ) && $prev['plain'] === $plain;
		$s['last'] = array(
			'time'  => time(),
			'ok'    => false,
			'why'   => $why,
			'what'  => (string) $what,
			'url'   => (string) $result['url'],
			'plain' => $plain,
		);
		self::save( $s );
		SLC_Health::compute(); // Put the problem on the Health list right away.

		if ( 'hourly' === $mode && $same ) {
			return $s['last'];
		}
		SLC_Guard::event( 'update-check', '/', ( '' !== $what ? $what . ': ' : '' ) . $text );
		if ( 'manual' !== $mode ) {
			self::email( $what, $text, $result['url'] );
		}
		return $s['last'];
	}

	/** With ?noslc (Speedlane switched off for the request): does the home page work? Returns a sentence, or '' when not known. */
	private static function without_speedlane() {
		$url = add_query_arg( 'noslc', '1', home_url( '/' ) );
		$j   = self::judge( self::fetch( $url ) );
		if ( 'ok' === $j[0] ) {
			return 'It works with Speedlane switched off for the request, so an optimization may be the cause: turn on Safe mode (Cache > Safe mode), then switch the optimizations on again one at a time';
		}
		if ( 'broken' === $j[0] ) {
			return 'It is broken with Speedlane switched off too, so the cause is in WordPress, the theme or a plugin, not in the optimizations. Check the PHP error log, or deactivate the plugin or theme that was just updated';
		}
		return '';
	}

	private static function email( $what, $text, $url, $subject = '', $intro = '', $gap_key = 'slc_postcheck_mailed' ) {
		if ( ! SLC_Settings::get( 'health_email' ) || get_transient( $gap_key ) ) {
			return false; // One switch for all alert e-mails (Cache > Alerts).
		}
		$to = SLC_Health::alert_address();
		if ( '' === $to ) {
			return false;
		}
		set_transient( $gap_key, 1, self::MAIL_GAP );
		$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		if ( '' !== $intro ) {
			$body = sprintf( $intro, $url, $what ) . "\n\n"; // After a settings change that was undone.
		} else {
			$body = sprintf( "Speedlane Cache asked for %s%s and it is not working:\n\n", $url, '' !== $what ? ' after the change (' . $what . ')' : '' );
		}
		$body .= $text . "\n\n";
		$body .= '' !== $intro ? "Nothing more is needed. To try your settings again, change them one at a time, or restore them from Tools > Snapshots.\n" : "Speedlane looks again every hour and the warning disappears when the page works.\n";
		$body .= 'Open the Overview: ' . SLC_Admin::page_url( 'dashboard' ) . "\n\n";
		$body .= "You can switch this e-mail off in Settings > Speedlane Cache > Cache > Alerts.\n";
		if ( '' === $subject ) {
			$subject = untrailingslashit( (string) $url ) === untrailingslashit( home_url( '/' ) ) ? 'Home page broken after an update' : 'A page is broken after an update';
		}
		$ok    = wp_mail( $to, '[' . $site . '] ' . $subject, $body );
		SLC_Debug::log( 'postcheck', 'e-mail ' . ( $ok ? 'sent' : 'could not be sent' ) );
		return (bool) $ok;
	}

	/* ------------------------------------------------------------------
	 * "Check now" (Overview, Safety net card)
	 * ------------------------------------------------------------------ */

	public static function handle_run() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( 'slc_postcheck_run' );
		$r   = self::once( 'Checked by hand', 'manual' );
		$msg = null === $r['ok'] ? 'postcheck_unsure' : ( $r['ok'] ? 'postcheck_ok' : 'postcheck_bad' );
		wp_safe_redirect( SLC_Admin::page_url( SLC_Admin::return_tab( 'dashboard' ), array( 'slc_msg' => $msg ) ) );
		exit;
	}

	private static function cut( $text, $max ) {
		$text = (string) $text;
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $text, 0, $max );
		}
		return substr( $text, 0, $max );
	}
}
