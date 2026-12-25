<?php
defined( 'ABSPATH' ) || exit;

/**
 * Warms the cache by requesting pages in small batches through WP-Cron.
 *
 * Order: recently modified pages first (default) or the most visited pages first (uses the
 * per-URL statistics). Load: a batch waits when the server load average is above the chosen share
 * of the CPU cores, and every request is followed by a short pause.
 */
class SLC_Preload {

	const QUEUE = 'slc_preload_queue';
	const HOOK  = 'slc_preload_batch';
	const BATCH = 5; // Default pages per batch (setting: preload_batch).
	const DEFER = 'slc_preload_defer'; // How many batches in a row were postponed because the server was busy.

	const HOOK_SITEMAP   = 'slc_preload_sitemap';
	const SITEMAP_STATUS = 'slc_sitemap_status';

	public static function boot() {
		add_action( self::HOOK, array( __CLASS__, 'run_batch' ) );
		add_action( self::HOOK_SITEMAP, array( __CLASS__, 'append_sitemap_urls' ) );
	}

	/** URLs to warm: home page + the most visited pages (order "traffic") + most recently modified public posts. */
	public static function build_urls() {
		$urls  = array( home_url( '/' ) );
		$types = get_post_types( array( 'public' => true ) );
		unset( $types['attachment'] );
		$limit = max( 10, (int) SLC_Settings::get( 'preload_limit' ) );
		$ids   = get_posts(
			array(
				'post_type'        => array_values( $types ),
				'post_status'      => 'publish',
				'posts_per_page'   => $limit,
				'orderby'          => 'modified',
				'order'            => 'DESC',
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		$recent = array();
		foreach ( $ids as $id ) {
			if ( SLC_Page_Exclude::is_excluded( $id ) ) {
				continue;
			}
			$link = get_permalink( $id );
			if ( $link && false === strpos( $link, '?' ) ) {
				$recent[] = $link;
			}
		}
		if ( self::by_traffic() ) {
			$traffic = self::traffic();
			if ( $traffic ) {
				$recent = self::merge_by_traffic( $recent, $traffic, $limit );
			} else {
				SLC_Debug::log( 'preload', 'order is "most visited" but there are no statistics yet, using recently modified pages' );
			}
		}
		return array_values( array_unique( array_merge( $urls, $recent ) ) );
	}

	/* ------------------------------------------------------------------
	 * Order: most visited first
	 * ------------------------------------------------------------------ */

	public static function by_traffic() {
		return 'traffic' === SLC_Settings::get( 'preload_order' );
	}

	/**
	 * Pages of this site that visitors request, busiest first: array( url => requests ).
	 * Requests = PHP hits + misses from the per-URL statistics. Pages Apache serves straight from
	 * disk never reach PHP, so very busy pages can look quieter than they are; the ranking is still
	 * a good guide. Empty when the statistics are off or have no data yet.
	 */
	public static function traffic() {
		if ( ! SLC_URL_Stats::enabled() ) {
			return array();
		}
		SLC_URL_Stats::fold();
		$scheme = (string) wp_parse_url( home_url(), PHP_URL_SCHEME );
		$rows   = array();
		foreach ( SLC_URL_Stats::load() as $key => $r ) {
			$key   = (string) $key;
			$score = (int) $r['h'] + (int) $r['m'];
			$slash = strpos( $key, '/' );
			if ( $score < 1 || false === $slash || false !== strpos( $key, '?' ) ) {
				continue; // No visits, or a copy made for chosen parameters.
			}
			// The statistics keep the decoded path; rebuild a real URL.
			$path = implode( '/', array_map( 'rawurlencode', explode( '/', substr( $key, $slash ) ) ) );
			$url  = self::warmable( $scheme . '://' . substr( $key, 0, $slash ) . $path );
			if ( $url ) {
				$rows[ $url ] = array( $score, (int) $r['ls'] );
			}
		}
		uasort(
			$rows,
			function ( $a, $b ) {
				$by_requests = $b[0] <=> $a[0];
				return 0 !== $by_requests ? $by_requests : $b[1] <=> $a[1];
			}
		);
		return array_map(
			function ( $row ) {
				return $row[0];
			},
			$rows
		);
	}

	/** The busiest pages first, then the recently modified ones, at most $limit in total. */
	public static function merge_by_traffic( array $recent, array $traffic, $limit ) {
		$merged = array_merge( array_keys( $traffic ), $recent );
		return array_slice( array_values( array_unique( $merged ) ), 0, max( 1, (int) $limit ) );
	}

	/** Put the URLs that have traffic first (busiest first); the others keep their order. */
	public static function sort_by_traffic( array $urls, array $traffic ) {
		if ( ! $traffic ) {
			return $urls;
		}
		$set  = array_flip( $urls );
		$hot  = array();
		foreach ( $traffic as $url => $score ) {
			if ( isset( $set[ $url ] ) ) {
				$hot[] = $url;
			}
		}
		$hot  = array_flip( $hot );
		$cold = array();
		foreach ( $urls as $url ) {
			if ( ! isset( $hot[ $url ] ) ) {
				$cold[] = $url;
			}
		}
		return array_merge( array_keys( $hot ), $cold );
	}

	/* ------------------------------------------------------------------
	 * Load: do not slow the visitors down
	 * ------------------------------------------------------------------ */

	/** Number of CPU cores (Linux), 1 when unknown. Filter: slc_preload_cpu_cores. */
	public static function cpu_cores() {
		static $cores = null;
		if ( null === $cores ) {
			$cores = 1;
			if ( @is_readable( '/proc/cpuinfo' ) ) {
				$info = (string) @file_get_contents( '/proc/cpuinfo' );
				$n    = preg_match_all( '/^processor\s*:/m', $info );
				if ( $n > 0 ) {
					$cores = (int) $n;
				}
			}
		}
		return max( 1, (int) apply_filters( 'slc_preload_cpu_cores', $cores ) );
	}

	/** One-minute load average, or null when the server does not tell. Filter: slc_preload_server_load. */
	public static function server_load() {
		$filtered = apply_filters( 'slc_preload_server_load', null );
		if ( null !== $filtered ) {
			return (float) $filtered;
		}
		if ( ! function_exists( 'sys_getloadavg' ) ) {
			return null;
		}
		$avg = @sys_getloadavg();
		return is_array( $avg ) && isset( $avg[0] ) ? (float) $avg[0] : null;
	}

	/** array( load, limit ) while the server is busier than the setting allows, otherwise false. */
	public static function busy() {
		$max = (int) SLC_Settings::get( 'preload_max_load' );
		if ( $max <= 0 ) {
			return false;
		}
		$load = self::server_load();
		if ( null === $load ) {
			return false;
		}
		$limit = self::cpu_cores() * $max / 100;
		return $load > $limit ? array( $load, $limit ) : false;
	}

	/** Pages per batch (setting, 1 to 50). */
	public static function batch_size() {
		$n = (int) SLC_Settings::get( 'preload_batch' );
		return $n < 1 ? self::BATCH : min( 50, $n );
	}

	private static $deferred = false;

	/** True when the last run_batch() stopped because the server was busy. */
	public static function deferred() {
		return self::$deferred;
	}

	/** Where preload stands: queue, waiting, settings and the server load. Used by `wp speedlane preload --status` and the REST status call. */
	public static function status() {
		$busy = self::busy();
		$next = wp_next_scheduled( self::HOOK );
		return array(
			'queued'             => self::remaining(),
			'next_run'           => $next ? (int) $next : null,
			'postponed_batches'  => (int) get_option( self::DEFER, 0 ),
			'last_started'       => (int) get_option( 'slc_last_preload', 0 ),
			'order'              => self::by_traffic() ? 'traffic' : 'modified',
			'pages_per_batch'    => self::batch_size(),
			'pause_ms'           => max( 0, min( 10000, (int) SLC_Settings::get( 'preload_delay' ) ) ),
			'max_load_percent'   => (int) SLC_Settings::get( 'preload_max_load' ),
			'load'               => self::server_load(),
			'cpu_cores'          => self::cpu_cores(),
			'server_busy'        => (bool) $busy,
		);
	}

	/** Start a full preload. */
	public static function start() {
		update_option( self::QUEUE, self::build_urls(), false );
		update_option( 'slc_last_preload', time(), false );
		update_option( self::DEFER, 0, false );
		self::schedule( 5 );
		// The sitemap is fetched by its own cron job so a slow sitemap never delays saving a post.
		if ( SLC_Settings::get( 'preload_sitemap' ) && ! wp_next_scheduled( self::HOOK_SITEMAP ) ) {
			wp_schedule_single_event( time() + 20, self::HOOK_SITEMAP );
		}
	}

	/** Add specific URLs to the front of the queue. */
	public static function enqueue( $urls ) {
		// Only URLs of this site that can be cached (same host, no query string, not excluded).
		$clean = array();
		foreach ( array_filter( (array) $urls ) as $url ) {
			$ok = self::warmable( $url );
			if ( $ok ) {
				$clean[] = $ok;
			}
		}
		if ( ! $clean ) {
			return;
		}
		$queue = get_option( self::QUEUE, array() );
		if ( ! is_array( $queue ) ) {
			$queue = array();
		}
		$queue = array_values( array_unique( array_merge( $clean, $queue ) ) );
		update_option( self::QUEUE, $queue, false );
		self::schedule( 10 );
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

	/* ------------------------------------------------------------------
	 * Sitemap
	 * ------------------------------------------------------------------ */

	private static $fetch_error = '';

	private static function fetch_xml( $url ) {
		$res = SLC_Cache::http_get(
			$url,
			array(
				'timeout'             => 15,
				'redirection'         => 3,
				'user-agent'          => 'SpeedlanePreload/1.0 (WordPress)',
				'limit_response_size' => 5 * MB_IN_BYTES,
			)
		);
		if ( is_wp_error( $res ) ) {
			self::$fetch_error = $url . ': ' . $res->get_error_message();
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			self::$fetch_error = $url . ': HTTP ' . $code;
			return false;
		}
		return (string) wp_remote_retrieve_body( $res );
	}

	/** All <loc> values of a sitemap document (the image:loc / video:loc tags are not matched). */
	public static function locs( $xml ) {
		$out = array();
		if ( preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*(.*?)\s*(?:\]\]>)?\s*</loc>#is', $xml, $m ) ) {
			foreach ( $m[1] as $loc ) {
				$out[] = trim( html_entity_decode( $loc, ENT_QUOTES | ENT_XML1 ) );
			}
		}
		return $out;
	}

	private static function same_host( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return $host && strtolower( $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/** A sitemap URL we are willing to warm (normalised to the site scheme), or false. */
	public static function warmable( $url ) {
		if ( false !== strpos( $url, '?' ) || false !== strpos( $url, '#' ) || ! self::same_host( $url ) ) {
			return false;
		}
		$path = SLC_Cache::normalize_path( wp_parse_url( $url, PHP_URL_PATH ) );
		if ( false === $path || SLC_Cache::url_excluded( $path ) ) {
			return false;
		}
		return set_url_scheme( $url, wp_parse_url( home_url(), PHP_URL_SCHEME ) );
	}

	private static function collect( $url, $depth, array &$urls, $cap, &$fetched ) {
		if ( count( $urls ) >= $cap || $fetched >= 60 ) {
			return;
		}
		$fetched++;
		$xml = self::fetch_xml( $url );
		if ( false === $xml ) {
			return;
		}
		$locs = self::locs( $xml );
		if ( false !== stripos( $xml, '<sitemapindex' ) ) {
			if ( $depth >= 2 ) {
				return;
			}
			foreach ( $locs as $child ) {
				if ( self::same_host( $child ) ) {
					self::collect( $child, $depth + 1, $urls, $cap, $fetched );
				}
				if ( count( $urls ) >= $cap ) {
					return;
				}
			}
			return;
		}
		foreach ( $locs as $loc ) {
			$ok = self::warmable( $loc );
			if ( $ok ) {
				$urls[ $ok ] = true;
			}
			if ( count( $urls ) >= $cap ) {
				return;
			}
		}
	}

	/** URLs found in the sitemap(s). Also stores a status record for the Debug tab. */
	public static function sitemap_urls() {
		$cap     = max( 10, min( 5000, (int) SLC_Settings::get( 'preload_sitemap_limit' ) ) );
		$custom  = SLC_Settings::lines( 'preload_sitemaps' );
		$list    = $custom ? $custom : array( home_url( '/wp-sitemap.xml' ), home_url( '/sitemap_index.xml' ), home_url( '/sitemap.xml' ) );
		$all     = array();
		$fetched = 0;
		$source  = array();
		self::$fetch_error = '';
		foreach ( $list as $sm ) {
			if ( 0 === strpos( $sm, '/' ) ) {
				$sm = home_url( $sm );
			}
			if ( ! self::same_host( $sm ) ) {
				continue;
			}
			$before = count( $all );
			self::collect( $sm, 0, $all, $cap, $fetched );
			if ( count( $all ) > $before ) {
				$source[] = $sm;
				if ( ! $custom ) {
					break; // Auto-detect: the first sitemap that works is enough.
				}
			}
		}
		$urls = array_keys( $all );
		update_option(
			self::SITEMAP_STATUS,
			array(
				'time'   => time(),
				'source' => implode( ', ', $source ),
				'urls'   => count( $urls ),
				'error'  => $urls ? '' : ( self::$fetch_error ? self::$fetch_error : 'No sitemap with usable URLs found' ),
			),
			false
		);
		return $urls;
	}

	/** Add sitemap URLs to the END of the queue (recent posts are warmed first). Returns how many were added. */
	public static function append_sitemap_urls() {
		if ( ! SLC_Settings::get( 'preload_sitemap' ) ) {
			return 0;
		}
		$urls = self::sitemap_urls();
		if ( self::by_traffic() ) {
			$urls = self::sort_by_traffic( $urls, self::traffic() );
		}
		$queue = get_option( self::QUEUE, array() );
		if ( ! is_array( $queue ) ) {
			$queue = array();
		}
		$before = count( $queue );
		$queue  = array_values( array_unique( array_merge( $queue, $urls ) ) );
		update_option( self::QUEUE, $queue, false );
		$added = count( $queue ) - $before;
		SLC_Debug::log( 'preload', 'sitemap: ' . count( $urls ) . ' URLs found, ' . $added . ' new ones queued' );
		if ( $added > 0 ) {
			self::schedule( 8 );
		}
		return $added;
	}

	/** True when the page is saved and fresh: for phones too while they have a copy of their own. */
	private static function is_warm( $url ) {
		if ( ! SLC_Cache::is_fresh( SLC_Cache::file_for_url( $url ) ) ) {
			return false;
		}
		return ! SLC_Cache::mobile_enabled() || SLC_Cache::is_fresh( SLC_Cache::file_for_url( $url, false, true ) );
	}

	private static function warm( $url ) {
		$visits = array( 'SpeedlanePreload/1.0 (WordPress)' => SLC_Cache::file_for_url( $url ) );
		if ( SLC_Cache::mobile_enabled() ) {
			$visits['SpeedlanePreload-Mobile/1.0 (WordPress)'] = SLC_Cache::file_for_url( $url, false, true );
		}
		foreach ( $visits as $agent => $file ) {
			if ( SLC_Cache::is_fresh( $file ) ) {
				continue; // This copy is already there; only the missing one is built.
			}
			$res = SLC_Cache::http_get(
				$url,
				array(
					'timeout'     => 20,
					'redirection' => 2,
					'user-agent'  => $agent,
				)
			);
			if ( is_wp_error( $res ) ) {
				SLC_Debug::log( 'preload', 'error for ' . $url . ': ' . $res->get_error_message() );
			} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
				SLC_Debug::log( 'preload', 'HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . ' for ' . $url );
			}
		}
	}

	/**
	 * Warm up to $batch cold URLs (default: the "Pages per batch" setting); reschedule itself while the
	 * queue is not empty. Stops early when the server is busy (the URL stays at the front of the queue and
	 * the next try comes later, 30 s, 60 s ... up to 5 minutes) or after about 25 seconds, so one
	 * WP-Cron run never grows long. A short pause follows every request ("Pause between pages").
	 * $respect_load = false ignores the load check (WP-CLI --ignore-load).
	 */
	public static function run_batch( $batch = null, $respect_load = true ) {
		self::$deferred = false;
		$handled        = SLC_Queue::exclusive(
			'preload',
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
		if ( SLC_Cache::cap_reached() ) {
			SLC_Debug::log( 'preload', 'saved pages are near the size limit, preload paused (' . count( $queue ) . ' left)' );
			return 0; // The queue is kept; it carries on once pages have been cleared and a preload is started again.
		}
		$batch    = null === $batch ? self::batch_size() : max( 1, (int) $batch );
		$pause    = max( 0, min( 10000, (int) SLC_Settings::get( 'preload_delay' ) ) );
		$deadline = microtime( true ) + max( 5, (float) apply_filters( 'slc_preload_time_budget', 25 ) );
		$warmed   = 0;
		$loops    = 0;
		$busy     = false;
		while ( $warmed < $batch && $loops < 500 ) {
			// Each URL is taken off the stored queue before it is worked on. Nothing is written back
			// afterwards, so whatever is added (or cleared) while the page is built stays that way.
			$queue = SLC_Queue::fresh_option( self::QUEUE, array() );
			if ( ! is_array( $queue ) || ! $queue ) {
				$queue = array();
				break;
			}
			$url     = false;
			$skipped = 0;
			while ( $queue && $loops < 500 ) {
				$loops++;
				if ( self::is_warm( reset( $queue ) ) ) {
					array_shift( $queue );
					$skipped++;
					continue;
				}
				if ( $respect_load ) {
					$busy = self::busy();
					if ( $busy ) {
						break; // The URL stays in the queue.
					}
				}
				$url = array_shift( $queue );
				break;
			}
			if ( $skipped || false !== $url ) {
				update_option( self::QUEUE, $queue, false );
			}
			if ( false === $url ) {
				break;
			}
			self::warm( $url );
			$warmed++;
			if ( $queue && $warmed < $batch ) {
				if ( ! SLC_Queue::pause( $pause, $deadline ) ) {
					break;
				}
			}
		}
		$queue = SLC_Queue::fresh_option( self::QUEUE, array() ); // Including anything added during the last page.
		$queue = is_array( $queue ) ? $queue : array();
		if ( $busy ) {
			self::$deferred = true;
			$wait           = SLC_Queue::postpone( self::DEFER, 'preload', $busy, count( $queue ) );
			self::schedule( $wait );
			return $warmed;
		}
		if ( (int) get_option( self::DEFER, 0 ) > 0 ) {
			update_option( self::DEFER, 0, false );
			SLC_Debug::log( 'preload', 'server load is back to normal, preload continues' );
		}
		SLC_Debug::log( 'preload', 'batch warmed ' . $warmed . ' pages, ' . count( $queue ) . ' left' );
		if ( $queue ) {
			self::schedule( 8 );
		}
		return $warmed;
	}
}
