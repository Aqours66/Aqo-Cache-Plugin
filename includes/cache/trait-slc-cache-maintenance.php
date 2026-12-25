<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Cache: the size limit, expiry, the hourly job and the folder statistics.
 * Moved out of class-slc-cache.php in 1.46.0 without any change to the code.
 */
trait SLC_Cache_Maintenance {

	/**
	 * Delete page files older than the configured lifespan. With stale-while-revalidate on, an
	 * expired page that can be rebuilt is refreshed in the background instead (oldest first, for
	 * about 40 seconds per run); it is deleted only when it is past the stale window, a member
	 * copy, or could not be refreshed in time. Returns the number of files deleted.
	 */
	/* ------------------------------------------------------------------
	 * Size limit (1.36.0)
	 *
	 * "Cache > Disk space > Largest size of saved pages (MB)" (0 = no limit). It counts the saved pages and their
	 * pre-compressed copies, that is the pages folder. Minified files, fonts and hosted scripts are small and
	 * are not counted. When the folder is over the limit, the OLDEST pages (by the time they were saved) are
	 * deleted until it is down to 80% of the limit, so the job does not run again on the next page. The check
	 * runs in the hourly job and, shortly after a page is saved, at most once every 5 minutes. Preload pauses
	 * at 90% of the limit so it does not refill what was just cleared.
	 * ------------------------------------------------------------------ */


	/** The limit in bytes, 0 when there is none. */
	public static function cap_bytes() {
		return max( 0, (int) SLC_Settings::get( 'cache_max_mb' ) ) * 1048576;
	}

	/** Bytes used by saved pages and their pre-compressed copies, from the (cached) statistics. */
	public static function cap_used( $stats = null ) {
		$stats = is_array( $stats ) ? $stats : self::stats();
		return (int) $stats['bytes'] + ( isset( $stats['pre_bytes'] ) ? (int) $stats['pre_bytes'] : 0 );
	}

	/** Is the pages folder at (default 90% of) the limit? Always false when there is no limit. */
	public static function cap_reached( $ratio = 0.9 ) {
		$cap = self::cap_bytes();
		return $cap > 0 && self::cap_used() >= $cap * $ratio;
	}

	/** Ask for a size check soon after a page was saved. Cheap: one transient read per page save. */
	private static function maybe_check_cap() {
		if ( self::cap_bytes() <= 0 || get_transient( 'slc_cap_check' ) ) {
			return;
		}
		set_transient( 'slc_cap_check', 1, 5 * MINUTE_IN_SECONDS );
		if ( ! wp_next_scheduled( 'slc_enforce_cap' ) ) {
			wp_schedule_single_event( time() + 30, 'slc_enforce_cap' );
		}
	}

	/**
	 * Delete the oldest saved pages while the pages folder is over the limit. Returns array( pages deleted, bytes freed ).
	 * A page and its pre-compressed copies go together. A pre-compressed copy whose page is gone goes first.
	 */
	public static function enforce_size_cap( $dir = '', $limit = 0 ) {
		// $dir and $limit are only given by the Test tab, which runs this on a throwaway folder.
		$test = is_string( $dir ) && '' !== $dir;
		$dir  = $test ? $dir : SLC_PAGES_DIR;
		$cap  = $test ? (int) $limit : self::cap_bytes();
		if ( $cap <= 0 || ! is_dir( $dir ) ) {
			return array( 0, 0 );
		}
		$pages   = array(); // Page path => array( modified time, bytes of the page and its copies ).
		$orphans = array();
		$total   = 0;
		$it      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( ! $f->isFile() ) {
				continue;
			}
			$path = $f->getPathname();
			if ( self::is_companion( $path ) ) {
				$orphans[ $path ] = (int) $f->getSize();
			} elseif ( 1 === preg_match( '/^index.*\.html$/', $f->getFilename() ) ) {
				$pages[ $path ] = array( (int) $f->getMTime(), (int) $f->getSize() );
			}
		}
		foreach ( $orphans as $path => $size ) {
			$page = preg_replace( '/\.(?:gz|br)$/', '', $path );
			if ( isset( $pages[ $page ] ) ) {
				$pages[ $page ][1] += $size;
				unset( $orphans[ $path ] );
			}
		}
		foreach ( $pages as $p ) {
			$total += $p[1];
		}
		foreach ( $orphans as $size ) {
			$total += $size;
		}
		if ( $total <= $cap ) {
			return array( 0, 0 );
		}

		$target = (int) ( $cap * 0.8 );
		$freed  = 0;
		$count  = 0;
		foreach ( $orphans as $path => $size ) { // Copies of pages that no longer exist.
			if ( self::fs_unlink( $path ) ) {
				$total -= $size;
				$freed += $size;
			}
		}
		uasort(
			$pages,
			function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		foreach ( $pages as $path => $p ) {
			if ( $total <= $target ) {
				break;
			}
			if ( ! self::fs_unlink( $path ) ) {
				continue;
			}
			self::remove_companions( $path );
			$total -= $p[1];
			$freed += $p[1];
			$count++;
		}
		if ( $test ) {
			return array( $count, $freed );
		}
		delete_transient( 'slc_stats' );
		update_option( self::CAP_LAST, array( time(), $count, $freed ), false );
		SLC_Debug::log( 'expire', sprintf( 'size limit %s reached: deleted the %d oldest saved pages (%s)', size_format( $cap ), $count, size_format( $freed ) ) );
		return array( $count, $freed );
	}

	public static function expire() {
		$life = (int) SLC_Settings::get( 'cache_lifespan' );
		if ( ( $life <= 0 && ! self::lifespan_rules() ) || ! is_dir( SLC_PAGES_DIR ) ) {
			return 0;
		}
		$now     = time();
		$window  = self::swr_window_seconds();
		$swr     = self::swr_enabled();
		$count   = 0;
		$refresh = array();
		$it      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( SLC_PAGES_DIR, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( ! $f->isFile() ) {
				continue;
			}
			$path = $f->getPathname();
			if ( self::is_temp_file( $path ) ) {
				continue; // A file still being written, or a leftover: sweep_temp_files() decides.
			}
			if ( self::is_companion( $path ) ) {
				// A pre-compressed copy goes when its page goes (below). Only one whose page is already gone is removed here.
				if ( ! is_file( preg_replace( '/\.(?:gz|br)$/', '', $path ) ) ) {
					self::fs_unlink( $path );
				}
				continue;
			}
			$page_life = self::lifespan_seconds( $path ); // The general lifespan, or the one a rule sets for this page (0 = never expires).
			if ( $page_life <= 0 ) {
				continue;
			}
			$limit = $now - $page_life;
			$hard  = $limit - $window;
			if ( $f->getMTime() >= $limit ) {
				continue;
			}
			if ( $swr && $f->getMTime() >= $hard && 1 === preg_match( '/^index.*\.html$/', $f->getFilename() ) && ! self::is_role_file( $path ) && self::url_for_file( $path ) ) {
				$refresh[ $path ] = $f->getMTime();
				continue;
			}
			self::fs_unlink( $path );
			self::remove_companions( $path );
			$count++;
		}
		if ( $refresh ) {
			asort( $refresh );
			$deadline = microtime( true ) + (float) apply_filters( 'slc_refresh_budget_seconds', 40 );
			$left     = 0;
			foreach ( array_keys( $refresh ) as $path ) {
				if ( microtime( true ) >= $deadline ) {
					$left++;
					continue;
				}
				self::refresh_file( $path );
			}
			if ( $left && function_exists( 'wp_schedule_single_event' ) ) {
				// More expired pages than one run can refresh: carry on shortly.
				wp_schedule_single_event( time() + 120, 'slc_expire' );
			}
		}
		if ( $count ) {
			delete_transient( 'slc_stats' );
		}
		return $count;
	}

	/** Remove old lock files (never one that is held) and minified files that no live page can still point at. */
	public static function housekeeping() {
		$now = time();
		foreach ( array_merge( (array) glob( SLC_LOCK_DIR . '/*.lock' ), (array) glob( SLC_LOCK_DIR . '/*.skip' ) ) as $f ) {
			if ( ! is_file( $f ) || filemtime( $f ) >= $now - HOUR_IN_SECONDS ) {
				continue;
			}
			// A lock a request still holds stays: its waiters would be locking a file with no name, and a new
			// request would open a new file and not be stopped. Only a file nobody holds is removed.
			$fp = @fopen( $f, 'c' );
			if ( $fp ) {
				if ( @flock( $fp, LOCK_EX | LOCK_NB ) ) {
					self::fs_unlink( $f );
				}
				@fclose( $fp );
			}
		}
		self::sweep_temp_files();
		// Minified files are reused while their source file is unchanged (and "touched" on reuse).
		// Pages are always rebuilt within the lifespan, so files unused for 30 days are orphans.
		$life = (int) SLC_Settings::get( 'cache_lifespan' );
		if ( $life > 0 && $life * HOUR_IN_SECONDS < 30 * DAY_IN_SECONDS ) {
			foreach ( (array) glob( SLC_MIN_DIR . '/*' ) as $f ) {
				if ( is_file( $f ) && filemtime( $f ) < $now - 30 * DAY_IN_SECONDS ) {
					self::fs_unlink( $f );
				}
			}
		}
	}

	/** Is this one of the temporary files a write leaves behind when it is cut off (index.html.k3j9x2ab.tmp)? */
	public static function is_temp_file( $path ) {
		return 1 === preg_match( '/\.tmp$/', (string) $path );
	}

	/**
	 * Delete temporary files that were never renamed into place (the request died, the disk was full)
	 * and are older than an hour: a write takes seconds, so nothing that old is still in use. Stops after
	 * $budget seconds on a very large cache; the next hourly run carries on. Returns the number deleted.
	 */
	public static function sweep_temp_files( $max_age = HOUR_IN_SECONDS, $budget = 10 ) {
		$limit    = time() - $max_age;
		$deadline = microtime( true ) + $budget;
		$count    = 0;
		foreach ( array( SLC_PAGES_DIR, SLC_MIN_DIR, SLC_FONTS_DIR, SLC_CRITICAL_DIR, SLC_UNUSED_DIR ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( microtime( true ) >= $deadline ) {
					return $count;
				}
				if ( $f->isFile() && self::is_temp_file( $f->getFilename() ) && $f->getMTime() < $limit && self::fs_unlink( $f->getPathname() ) ) {
					$count++;
				}
			}
		}
		return $count;
	}

	public static function cron_expire() {
		// Autoloaded on purpose: maybe_expire_inline() reads it on every PHP request.
		update_option( 'slc_last_expire', time(), true );
		self::housekeeping();
		SLC_URL_Stats::fold();
		$deleted = self::expire();
		self::enforce_size_cap();
		if ( $deleted && SLC_Settings::get( 'cache_preload' ) ) {
			SLC_Preload::start();
		}
	}

	/* ------------------------------------------------------------------
	 * Expiry safety net
	 *
	 * Apache serves a cached file without looking at its age, so expiry depends on the hourly
	 * "slc_expire" job. WP-Cron only runs when PHP runs, and on a site where Apache answers
	 * almost every request that can be rarely. Three layers guard against that:
	 *  1. ensure_cron()         re-creates the job if another plugin removed it;
	 *  2. maybe_expire_inline() runs the job itself, after the response, when it is overdue and
	 *                           some other PHP request (a cache miss, a logged-in user) happens;
	 *  3. expiry_health()       tells the Overview / Debug report when pages are older than
	 *                           the lifespan, so a system cron can be set up (see README).
	 * ------------------------------------------------------------------ */

	public static function ensure_cron() {
		if ( ! wp_next_scheduled( 'slc_expire' ) ) {
			wp_schedule_event( time() + 600, 'hourly', 'slc_expire' );
		}
	}

	/** Run the expiry job from an ordinary request when it has not run for 3 hours. */
	public static function maybe_expire_inline() {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ! SLC_Settings::get( 'cache_enabled' ) ) {
			return;
		}
		if ( (int) SLC_Settings::get( 'cache_lifespan' ) <= 0 ) {
			return;
		}
		$last = (int) get_option( 'slc_last_expire', 0 );
		if ( $last && ( time() - $last ) < 3 * HOUR_IN_SECONDS ) {
			return; // The normal job is doing its work.
		}
		if ( get_transient( 'slc_expire_lock' ) ) {
			return;
		}
		set_transient( 'slc_expire_lock', 1, 10 * MINUTE_IN_SECONDS );
		SLC_Debug::log( 'expire', 'expiry job was overdue (WP-Cron not running?); ran it from a normal request' );
		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request(); // The visitor already has the page; do the work afterwards.
		}
		self::cron_expire();
	}

	/**
	 * Is page expiry working? Returns array( true|null|false, message ): true = fine,
	 * null = warning, false = pages are already older than the lifespan.
	 */
	public static function expiry_health() {
		$life  = (int) SLC_Settings::get( 'cache_lifespan' );
		$rules = self::lifespan_rules();
		if ( $life <= 0 && ! $rules ) {
			return array( true, 'Pages never expire (lifespan is 0).' );
		}
		// With per-page rules the oldest page may be older than the general lifespan on purpose.
		$longest = $life * HOUR_IN_SECONDS;
		$never   = $life <= 0;
		foreach ( $rules as $rule ) {
			if ( $rule[1] <= 0 ) {
				$never = true;
			}
			$longest = max( $longest, $rule[1] );
		}
		$grace  = 2 * HOUR_IN_SECONDS + ( self::swr_enabled() ? self::swr_window_seconds() : 0 );
		$now    = time();
		$stats  = self::stats();
		$oldest = isset( $stats['oldest'] ) ? (int) $stats['oldest'] : 0;
		$next   = wp_next_scheduled( 'slc_expire' );
		$last   = (int) get_option( 'slc_last_expire', 0 );
		$hint   = ' Set up a system cron that calls wp-cron.php every 15 minutes (see README, "Page expiry").';

		if ( ! $never && $oldest && ( $now - $oldest ) > $longest + $grace ) {
			$age = (int) floor( ( $now - $oldest ) / HOUR_IN_SECONDS );
			return array( false, 'The oldest cached page is ' . $age . ' h old but the longest lifespan is ' . (int) floor( $longest / HOUR_IN_SECONDS ) . ' h, so the hourly expiry job is not running on time.' . $hint );
		}
		if ( ! $next ) {
			return array( null, 'The hourly expiry job is not scheduled. It is re-created the next time an admin page loads.' );
		}
		if ( $next < $now - $grace ) {
			return array( null, 'The hourly expiry job is ' . (int) floor( ( $now - $next ) / HOUR_IN_SECONDS ) . ' h overdue (WP-Cron is not running often enough).' . $hint );
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON && ( ! $last || ( $now - $last ) > 3 * HOUR_IN_SECONDS ) ) {
			return array( null, 'DISABLE_WP_CRON is on and no expiry run was recorded in the last 3 hours. Make sure a system cron calls wp-cron.php.' );
		}
		return array( true, $last ? 'Expiry job last ran ' . human_time_diff( $last, $now ) . ' ago.' : 'Expiry job is scheduled.' );
	}

	/* ------------------------------------------------------------------
	 * Housekeeping
	 * ------------------------------------------------------------------ */

	public static function ensure_dirs() {
		wp_mkdir_p( SLC_PAGES_DIR );
		if ( ! file_exists( SLC_CACHE_DIR . '/index.php' ) ) {
			@file_put_contents( SLC_CACHE_DIR . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		$ht = SLC_CACHE_DIR . '/.htaccess';
		// Cached files are only ever HTML, CSS, JS, fonts and images: no script may run from here, and member
		// copies (".r-<role>") are never sent directly: PHP serves them after checking the login (older copies of this file are upgraded).
		if ( ! file_exists( $ht ) || false === strpos( (string) @file_get_contents( $ht ), 'slc-role-guard' ) ) {
			$rules  = "# slc-no-php slc-role-guard\nOptions -Indexes\n";
			$rules .= "<FilesMatch \"\\.(?i:php[0-9]?|phtml|phar|pl|cgi)$\">\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n</FilesMatch>\n";
			// Also matches the .gz, .br and temporary files.
			$rules .= "<FilesMatch \"(?i)\\.r-[^/]*\\.html\">\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n</FilesMatch>\n";
			// The same as a rewrite rule, for OpenLiteSpeed, which reads only rewrite rules.
			$rules .= "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule \\.r-[^/]*\\.html - [F,NC]\n</IfModule>\n";
			@file_put_contents( $ht, $rules );
		}
	}

	/**
	 * Cache size figures. Walking every cached page is slow on a big site, so the result is kept for
	 * 5 minutes (30 when the walk itself took over a second) and cleared by every purge. Pass true to
	 * measure again now (WP-CLI and the debug report do).
	 */
	public static function stats( $force = false ) {
		$cached = get_transient( 'slc_stats' );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}
		$started = microtime( true );
		$data = array(
			'pages'     => 0,
			'bytes'     => 0,
			'min_files' => 0,
			'min_bytes' => 0,
			'fonts'     => 0,
			'oldest'    => 0, // Modified time of the oldest cached page (0 = none).
			'pre_files' => 0, // Pre-compressed copies (.html.gz / .html.br) next to the pages.
			'pre_bytes' => 0,
		);
		if ( is_dir( SLC_PAGES_DIR ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( SLC_PAGES_DIR, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( ! $f->isFile() ) {
					continue;
				}
				if ( preg_match( '/^index.*\.html$/', $f->getFilename() ) ) {
					$data['pages']++;
					$data['bytes'] += $f->getSize();
					$mtime          = $f->getMTime();
					if ( ! $data['oldest'] || $mtime < $data['oldest'] ) {
						$data['oldest'] = $mtime;
					}
				} elseif ( preg_match( '/^index.*\.html\.(?:gz|br)$/', $f->getFilename() ) ) {
					$data['pre_files']++;
					$data['pre_bytes'] += $f->getSize();
				}
			}
		}
		foreach ( (array) glob( SLC_MIN_DIR . '/*' ) as $f ) {
			if ( is_file( $f ) ) {
				$data['min_files']++;
				$data['min_bytes'] += filesize( $f );
			}
		}
		$data['fonts'] = count( (array) glob( SLC_FONTS_DIR . '/*.css' ) );
		set_transient( 'slc_stats', $data, ( microtime( true ) - $started ) > 1 ? 30 * MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		return $data;
	}
}
