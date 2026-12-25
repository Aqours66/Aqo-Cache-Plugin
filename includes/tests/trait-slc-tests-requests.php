<?php
defined( 'ABSPATH' ) || exit;

/**
 * Test tab, Page requests: who gets a saved copy, for how long, and what keeps it working. Used by SLC_Tests.
 */
trait SLC_Tests_Requests {

	private static function ua_exclude() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		$list = SLC_Settings::lines( 'cache_exclude_agents' );
		if ( ! $list ) {
			return array( 'skip', 'The list "Never save pages for these browsers or bots" is empty, so there is nothing to test. Add a word (for example SlcTestBot), save, and run this test again.' );
		}
		$url   = home_url( '/' );
		$own   = 'SpeedlaneDebug/1.0 (WordPress)';
		$words = array_slice( $list, 0, 3 );
		$proof = array( 'Address tested: ' . $url, 'Words on the list: ' . implode( ', ', $list ) . ( count( $list ) > count( $words ) ? ' (the first ' . count( $words ) . ' are tried)' : '' ) );

		// 1. The control: an ordinary visitor must get a HIT, or the rest proves nothing.
		self::probe( $url );
		$plain   = self::probe( $url );
		$proof[] = 'Ordinary visitor, 2nd request: ' . self::probe_label( $plain );
		if ( ! self::probe_hit( $plain ) ) {
			foreach ( $list as $w ) {
				if ( false !== stripos( $own, $w ) ) {
					return array( 'warn', 'The word "' . $w . '" is also part of the browser name this test uses, so even the ordinary request was kept out of the cache. Use a more specific word.', $proof );
				}
			}
			return array( 'warn', 'An ordinary visit does not get a saved copy either, so a bot cannot be told apart. Run the Page cache test and fix that first.', $proof );
		}

		// 2. Each listed word: asked twice, never served from the cache.
		$bad = array();
		foreach ( $words as $w ) {
			$agent = 'Mozilla/5.0 (compatible; ' . $w . '/1.0)';
			$a     = self::probe( $url, $agent );
			$b     = self::probe( $url, $agent );
			$proof[] = 'Browser name containing "' . $w . '": 1st ' . self::probe_label( $a ) . '; 2nd ' . self::probe_label( $b );
			if ( self::probe_hit( $a ) || self::probe_hit( $b ) ) {
				$bad[] = $w;
			}
		}
		if ( $bad ) {
			return array( 'fail', 'A visitor whose browser name contains ' . implode( ', ', $bad ) . ' was served a saved page, although the word is on the exclude list.', $proof );
		}
		return array( 'pass', 'Ordinary visitors get a saved copy, and browser names with ' . implode( ', ', $words ) . ' never do.', $proof );
	}

	private static function lifespan_expiry() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		$general = (int) SLC_Settings::get( 'cache_lifespan' ) * HOUR_IN_SECONDS;
		$rules   = SLC_Cache::lifespan_rules();
		if ( $general <= 0 && ! $rules ) {
			return array( 'skip', 'Pages never expire (the lifespan is 0 and there are no lifespan rules), so there is nothing to test.' );
		}
		$window = (int) SLC_Cache::swr_window_seconds();
		$mark   = wp_rand( 100000, 999999 );
		$proof  = array( 'General lifespan: ' . ( $general > 0 ? round( $general / 3600, 1 ) . ' hours' : 'never expires' ) . ( $rules ? '; ' . count( $rules ) . ' lifespan rule(s)' : '; no lifespan rules' ), 'Stale window (kept after expiry while a new copy is made): ' . round( $window / 3600, 1 ) . ' hours' );

		// 1. Made-up pages: one that no rule matches, and one for each rule (up to three) that matches a whole prefix.
		$samples = array( array( 'General lifespan', home_url( '/slc-expiry-' . $mark . '-plain/' ), '' ) );
		$taken   = 0;
		foreach ( $rules as $rule ) {
			if ( $taken >= 3 ) {
				break;
			}
			if ( 1 !== preg_match( '/^(.*\S)\s*[=|]\s*(\d+)\s*([hd]?)$/iu', (string) $rule[2], $m ) ) {
				continue;
			}
			$p = trim( $m[1] );
			if ( 'home' === strtolower( $p ) || '$' === substr( $p, -1 ) ) {
				$proof[] = 'Rule "' . $rule[2] . '" matches one exact page, so it is not tried with a made-up page (the real page is left alone).';
				continue;
			}
			$p = str_replace( '*', 'slc', $p );
			$p .= ( '/' === substr( $p, -1 ) ? '' : '-' ) . 'slc-expiry-' . $mark . '-r' . $taken . '/';
			$samples[] = array( 'Rule "' . $rule[2] . '"', home_url( $p ), (string) $rule[2] );
			++$taken;
		}

		// 2. For each: an expired copy (must go), a copy just inside its lifespan (must stay), and for a never-expire page an old copy (must stay).
		$cases = array();
		$made  = array();
		$n     = 0;
		try {
			foreach ( $samples as $s ) {
				list( $label, $base, $line ) = $s;
				$file = SLC_Cache::file_for_url( $base );
				if ( ! $file ) {
					$proof[] = $label . ': the address cannot be turned into a cache file name, skipped.';
					continue;
				}
				$info = SLC_Cache::lifespan_info( $file );
				if ( '' !== $line && $info[1] !== $line ) {
					$proof[] = $label . ' is covered by an earlier rule ("' . $info[1] . '"), so that one is what applies to this address.';
				}
				$life    = (int) $info[0];
				$variant = array();
				if ( $life > 0 ) {
					$variant[] = array( 'expired', $life + $window + 120, 'gone' );
					if ( $life > 300 ) {
						$variant[] = array( 'inside its lifespan', $life - 120, 'kept' );
					}
				} else {
					$variant[] = array( 'very old, never expires', 90 * DAY_IN_SECONDS, 'kept' );
				}
				foreach ( $variant as $v ) {
					++$n;
					$path = untrailingslashit( $base ) . '-' . $n . '/';
					$f    = SLC_Cache::file_for_url( $path );
					if ( ! $f || ! wp_mkdir_p( dirname( $f ) ) || false === @file_put_contents( $f, '<!-- speedlane expiry test -->' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
						return array( 'warn', 'A made-up saved page could not be written to the pages folder, so expiry cannot be tried.', $proof );
					}
					@touch( $f, time() - (int) $v[1] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$made[]  = $f;
					$cases[] = array( $label, $v[0], $v[2], $f, $life );
				}
			}

			// 3. The very job that runs every hour.
			$deleted = (int) SLC_Cache::expire();
			clearstatcache();
			$wrong = array();
			foreach ( $cases as $c ) {
				$exists  = is_file( $c[3] );
				$ok      = 'gone' === $c[2] ? ! $exists : $exists;
				$proof[] = $c[0] . ' (lifespan ' . ( $c[4] > 0 ? round( $c[4] / 3600, 1 ) . ' h' : 'never expires' ) . '), a copy that is ' . $c[1] . ': ' . ( $exists ? 'still there' : 'removed' ) . ' - ' . ( $ok ? 'as it should be' : 'WRONG' );
				if ( ! $ok ) {
					$wrong[] = $c;
				}
			}
			$proof[] = 'The expiry job removed ' . $deleted . ' expired page(s) in total (the made-up ones included; any real page that was past its lifespan goes the same way every hour).';
		} finally {
			foreach ( $made as $f ) {
				self::drop_test_page( $f );
			}
		}
		if ( ! $cases ) {
			return array( 'warn', 'No made-up page could be set up, so expiry was not tried.', $proof );
		}
		if ( $wrong ) {
			$first = $wrong[0];
			return array( 'fail', ( 'gone' === $first[2] ? 'A page past its lifespan was not removed by the expiry job' : 'A page that is still within its lifespan (or never expires) was removed' ) . ' (' . $first[0] . ', ' . $first[1] . '). ' . count( $wrong ) . ' of ' . count( $cases ) . ' made-up pages behaved wrongly.', $proof );
		}
		return array( 'pass', 'The expiry job removed every made-up page that was past its lifespan and kept the ones that were not, for the general lifespan' . ( $taken ? ' and ' . $taken . ' page rule(s)' : '' ) . '.', $proof );
	}

	/** Several requests at the same moment. Returns a list of array( 'error' ) or array( 'code', 'cache' ); null when no parallel client exists. */
	private static function multi_get( $url, $n, $agent ) {
		$class = class_exists( 'WpOrg\Requests\Requests' ) ? 'WpOrg\Requests\Requests' : ( class_exists( 'Requests' ) ? 'Requests' : '' );
		if ( '' === $class ) {
			return null;
		}
		$verify = SLC_Cache::ssl_verify( $url ) ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : false;
		$reqs   = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$reqs[] = array(
				'url'     => $url,
				'type'    => 'GET',
				'headers' => array( 'Accept-Encoding' => 'identity' ),
				'options' => array(
					'timeout'          => 30,
					'follow_redirects' => false,
					'useragent'        => $agent,
					'verify'           => $verify,
				),
			);
		}
		$out = array();
		try {
			$res = call_user_func( array( $class, 'request_multiple' ), $reqs );
		} catch ( \Throwable $e ) {
			return array( array( 'error' => $e->getMessage() ) );
		}
		foreach ( (array) $res as $r ) {
			if ( is_object( $r ) && isset( $r->status_code ) ) {
				$h     = isset( $r->headers['x-speedlane-cache'] ) ? $r->headers['x-speedlane-cache'] : '';
				$out[] = array( 'code' => (int) $r->status_code, 'cache' => is_array( $h ) ? implode( ', ', $h ) : (string) $h );
			} else {
				$out[] = array( 'error' => is_object( $r ) && method_exists( $r, 'getMessage' ) ? $r->getMessage() : 'no answer' );
			}
		}
		return $out;
	}

	private static function stampede_lock() {
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off.' );
		}
		if ( ! SLC_Settings::get( 'cache_lock' ) ) {
			return array( 'skip', 'Stampede protection is off.' );
		}
		$posts = get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'suppress_filters' => true ) );
		$url   = $posts ? get_permalink( (int) $posts[0] ) : home_url( '/' );
		$file  = SLC_Cache::file_for_url( $url );
		if ( ! $file ) {
			return array( 'warn', 'The address ' . $url . ' cannot be saved as a page, so the lock cannot be tried on it.' );
		}
		$proof = array( 'Address tested: ' . $url );

		// 1. Make the page cold: only its own saved file goes, nothing else.
		foreach ( array( '', '.gz', '.br' ) as $ext ) {
			if ( is_file( $file . $ext ) ) {
				SLC_Cache::fs_unlink( $file . $ext );
			}
		}
		$proof[] = 'Removed the saved copy of this one page, so the next request has to build it.';

		// 2. Five visitors arrive at the same moment.
		$answers = self::multi_get( $url, 5, 'SpeedlaneDebug/1.0 (WordPress)' );
		if ( null === $answers ) {
			return array( 'warn', 'This WordPress has no client for parallel requests, so five visitors at once cannot be simulated.', $proof );
		}
		$miss   = 0;
		$waited = 0;
		$hit    = 0;
		$bad    = 0;
		foreach ( $answers as $i => $a ) {
			if ( isset( $a['error'] ) ) {
				++$bad;
				$proof[] = 'Visitor ' . ( $i + 1 ) . ': failed (' . $a['error'] . ')';
				continue;
			}
			$proof[] = 'Visitor ' . ( $i + 1 ) . ': HTTP ' . $a['code'] . ', X-Speedlane-Cache: ' . ( '' !== $a['cache'] ? $a['cache'] : '(none)' );
			if ( 0 === stripos( $a['cache'], 'MISS' ) ) {
				++$miss;
			} elseif ( false !== stripos( $a['cache'], 'waited' ) ) {
				++$waited;
			} elseif ( 0 === stripos( $a['cache'], 'HIT' ) ) {
				++$hit;
			}
		}
		clearstatcache();
		$lock    = SLC_LOCK_DIR . '/' . md5( $file ) . '.lock';
		$saved   = is_file( $file );
		$proof[] = 'Built the page (MISS): ' . $miss . '; waited for the finished copy: ' . $waited . '; got the saved copy: ' . $hit;
		$proof[] = 'Lock file for this page: ' . ( is_file( $lock ) ? 'present' : 'not found' ) . '; saved copy after the test: ' . ( $saved ? 'yes' : 'no' );
		if ( $bad === count( $answers ) ) {
			return array( 'warn', 'The site could not request itself, so the lock could not be tried.', $proof );
		}
		if ( ! $saved ) {
			return array( 'warn', 'The page was not saved by these requests, so there was nothing for the others to wait for. Run the Page cache test.', $proof );
		}
		if ( $miss >= 2 ) {
			return array( 'fail', $miss . ' of 5 simultaneous visitors each built the page themselves. With the lock on, only one should build it and the others should wait for the finished copy.', $proof );
		}
		if ( 1 === $miss && $waited >= 1 ) {
			return array( 'pass', 'Five visitors arrived together: one built the page and ' . $waited . ' waited for the finished copy instead of building it again.', $proof );
		}
		if ( 1 === $miss ) {
			return array( 'warn', 'Only one visitor built the page, but nobody had to wait (the page builds very fast, or the server handles one request at a time), so the lock itself was not really exercised.', $proof );
		}
		return array( 'warn', 'Nobody built the page: another request saved it first. Run the test again.', $proof );
	}

	private static function proxy_hosts() {
		$keys = array( 'HTTPS', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO', 'REMOTE_ADDR', 'HTTP_HOST' );
		$was  = array();
		foreach ( $keys as $k ) {
			$was[ $k ] = array_key_exists( $k, $_SERVER ) ? $_SERVER[ $k ] : null;
		}
		$proof = array();
		$parts = array();
		try {
			// ---- Part 1: when is X-Forwarded-Proto believed? (This is a test of the logic, run inside this request.)
			$_SERVER['HTTPS']       = 'off';
			$_SERVER['SERVER_PORT'] = '80';
			SLC_Settings::override( array( 'cache_trust_proto' => 0, 'cf_enabled' => 0 ) );
			$forced = SLC_Cache::trusts_forwarded_proto();
			if ( $forced ) {
				$proof[]  = 'Header trust: the SLC_TRUST_FORWARDED_PROTO constant or the slc_trust_forwarded_proto filter forces it on, so the setting cannot be tried.';
				$parts[]  = array( 'warn', 'Header trust is forced by a constant or a filter.' );
			} else {
				$cases = array(
					array( 'a public address sends the header, the setting is off', 'https', '203.0.113.9', array(), false ),
					array( 'a public address sends the header, the setting is on', 'https', '203.0.113.9', array( 'cache_trust_proto' => 1 ), true ),
					array( 'a private address (a proxy on the same network) sends the header, the setting is off', 'https', '10.0.0.5', array(), true ),
					array( 'a public address sends the header "http", the setting is on', 'http', '203.0.113.9', array( 'cache_trust_proto' => 1 ), false ),
					array( 'no header, the setting is on', '', '203.0.113.9', array( 'cache_trust_proto' => 1 ), false ),
				);
				$wrong = array();
				foreach ( $cases as $c ) {
					SLC_Settings::override( array_merge( array( 'cache_trust_proto' => 0, 'cf_enabled' => 0 ), $c[3] ) );
					$_SERVER['REMOTE_ADDR'] = $c[2];
					if ( '' === $c[1] ) {
						unset( $_SERVER['HTTP_X_FORWARDED_PROTO'] );
					} else {
						$_SERVER['HTTP_X_FORWARDED_PROTO'] = $c[1];
					}
					$got     = (bool) SLC_Cache::is_https();
					$proof[] = 'Header trust: ' . $c[0] . ' -> treated as https: ' . ( $got ? 'yes' : 'no' ) . ( $got === $c[4] ? '' : ' (WRONG, expected ' . ( $c[4] ? 'yes' : 'no' ) . ')' );
					if ( $got !== $c[4] ) {
						$wrong[] = $c[0];
					}
				}
				$parts[] = $wrong ? array( 'fail', 'The proxy header is believed when it should not be, or ignored when it should be: ' . $wrong[0] . '.' ) : array( 'pass', 'The proxy header is believed only from a private address or when "trust the proxy header" is on.' );
			}

			// ---- Part 2: extra host names.
			$sample = 'slc-extra-test.example.org';
			SLC_Settings::override( array( 'cache_extra_hosts' => $sample . "\nbad host!" ) );
			SLC_Cache::reset_runtime();
			$allowed = SLC_Cache::allowed_hosts();
			$_SERVER['HTTP_HOST'] = $sample;
			$listed               = SLC_Cache::request_host();
			$_SERVER['HTTP_HOST'] = 'slc-unlisted.example.org';
			$unlisted             = SLC_Cache::request_host();
			$proof[]              = 'Extra hosts (a made-up list): "' . $sample . '" allowed: ' . ( in_array( $sample, $allowed, true ) ? 'yes' : 'no' ) . '; the invalid line "bad host!" allowed: ' . ( in_array( 'bad host!', $allowed, true ) ? 'yes' : 'no' ) . '; request for the listed name accepted: ' . ( $sample === $listed ? 'yes' : 'no' ) . '; request for an unlisted name accepted: ' . ( false !== $unlisted ? 'yes' : 'no' );
			$home_host            = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$ok2                  = in_array( $sample, $allowed, true ) && ! in_array( 'bad host!', $allowed, true ) && $sample === $listed && false === $unlisted;

			// The real list of this site.
			SLC_Settings::override( array() );
			SLC_Cache::reset_runtime();
			$real_lines = SLC_Settings::lines( 'cache_extra_hosts' );
			$real       = SLC_Cache::allowed_hosts();
			$_SERVER['HTTP_HOST'] = $home_host;
			$home_ok              = SLC_Cache::request_host() === $home_host;
			$proof[]              = 'This site\'s own host name ' . $home_host . ' accepted: ' . ( $home_ok ? 'yes' : 'no' );
			$unused               = array();
			foreach ( $real_lines as $line ) {
				$low = strtolower( $line );
				if ( ! in_array( $low, $real, true ) ) {
					$unused[] = $line;
				}
			}
			if ( $real_lines ) {
				$proof[] = 'Your extra host names: ' . implode( ', ', $real_lines ) . '; accepted: ' . ( count( $real_lines ) - count( $unused ) ) . ( $unused ? '; ignored (not a valid host name): ' . implode( ', ', $unused ) : '' );
			} else {
				$proof[] = 'Your list of extra host names is empty (only the site address and its www twin are accepted).';
			}
			if ( ! $ok2 || ! $home_ok ) {
				$parts[] = array( 'fail', 'Host names are not handled right: a listed name must be accepted, an unlisted or invalid one never.' );
			} elseif ( $unused ) {
				$parts[] = array( 'warn', 'These extra host names are ignored because they are not valid host names: ' . implode( ', ', $unused ) . '.' );
			} else {
				$parts[] = array( 'pass', 'Listed host names are accepted and every other name is refused.' );
			}
		} finally {
			SLC_Settings::override( array() );
			SLC_Cache::reset_runtime();
			foreach ( $was as $k => $v ) {
				if ( null === $v ) {
					unset( $_SERVER[ $k ] );
				} else {
					$_SERVER[ $k ] = $v;
				}
			}
		}
		$state = self::worst_state( $parts );
		$text  = array();
		foreach ( $parts as $p ) {
			$text[] = $p[1];
		}
		return array( $state, implode( ' ', $text ), $proof );
	}

	private static function nonce_test() {
		if ( ! SLC_Settings::get( 'nonce_refresh' ) ) {
			return array( 'skip', 'Keeping security codes fresh is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		if ( ! preg_match( '#<script data-slc-skip data-slc-nonce>.*?\)\((\{"u":.*?\})\);</script>#s', $home['body'], $m ) ) {
			return array( 'skip', 'The home page holds no security code that Speedlane recognises. If you just switched this on, clear the cache and test again.' );
		}
		$data = json_decode( $m[1], true );
		if ( empty( $data['u'] ) || empty( $data['n'] ) ) {
			return array( 'fail', 'The script in the page cannot be read.' );
		}
		$url = $data['u'];
		foreach ( array_keys( $data['n'] ) as $action ) {
			$url .= '&a[]=' . rawurlencode( $action );
		}
		$res   = self::fetch( $url );
		$proof = array( 'Codes on the page: ' . implode( ', ', array_keys( $data['n'] ) ) );
		if ( is_wp_error( $res ) ) {
			return array( 'fail', 'The request for new codes failed: ' . $res->get_error_message(), $proof );
		}
		$json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( empty( $json['success'] ) || array_diff_key( $data['n'], (array) $json['data'] ) ) {
			return array( 'fail', 'Your site did not return a new code for every entry (HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . ').', $proof );
		}
		return array( 'pass', 'All ' . count( $data['n'] ) . ' code(s) on the home page can be renewed.', $proof );
	}
}
