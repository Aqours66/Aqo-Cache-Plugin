<?php
defined( 'ABSPATH' ) || exit;

/**
 * Keeps the cache honest after changes made outside the normal WordPress flow, and tells the
 * administrator when something needs attention:
 *
 * - Update detection: a fingerprint of WordPress, the active theme and the active plugins (name and
 *   version). When it changes without WordPress noticing (files copied by FTP, cPanel, git, a host
 *   that updates plugins itself), the cached pages are cleared once.
 * - Health alerts: the checks from the Overview are re-run in the background and the result is
 *   shown as an admin notice, in Site Health and (optionally) by e-mail.
 */
class SLC_Health {

	const OPTION      = 'slc_health';           // array( 'time' => int, 'items' => array of items ).
	const FINGERPRINT = 'slc_fingerprint';      // array( key => version ).
	const REASON      = 'slc_last_purge_reason'; // array( 'time' => int, 'text' => string ).
	const EMAILED     = 'slc_health_emailed';   // array( 'sig' => string, 'time' => int ).
	const STALE       = 10800;                  // Seconds after which the stored result is recomputed on an admin page load.

	public static function boot() {
		add_action( 'slc_expire', array( __CLASS__, 'cron' ), 20 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_refresh' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_slc_health_dismiss', array( __CLASS__, 'handle_dismiss' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_tests' ) );
	}

	/* ------------------------------------------------------------------
	 * Update detection
	 * ------------------------------------------------------------------ */

	/** WordPress, active theme (and parent) and active plugins with their versions: key => version. */
	public static function snapshot() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		global $wp_version;
		$out = array( 'core' => (string) $wp_version );

		$all = get_plugins();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( is_string( $file ) && isset( $all[ $file ] ) ) {
				$out[ 'plugin:' . $file ] = (string) $all[ $file ]['Version'];
			}
		}

		$theme = wp_get_theme();
		if ( $theme && $theme->exists() ) {
			$out[ 'theme:' . $theme->get_stylesheet() ] = (string) $theme->get( 'Version' );
			if ( $theme->parent() ) {
				$out[ 'theme:' . $theme->parent()->get_stylesheet() ] = (string) $theme->parent()->get( 'Version' );
			}
		}
		ksort( $out );
		return $out;
	}

	/** Readable name for a snapshot key. */
	private static function pretty( $key ) {
		if ( 'core' === $key ) {
			return 'WordPress';
		}
		if ( 0 === strpos( $key, 'plugin:' ) ) {
			$file = substr( $key, 7 );
			$dir  = dirname( $file );
			return '.' === $dir ? basename( $file, '.php' ) : $dir;
		}
		if ( 0 === strpos( $key, 'theme:' ) ) {
			return 'theme ' . substr( $key, 6 );
		}
		return $key;
	}

	/** Differences between two snapshots, as short phrases. */
	public static function diff( $old, $new ) {
		$out = array();
		foreach ( $new as $key => $version ) {
			if ( ! isset( $old[ $key ] ) ) {
				$out[] = self::pretty( $key ) . ' added';
			} elseif ( (string) $old[ $key ] !== (string) $version ) {
				$out[] = self::pretty( $key ) . ' ' . $old[ $key ] . ' to ' . $version;
			}
		}
		foreach ( $old as $key => $version ) {
			if ( ! isset( $new[ $key ] ) ) {
				$out[] = self::pretty( $key ) . ' removed';
			}
		}
		return $out;
	}

	/**
	 * A full purge just ran, so the cache is rebuilt under the code that is installed now: remember it.
	 * Without this, a purge caused by a WordPress update would be followed by a second one when the
	 * change is found by the check below.
	 */
	public static function remember_fingerprint() {
		if ( ! SLC_Settings::get( 'purge_detect_outside' ) ) {
			return;
		}
		update_option( self::FINGERPRINT, self::snapshot(), false );
	}

	/** Compare with the remembered fingerprint; clear the cache once when something changed. */
	public static function check_outside() {
		if ( ! SLC_Settings::get( 'purge_detect_outside' ) || ! SLC_Settings::get( 'cache_enabled' ) ) {
			return;
		}
		$now = self::snapshot();
		$old = get_option( self::FINGERPRINT );
		if ( ! is_array( $old ) ) {
			update_option( self::FINGERPRINT, $now, false ); // First run: nothing to compare with.
			return;
		}
		$changes = self::diff( $old, $now );
		if ( ! $changes ) {
			return;
		}
		update_option( self::FINGERPRINT, $now, false );
		$text = 'Change found outside the WordPress updater: ' . implode( ', ', array_slice( $changes, 0, 5 ) ) . ( count( $changes ) > 5 ? ' and ' . ( count( $changes ) - 5 ) . ' more' : '' );
		self::set_reason( $text );
		SLC_Debug::log( 'purge', $text );
		SLC_Purge::queue_purge_all();
		SLC_Postcheck::schedule( $changes ? 'After a change outside the WordPress updater: ' . implode( ', ', array_slice( $changes, 0, 3 ) ) : 'After a change outside the WordPress updater' );
	}

	/** Why the last automatic full purge happened (shown on the Overview next to "Last purge"). */
	public static function set_reason( $text ) {
		update_option(
			self::REASON,
			array(
				'time' => time(),
				'text' => function_exists( 'mb_substr' ) ? mb_substr( (string) $text, 0, 240 ) : substr( (string) $text, 0, 240 ),
			),
			false
		);
	}

	/** The reason recorded for the purge at $purge_time, or '' when the last purge had another cause. */
	public static function reason_for( $purge_time ) {
		$r = get_option( self::REASON );
		if ( ! is_array( $r ) || empty( $r['text'] ) || empty( $r['time'] ) || ! $purge_time ) {
			return '';
		}
		return abs( (int) $purge_time - (int) $r['time'] ) <= 300 ? (string) $r['text'] : '';
	}

	/* ------------------------------------------------------------------
	 * Health alerts
	 * ------------------------------------------------------------------ */

	/**
	 * Re-run the checks. Returns the list of problems: array( 'k' => key, 'level' => 'error'|'warning', 'label' => string, 'text' => string ).
	 * Stored in an option so admin pages only read it.
	 */
	public static function compute() {
		$items = array();
		foreach ( SLC_Admin::checks() as $c ) {
			if ( true === $c[1] || 'info' === $c[1] || ! empty( $c[4] ) ) {
				continue; // Fine, only information, or advice that should not raise a notice or an e-mail.
			}
			$items[] = array(
				'k'     => sanitize_key( $c[0] ),
				'level' => false === $c[1] ? 'error' : 'warning',
				'label' => (string) $c[0],
				'text'  => (string) $c[2],
			);
		}

		// Pages where the safety net turned an optimization off by itself.
		$auto = 0;
		foreach ( SLC_Guard::pages() as $e ) {
			if ( ! empty( $e['auto'] ) ) {
				$auto++;
			}
		}
		if ( $auto > 0 ) {
			$items[] = array(
				'k'     => 'safety-net',
				'level' => 'warning',
				/* translators: %d: number of pages */
				'label' => __( 'Safety net', 'speedlane-cache' ),
				'text'  => sprintf( _n( 'An optimization was turned off automatically on %d page because visitors hit errors. See the Safety net list on the Overview.', 'An optimization was turned off automatically on %d pages because visitors hit errors. See the Safety net list on the Overview.', $auto, 'speedlane-cache' ), $auto ),
			);
		}

		// The home page was found broken by the check after an update (and has not been seen working since).
		$pc = SLC_Postcheck::problem();
		if ( $pc && SLC_Postcheck::enabled() ) {
			$items[] = array(
				'k'     => 'update-check',
				'level' => 'error',
				'label' => __( 'Pages after an update', 'speedlane-cache' ),
				'text'  => sprintf(
					/* translators: 1: what was changed (may be empty), 2: what is wrong and what to do, 3: how long ago */
					__( 'The check found a problem%1$s: %2$s (found %3$s ago). Speedlane asks again every hour and this goes away by itself when the page works.', 'speedlane-cache' ),
					! empty( $pc['what'] ) ? ' (' . lcfirst( (string) $pc['what'] ) . ')' : '',
					ucfirst( (string) $pc['why'] ) . ( ! empty( $pc['plain'] ) ? '. ' . $pc['plain'] : '' ),
					human_time_diff( (int) $pc['time'], time() )
				),
			);
		}

		// A settings change broke the page and was put back automatically (shown for 7 days).
		$undone = SLC_Postcheck::reverted();
		if ( $undone && SLC_Postcheck::enabled() ) {
			$items[] = array(
				'k'     => 'settings-undone',
				'level' => 'warning',
				'label' => __( 'Settings change undone', 'speedlane-cache' ),
				'text'  => sprintf(
					/* translators: 1: names of the settings, 2: how long ago */
					__( 'A settings change (%1$s) broke your site %2$s ago, so Speedlane put the earlier settings back. Your version is saved under Tools > Snapshots.', 'speedlane-cache' ),
					implode( ', ', array_map( 'strval', ! empty( $undone['labels'] ) ? (array) $undone['labels'] : (array) $undone['keys'] ) ),
					human_time_diff( (int) $undone['time'], time() )
				),
			);
		}

		// The certificate check was switched off after a certificate error (see SLC_Cache::http_get()).
		$relaxed = SLC_Cache::ssl_relaxed_hosts();
		if ( $relaxed && ! defined( 'SLC_SSL_VERIFY' ) ) {
			$last  = get_option( 'slc_ssl_last' );
			$until = max( $relaxed );
			$items[] = array(
				'k'     => 'ssl-check',
				'level' => 'warning',
				'label' => __( 'SSL certificate', 'speedlane-cache' ),
				'text'  => sprintf(
					/* translators: 1: host names, 2: the error, 3: how long until it is checked again */
					__( 'The certificate of %1$s did not pass the check%2$s, so Speedlane stopped checking it for now and will check again in %3$s. Meanwhile its requests to your own site can be read by someone in the middle, and the background refresh of old pages is paused. Ask your host to install a valid certificate for this address. On a test site with a self-signed certificate you can hide this warning by adding define( \'SLC_SSL_VERIFY\', false ); to wp-config.php.', 'speedlane-cache' ),
					implode( ', ', array_keys( $relaxed ) ),
					is_array( $last ) && ! empty( $last['why'] ) ? ' (' . $last['why'] . ')' : '',
					human_time_diff( time(), $until )
				),
			);
		}

		// Cache files that could not be written or deleted (usually folder permissions).
		$fs = SLC_Cache::fs_errors();
		if ( $fs ) {
			$items[] = array(
				'k'     => 'file-access',
				'level' => 'error',
				'label' => __( 'Cache files', 'speedlane-cache' ),
				'text'  => sprintf(
					/* translators: 1: what failed, such as "delete" or "write", 2: file path, 3: reason such as "Permission denied" (may be empty), 4: how long ago */
					__( 'Speedlane could not %1$s a cache file (%2$s%3$s), %4$s ago. This is usually a permission problem: the web server must be allowed to change files in wp-content/cache/speedlane. Ask your host to fix the folder permissions, or turn on debug logging (Debug tab) to see every failure. This warning goes away by itself when nothing fails for 6 hours.', 'speedlane-cache' ),
					$fs['op'],
					$fs['path'],
					'' !== $fs['why'] ? ': ' . $fs['why'] : '',
					human_time_diff( (int) $fs['t'], time() )
				),
			);
		}

		// Very large autoloaded options slow down every page build.
		$sum  = SLC_DBClean::autoload_summary();
		$warn = (int) apply_filters( 'slc_autoload_warn_bytes', 1000000 );
		if ( $warn > 0 && $sum['bytes'] > $warn ) {
			$items[] = array(
				'k'     => 'autoload',
				'level' => 'warning',
				'label' => __( 'Autoloaded options', 'speedlane-cache' ),
				'text'  => sprintf(
					/* translators: 1: size, 2: number of options */
					__( 'WordPress loads %1$s of options (%2$s rows) on every request. See Database > Autoloaded options for the biggest ones.', 'speedlane-cache' ),
					size_format( $sum['bytes'] ),
					number_format_i18n( $sum['count'] )
				),
			);
		}

		update_option( self::OPTION, array( 'time' => time(), 'items' => $items ), false );
		return $items;
	}

	/** The stored problems. Recomputed when there is no result yet, or when it is older than $max_age seconds. */
	public static function items( $max_age = null ) {
		$h = get_option( self::OPTION );
		if ( ! is_array( $h ) || ! isset( $h['items'] ) || ! isset( $h['time'] ) ) {
			return self::compute();
		}
		if ( null !== $max_age && ( time() - (int) $h['time'] ) > $max_age ) {
			return self::compute();
		}
		return (array) $h['items'];
	}

	/** A short fingerprint of the set of problems, used to know when something new appears. */
	public static function signature( $items ) {
		$parts = array();
		foreach ( (array) $items as $i ) {
			$parts[] = $i['k'] . ':' . $i['level'];
		}
		sort( $parts );
		return $parts ? md5( implode( '|', $parts ) ) : '';
	}

	/** Hourly job (runs right after the expiry job). */
	public static function cron() {
		self::check_outside();
		$items = self::compute();
		self::maybe_email( $items );
	}

	/**
	 * On admin pages: look for outside changes every 10 minutes at most, and refresh the stored problems when
	 * they are older than 3 hours (sites where WP-Cron runs rarely).
	 */
	public static function maybe_refresh() {
		if ( ! current_user_can( 'manage_options' ) || wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		if ( ! get_transient( 'slc_fp_lock' ) ) {
			set_transient( 'slc_fp_lock', 1, 10 * MINUTE_IN_SECONDS );
			self::check_outside();
		}
		$h = get_option( self::OPTION );
		if ( is_array( $h ) && ! empty( $h['time'] ) && ( time() - (int) $h['time'] ) < self::STALE ) {
			return;
		}
		if ( get_transient( 'slc_health_lock' ) ) {
			return;
		}
		set_transient( 'slc_health_lock', 1, 5 * MINUTE_IN_SECONDS );
		$items = self::compute();
		self::maybe_email( $items );
	}

	/**
	 * Where every Speedlane alert e-mail goes (new problems and a broken page after an update): the address under
	 * "Send alerts to", or the site administrator. '' when there is none.
	 */
	public static function alert_address() {
		$to = trim( (string) SLC_Settings::get( 'health_email_to' ) );
		if ( '' === $to || ! is_email( $to ) ) {
			$to = (string) get_option( 'admin_email' );
		}
		return is_email( $to ) ? $to : '';
	}

	/**
	 * E-mail when a new problem appears: not for the same problems again, and at most one message a day.
	 * $force skips both limits (WP-CLI: wp speedlane health --send).
	 */
	public static function maybe_email( $items, $force = false ) {
		if ( ! $force && ! SLC_Settings::get( 'health_email' ) ) {
			return false;
		}
		$sig  = self::signature( $items );
		$sent = get_option( self::EMAILED );
		$sent = is_array( $sent ) ? array_merge( array( 'sig' => '', 'time' => 0 ), $sent ) : array( 'sig' => '', 'time' => 0 );

		if ( ! $items ) {
			if ( '' !== $sent['sig'] ) {
				$sent['sig'] = ''; // Problems are gone: a new one may be mailed again (still at most once a day).
				update_option( self::EMAILED, $sent, false );
			}
			return false;
		}
		if ( ! $force && ( $sent['sig'] === $sig || ( time() - (int) $sent['time'] ) < DAY_IN_SECONDS ) ) {
			return false;
		}

		$to = self::alert_address();
		if ( '' === $to ) {
			return false;
		}
		$site  = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$lines = array();
		foreach ( $items as $i ) {
			$lines[] = '- ' . $i['label'] . ': ' . wp_strip_all_tags( $i['text'] );
		}
		$body  = sprintf( "Speedlane Cache found %d thing(s) that need attention on %s:\n\n", count( $items ), home_url( '/' ) );
		$body .= implode( "\n", $lines ) . "\n\n";
		$body .= 'Open the Overview: ' . SLC_Admin::page_url( 'dashboard' ) . "\n\n";
		$body .= "You get this message once a day at most, and only when a new problem appears. You can switch it off in Settings > Speedlane Cache > Cache > Alerts.\n";

		$ok = wp_mail( $to, '[' . $site . '] Speedlane Cache needs attention', $body );
		update_option( self::EMAILED, array( 'sig' => $sig, 'time' => time() ), false );
		SLC_Debug::log( 'health', 'alert e-mail ' . ( $ok ? 'sent' : 'could not be sent' ) );
		return (bool) $ok;
	}

	/* ------------------------------------------------------------------
	 * Admin notice
	 * ------------------------------------------------------------------ */

	private static function on_own_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		return $screen && false !== strpos( (string) $screen->id, SLC_Admin::PAGE );
	}

	public static function notice() {
		if ( ! current_user_can( 'manage_options' ) || ! SLC_Settings::get( 'health_notice' ) || self::on_own_screen() ) {
			return;
		}
		$h = get_option( self::OPTION );
		if ( ! is_array( $h ) || empty( $h['items'] ) ) {
			return;
		}
		$items = (array) $h['items'];
		$sig   = self::signature( $items );
		$dis   = get_user_meta( get_current_user_id(), 'slc_health_dismissed', true );
		if ( is_array( $dis ) && isset( $dis['sig'], $dis['time'] ) && $dis['sig'] === $sig && (int) $dis['time'] > time() - 7 * DAY_IN_SECONDS ) {
			return;
		}

		$level = 'warning';
		foreach ( $items as $i ) {
			if ( 'error' === $i['level'] ) {
				$level = 'error';
			}
		}
		$n = count( $items );
		echo '<div class="notice notice-' . esc_attr( $level ) . '"><p><strong>Speedlane Cache:</strong> ' . esc_html( sprintf( _n( '%d thing needs attention.', '%d things need attention.', $n, 'speedlane-cache' ), $n ) ) . '</p><ul style="list-style:disc;margin:0 0 8px 22px">';
		foreach ( array_slice( $items, 0, 4 ) as $i ) {
			$text = wp_strip_all_tags( $i['text'] );
			$text = strlen( $text ) > 200 ? substr( $text, 0, 197 ) . '...' : $text;
			echo '<li><strong>' . esc_html( $i['label'] ) . ':</strong> ' . esc_html( $text ) . '</li>';
		}
		if ( $n > 4 ) {
			echo '<li>' . esc_html( sprintf( _n( 'and %d more.', 'and %d more.', $n - 4, 'speedlane-cache' ), $n - 4 ) ) . '</li>';
		}
		echo '</ul><p><a class="button button-primary" href="' . esc_url( SLC_Admin::page_url( 'dashboard' ) ) . '">' . esc_html__( 'Open the Overview', 'speedlane-cache' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=slc_health_dismiss' ), 'slc_health_dismiss' ) ) . '">' . esc_html__( 'Hide for 7 days', 'speedlane-cache' ) . '</a></p></div>';
	}

	public static function handle_dismiss() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You do not have permission to do this.', 403 );
		}
		check_admin_referer( 'slc_health_dismiss' );
		$h = get_option( self::OPTION );
		update_user_meta(
			get_current_user_id(),
			'slc_health_dismissed',
			array(
				'sig'  => self::signature( is_array( $h ) && isset( $h['items'] ) ? $h['items'] : array() ),
				'time' => time(),
			)
		);
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Tools > Site Health
	 * ------------------------------------------------------------------ */

	public static function site_tests( $tests ) {
		$tests['direct']['speedlane_cache'] = array(
			'label' => __( 'Speedlane Cache', 'speedlane-cache' ),
			'test'  => array( __CLASS__, 'site_test' ),
		);
		return $tests;
	}

	public static function site_test() {
		$result = array(
			'label'       => __( 'Speedlane Cache is working', 'speedlane-cache' ),
			'status'      => 'good',
			'badge'       => array( 'label' => __( 'Performance', 'speedlane-cache' ), 'color' => 'blue' ),
			'description' => '<p>' . esc_html__( 'The page cache and the background checks found no problem.', 'speedlane-cache' ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( SLC_Admin::page_url( 'dashboard' ) ) . '">' . esc_html__( 'Open the Speedlane Cache Overview', 'speedlane-cache' ) . '</a></p>',
			'test'        => 'speedlane_cache',
		);
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			$result['label']       = __( 'Speedlane Cache: the page cache is switched off', 'speedlane-cache' );
			$result['status']      = 'recommended';
			$result['description'] = '<p>' . esc_html__( 'Pages are built from scratch on every visit. Turn the page cache on in Speedlane Cache > Cache.', 'speedlane-cache' ) . '</p>';
			return $result;
		}
		$items = self::items( self::STALE );
		if ( ! $items ) {
			return $result;
		}
		$status = 'recommended';
		$list   = '';
		foreach ( $items as $i ) {
			if ( 'error' === $i['level'] ) {
				$status = 'critical';
			}
			$list .= '<li><strong>' . esc_html( $i['label'] ) . ':</strong> ' . esc_html( wp_strip_all_tags( $i['text'] ) ) . '</li>';
		}
		$result['status']      = $status;
		$result['label']       = 'critical' === $status ? __( 'Speedlane Cache has a problem', 'speedlane-cache' ) : __( 'Speedlane Cache needs a look', 'speedlane-cache' );
		$result['description'] = '<ul style="list-style:disc;margin-left:20px">' . $list . '</ul>';
		return $result;
	}
}
