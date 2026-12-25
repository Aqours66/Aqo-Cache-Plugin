<?php
defined( 'ABSPATH' ) || exit;

/**
 * Rebuild cached pages in place, without a gap.
 *
 * Clearing the cache and warming it again leaves a moment where visitors wait for a cold page. A refresh
 * builds each page again while the old copy is still served, and replaces the file when the new one is
 * ready. It is what a deploy wants: new code or content live everywhere, no slow first visits.
 *
 * Runs in small batches through WP-Cron (REST call) or in the foreground (wp speedlane refresh), with the
 * same care for the server as preload: batch size, pause between pages, wait while the load is high.
 */
class SLC_Refresh {

	const QUEUE = 'slc_refresh_queue';
	const HOOK  = 'slc_refresh_batch';
	const DEFER = 'slc_refresh_defer';
	const LAST  = 'slc_refresh_last';

	private static $deferred = false;

	public static function boot() {
		add_action( self::HOOK, array( __CLASS__, 'run_batch' ) );
	}

	/** True when the last run_batch() stopped because the server was busy. */
	public static function deferred() {
		return self::$deferred;
	}

	/** Every cached page (https / http copy without parameters) as a URL, oldest first. $limit 0 = all. */
	public static function cached_urls( $limit = 0 ) {
		$files = array();
		if ( ! is_dir( SLC_PAGES_DIR ) ) {
			return array();
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( SLC_PAGES_DIR, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			// The phone copy counts too: a page that only has a phone copy is still a cached page.
			if ( $f->isFile() && 1 === preg_match( '/^index(?:-https)?(?:\.mobile)?\.html$/', $f->getFilename() ) ) {
				$files[ $f->getPathname() ] = $f->getMTime();
			}
		}
		asort( $files );
		$out = array();
		foreach ( array_keys( $files ) as $path ) {
			$url = SLC_Cache::url_for_file( $path );
			if ( $url ) {
				$out[ $url ] = true;
			}
			if ( $limit > 0 && count( $out ) >= $limit ) {
				break;
			}
		}
		return array_keys( $out );
	}

	/** Keep only URLs of this site that can be cached. */
	public static function clean_urls( $urls ) {
		$out = array();
		foreach ( array_filter( (array) $urls ) as $url ) {
			$ok = SLC_Preload::warmable( $url );
			if ( $ok ) {
				$out[ $ok ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Delete the copies a refresh cannot rebuild by itself: member (role) copies, copies made for URL
	 * parameters and leftovers. The next visit builds them again, one visitor at a time (stampede
	 * protection). Returns how many were deleted.
	 */
	private static function delete_variants() {
		$n = 0;
		if ( ! is_dir( SLC_PAGES_DIR ) ) {
			return 0;
		}
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( SLC_PAGES_DIR, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			if ( ! $f->isFile() ) {
				continue;
			}
			$name = $f->getFilename();
			// Phone copies are rebuilt in place like the others while the separate phone cache is on.
			$keep = SLC_Cache::mobile_enabled() ? '/^index(?:-https)?(?:\.mobile)?\.html$/' : '/^index(?:-https)?\.html$/';
			if ( 1 === preg_match( '/^index.*\.html$/', $name ) && 1 !== preg_match( $keep, $name ) ) {
				$path = $f->getPathname();
				@unlink( $path );
				SLC_Cache::remove_companions( $path );
				$n++;
			}
		}
		return $n;
	}

	/** The staggered purge is done: every page was rebuilt (or removed), so Cloudflare can drop its old copies now. */
	private static function finish_purge() {
		$l = self::last();
		if ( empty( $l['purge'] ) ) {
			return;
		}
		$l['purge'] = false;
		update_option( self::LAST, $l, false );
		delete_transient( 'slc_stats' );
		SLC_Debug::log( 'purge', 'staggered purge finished: ' . (int) $l['done'] . ' pages rebuilt, ' . (int) $l['failed'] . ' could not be' );
		do_action( 'slc_pages_cleared' );
	}

	/**
	 * Queue a refresh: the given URLs, or every cached page when $urls is null. Returns how many were queued.
	 *
	 * $purge = true is the staggered purge (setting "Staggered purge"): the same rolling rebuild, but for a
	 * clear. The busiest pages go first when the preload order is "Most visited first"; a page that cannot be
	 * rebuilt is deleted instead of being served old for ever; Cloudflare is purged when the last page is done.
	 */
	public static function start( $urls = null, $limit = 0, $purge = false ) {
		$list = null === $urls ? self::cached_urls( (int) $limit ) : self::clean_urls( $urls );
		if ( $purge ) {
			$gone = self::delete_variants();
			if ( SLC_Preload::by_traffic() ) {
				$list = SLC_Preload::sort_by_traffic( $list, SLC_Preload::traffic() );
			}
			update_option( 'slc_last_purge', time(), false );
			delete_transient( 'slc_stats' );
			SLC_Debug::log( 'purge', 'staggered purge: ' . count( $list ) . ' pages to rebuild, ' . $gone . ' member/parameter copies deleted now' );
		}
		update_option( self::QUEUE, $list, false );
		update_option( self::DEFER, 0, false );
		update_option(
			self::LAST,
			array(
				'started' => time(),
				'updated' => time(),
				'total'   => count( $list ),
				'done'    => 0,
				'failed'  => 0,
				'purge'   => (bool) $purge,
			),
			false
		);
		SLC_Debug::log( 'refresh', 'refresh queued: ' . count( $list ) . ' pages' );
		if ( $list ) {
			self::schedule( 5 );
		} else {
			self::finish_purge();
		}
		return count( $list );
	}

	public static function schedule( $delay = 10 ) {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::HOOK );
		}
	}

	public static function remaining() {
		$queue = get_option( self::QUEUE, array() );
		return is_array( $queue ) ? count( $queue ) : 0;
	}

	/** array( started, updated, total, done, failed ) of the last refresh, or empty. */
	public static function last() {
		$l = get_option( self::LAST );
		return is_array( $l ) ? $l : array();
	}

	/** Refresh one URL: rebuild in place when a copy exists, build it when not. */
	private static function refresh_one( $url ) {
		$file = SLC_Cache::file_for_url( $url );
		if ( $file && is_file( $file ) ) {
			$ok = SLC_Cache::refresh_file( $file );
		} else {
			$ok = SLC_Cache::rebuild_url( $url );
		}
		// The phone copy is rebuilt in place too (its own request, as a phone). Its result does not decide whether
		// the page counts as refreshed: the page itself did, and a phone copy that fails is built again by the next visit.
		if ( SLC_Cache::mobile_enabled() ) {
			$mfile = SLC_Cache::file_for_url( $url, false, true );
			if ( $mfile && is_file( $mfile ) ) {
				SLC_Cache::refresh_file( $mfile );
			}
		}
		return $ok;
	}

	private static function add_counts( $done, $failed ) {
		SLC_Queue::fresh_option( self::LAST );
		$l = self::last();
		if ( ! $l ) {
			$l = array( 'started' => time(), 'total' => 0, 'done' => 0, 'failed' => 0 );
		}
		$l['done']    = (int) $l['done'] + $done;
		$l['failed']  = (int) $l['failed'] + $failed;
		$l['updated'] = time();
		update_option( self::LAST, $l, false );
	}

	/**
	 * Refresh up to $batch queued pages (default: the "Pages per batch" setting of preload). Stops early when the
	 * server is busy (the page stays queued, next try after 30 s, 60 s ... up to 5 minutes) or after about 25 seconds.
	 * Returns the number of pages handled.
	 */
	public static function run_batch( $batch = null, $respect_load = true ) {
		self::$deferred = false;
		$handled        = SLC_Queue::exclusive(
			'refresh',
			function () use ( $batch, $respect_load ) {
				return self::process_batch( $batch, $respect_load );
			}
		);
		if ( null === $handled ) {
			self::$deferred = true; // Another batch is working: come back later.
			self::schedule( 30 );
			return 0;
		}
		return $handled;
	}

	private static function process_batch( $batch, $respect_load ) {
		$queue = SLC_Queue::fresh_option( self::QUEUE, array() );
		if ( empty( $queue ) || ! is_array( $queue ) ) {
			return 0;
		}
		$batch    = null === $batch ? SLC_Preload::batch_size() : max( 1, (int) $batch );
		$pause    = max( 0, min( 10000, (int) SLC_Settings::get( 'preload_delay' ) ) );
		$deadline = microtime( true ) + max( 5, (float) apply_filters( 'slc_refresh_time_budget', 25 ) );
		$done     = 0;
		$failed   = 0;
		$busy     = false;
		while ( ( $done + $failed ) < $batch ) {
			// Each URL is taken off the stored queue before it is worked on. Nothing is written back
			// afterwards, so a purge or refresh started while the page is built is not overwritten.
			$queue = SLC_Queue::fresh_option( self::QUEUE, array() );
			if ( ! is_array( $queue ) || ! $queue ) {
				break;
			}
			if ( $respect_load ) {
				$busy = SLC_Preload::busy();
				if ( $busy ) {
					break;
				}
			}
			$url = array_shift( $queue );
			update_option( self::QUEUE, $queue, false );
			// Which run this URL belongs to: a new one may have started since the last URL.
			$state   = SLC_Queue::fresh_option( self::LAST );
			$purge   = ! empty( $state['purge'] );
			$started = isset( $state['started'] ) ? (int) $state['started'] : 0;
			if ( self::refresh_one( $url ) ) {
				$done++;
				self::add_counts( 1, 0 );
			} else {
				$failed++;
				self::add_counts( 0, 1 );
				if ( $purge ) {
					// A cleared page that cannot be rebuilt (gone, redirected, error) must not keep serving the old copy.
					// A copy a visitor or a slow rebuild already replaced after the purge started is the new one: keep it.
					$file = SLC_Cache::file_for_url( $url );
					if ( $file ) {
						clearstatcache( true, $file );
					}
					if ( $file && is_file( $file ) && filemtime( $file ) < $started ) {
						SLC_Cache::delete_url( $url );
					}
				}
			}
			if ( $queue && ( $done + $failed ) < $batch ) {
				if ( ! SLC_Queue::pause( $pause, $deadline ) ) {
					break;
				}
			}
		}
		$queue = SLC_Queue::fresh_option( self::QUEUE, array() ); // Including anything added during the last page.
		$queue = is_array( $queue ) ? $queue : array();
		if ( $busy ) {
			self::$deferred = true;
			$wait           = SLC_Queue::postpone( self::DEFER, 'refresh', $busy, count( $queue ) );
			self::schedule( $wait );
			return $done + $failed;
		}
		if ( (int) get_option( self::DEFER, 0 ) > 0 ) {
			update_option( self::DEFER, 0, false );
		}
		if ( ! $queue ) {
			SLC_Queue::fresh_option( self::LAST );
			self::finish_purge(); // Does nothing unless the latest run is a purge.
		}
		SLC_Debug::log( 'refresh', 'batch refreshed ' . $done . ' pages (' . $failed . ' failed), ' . count( $queue ) . ' left' );
		if ( $queue ) {
			self::schedule( 8 );
		}
		return $done + $failed;
	}
}
