<?php
defined( 'ABSPATH' ) || exit;

/**
 * Test tab, Page cache: saving, serving, expiry, variations and object cache. Used by SLC_Tests.
 */
trait SLC_Tests_Cache {

	private static function folder() {
		if ( ! wp_mkdir_p( SLC_CACHE_DIR ) ) {
			return array( 'fail', 'Could not create ' . SLC_CACHE_DIR );
		}
		$file  = SLC_CACHE_DIR . '/test-' . wp_rand( 1000, 999999 ) . '.tmp';
		$value = 'ok-' . wp_rand( 1000, 999999 );
		$wrote = false !== @file_put_contents( $file, $value ); // phpcs:ignore
		$read  = $wrote ? (string) @file_get_contents( $file ) : ''; // phpcs:ignore
		$gone  = $wrote ? @unlink( $file ) : false; // phpcs:ignore
		$proof = array(
			'Folder: ' . SLC_CACHE_DIR,
			'Wrote a test file: ' . ( $wrote ? 'yes' : 'no' ),
			'Read it back: ' . ( $read === $value ? 'same content' : 'did not match' ),
			'Removed it again: ' . ( $gone ? 'yes' : 'no' ),
		);
		return $wrote && $read === $value && $gone ? array( 'pass', 'Files can be written, read and removed.', $proof ) : array( 'fail', 'Cannot write to ' . SLC_CACHE_DIR, $proof );
	}

	private static function page_cache() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		$t      = SLC_Debug::run_test();
		$second = isset( $t['requests'][1] ) ? $t['requests'][1] : array();
		$header = isset( $second['x-speedlane-cache'] ) ? (string) $second['x-speedlane-cache'] : '';
		$proof  = array( 'Address tested: ' . $t['url'] );
		foreach ( $t['requests'] as $r ) {
			if ( isset( $r['error'] ) ) {
				$proof[] = 'Request ' . $r['request'] . ': failed (' . $r['error'] . ')';
				continue;
			}
			$proof[] = 'Request ' . $r['request'] . ': HTTP ' . $r['status'] . ', X-Speedlane-Cache: ' . ( '' !== $r['x-speedlane-cache'] ? $r['x-speedlane-cache'] : '(none)' ) . ', ' . $r['ms'] . ' ms, ' . size_format( (int) $r['bytes'] ) . ', cache stamp in the page: ' . ( $r['has cache stamp'] ? 'yes' : 'no' );
		}
		if ( 0 !== stripos( $header, 'HIT' ) ) {
			return array( 'fail', $t['verdict'], $proof );
		}
		return array( false === stripos( $header, 'php' ) ? 'pass' : 'warn', $t['verdict'], $proof );
	}

	private static function stale() {
		if ( ! SLC_Settings::get( 'cache_swr' ) ) {
			return array( 'skip', 'Serve expired pages while refreshing is off.' );
		}
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		if ( ! SLC_Cache::swr_enabled() ) {
			return array( 'skip', 'The option is on, but pages never expire (lifespan 0 and no lifespan rules), so nothing becomes stale.' );
		}
		$home = self::home(); // Also saves a copy of the home page when there is none.
		if ( isset( $home['error'] ) ) {
			return array( 'warn', $home['error'] );
		}
		$url  = home_url( '/' );
		$file = SLC_Cache::file_for_url( $url );
		if ( ! $file || ! is_file( $file ) ) {
			return array( 'warn', 'No saved copy of the home page was found, so there is nothing to make stale. The home page may be on the never-cache list.' );
		}
		$life = (int) SLC_Cache::lifespan_seconds( $file );
		if ( $life <= 0 ) {
			return array( 'skip', 'The home page never expires (its lifespan is 0), so it can never be stale.' );
		}
		$orig  = (int) filemtime( $file );
		$aged  = time() - $life - 60;
		$proof = array( 'Address tested: ' . $url, 'Lifespan of this page: ' . round( $life / 60 ) . ' minutes; stale window: ' . round( SLC_Cache::swr_window_seconds() / 3600, 1 ) . ' hours' );
		if ( ! @touch( $file, $aged ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return array( 'warn', 'The file time of the saved copy could not be changed, so it cannot be made to look expired.', $proof );
		}
		clearstatcache( true, $file );
		try {
			$proof[] = 'Set the saved copy back to 1 minute past its lifespan.';
			if ( ! SLC_Cache::swr_usable( $file ) ) {
				return array( 'fail', 'The copy is past its lifespan but is not treated as usable while stale, so visitors would get a cold build.', $proof );
			}
			SLC_Cache::forget_refresh_lock( $file );
			$t0 = time();
			$r  = self::ask( $url );
			if ( isset( $r['error'] ) ) {
				return array( 'warn', 'The site could not request itself: ' . $r['error'], $proof );
			}
			$proof[] = 'Visit 1 (expired copy): HTTP ' . $r['code'] . ', X-Speedlane-Cache: ' . ( '' !== $r['cache'] ? $r['cache'] : '(none)' );
			$stale   = 0 === stripos( $r['cache'], 'STALE' );
			$hit     = 0 === stripos( $r['cache'], 'HIT' );
			if ( $hit && false !== stripos( $r['cache'], 'php' ) ) {
				return array( 'fail', 'The expired copy was handed out as a fresh page (HIT by PHP), so the lifespan is not being applied.', $proof );
			}
			if ( ! $stale && ! $hit ) {
				return array( 'fail', 'The expired copy was not handed out (answer: ' . ( '' !== $r['cache'] ? $r['cache'] : 'no cache header' ) . '). A visitor would wait for a cold build.', $proof );
			}

			// The rebuild: started by PHP after a STALE visit, or run here when the web server answered without PHP.
			$refreshed = false;
			$took      = 0;
			$start     = microtime( true );
			if ( $stale ) {
				for ( $i = 0; $i < 20; $i++ ) {
					clearstatcache( true, $file );
					if ( is_file( $file ) && (int) filemtime( $file ) >= $t0 ) {
						$refreshed = true;
						break;
					}
					usleep( 500000 );
				}
			} else {
				$refreshed = SLC_Cache::refresh_file( $file );
			}
			$took    = (int) round( microtime( true ) - $start );
			$proof[] = $stale
				? 'Waited for PHP to rebuild the page after the answer: ' . ( $refreshed ? 'a newer file appeared after about ' . $took . ' s' : 'no newer file within 10 s' )
				: 'The web server answered without PHP, so no rebuild started by itself. Ran the same rebuild step directly: ' . ( $refreshed ? 'a newer file was written (' . $took . ' s)' : 'it could not rebuild the page' );
			if ( ! $refreshed ) {
				return array( 'fail', $stale ? 'The expired copy was served as STALE but was not rebuilt within 10 seconds. The background request to the site itself may be blocked (see the Page cache test) or PHP may stop after the answer.' : 'The expired copy was handed out, but the rebuild could not replace it. Turn on debug logging and look at the lines marked refresh.', $proof );
			}

			// The next visitor gets the new copy.
			SLC_Cache::forget_refresh_lock( $file );
			$r2      = self::ask( $url );
			$proof[] = 'Visit 2 (after the rebuild): ' . ( isset( $r2['error'] ) ? 'failed (' . $r2['error'] . ')' : 'HTTP ' . $r2['code'] . ', X-Speedlane-Cache: ' . ( '' !== $r2['cache'] ? $r2['cache'] : '(none)' ) );
			if ( isset( $r2['error'] ) ) {
				return array( 'warn', 'The page was rebuilt, but the check afterwards failed: ' . $r2['error'], $proof );
			}
			if ( 0 !== stripos( $r2['cache'], 'HIT' ) ) {
				return array( 'fail', 'The page was rebuilt, but the next visit did not get a HIT (answer: ' . ( '' !== $r2['cache'] ? $r2['cache'] : 'no cache header' ) . ').', $proof );
			}
			return $stale
				? array( 'pass', 'The expired page was served as STALE, rebuilt in the background (about ' . $took . ' s), and the next visit got a fresh HIT.', $proof )
				: array( 'pass', 'The expired page was still handed out as a saved copy (a HIT from the web server, which has no STALE label), it was rebuilt, and the next visit got a fresh HIT.', $proof );
		} finally {
			clearstatcache( true, $file );
			if ( is_file( $file ) && (int) filemtime( $file ) === $aged ) {
				@touch( $file, $orig ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- not rebuilt: give the copy its own time back.
			}
		}
	}

	private static function compression() {
		if ( ! SLC_Settings::get( 'gzip' ) && ! SLC_Settings::get( 'precompress' ) ) {
			return array( 'skip', 'Compression is off.' );
		}
		$home = self::home();
		if ( isset( $home['error'] ) ) {
			return array( 'fail', $home['error'] );
		}
		$proof = array( 'Address tested: ' . $home['url'], 'Sent: Accept-Encoding: gzip', 'Answer header Content-Encoding: ' . ( '' !== $home['encoding'] ? $home['encoding'] : '(none)' ) );
		return '' !== $home['encoding']
			? array( 'pass', 'The home page is sent compressed (' . $home['encoding'] . ').', $proof )
			: array( 'warn', 'No compression header seen on this request. A proxy in front of the site may remove it; check in the browser\'s Network tab.', $proof );
	}

	private static function browser() {
		if ( ! SLC_Settings::get( 'browser_cache' ) ) {
			return array( 'skip', 'Browser caching is off.' );
		}
		$res = self::fetch( plugins_url( 'assets/slc-images.js', SLC_FILE ) );
		if ( is_wp_error( $res ) ) {
			return array( 'fail', $res->get_error_message() );
		}
		$cc    = (string) wp_remote_retrieve_header( $res, 'cache-control' );
		$exp   = (string) wp_remote_retrieve_header( $res, 'expires' );
		$proof = array(
			'File tested: ' . plugins_url( 'assets/slc-images.js', SLC_FILE ),
			'Cache-Control: ' . ( $cc ? $cc : '(none)' ),
			'Expires: ' . ( $exp ? $exp : '(none)' ),
		);
		if ( preg_match( '/max-age=(\d+)/', $cc, $m ) ? (int) $m[1] >= DAY_IN_SECONDS : ( $exp && strtotime( $exp ) > time() + DAY_IN_SECONDS ) ) {
			return array( 'pass', 'Static files are kept by the browser (' . ( $cc ? $cc : 'Expires: ' . $exp ) . ').', $proof );
		}
		return array( 'fail', 'A static file came without a long cache time. Rewrite the .htaccess rules, or add the Nginx rules.', $proof );
	}

	private static function size_cap() {
		if ( SLC_Cache::cap_bytes() <= 0 ) {
			return array( 'skip', 'No size limit is set.' );
		}
		$dir   = SLC_CACHE_DIR . '/selftest-cap-' . wp_generate_password( 8, false );
		$files = array();
		$ready = true;
		for ( $i = 1; $i <= 4; $i++ ) {
			$files[ $i ] = $dir . '/p' . $i . '/index.html';
			$ready       = $ready && wp_mkdir_p( dirname( $files[ $i ] ) )
				&& false !== file_put_contents( $files[ $i ], str_repeat( 'a', 102400 ) )
				&& touch( $files[ $i ], time() - ( 5 - $i ) * 3600 ); // p1 is the oldest.
		}
		$deleted = 0;
		$left    = array();
		if ( $ready ) {
			list( $deleted ) = SLC_Cache::enforce_size_cap( $dir, 307200 );
			clearstatcache();
			foreach ( $files as $i => $file ) {
				if ( is_file( $file ) ) {
					$left[] = 'p' . $i;
				}
			}
		}
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				SLC_Cache::fs_unlink( $file );
			}
			if ( is_dir( dirname( $file ) ) ) {
				rmdir( dirname( $file ) );
			}
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir );
		}
		if ( ! $ready ) {
			return array( 'fail', 'The sample files could not be written to the cache folder.' );
		}
		$proof = array( '4 sample pages of 100 KB (p1 oldest), limit 300 KB.', 'Deleted: ' . $deleted . '. Remaining: ' . implode( ', ', $left ) . '.' );
		return ( 2 === $deleted && array( 'p3', 'p4' ) === $left )
			? array( 'pass', 'Over the limit, the 2 oldest pages were deleted and the 2 newest kept.', $proof )
			: array( 'fail', 'The clean-up did not delete exactly the 2 oldest sample pages.', $proof );
	}

	private static function woo() {
		if ( ! SLC_Woo::active() || ! function_exists( 'wc_get_page_permalink' ) ) {
			return array( 'skip', 'WooCommerce is not active.' );
		}
		$cached = array();
		$failed = array();
		$proof  = array();
		foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
			$url = wc_get_page_permalink( $page );
			if ( ! $url || untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
				continue; // Page not set up.
			}
			self::fetch( $url );
			$res = self::fetch( $url );
			if ( is_wp_error( $res ) ) {
				$failed[] = $page;
				$proof[]  = $page . ' (' . $url . '): request failed';
				continue;
			}
			$stamp   = (string) wp_remote_retrieve_header( $res, 'x-speedlane-cache' );
			$proof[] = $page . ' (' . $url . '): asked twice, HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . ', X-Speedlane-Cache: ' . ( '' !== $stamp ? $stamp : '(none, not cached)' );
			if ( 0 === stripos( $stamp, 'HIT' ) ) {
				$cached[] = $page;
			}
		}
		if ( $cached ) {
			return array( 'fail', 'These pages are being cached and must not be: ' . implode( ', ', $cached ), $proof );
		}
		return $failed ? array( 'warn', 'Could not request: ' . implode( ', ', $failed ), $proof ) : array( 'pass', 'Cart, checkout and account pages are not served from the cache.', $proof );
	}

	/** One request to the home page, reduced to what the bypass test needs. $cookie is a full "name=value" string or ''. */
	private static function ask( $url, $cookie = '' ) {
		$res = SLC_Cache::http_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'user-agent'  => 'SpeedlaneDebug/1.0 (WordPress)',
				'headers'     => '' !== $cookie ? array( 'Cookie' => $cookie ) : array(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 'error' => $res->get_error_message() );
		}
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $res ),
			'cache' => implode( ', ', array_filter( (array) wp_remote_retrieve_header( $res, 'x-speedlane-cache' ), 'strlen' ) ),
		);
	}

	private static function login_bypass() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		$url    = home_url( '/' );
		$name   = defined( 'LOGGED_IN_COOKIE' ) ? LOGGED_IN_COOKIE : 'wordpress_logged_in_' . md5( site_url() );
		$cookie = $name . '=' . rawurlencode( 'slc-test|' . ( time() + DAY_IN_SECONDS ) . '|fake|fake' );
		$label  = function ( $r ) {
			return isset( $r['error'] ) ? 'failed (' . $r['error'] . ')' : 'HTTP ' . $r['code'] . ', X-Speedlane-Cache: ' . ( '' !== $r['cache'] ? $r['cache'] : '(none, not served from the cache)' );
		};

		// 1. A normal visitor: there must be a saved copy to bypass.
		self::ask( $url );
		$plain = self::ask( $url );
		$proof = array( 'Address tested: ' . $url, 'No cookie, 2nd request: ' . $label( $plain ) );
		if ( isset( $plain['error'] ) ) {
			return array( 'warn', 'The site could not request itself: ' . $plain['error'], $proof );
		}
		if ( 0 !== stripos( $plain['cache'], 'HIT' ) ) {
			return array( 'warn', 'A visitor without a cookie does not get a saved copy either, so there is nothing a login cookie could bypass. Run the Page cache test and fix that first.', $proof );
		}

		// 2. The same page with a fake login cookie, twice.
		$proof[] = 'Fake cookie sent: ' . $name . '=(made-up value)';
		$hits    = array();
		$failed  = '';
		foreach ( array( 1, 2 ) as $n ) {
			$r       = self::ask( $url, $cookie );
			$proof[] = 'With the login cookie, request ' . $n . ': ' . $label( $r );
			if ( isset( $r['error'] ) ) {
				$failed = $r['error'];
			} elseif ( 0 === stripos( $r['cache'], 'HIT' ) ) {
				$hits[] = $n;
			}
		}
		if ( $hits ) {
			return array( 'fail', 'A request with a login cookie was served from the cache (request ' . implode( ' and ', $hits ) . '). A logged-in person could be shown a page saved for someone else.', $proof );
		}
		if ( '' !== $failed ) {
			return array( 'warn', 'The request with the login cookie failed: ' . $failed, $proof );
		}
		return array( 'pass', 'With a login cookie the page was never served from the cache, while a visitor without one got a HIT.', $proof );
	}

	/* ------------------------------------------------------------------
	 * Cache variations: the phone copy, member copies and URL parameters
	 * ------------------------------------------------------------------ */

	/**
	 * One request, reduced to what the variation test needs: answer code, X-Speedlane-Cache, Vary and a
	 * fingerprint of the page. $agent is a browser name and $cookie a full "name=value" string (both optional).
	 * The page is asked for without compression, so its fingerprint can be compared with the saved file.
	 */
	private static function probe( $url, $agent = '', $cookie = '' ) {
		$headers = array( 'Accept-Encoding' => 'identity' );
		if ( '' !== $cookie ) {
			$headers['Cookie'] = $cookie;
		}
		$res = SLC_Cache::http_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'user-agent'  => '' !== $agent ? $agent : 'SpeedlaneDebug/1.0 (WordPress)',
				'headers'     => $headers,
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 'error' => $res->get_error_message() );
		}
		$body = (string) wp_remote_retrieve_body( $res );
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $res ),
			'cache' => implode( ', ', array_filter( (array) wp_remote_retrieve_header( $res, 'x-speedlane-cache' ), 'strlen' ) ),
			'vary'  => implode( ', ', array_filter( (array) wp_remote_retrieve_header( $res, 'vary' ), 'strlen' ) ),
			'hash'  => md5( $body ),
			'bytes' => strlen( $body ),
		);
	}

	private static function probe_label( $r ) {
		if ( isset( $r['error'] ) ) {
			return 'failed (' . $r['error'] . ')';
		}
		return 'HTTP ' . $r['code'] . ', X-Speedlane-Cache: ' . ( '' !== $r['cache'] ? $r['cache'] : '(none, not served from the cache)' );
	}

	private static function probe_hit( $r ) {
		return ! isset( $r['error'] ) && 0 === stripos( $r['cache'], 'HIT' );
	}

	/** File names of the saved copies of one page (index.html, index.mobile.html, index.q-lang~fr.html ...), sorted. */
	private static function copies( $dir ) {
		clearstatcache();
		$found = glob( $dir . '/index*.html' );
		$names = array();
		foreach ( is_array( $found ) ? $found : array() as $f ) {
			$names[] = basename( $f );
		}
		sort( $names );
		return $names;
	}

	private static function variations() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		$url  = home_url( '/' );
		$file = SLC_Cache::file_for_url( $url );
		if ( ! $file ) {
			return array( 'warn', 'The home page address cannot be turned into a cache file name, so its saved copies cannot be looked at.' );
		}
		$dir = dirname( $file );

		// The ordinary copy: everything below is compared with it.
		self::probe( $url );
		$plain = self::probe( $url );
		$proof = array( 'Address tested: ' . $url, 'Ordinary visitor (no cookie, no parameter), 2nd request: ' . self::probe_label( $plain ) );
		if ( ! self::probe_hit( $plain ) ) {
			return array( 'warn', 'An ordinary visit does not get a saved copy, so there is nothing to compare the variations with. Run the Page cache test and fix that first.', $proof );
		}

		$parts = array(
			'Phone copy'     => self::variation_phone( $url, $file, $proof ),
			'Member copies'  => self::variation_members( $url, $dir, $proof ),
			'URL parameters' => self::variation_params( $url, $dir, $plain, $proof ),
		);
		$rank  = array( 'skip' => 0, 'pass' => 1, 'warn' => 2, 'fail' => 3 );
		$worst = 'skip';
		$texts = array();
		foreach ( $parts as $name => $r ) {
			$texts[] = $name . ': ' . ucfirst( $r[1] );
			if ( $rank[ $r[0] ] > $rank[ $worst ] ) {
				$worst = $r[0];
			}
		}
		return array( $worst, implode( ' ', $texts ), $proof );
	}

	/** Part 1: a phone and a computer each get their own saved copy. array( state, text ). */
	private static function variation_phone( $url, $desk_file, array &$proof ) {
		if ( ! SLC_Cache::mobile_enabled() ) {
			return array( 'skip', 'not tested, because "Keep a separate saved copy for phones" is off.' );
		}
		$words    = SLC_Cache::mobile_patterns();
		$phone    = 'SpeedlaneDebug/1.0 (' . ( $words ? $words[0] : 'Mobile' ) . ')';
		$computer = 'Mozilla/5.0 (X11; Linux x86_64) SpeedlaneDebug/1.0';
		foreach ( $words as $w ) {
			if ( false !== stripos( $computer, $w ) ) {
				return array( 'warn', 'the computer browser name used by the test contains "' . $w . '", which is on your phone list, so the two cannot be told apart. Test by hand with a real phone.' );
			}
		}
		$mob_file = SLC_Cache::file_for_url( $url, false, true );
		self::probe( $url, $computer );
		$c = self::probe( $url, $computer );
		self::probe( $url, $phone );
		$m = self::probe( $url, $phone );
		$proof[] = 'Phone: computer browser name, 2nd request: ' . self::probe_label( $c );
		$proof[] = 'Phone: phone browser name (' . ( $words ? $words[0] : 'Mobile' ) . '), 2nd request: ' . self::probe_label( $m );
		if ( isset( $c['error'] ) || isset( $m['error'] ) ) {
			return array( 'warn', 'a request failed, so the two copies could not be compared.' );
		}
		if ( ! self::probe_hit( $c ) ) {
			return array( 'warn', 'the computer visit did not get a saved copy, so nothing could be compared. Run the Page cache test.' );
		}
		if ( ! self::probe_hit( $m ) ) {
			return array( 'fail', 'a phone visit was not served from the cache (' . ( '' !== $m['cache'] ? $m['cache'] : 'no cache header' ) . '). Phones would wait for a full page build every time.' );
		}
		clearstatcache();
		$have_mob = $mob_file && is_file( $mob_file );
		$proof[]  = 'Phone: saved files next to each other: ' . basename( $desk_file ) . ' ' . ( is_file( $desk_file ) ? '(there)' : '(missing)' ) . ', ' . ( $mob_file ? basename( $mob_file ) : 'index.mobile.html' ) . ' ' . ( $have_mob ? '(there)' : '(missing)' );
		if ( ! $have_mob ) {
			return array( 'fail', 'the phone visit got a HIT, but there is no separate phone file. The phone was handed the computer copy, so it can show the wrong layout.' );
		}
		$same = false;
		if ( is_file( $desk_file ) ) {
			$dh   = md5_file( $desk_file );
			$mh   = md5_file( $mob_file );
			$same = $dh === $mh;
			if ( $same ) {
				$proof[] = 'Phone: the two saved files are identical on this site, so their content cannot tell them apart; the separate files are the proof.';
			} else {
				$proof[] = 'Phone: the phone answer is ' . ( $m['hash'] === $mh ? 'the phone file' : ( $m['hash'] === $dh ? 'the COMPUTER file' : 'neither saved file byte for byte' ) ) . '; the computer answer is ' . ( $c['hash'] === $dh ? 'the computer file' : ( $c['hash'] === $mh ? 'the PHONE file' : 'neither saved file byte for byte' ) ) . '.';
				if ( $m['hash'] === $dh ) {
					return array( 'fail', 'the phone was handed the computer copy although a different phone copy exists.' );
				}
				if ( $c['hash'] === $mh ) {
					return array( 'fail', 'a computer was handed the phone copy.' );
				}
			}
		}
		if ( false === stripos( $m['vary'], 'user-agent' ) ) {
			return array( 'warn', 'phones and computers get their own copies, but the answer has no "Vary: User-Agent" header, so a CDN or proxy in front of the site could hand one copy to the other kind of visitor.' );
		}
		return array( 'pass', 'a phone and a computer each got a saved copy (HIT) from their own file' . ( $same ? ' (the two files are identical on this site)' : '' ) . '.' );
	}

	/** Part 2: a logged-in member gets the role copy, and a visitor never does. array( state, text ). */
	private static function variation_members( $url, $dir, array &$proof ) {
		$roles = SLC_Cache::role_rules();
		if ( ! $roles ) {
			return array( 'skip', 'not tested, because no role is listed under "Also save pages for logged-in members".' );
		}
		if ( ! class_exists( 'WP_Session_Tokens' ) || ! function_exists( 'wp_generate_auth_cookie' ) ) {
			return array( 'warn', 'WordPress login functions are not available here, so a member visit could not be made.' );
		}
		$user = null;
		foreach ( get_users( array( 'role__in' => $roles, 'number' => 25, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $u ) {
			if ( ! empty( $u->roles ) && ! array_diff( (array) $u->roles, $roles ) ) {
				$user = $u;
				break;
			}
		}
		if ( ! $user ) {
			return array( 'warn', 'no member account has only the listed role(s) (' . implode( ', ', $roles ) . '), so a real member visit could not be made. Create a test member and run this test again.' );
		}
		$role    = (string) reset( $user->roles );
		$before  = self::copies( $dir );
		$manager = WP_Session_Tokens::get_instance( $user->ID );
		$expires = time() + HOUR_IN_SECONDS;
		$token   = $manager->create( $expires );
		try {
			$cookie = ( defined( 'LOGGED_IN_COOKIE' ) ? LOGGED_IN_COOKIE : 'wordpress_logged_in_' . md5( site_url() ) ) . '=' . rawurlencode( wp_generate_auth_cookie( $user->ID, $expires, 'logged_in', $token ) );
			$m1     = self::probe( $url, '', $cookie );
			$m2     = self::probe( $url, '', $cookie );
		} finally {
			$manager->destroy( $token ); // The one-hour session exists only for these two requests.
		}
		$guest   = self::probe( $url );
		$after   = self::copies( $dir );
		$members = array_values( array_filter( $after, function ( $n ) {
			return false !== strpos( $n, '.r-' );
		} ) );
		$proof[] = 'Members: signed in as one real member with the role "' . $role . '" (a one-hour session, removed again afterwards)';
		$proof[] = 'Members: member, request 1: ' . self::probe_label( $m1 );
		$proof[] = 'Members: member, request 2: ' . self::probe_label( $m2 );
		$proof[] = 'Members: visitor without a cookie, afterwards: ' . self::probe_label( $guest );
		$proof[] = 'Members: saved copies of the home page: ' . implode( ', ', $after ) . ( array_diff( $after, $before ) ? ' (new: ' . implode( ', ', array_diff( $after, $before ) ) . ')' : '' );
		foreach ( array( $m1, $m2 ) as $r ) {
			if ( isset( $r['error'] ) ) {
				return array( 'warn', 'the member visit failed (' . $r['error'] . ').' );
			}
		}
		if ( isset( $guest['error'] ) ) {
			return array( 'warn', 'the visit without a cookie failed (' . $guest['error'] . ').' );
		}
		foreach ( array( $m1, $m2 ) as $r ) {
			if ( self::probe_hit( $r ) && false === stripos( $r['cache'], 'role' ) ) {
				return array( 'fail', 'a signed-in member was handed an ordinary saved copy (' . $r['cache'] . ') instead of a member copy. Check the cookie rules, another cache in front of the site, or the .htaccess / Nginx rules.' );
			}
		}
		if ( false !== stripos( $guest['cache'], 'role' ) ) {
			return array( 'fail', 'a visitor without a cookie was handed a member copy (' . $guest['cache'] . '). Somebody who is not logged in could see a members-only page.' );
		}
		if ( ! ( self::probe_hit( $m2 ) && false !== stripos( $m2['cache'], 'role' ) ) ) {
			return array( 'warn', 'the member\'s page was not served from a member copy (' . ( '' !== $m2['cache'] ? $m2['cache'] : 'no cache header' ) . '). Usually the page shows something personal (name, e-mail, a security code or a value you put on the "keep out" list) and Speedlane rightly refuses to save it, or a security plugin did not accept the login. Turn on debug logging and look for lines marked skip.' );
		}
		if ( ! self::probe_hit( $guest ) ) {
			return array( 'warn', 'the member got a member copy, but the visitor afterwards did not get a HIT on the ordinary copy.' );
		}
		return array( 'pass', 'a member got a member copy (HIT, role) and the visitor without a cookie still got the ordinary copy.' );
	}

	/** Part 3: ignored parameters, listed parameters and unlisted parameters. array( state, text ). */
	private static function variation_params( $url, $dir, array $plain, array &$proof ) {
		$fails = array();
		$warns = array();
		$oks   = array();

		// 1. Ignored (tracking) parameters share the ordinary copy.
		$ignored = array();
		foreach ( SLC_Settings::lines( 'cache_ignore_params' ) as $n ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9_\-]+$/', (string) $n ) ) {
				$ignored[] = $n;
			}
		}
		if ( $ignored ) {
			$name    = in_array( 'utm_source', $ignored, true ) ? 'utm_source' : $ignored[0];
			$r       = self::probe( add_query_arg( $name, 'slc-test-' . wp_rand( 1000, 9999 ), $url ) );
			$proof[] = 'Parameters: ?' . $name . '=slc-test-... (ignored), 1st request: ' . self::probe_label( $r ) . ( self::probe_hit( $r ) ? ', same page as without the parameter: ' . ( $r['hash'] === $plain['hash'] ? 'yes' : 'no' ) : '' );
			if ( isset( $r['error'] ) ) {
				$warns[] = '?' . $name . ' could not be requested.';
			} elseif ( self::probe_hit( $r ) ) {
				$oks[] = '?' . $name . ' (ignored) was answered from the ordinary copy.';
			} else {
				$fails[] = '?' . $name . ' is on the ignore list but did not get the ordinary copy (' . ( '' !== $r['cache'] ? $r['cache'] : 'no cache header' ) . '), so every campaign link builds a page.';
			}
		} else {
			$oks[] = 'no tracking name is on the ignore list (not tested).';
		}

		// 2. Parameters that get a copy of their own.
		$rules = SLC_Cache::vary_rules();
		if ( $rules ) {
			$names  = array_keys( $rules );
			$pname  = (string) $names[0];
			$values = $rules[ $pname ];
			$made   = ! is_array( $values );
			$values = $made ? array( 'slctest1', 'slctest2' ) : array_slice( $values, 0, 2 );
			$made_files = array();
			$hashes     = array();
			$good       = 0;
			foreach ( $values as $v ) {
				$u       = add_query_arg( $pname, $v, $url );
				$f       = SLC_Cache::file_for_url( $u, true );
				$existed = $f && is_file( $f );
				self::probe( $u );
				$r = self::probe( $u );
				clearstatcache();
				$have    = $f && is_file( $f );
				$proof[] = 'Parameters: ?' . $pname . '=' . $v . ' (own copy), 2nd request: ' . self::probe_label( $r ) . ', file ' . ( $f ? basename( $f ) : '(none)' ) . ' ' . ( $have ? 'there' : 'missing' );
				if ( $made && $have && ! $existed ) {
					$made_files[] = $f;
				}
				if ( isset( $r['error'] ) ) {
					$warns[] = '?' . $pname . '=' . $v . ' could not be requested.';
				} elseif ( $r['code'] >= 300 && $r['code'] < 400 ) {
					$warns[] = '?' . $pname . '=' . $v . ' answers a redirect (HTTP ' . $r['code'] . '), which is never cached, so it could not be judged.';
				} elseif ( ! self::probe_hit( $r ) ) {
					$fails[] = '?' . $pname . '=' . $v . ' is listed but did not get a saved copy (' . ( '' !== $r['cache'] ? $r['cache'] : 'no cache header' ) . ').';
				} elseif ( ! $have ) {
					$fails[] = '?' . $pname . '=' . $v . ' got a HIT but has no file of its own, so it was answered with another copy.';
				} else {
					$good++;
					$hashes[ $v ] = $r['hash'];
				}
			}
			foreach ( $made_files as $f ) { // Only what this test made for its made-up values.
				SLC_Cache::fs_unlink( $f );
				SLC_Cache::remove_companions( $f );
			}
			if ( $made_files ) {
				$proof[] = 'Parameters: removed the ' . count( $made_files ) . ' test file(s) made for the made-up value(s) again.';
			}
			if ( $good === count( $values ) ) {
				$oks[] = '?' . $pname . ' gets a copy of its own for each value' . ( count( $hashes ) > 1 && count( array_unique( $hashes ) ) < 2 ? ' (the pages are identical on this site, so only the separate files prove it)' : '' ) . '.';
			}
		} else {
			$oks[] = 'no link option is listed under "Keep a separate saved copy for these link options", so none gets its own copy (not tested).';
		}

		// 3. A parameter that is on no list is never saved.
		$u0 = array_filter( self::copies( $dir ), function ( $n ) {
			return false !== strpos( $n, '.q-' );
		} );
		$u  = add_query_arg( 'slcvartest', '1', $url );
		$a  = self::probe( $u );
		$b  = self::probe( $u );
		$u1 = array_filter( self::copies( $dir ), function ( $n ) {
			return false !== strpos( $n, '.q-' );
		} );
		$new     = array_values( array_diff( $u1, $u0 ) );
		$proof[] = 'Parameters: ?slcvartest=1 (on no list), request 1: ' . self::probe_label( $a ) . '; request 2: ' . self::probe_label( $b ) . '; new parameter files: ' . ( $new ? implode( ', ', $new ) : 'none' );
		if ( isset( $a['error'] ) || isset( $b['error'] ) ) {
			$warns[] = 'an unlisted parameter could not be requested.';
		} elseif ( self::probe_hit( $a ) || self::probe_hit( $b ) || $new ) {
			$fails[] = 'a parameter that is on no list was saved or handed out from the cache. Anybody could fill the cache folder with made-up links.';
		} else {
			$oks[] = 'a parameter that is on no list was never saved.';
		}

		$join = function ( array $list ) {
			return implode( ' ', array_map( 'ucfirst', $list ) );
		};
		if ( $fails ) {
			return array( 'fail', $join( $fails ) );
		}
		if ( $warns ) {
			return array( 'warn', $join( array_merge( $warns, $oks ) ) );
		}
		return array( 'pass', $join( $oks ) );
	}

	/** One visitor request to the home page: X-Speedlane-Cache and Speedlane's own Server-Timing values. */
	private static function ask_timing( $url ) {
		$res = SLC_Cache::http_get( $url, array( 'timeout' => 20, 'redirection' => 0, 'user-agent' => 'SpeedlaneDebug/1.0 (WordPress)' ) );
		if ( is_wp_error( $res ) ) {
			return array( 'error' => $res->get_error_message() );
		}
		$header = implode( ', ', (array) wp_remote_retrieve_header( $res, 'server-timing' ) );
		preg_match_all( '/(?:^|,)\s*slc;desc="([^"]*)"/', $header, $m ); // Other plugins and CDNs add their own entries.
		return array(
			'code'   => (int) wp_remote_retrieve_response_code( $res ),
			'cache'  => implode( ', ', array_filter( (array) wp_remote_retrieve_header( $res, 'x-speedlane-cache' ), 'strlen' ) ),
			'timing' => $m[1],
		);
	}

	private static function server_timing() {
		if ( ! SLC_Settings::get( 'server_timing' ) ) {
			return array( 'skip', 'Server-Timing is off.' );
		}
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		$home = self::home(); // Also saves a copy of the home page when there is none.
		if ( isset( $home['error'] ) ) {
			return array( 'warn', $home['error'] );
		}
		$url  = home_url( '/' );
		$file = SLC_Cache::file_for_url( $url );
		if ( ! $file || ! is_file( $file ) ) {
			return array( 'warn', 'No saved copy of the home page was found. It may be on the never-cache list.' );
		}
		$hold = $file . '.slc-test-hold';
		if ( ! SLC_Cache::fs_rename( $file, $hold ) ) {
			return array( 'warn', 'The saved copy of the home page could not be set aside, so a MISS cannot be made.' );
		}
		try {
			$first = self::ask_timing( $url );
			clearstatcache( true, $file );
			$built = is_file( $file );
		} finally {
			clearstatcache( true, $file );
			if ( is_file( $file ) ) {
				SLC_Cache::fs_unlink( $hold ); // A new copy was written.
			} else {
				SLC_Cache::fs_rename( $hold, $file );
			}
		}
		$show  = function ( $r ) {
			return isset( $r['error'] ) ? 'failed (' . $r['error'] . ')' : 'HTTP ' . $r['code'] . ', X-Speedlane-Cache: ' . ( '' !== $r['cache'] ? $r['cache'] : '(none)' ) . ', Server-Timing slc: ' . ( $r['timing'] ? implode( ' + ', $r['timing'] ) : '(none)' );
		};
		$proof = array( 'Address tested: ' . $url, 'Visit 1 (saved copy set aside): ' . $show( $first ), 'New cache file written: ' . ( $built ? 'yes' : 'no' ) );
		if ( isset( $first['error'] ) ) {
			return array( 'warn', 'The site could not request itself: ' . $first['error'], $proof );
		}
		if ( 0 === stripos( $first['cache'], 'HIT' ) ) {
			return array( 'warn', 'The 1st visit was already a HIT: something else rebuilt the page, or another cache answered. Run the test again.', $proof );
		}
		if ( ! $first['timing'] ) {
			return array( 'fail', 'The page was built, but the answer has no Speedlane Server-Timing value. A proxy or CDN may remove the header.', $proof );
		}
		if ( ! $built ) {
			return array( 'warn', 'No new copy of the home page was saved, so there is no HIT to compare. Server-Timing says: ' . implode( ' + ', $first['timing'] ), $proof );
		}
		if ( array( 'MISS' ) !== $first['timing'] ) {
			return array( 'fail', 'The page was built and saved (a MISS), but Server-Timing says: ' . implode( ' + ', $first['timing'] ), $proof );
		}

		$second  = self::ask_timing( $url );
		$proof[] = 'Visit 2: ' . $show( $second );
		if ( isset( $second['error'] ) ) {
			return array( 'warn', 'The second request failed: ' . $second['error'], $proof );
		}
		if ( 0 !== stripos( $second['cache'], 'HIT' ) ) {
			return array( 'fail', 'The 2nd visit was not a HIT, although a copy had just been saved.', $proof );
		}
		if ( false !== stripos( $second['cache'], 'php' ) ) {
			return array( $second['cache'] ) === $second['timing']
				? array( 'pass', 'Server-Timing said MISS for the build and ' . $second['cache'] . ' for the saved copy.', $proof )
				: array( 'fail', 'The 2nd visit was ' . $second['cache'] . ', but Server-Timing says: ' . ( $second['timing'] ? implode( ' + ', $second['timing'] ) : '(nothing)' ), $proof );
		}
		// Served by the web server: PHP did not run, so any value here is left over or wrong.
		foreach ( $second['timing'] as $desc ) {
			if ( 0 !== stripos( $desc, 'HIT' ) ) {
				return array( 'fail', 'The web server served a HIT, but Server-Timing says: ' . $desc . '. A proxy or CDN may be replaying an old header.', $proof );
			}
		}
		return array( 'pass', 'The MISS matched. The HIT came straight from the web server, which adds no Server-Timing value' . ( $second['timing'] ? ' of its own (the one seen says HIT).' : ' (expected).' ), $proof );
	}

	/** Every tag and attribute count of a page that an optimisation could change. */
	private static function safe_counts( $html ) {
		$html     = (string) $html;
		$el       = SLC_ElAssets::audit( $html );
		$el_files = 0;
		if ( $el ) {
			foreach ( $el['found'] as $list ) {
				$el_files += count( $list );
			}
		}
		return array(
			'script tags'              => (int) preg_match_all( '#<script\b#i', $html ),
			'scripts with defer'       => (int) preg_match_all( '#<script\b[^>]*\sdefer\b#i', $html ),
			'scripts with async'       => (int) preg_match_all( '#<script\b[^>]*\sasync\b#i', $html ),
			'stylesheet links'         => (int) preg_match_all( '#<link\b[^>]*\brel\s*=\s*["\']?stylesheet#i', $html ),
			'preload / preconnect links' => (int) preg_match_all( '#<link\b[^>]*\brel\s*=\s*["\']?(?:preload|preconnect|dns-prefetch|prefetch|modulepreload)#i', $html ),
			'style tags'               => (int) preg_match_all( '#<style\b#i', $html ),
			'images'                   => (int) preg_match_all( '#<img\b#i', $html ),
			'iframes'                  => (int) preg_match_all( '#<iframe\b#i', $html ),
			'lazy images'              => (int) preg_match_all( '#<img\b[^>]*\sloading\s*=\s*["\']?lazy#i', $html ),
			'Elementor lib files'      => $el_files,
			'HTML comments'            => (int) preg_match_all( '#<!--(?!\s*Cached by Speedlane Cache)#', $html ),
		);
	}

	private static function safe_mode() {
		if ( ! SLC_Settings::get( 'safe_mode' ) ) {
			return array( 'skip', 'Safe mode is off.' );
		}
		$home = self::home();
		if ( isset( $home['error'] ) ) {
			return array( 'warn', $home['error'] );
		}
		$body  = $home['body'];
		$proof = array( 'Address tested: ' . $home['url'], 'Safe mode: on' );

		// 1. Marks that only Speedlane leaves.
		$marks = array(
			'a script held back by Delay JavaScript (type="slc/delay", data-slc-src)' => '#\btype\s*=\s*["\']slc/(?:delay|captcha)|\sdata-slc-src\s*=#i',
			'the delay loader script'                  => '#\bid\s*=\s*["\']slc-delay-loader["\']#i',
			'a file from the min folder (minify or combine)' => '#(?:href|src)\s*=\s*["\'][^"\']*/cache/speedlane/min/#i',
			'a file from the local fonts folder'       => '#/cache/speedlane/fonts/#i',
			'the inline critical CSS'                  => '#\bid\s*=\s*["\']slc-critical-css["\']#i',
			'a reduced stylesheet (unused CSS removal)' => '#\sdata-slc-used\s*=#i',
			'a stylesheet that loads without blocking' => '#<link\b[^>]*\bonload\s*=\s*["\']this\.onload=null;this\.media=#i',
			'the lazy background style or marks'       => '#\bid\s*=\s*["\']slc-lazy-bg["\']|\bclass\s*=\s*["\'][^"\']*\bslc-(?:lazybg|bg-on)\b#i',
			'the lazy rendering style or marks'        => '#\bid\s*=\s*["\']slc-lazy-render["\']|\bclass\s*=\s*["\'][^"\']*\bslc-cv\b#i',
			'a video facade'                           => '#\bid\s*=\s*["\']slc-facade-css["\']|\bclass\s*=\s*["\'][^"\']*\bslc-facade\b#i',
			'a map facade'                             => '#\bid\s*=\s*["\']slc-map-css["\']|\bclass\s*=\s*["\'][^"\']*\bslc-map-ov\b#i',
			'the safety-net script'                    => '#\bid\s*=\s*["\']slc-guard["\']#i',
			'Speedlane\'s speculation rules'           => '#<script\b[^>]*\btype\s*=\s*["\']speculationrules["\'][^>]*>[^<]*data-slc-noprefetch#is',
		);
		$seen = array();
		foreach ( $marks as $label => $pattern ) {
			if ( preg_match( $pattern, $body, $m ) ) {
				$seen[]  = $label;
				$proof[] = 'Found: ' . $label . ' - ' . wp_html_excerpt( trim( $m[0] ), 90, '...' );
			}
		}
		if ( SLC_Settings::get( 'cdn_enabled' ) && SLC_CDN::active() ) {
			$cdn = self::host_of( self::full_url( SLC_Settings::get( 'cdn_url' ), home_url( '/' ) ) );
			if ( '' !== $cdn && false !== stripos( $body, $cdn ) ) {
				$seen[]  = 'addresses rewritten to the CDN';
				$proof[] = 'Found: addresses of the CDN host ' . $cdn . ' in the page';
			}
		}
		$proof[] = 'Speedlane marks looked for: ' . ( count( $marks ) + 1 ) . ', found: ' . count( $seen );
		if ( $seen ) {
			return array( 'fail', 'Safe mode is on, but the home page still has ' . implode( '; ', array_slice( $seen, 0, 4 ) ) . ( count( $seen ) > 4 ? ' and ' . ( count( $seen ) - 4 ) . ' more' : '' ) . '. The saved copy may be from before Safe mode was turned on, or another cache holds an old copy. Clear the cache and test again.', $proof );
		}

		// 2. The same page with Speedlane off.
		$res = self::fetch( add_query_arg( 'noslc', '1', home_url( '/' ) ) );
		if ( is_wp_error( $res ) ) {
			return array( 'warn', 'No Speedlane mark is in the page, but the page without Speedlane could not be requested, so the two could not be compared: ' . $res->get_error_message(), $proof );
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return array( 'warn', 'No Speedlane mark is in the page, but the page without Speedlane answered HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . ', so the two could not be compared.', $proof );
		}
		$base    = (string) wp_remote_retrieve_body( $res );
		$a       = self::safe_counts( $body );
		$b       = self::safe_counts( $base );
		$differs = array();
		foreach ( $b as $name => $n ) {
			$proof[] = ucfirst( $name ) . ': ' . $a[ $name ] . ' with Safe mode, ' . $n . ' without Speedlane';
			if ( $a[ $name ] !== $n ) {
				$differs[] = $name . ' (' . $a[ $name ] . ' against ' . $n . ')';
			}
		}
		$lines_a = substr_count( $body, "\n" );
		$lines_b = substr_count( $base, "\n" );
		$proof[] = 'Size: ' . size_format( strlen( $body ) ) . ' with Safe mode, ' . size_format( strlen( $base ) ) . ' without Speedlane; line breaks: ' . $lines_a . ' and ' . $lines_b;
		if ( $lines_b > 40 && $lines_a < 0.9 * $lines_b ) {
			return array( 'warn', 'No Speedlane mark is in the page, but it has far fewer line breaks than the page without Speedlane (' . $lines_a . ' against ' . $lines_b . '), as if the HTML had been minified.', $proof );
		}
		if ( $differs ) {
			return array( 'warn', 'No Speedlane mark is in the page, but it differs from the page without Speedlane: ' . implode( '; ', array_slice( $differs, 0, 4 ) ) . '. A page that changes on every visit can do this by itself; run the test again to see.', $proof );
		}
		return array( 'pass', 'With Safe mode on, the home page has no Speedlane optimisation: no mark is in it, and its tags match the page without Speedlane.', $proof );
	}

	private static function sitemap() {
		if ( ! SLC_Settings::get( 'preload_sitemap' ) ) {
			return array( 'skip', 'Preloading from the sitemap is off.' );
		}
		$urls  = SLC_Preload::sitemap_urls();
		$st    = get_option( SLC_Preload::SITEMAP_STATUS );
		$list  = SLC_Settings::lines( 'preload_sitemaps' );
		$tried = $list ? $list : array( home_url( '/wp-sitemap.xml' ), home_url( '/sitemap_index.xml' ), home_url( '/sitemap.xml' ) );
		$proof = array(
			'Sitemap addresses ' . ( $list ? 'from the settings' : 'tried automatically' ) . ': ' . implode( ', ', $tried ),
			'Addresses found: ' . count( $urls ),
		);
		if ( $urls ) {
			if ( is_array( $st ) && ! empty( $st['source'] ) ) {
				$proof[] = 'Read from: ' . $st['source'];
			}
			foreach ( array_slice( array_values( (array) $urls ), 0, 3 ) as $u ) {
				$proof[] = 'For example: ' . ( is_array( $u ) ? wp_json_encode( $u ) : $u );
			}
		} elseif ( is_array( $st ) && ! empty( $st['error'] ) ) {
			$proof[] = 'Last error: ' . $st['error'];
		}
		return $urls
			? array( 'pass', count( $urls ) . ' addresses found in the sitemap.', $proof )
			: array( 'fail', 'No sitemap with usable addresses found.', $proof );
	}

	private static function cron() {
		$next = wp_next_scheduled( 'slc_expire' );
		$off   = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$proof = array(
			'Next run of the hourly clean-up (slc_expire): ' . ( $next ? gmdate( 'Y-m-d H:i:s', $next ) . ' UTC' : 'not scheduled' ),
			'Time now: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'DISABLE_WP_CRON: ' . ( $off ? 'on' : 'off' ),
		);
		if ( $next && $next < time() - HOUR_IN_SECONDS ) {
			return array( 'fail', 'Scheduled tasks are more than an hour late. ' . ( $off ? 'WP-Cron is disabled in wp-config.php: check the server cron job.' : 'WP-Cron is not running.' ), $proof );
		}
		if ( ! $next ) {
			return array( 'warn', 'The hourly clean-up is not scheduled. It is normal when pages never expire.', $proof );
		}
		return array( 'pass', 'Scheduled tasks are on time.' . ( $off ? ' (WP-Cron is disabled, so a server cron job must be doing it.)' : '' ), $proof );
	}

	private static function object_cache() {
		$s = SLC_ObjectCache::status();
		if ( 'none' === $s['state'] ) {
			return array( 'skip', 'No object cache is installed.' );
		}
		if ( 'dropin_off' === $s['state'] ) {
			return array( 'fail', 'object-cache.php is there but WordPress is not using it.' );
		}
		$value = (string) wp_rand( 1000, 999999 );
		wp_cache_set( 'slc_test', $value, 'slc', 60 );
		$found = false;
		$got   = wp_cache_get( 'slc_test', 'slc', true, $found );
		wp_cache_delete( 'slc_test', 'slc' );
		$proof = array( 'Engine: ' . $s['engine'], 'Stored the number ' . $value, 'Read back: ' . ( '' === (string) $got ? '(nothing)' : (string) $got ) );
		return $value === (string) $got ? array( 'pass', 'Running (' . $s['engine'] . '), a value was stored and read back.', $proof ) : array( 'fail', 'A stored value could not be read back.', $proof );
	}
}
