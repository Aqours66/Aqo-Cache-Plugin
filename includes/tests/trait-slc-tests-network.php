<?php
defined( 'ABSPATH' ) || exit;

/**
 * Test tab, CDN, Cloudflare, prefetch hints and mixed content. Used by SLC_Tests.
 */
trait SLC_Tests_Network {

	private static function link_prefetch_test() {
		if ( ! SLC_Settings::get( 'link_prefetch' ) ) {
			return array( 'skip', 'Loading the next page on hover is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home  = self::home();
		$a     = SLC_Optimizer::audit_link_prefetch( $home['body'] );
		$proof = array( 'Address tested: ' . $home['url'], 'Prefetch script in the page: ' . ( $a['found'] ? 'yes' : 'no' ) );
		if ( ! $a['found'] ) {
			return array( 'fail', 'The prefetch script is not in the home page. Clear the cache and test again.', $proof );
		}
		$want = array_merge( SLC_Settings::lines( 'cache_exclude_urls' ), array( '/wp-admin', '/wp-login.php', '/wp-json', '/feed', '/logout' ) );
		$want = array_values( array_unique( $want ) );
		$got  = null === $a['skip'] ? null : array_values( array_unique( $a['skip'] ) );
		$proof[] = 'Pages never loaded in advance, in the page: ' . ( null === $got ? '(could not be read)' : count( $got ) . ' (' . wp_html_excerpt( implode( ', ', $got ), 120, '...' ) . ')' );
		$proof[] = 'Expected from your settings: ' . count( $want );
		if ( null === $got ) {
			return array( 'warn', 'The script is in the page, but its list of left-out pages could not be read, so it could not be compared with your settings.', $proof );
		}
		$missing = array_diff( $want, $got );
		$extra   = array_diff( $got, $want );
		if ( $missing || $extra ) {
			$proof[] = 'Missing from the page: ' . ( $missing ? implode( ', ', $missing ) : '(none)' );
			$proof[] = 'Only in the page: ' . ( $extra ? implode( ', ', $extra ) : '(none)' );
			return array( 'fail', 'The left-out pages in the script differ from your settings (' . count( $missing ) . ' missing, ' . count( $extra ) . ' extra). The saved copy is from before you changed "Never cache these URLs": clear the cache and test again.', $proof );
		}
		$spec    = (bool) SLC_Settings::get( 'speculation_rules' );
		$proof[] = 'Steps aside for Speculation Rules: ' . ( $a['yields'] ? 'yes' : 'no' ) . ' (Speculation Rules are ' . ( $spec ? 'on' : 'off' ) . ')';
		if ( $spec !== $a['yields'] ) {
			return array( 'fail', $spec ? 'Speculation Rules are on, but the script does not step aside for browsers that support them, so both would prefetch. Clear the cache and test again.' : 'Speculation Rules are off, but the script still steps aside for them, so those browsers would not prefetch at all. Clear the cache and test again.', $proof );
		}
		return array( 'pass', 'The prefetch script is in the home page and leaves out the ' . count( $got ) . ' pages from your settings.', $proof );
	}

	private static function dns_prefetch_test() {
		$listed_on = '' !== trim( (string) SLC_Settings::get( 'dns_prefetch_hosts' ) );
		$auto_on   = (bool) SLC_Settings::get( 'hints_auto' );
		if ( ! $listed_on && ! $auto_on ) {
			return array( 'skip', 'The list of services to look up early is empty and Automatic connection hints is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home  = self::home();
		$a     = SLC_Optimizer::audit_dns_prefetch( $home['body'] );
		$proof = array( 'Address tested: ' . $home['url'], 'Services in your list: ' . count( $a['listed'] ), 'dns-prefetch links in the page: ' . count( $a['dns'] ), 'preconnect links in the page: ' . count( $a['pre'] ) );
		foreach ( array_keys( $a['dns'] ) as $o ) {
			$proof[] = 'dns-prefetch: ' . $o . ( in_array( $o, $a['listed'], true ) ? ' (from your list)' : ' (added automatically or by the theme)' );
		}
		foreach ( $a['invalid'] as $line ) {
			$proof[] = 'Cannot be read as an address: ' . wp_html_excerpt( $line, 80, '...' );
		}
		foreach ( $a['own'] as $o ) {
			$proof[] = 'Your own site, never added: ' . $o;
		}
		foreach ( $a['missing'] as $o ) {
			$proof[] = 'Listed but not in the page: ' . $o;
		}
		if ( $a['missing'] ) {
			return array( 'fail', count( $a['missing'] ) . ' of the ' . count( $a['listed'] ) . ' listed service(s) have no dns-prefetch link in the home page: ' . wp_html_excerpt( implode( ', ', $a['missing'] ), 120, '...' ) . '. Clear the cache and test again.', $proof );
		}
		if ( $a['invalid'] ) {
			return array( 'warn', count( $a['invalid'] ) . ' line(s) of the list cannot be read as an address and are ignored. Write one address per line, like //www.googletagmanager.com.', $proof );
		}
		if ( $a['listed'] ) {
			return array( 'pass', 'All ' . count( $a['listed'] ) . ' listed service(s) have a link in the home page (' . count( $a['dns'] ) . ' dns-prefetch in total).', $proof );
		}
		if ( $a['own'] && ! $a['dns'] && ! $auto_on ) {
			return array( 'skip', 'The only listed address is your own site, which never gets a hint.', $proof );
		}
		if ( $a['dns'] ) {
			return array( 'pass', 'Nothing is listed by hand, and ' . count( $a['dns'] ) . ' dns-prefetch link(s) were added automatically.', $proof );
		}
		return array( 'skip', 'Nothing is listed by hand, and the home page loads no scripts or styles from other websites, so no automatic hint was needed.', $proof );
	}

	private static function cdn() {
		if ( ! SLC_Settings::get( 'cdn_enabled' ) ) {
			return array( 'skip', 'The CDN is off.' );
		}
		if ( ! SLC_CDN::active() ) {
			return array( 'fail', 'Switched on, but the CDN address is empty or the same as this site.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$cdn  = untrailingslashit( preg_replace( '#^https?:#', '', (string) SLC_Settings::get( 'cdn_url' ) ) );
		if ( ! preg_match( '#(?:https?:)?' . preg_quote( $cdn, '#' ) . '/[^"\'\s)<>]+\.(?:css|js|png|jpe?g|webp|svg|woff2?)#i', $home['body'], $m ) ) {
			return array( 'warn', 'No file from the CDN found on the home page. Clear the cache and test again.' );
		}
		$url = 0 === strpos( $m[0], '//' ) ? 'https:' . $m[0] : $m[0];
		$res = wp_remote_get( $url, array( 'timeout' => 15 ) );
		$ok    = ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res );
		$proof = array( 'CDN address in settings: ' . SLC_Settings::get( 'cdn_url' ), 'File found on the home page and downloaded: ' . $url, 'Answer: ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . (int) wp_remote_retrieve_response_code( $res ) ) );
		return array( $ok ? 'pass' : 'fail', ( $ok ? 'Loads from the CDN: ' : 'The CDN does not serve: ' ) . $url, $proof );
	}

	private static function cloudflare() {
		if ( ! SLC_Cloudflare::enabled() ) {
			return array( 'skip', 'Cloudflare is off.' );
		}
		list( $ok, $msg ) = SLC_Cloudflare::test();
		return array( $ok ? 'pass' : 'fail', $msg, array( 'Asked the Cloudflare API to check the saved token and zone.', 'Cloudflare answered: ' . $msg ) );
	}

	private static function mixed() {
		if ( ! SLC_Settings::get( 'fix_mixed_content' ) ) {
			return array( 'skip', 'The mixed-content fixer is off.' );
		}
		if ( ! SLC_Settings::get( 'cache_enabled' ) ) {
			return array( 'skip', 'The page cache is off, so no saved page is made for the fixer to work on.' );
		}
		if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			return array( 'skip', 'The site address starts with http://, so there is no https page to be mixed with.' );
		}
		$why = self::blocked(); // Also asks for the home page, which saves a copy when there is none.
		if ( $why ) {
			return array( 'warn', $why );
		}
		$file = SLC_Cache::file_for_url( home_url( '/' ) );
		if ( ! $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			return array( 'warn', 'No saved copy of the home page could be read, so there is nothing to look at. The home page may be on the never-cache list.', array( 'Looked for: ' . ( $file ? $file : '(no file name for this address)' ) ) );
		}
		$html  = (string) @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$rel   = ltrim( str_replace( wp_normalize_path( SLC_PAGES_DIR ), '', wp_normalize_path( $file ) ), '/' );
		$proof = array( 'Saved copy read: pages/' . $rel . ' (' . size_format( strlen( $html ) ) . ', saved ' . human_time_diff( (int) filemtime( $file ) ) . ' ago)' );
		$found = SLC_Mixed::leftovers( $html );
		if ( $found['too_big'] ) {
			return array( 'warn', 'The saved home page is over 4 MB, a size the fixer does not look at.', $proof );
		}
		$https   = (int) preg_match_all( '~\s(?:src|srcset|poster|data-src|data-srcset)\s*=\s*["\']https://~i', $html );
		$proof[] = 'File addresses already on https:// (src, srcset, poster): ' . $https;
		$proof[] = 'http:// addresses the fixer should have changed (files, and any address of this site): ' . count( $found['fixable'] );
		$proof[] = 'http:// file addresses it leaves alone on purpose: ' . count( $found['kept'] );
		foreach ( array_slice( $found['fixable'], 0, 5 ) as $u ) {
			$proof[] = 'Still http:// (should be https://): ' . wp_html_excerpt( $u, 110, '...' );
		}
		foreach ( array_slice( $found['kept'], 0, 5 ) as $u ) {
			$proof[] = 'Left on purpose (skip list, local or IP host, or special port): ' . wp_html_excerpt( $u, 110, '...' );
		}
		if ( $found['fixable'] ) {
			return array( 'fail', count( $found['fixable'] ) . ' http:// address(es) are still in the saved home page although the fixer is on. If you switched it on recently, clear the cache and run the test again: this copy may be older.', $proof );
		}
		if ( $found['kept'] ) {
			return array( 'warn', count( $found['kept'] ) . ' http:// file address(es) are left on purpose (see the evidence). A browser will still warn about them unless you put them on https yourself.', $proof );
		}
		return array( 'pass', 'No http:// file address is left in the saved home page.', $proof );
	}

	private static function speculation() {
		if ( ! SLC_Settings::get( 'speculation_rules' ) ) {
			return array( 'skip', 'Speculation Rules are off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$html = preg_replace( '#<!--.*?-->#s', '', $home['body'] );
		preg_match_all( '#<script\b[^>]*\btype\s*=\s*["\']speculationrules["\'][^>]*>(.*?)</script>#is', null === $html ? $home['body'] : $html, $m );
		$proof = array( 'Address tested: ' . $home['url'], 'speculationrules blocks in the HTML: ' . count( $m[1] ) );
		$ours  = null;
		foreach ( $m[1] as $i => $json ) {
			$data = json_decode( trim( $json ), true );
			if ( ! is_array( $data ) ) {
				$proof[] = 'Block ' . ( $i + 1 ) . ': invalid (' . ( JSON_ERROR_NONE === json_last_error() ? 'not an object' : json_last_error_msg() ) . '): ' . wp_html_excerpt( trim( $json ), 110, '...' );
				return array( 'fail', 'A speculationrules block is not valid JSON, so the browser ignores it.', $proof );
			}
			$mine    = false !== strpos( $json, 'data-slc-noprefetch' );
			$proof[] = 'Block ' . ( $i + 1 ) . ': valid JSON, ' . ( $mine ? 'made by Speedlane' : 'made by WordPress, a theme or another plugin' );
			if ( $mine ) {
				$ours = $data;
			}
		}
		if ( null === $ours ) {
			return array( 'fail', 'The Speedlane rules are not in the home page. Clear the cache and test again.', $proof );
		}
		$mode      = 'prerender' === SLC_Settings::get( 'speculation_mode' ) ? 'prerender' : 'prefetch';
		$eagerness = 'conservative' === SLC_Settings::get( 'speculation_eagerness' ) ? 'conservative' : 'moderate';
		$rule      = isset( $ours[ $mode ][0] ) && is_array( $ours[ $mode ][0] ) ? $ours[ $mode ][0] : array();
		if ( ! $rule ) {
			return array( 'fail', 'The rules have no "' . $mode . '" list, although that is the mode in your settings. Clear the cache and test again.', $proof );
		}
		$got   = isset( $rule['eagerness'] ) ? (string) $rule['eagerness'] : '(none)';
		$match = isset( $rule['where']['and'][0]['href_matches'] ) ? $rule['where']['and'][0]['href_matches'] : '';
		$left  = isset( $rule['where']['and'][1]['not']['href_matches'] ) ? (array) $rule['where']['and'][1]['not']['href_matches'] : array();
		$proof[] = 'Mode: ' . $mode . ', eagerness: ' . $got . ', links matched: ' . ( is_string( $match ) && '' !== $match ? $match : '(none)' ) . ', address patterns left out: ' . count( $left );
		if ( $got !== $eagerness ) {
			return array( 'fail', 'The eagerness in the page is ' . $got . ', but your setting is ' . $eagerness . '. Clear the cache and test again.', $proof );
		}
		if ( ! $match || ! $left ) {
			return array( 'fail', 'The rules lack the link condition or the list of pages to leave out.', $proof );
		}
		return array( 'pass', 'The rules are valid JSON and match your settings (' . $mode . ', ' . $eagerness . ').', $proof );
	}

	private static function cf_edge() {
		$tags_on = SLC_Tags::enabled() && SLC_Settings::get( 'cache_enabled' );
		$cf_on   = SLC_Cloudflare::enabled();
		if ( ! $tags_on && ! $cf_on ) {
			return array( 'skip', 'Cloudflare and the Cache-Tag header are both switched off.' );
		}
		$proof = array();
		$parts = array();

		// 1. Cache tags: in the saved copy, and in the header sent to Cloudflare.
		if ( $tags_on ) {
			$home = self::home(); // Makes sure a saved copy exists.
			$file = SLC_Cache::file_for_url( home_url( '/' ) );
			$prefix = SLC_Tags::prefix();
			$saved  = ( $file && is_file( $file ) ) ? SLC_Tags::read_from_file( $file ) : array();
			$proof[] = 'Tags saved with the home page copy: ' . ( $saved ? implode( ', ', array_slice( $saved, 0, 8 ) ) : '(none)' ) . '; prefix: ' . ( '' !== $prefix ? $prefix : '(none)' );
			// A request that looks like it came through Cloudflare is handed to PHP, which adds the header.
			$res   = self::fetch( home_url( '/' ), array( 'CF-Ray' => '0123456789abcdef-SIN', 'Accept-Encoding' => 'identity' ) );
			$hdr   = is_wp_error( $res ) ? '' : implode( ',', array_filter( (array) wp_remote_retrieve_header( $res, 'cache-tag' ), 'strlen' ) );
			$sent  = array_values( array_filter( array_map( 'trim', explode( ',', $hdr ) ), 'strlen' ) );
			$proof[] = 'Cache-Tag header sent for a Cloudflare request: ' . ( $sent ? implode( ', ', array_slice( $sent, 0, 8 ) ) : '(none)' );
			if ( isset( $home['error'] ) || ! $saved ) {
				$parts[] = array( 'warn', 'The home page copy carries no tags yet (or could not be fetched). Clear the cache, visit the home page and run again.' );
			} elseif ( ! $sent ) {
				$parts[] = array( 'warn', 'The copy has tags, but no Cache-Tag header came back for a Cloudflare-style request. The .htaccess rules that hand those requests to PHP are missing (Nginx needs them added), or a proxy strips the header.' );
			} else {
				$want = array();
				foreach ( $saved as $t ) {
					$want[] = $prefix . $t;
				}
				$missing = array_diff( $want, $sent );
				$noprefix = '' === $prefix ? array() : array_filter( $sent, function ( $t ) use ( $prefix ) {
					return 0 !== strpos( $t, $prefix );
				} );
				if ( $missing || $noprefix ) {
					$parts[] = array( 'fail', 'The Cache-Tag header does not match the tags saved with the page' . ( $noprefix ? ' (a tag is missing the prefix)' : '' ) . '.' );
				} else {
					$parts[] = array( 'pass', 'The page carries ' . count( $saved ) . ' tag(s) and the Cache-Tag header sent to Cloudflare repeats them' . ( '' !== $prefix ? ' with the prefix' : '' ) . '.' );
				}
			}
		} else {
			$proof[] = 'Cache tags: switched off, not tested.';
		}

		// 2. Edge TTL and the rule: what Speedlane would ask Cloudflare for.
		if ( $cf_on ) {
			$want_ttl = max( 60, min( 31536000, (int) SLC_Settings::get( 'cf_edge_ttl' ) * 3600 ) );
			$rule     = SLC_Cloudflare::cache_rule();
			$ap       = isset( $rule['action_parameters'] ) ? $rule['action_parameters'] : array();
			$expr     = isset( $rule['expression'] ) ? (string) $rule['expression'] : '';
			$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$problems = array();
			if ( SLC_Cloudflare::edge_ttl() !== $want_ttl || ( isset( $ap['edge_ttl']['default'] ) ? (int) $ap['edge_ttl']['default'] : 0 ) !== $want_ttl ) {
				$problems[] = 'the edge TTL in the rule is not the number of hours you set';
			}
			if ( ! isset( $ap['edge_ttl']['mode'] ) || 'override_origin' !== $ap['edge_ttl']['mode'] ) {
				$problems[] = 'the edge TTL mode is not "override origin" (Cloudflare would follow the headers of the page instead)';
			}
			if ( empty( $rule['action'] ) || 'set_cache_settings' !== $rule['action'] ) {
				$problems[] = 'the rule does not set cache settings';
			}
			if ( false === strpos( $expr, $host ) ) {
				$problems[] = 'the rule does not mention this site\'s host name';
			}
			foreach ( array_slice( SLC_Cloudflare::bypass_cookies(), 0, 3 ) as $c ) {
				if ( false === strpos( $expr, $c ) ) {
					$problems[] = 'the cookie ' . $c . ' does not send a visitor to the server';
					break;
				}
			}
			if ( (bool) SLC_Cloudflare::cache_key_by_device() !== isset( $ap['cache_key']['custom_key']['user']['device_type'] ) ) {
				$problems[] = 'the device split of the cache key does not follow the mobile cache setting';
			}
			$proof[] = 'Rule Speedlane would create: edge TTL ' . round( $want_ttl / 3600, 1 ) . ' h, mode ' . ( isset( $ap['edge_ttl']['mode'] ) ? $ap['edge_ttl']['mode'] : '?' ) . ', browser TTL ' . ( isset( $ap['browser_ttl']['mode'] ) ? $ap['browser_ttl']['mode'] : '?' ) . ', cache key by device: ' . ( isset( $ap['cache_key'] ) ? 'yes' : 'no' ) . '; purge mode: ' . ( SLC_Settings::get( 'cf_mode' ) ? SLC_Settings::get( 'cf_mode' ) : 'smart' ) . ' (' . ( 'everything' === SLC_Settings::get( 'cf_mode' ) ? 'clears the whole zone' : 'clears only the changed pages' ) . ')';
			if ( $problems ) {
				$parts[] = array( 'fail', 'The Cloudflare cache rule is built wrong: ' . $problems[0] . '.' );
			} elseif ( ! SLC_Cloudflare::ready() ) {
				$parts[] = array( 'warn', 'The rule Speedlane builds is correct, but Cloudflare is not connected, so it cannot be compared with the zone.' );
			} else {
				// Read only: what is in the zone right now.
				$ask     = SLC_Cloudflare::check_cache_rule();
				$proof[] = 'Cloudflare answered: ' . $ask[1];
				if ( ! $ask[0] ) {
					$parts[] = array( 'warn', 'Cloudflare could not be asked about the cache rule: ' . $ask[1] );
				} elseif ( false !== stripos( $ask[1], 'up to date' ) ) {
					$parts[] = array( 'pass', 'The cache rule in your Cloudflare zone matches the edge TTL and the rules Speedlane builds.' );
				} elseif ( false !== stripos( $ask[1], 'differs' ) ) {
					$parts[] = array( 'fail', 'The cache rule in your Cloudflare zone is different from the current settings. Press "Update rule" on the Cloudflare tab.' );
				} else {
					$parts[] = array( 'warn', 'There is no Speedlane cache rule in the zone, so Cloudflare caches pages only if you set that up yourself. Press "Create rule" on the Cloudflare tab.' );
				}
			}
		} else {
			$proof[] = 'Edge TTL and purge mode: Cloudflare is switched off, not tested.';
		}
		$text = array();
		foreach ( $parts as $p ) {
			$text[] = $p[1];
		}
		return array( self::worst_state( $parts ), implode( ' ', $text ), $proof );
	}

	/** Empties the object cache once (runs from its own button). */
	private static function objcache_flush() {
		if ( ! SLC_ObjectCache::active() ) {
			return array( 'skip', 'No persistent object cache (Redis or Memcached) is connected to this site.' );
		}
		$engine  = SLC_ObjectCache::engine();
		$on      = (bool) SLC_Settings::get( 'objcache_flush' );
		$proof   = array( 'Object cache: ' . ( '' !== $engine ? $engine : 'connected' ) . '; "Empty the object cache with Clear all": ' . ( $on ? 'on' : 'off' ) );
		$key     = 'slc_selftest_' . wp_generate_password( 8, false );
		wp_cache_set( $key, 'alive', 'slc_selftest', 300 );
		if ( 'alive' !== wp_cache_get( $key, 'slc_selftest' ) ) {
			return array( 'warn', 'The object cache did not keep a test value, so a flush cannot be seen.', $proof );
		}
		if ( ! $on ) {
			$r       = SLC_ObjectCache::flush();
			$still   = wp_cache_get( $key, 'slc_selftest' );
			wp_cache_delete( $key, 'slc_selftest' );
			$proof[] = 'Flush asked without force: ' . $r . '; test value still there: ' . ( 'alive' === $still ? 'yes' : 'no' );
			if ( 'skipped' === $r && 'alive' === $still ) {
				return array( 'pass', 'The switch is off and the object cache is left alone. Turn it on and run the test again to see the real flush.', $proof );
			}
			return array( 'fail', 'The switch is off, but the object cache was emptied.', $proof );
		}
		$r       = SLC_ObjectCache::flush();
		$after   = wp_cache_get( $key, 'slc_selftest' );
		$proof[] = 'Flush: ' . $r . '; test value afterwards: ' . ( false === $after ? 'gone' : 'still there' );
		if ( 'flushed' === $r && false === $after ) {
			return array( 'pass', 'The object cache was emptied: a test value stored just before is gone.', $proof );
		}
		wp_cache_delete( $key, 'slc_selftest' );
		return array( 'fail', 'The flush did not empty the object cache (' . $r . ').', $proof );
	}
}
