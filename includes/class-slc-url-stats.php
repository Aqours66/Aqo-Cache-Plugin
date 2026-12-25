<?php
defined( 'ABSPATH' ) || exit;

/**
 * Per-URL statistics: hits, misses and build time for every cached page.
 *
 * What is counted, and what is not:
 *  - A MISS is a visitor request that found no cached copy, so WordPress built the page and
 *    Speedlane saved it. Its build time is measured from the start of the request to the saved
 *    file (WordPress, the theme, the optimizer, writing the copies).
 *  - A background build (preload, the stale-while-revalidate refresh, admin-bar refresh) adds a
 *    build time but is not a miss: no visitor was waiting.
 *  - A HIT is counted only when PHP served the copy (HIT (php), (php, role), (php, waited), STALE (php)).
 *    Copies that Apache sends straight from disk never start PHP, so they cannot be counted
 *    without slowing them down. That is the point of the fast path.
 *
 * Storage: requests only append one short line to stats/events.php (a cheap, locked append, no
 * database write). The lines are folded into stats/urls.php (one capped JSON summary) by the
 * hourly expiry job, when the Overview is opened, or when the log grows past LOG_MAX.
 * Both files start with a PHP exit line, so a web server that ignores .htaccess never shows them.
 */
class SLC_URL_Stats {

	const LOG_MAX  = 524288; // Fold the event log into the summary once it is this many bytes.
	const MAX_URLS = 1000;   // Most URLs kept in the summary (filter: slc_url_stats_max).
	const HEADER   = "<?php exit; ?>\n";

	/* ------------------------------------------------------------------
	 * Paths and switches
	 * ------------------------------------------------------------------ */

	public static function dir() {
		return SLC_CACHE_DIR . '/stats';
	}

	private static function log_file() {
		return self::dir() . '/events.php';
	}

	private static function data_file() {
		return self::dir() . '/urls.php';
	}

	public static function enabled() {
		return (bool) SLC_Settings::get( 'url_stats' ) && (bool) SLC_Settings::get( 'cache_enabled' );
	}

	/** Speedlane's own preload and refresh requests (no visitor is waiting for them). */
	public static function is_internal_request() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : '';
		return 0 === strpos( $ua, 'Speedlane' ) || SLC_Cache::is_refresh_request();
	}

	/** "host/path/" plus "?a=b" for a copy made for chosen parameters, or false when this request has no cache identity. */
	public static function current_key() {
		$host = SLC_Cache::request_host();
		$path = SLC_Cache::request_path();
		if ( ! $host || false === $path ) {
			return false;
		}
		$query = SLC_Cache::query_key();
		if ( false === $query ) {
			return false; // A query string that is never cached.
		}
		return $host . $path . ( '' !== $query ? '?' . $query : '' );
	}

	/* ------------------------------------------------------------------
	 * Recording (runs inside visitor requests: must be cheap and must never fail loudly)
	 * ------------------------------------------------------------------ */

	/** A visitor got a cached copy from PHP. */
	public static function hit() {
		self::record( 'h', 0 );
	}

	/** A page was built and saved. $ms is how long the request took so far. */
	public static function built( $ms ) {
		self::record( self::is_internal_request() ? 'b' : 'm', $ms );
	}

	/** Milliseconds since this request started. */
	public static function elapsed_ms() {
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : 0.0;
		return $start > 0 ? max( 0, (int) round( ( microtime( true ) - $start ) * 1000 ) ) : 0;
	}

	private static function record( $type, $ms ) {
		try {
			if ( ! self::enabled() ) {
				return;
			}
			$key = self::current_key();
			if ( false !== $key ) {
				self::append( $type, $ms, $key );
			}
		} catch ( \Throwable $e ) {
			// Statistics must never break a page.
			return;
		}
	}

	/** Add one event line. Public so the tests can write events without a request. */
	public static function append( $type, $ms, $key, $time = null ) {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return false;
			}
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
			@file_put_contents( $dir . '/.htaccess', "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		$log  = self::log_file();
		$size = is_file( $log ) ? (int) @filesize( $log ) : 0;
		if ( $size >= self::LOG_MAX ) {
			self::fold();
			clearstatcache( true, $log );
			$size = is_file( $log ) ? (int) @filesize( $log ) : 0;
			if ( $size >= self::LOG_MAX ) {
				return false; // Another request is folding right now; drop this event rather than wait.
			}
		}
		$key  = preg_replace( '/[\x00-\x1f\x7f]/', '', (string) $key );
		$line = (int) ( null === $time ? time() : $time ) . "\t" . $type . "\t" . max( 0, (int) $ms ) . "\t" . $key . "\n";
		return false !== @file_put_contents( $log, ( 0 === $size ? self::HEADER : '' ) . $line, FILE_APPEND | LOCK_EX );
	}

	/* ------------------------------------------------------------------
	 * Folding the event log into the summary
	 * ------------------------------------------------------------------ */

	private static function blank_row() {
		// h hits (PHP), m misses, b builds (misses and background builds), t total build ms,
		// x slowest build ms, l last build ms, lb last build time, ls last event time.
		return array( 'h' => 0, 'm' => 0, 'b' => 0, 't' => 0, 'x' => 0, 'l' => 0, 'lb' => 0, 'ls' => 0 );
	}

	/** The saved summary: key => row. */
	public static function load() {
		$file = self::data_file();
		if ( ! is_file( $file ) ) {
			return array();
		}
		$raw = (string) @file_get_contents( $file );
		if ( 0 === strpos( $raw, self::HEADER ) ) {
			$raw = substr( $raw, strlen( self::HEADER ) );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $key => $row ) {
			if ( is_array( $row ) ) {
				$out[ (string) $key ] = array_map( 'intval', array_merge( self::blank_row(), array_intersect_key( $row, self::blank_row() ) ) );
			}
		}
		return $out;
	}

	private static function save( array $data ) {
		$file = self::data_file();
		$tmp  = $file . '.' . wp_generate_password( 8, false ) . '.tmp';
		if ( false === @file_put_contents( $tmp, self::HEADER . json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), LOCK_EX ) ) {
			return false;
		}
		if ( ! @rename( $tmp, $file ) ) {
			@unlink( $tmp );
			return false;
		}
		return true;
	}

	/** Apply the lines of one event file to $data. Returns the number of events used. */
	private static function apply_file( $path, array &$data ) {
		$used = 0;
		$fh   = @fopen( $path, 'r' );
		if ( ! $fh ) {
			return 0;
		}
		while ( false !== ( $line = fgets( $fh ) ) ) {
			$parts = explode( "\t", rtrim( $line, "\r\n" ), 4 );
			if ( 4 !== count( $parts ) || ! in_array( $parts[1], array( 'h', 'm', 'b' ), true ) || '' === $parts[3] ) {
				continue; // The header line, or a damaged line.
			}
			list( $time, $type, $ms, $key ) = $parts;
			$time = (int) $time;
			$ms   = max( 0, (int) $ms );
			if ( ! isset( $data[ $key ] ) ) {
				$data[ $key ] = self::blank_row();
			}
			$row = &$data[ $key ];
			if ( 'h' === $type ) {
				$row['h']++;
			} else {
				if ( 'm' === $type ) {
					$row['m']++;
				}
				$row['b']++;
				$row['t'] += $ms;
				$row['x']  = max( $row['x'], $ms );
				if ( $time >= $row['lb'] ) {
					$row['l']  = $ms;
					$row['lb'] = $time;
				}
			}
			$row['ls'] = max( $row['ls'], $time );
			unset( $row );
			$used++;
		}
		fclose( $fh );
		return $used;
	}

	/** Keep the busiest URLs when there are more than the cap. */
	private static function trim( array $data ) {
		$max = max( 50, (int) apply_filters( 'slc_url_stats_max', self::MAX_URLS ) );
		if ( count( $data ) <= $max ) {
			return $data;
		}
		$keys = array_keys( $data );
		usort(
			$keys,
			function ( $a, $b ) use ( $data ) {
				$x = $data[ $a ]['h'] + $data[ $a ]['m'] + $data[ $a ]['b'];
				$y = $data[ $b ]['h'] + $data[ $b ]['m'] + $data[ $b ]['b'];
				return $x === $y ? $data[ $a ]['ls'] <=> $data[ $b ]['ls'] : $x <=> $y;
			}
		);
		foreach ( array_slice( $keys, 0, count( $keys ) - $max ) as $drop ) {
			unset( $data[ $drop ] );
		}
		return $data;
	}

	/**
	 * Merge the event log into the summary. One request does it at a time (the others return 0 at
	 * once). Returns the number of events folded in.
	 */
	public static function fold() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$log = self::log_file();
		if ( ! is_file( $log ) && ! glob( $dir . '/events-*.php' ) ) {
			return 0;
		}
		$lock = @fopen( $dir . '/fold.lock', 'c' );
		if ( ! $lock ) {
			return 0;
		}
		if ( ! @flock( $lock, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock );
			return 0;
		}
		$used = 0;
		try {
			if ( is_file( $log ) ) {
				// New events go to a fresh events.php while this batch is read.
				@rename( $log, $dir . '/events-' . time() . '-' . wp_generate_password( 6, false ) . '.php' );
			}
			$files = (array) glob( $dir . '/events-*.php' );
			$data  = self::load();
			foreach ( $files as $file ) {
				$used += self::apply_file( $file, $data );
			}
			if ( $files && self::save( self::trim( $data ) ) ) {
				foreach ( $files as $file ) {
					@unlink( $file );
				}
			}
		} finally {
			@flock( $lock, LOCK_UN );
			fclose( $lock );
		}
		return $used;
	}

	/* ------------------------------------------------------------------
	 * Reading
	 * ------------------------------------------------------------------ */

	public static function sorts() {
		return array(
			'misses'  => 'Most misses',
			'hits'    => 'Most PHP hits',
			'rate'    => 'Lowest hit rate',
			'avg'     => 'Slowest on average',
			'slowest' => 'Slowest build',
			'recent'  => 'Most recent',
		);
	}

	/** Rows for the Overview and WP-CLI: array of url, hits, misses, rate (null when unknown), builds, avg, slowest, last, last_build_at, last_seen. */
	public static function rows( $sort = 'misses', $limit = 25 ) {
		self::fold();
		$rows = array();
		foreach ( self::load() as $url => $r ) {
			$requests = $r['h'] + $r['m'];
			$rows[]   = array(
				'url'           => $url,
				'hits'          => $r['h'],
				'misses'        => $r['m'],
				'rate'          => $requests > 0 ? $r['h'] / $requests : null,
				'builds'        => $r['b'],
				'avg'           => $r['b'] > 0 ? (int) round( $r['t'] / $r['b'] ) : 0,
				'slowest'       => $r['x'],
				'last'          => $r['l'],
				'last_build_at' => $r['lb'],
				'last_seen'     => $r['ls'],
			);
		}
		$sort = isset( self::sorts()[ $sort ] ) ? $sort : 'misses';
		usort(
			$rows,
			function ( $a, $b ) use ( $sort ) {
				switch ( $sort ) {
					case 'hits':
						$c = $b['hits'] <=> $a['hits'];
						break;
					case 'rate':
						// URLs with no request yet go last; the lowest rate comes first.
						$c = ( null === $a['rate'] ? 2 : $a['rate'] ) <=> ( null === $b['rate'] ? 2 : $b['rate'] );
						break;
					case 'avg':
						$c = $b['avg'] <=> $a['avg'];
						break;
					case 'slowest':
						$c = $b['slowest'] <=> $a['slowest'];
						break;
					case 'recent':
						$c = $b['last_seen'] <=> $a['last_seen'];
						break;
					default:
						$c = $b['misses'] <=> $a['misses'];
				}
				return 0 !== $c ? $c : strcmp( $a['url'], $b['url'] );
			}
		);
		return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
	}

	/**
	 * Plain-English pointers for one row of rows(): at most three, most important first. Each one is
	 * array( level, text ) with level 'bad', 'warn', 'info' or 'ok' (the dots used by the Overview checks).
	 * Only figures that are already kept are used, plus one file check for critical CSS, so visitor requests
	 * are not touched.
	 */
	public static function hints( array $r ) {
		$out    = array();
		$avg    = isset( $r['avg'] ) ? (int) $r['avg'] : 0;
		$slow   = isset( $r['slowest'] ) ? (int) $r['slowest'] : 0;
		$builds = isset( $r['builds'] ) ? (int) $r['builds'] : 0;
		$waited = isset( $r['misses'] ) ? (int) $r['misses'] : 0;

		// How long a build takes, and how many visitors had to sit through it.
		if ( $builds >= 1 && $avg >= 1000 ) {
			$text = $avg >= 3000
				/* translators: %s: a time such as 3.4 s */
				? sprintf( __( 'Slow to build: about %s on average. A slow plugin, a heavy database query or an outside service is the usual cause.', 'speedlane-cache' ), self::format_ms( $avg ) )
				/* translators: %s: a time such as 1.8 s */
				: sprintf( __( 'Takes about %s to build.', 'speedlane-cache' ), self::format_ms( $avg ) );
			if ( $waited >= 1 ) {
				/* translators: %d: number of visitors */
				$text .= ' ' . sprintf( _n( '%d visitor waited for it.', '%d visitors waited for it.', $waited, 'speedlane-cache' ), $waited );
			}
			$out[] = array( $avg >= 3000 ? 'bad' : 'warn', $text );
		}

		// One build far slower than the rest.
		if ( $builds >= 3 && $slow >= 2000 && $slow >= 2 * max( 1, $avg ) ) {
			/* translators: %s: a time such as 6.4 s */
			$out[] = array( 'warn', sprintf( __( 'One build took %s, far slower than usual. The server being busy, or an outside service answering slowly at that moment, is the likely cause.', 'speedlane-cache' ), self::format_ms( $slow ) ) );
		}

		// Fast to build, but many visitors still met a page that was not saved.
		if ( $waited >= 20 && $avg < 1000 ) {
			/* translators: %d: number of visitors */
			$out[] = array( 'info', sprintf( __( '%d visitors met this page before it was saved. It may be cleared often, or missing from the preload.', 'speedlane-cache' ), $waited ) );
		}

		// Critical CSS is on, but this page has none of its own.
		if ( SLC_Settings::get( 'critical_css' ) && isset( $r['url'] ) && ! SLC_Critical::exists_for_stats_key( $r['url'] ) ) {
			$out[] = '' !== trim( (string) SLC_Settings::get( 'critical_fallback' ) )
				? array( 'info', __( 'No critical CSS generated for this page; your fallback CSS is used instead.', 'speedlane-cache' ) )
				: array( 'warn', __( 'No critical CSS generated for this page, so the browser waits for the full style files before it shows anything. Make it in the Critical CSS tab.', 'speedlane-cache' ) );
		}

		// Nothing wrong: say so, instead of leaving the line empty.
		$problem = false;
		foreach ( $out as $h ) {
			if ( 'bad' === $h[0] || 'warn' === $h[0] ) {
				$problem = true;
			}
		}
		if ( ! $problem && $builds >= 1 && $avg > 0 ) {
			/* translators: %s: a time such as 420 ms */
			$text = sprintf( __( 'Builds quickly (about %s).', 'speedlane-cache' ), self::format_ms( $avg ) );
			if ( 0 === $waited ) {
				$text .= ' ' . __( 'No visitor has had to wait for it.', 'speedlane-cache' );
			}
			$out[] = array( 'ok', $text );
		}

		$rank = array( 'bad' => 0, 'warn' => 1, 'info' => 2, 'ok' => 3 );
		usort(
			$out,
			function ( $a, $b ) use ( $rank ) {
				return $rank[ $a[0] ] <=> $rank[ $b[0] ];
			}
		);
		return array_slice( $out, 0, 3 );
	}

	/** Totals over every tracked URL. */
	public static function totals() {
		self::fold();
		$t = array( 'urls' => 0, 'hits' => 0, 'misses' => 0, 'builds' => 0, 'ms' => 0 );
		foreach ( self::load() as $r ) {
			$t['urls']++;
			$t['hits']   += $r['h'];
			$t['misses'] += $r['m'];
			$t['builds'] += $r['b'];
			$t['ms']     += $r['t'];
		}
		$t['avg'] = $t['builds'] > 0 ? (int) round( $t['ms'] / $t['builds'] ) : 0;
		return $t;
	}

	/** Forget every figure. */
	public static function reset() {
		$dir = self::dir();
		foreach ( array_merge( (array) glob( $dir . '/events*.php' ), (array) glob( $dir . '/urls.php*' ) ) as $f ) {
			@unlink( $f );
		}
	}

	/** The saved statistics row for an absolute URL (no query string), or null when nothing was recorded for it. */
	public static function row_for_url( $url ) {
		$p = wp_parse_url( $url );
		if ( empty( $p['host'] ) ) {
			return null;
		}
		$host = strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$path = SLC_Cache::normalize_path( isset( $p['path'] ) ? $p['path'] : '/' );
		if ( false === $path ) {
			return null;
		}
		$all = self::load();
		return isset( $all[ $host . $path ] ) ? $all[ $host . $path ] : null;
	}

	/** 420 ms, 1.3 s */
	public static function format_ms( $ms ) {
		$ms = (int) $ms;
		if ( $ms <= 0 ) {
			return '-';
		}
		return $ms < 1000 ? $ms . ' ms' : rtrim( rtrim( number_format( $ms / 1000, 2, '.', '' ), '0' ), '.' ) . ' s';
	}
}
