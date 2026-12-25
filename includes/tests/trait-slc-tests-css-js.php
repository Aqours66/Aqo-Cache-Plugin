<?php
defined( 'ABSPATH' ) || exit;

/**
 * Test tab, CSS, JavaScript and HTML optimisation, including Elementor files. Used by SLC_Tests.
 */
trait SLC_Tests_CSS_JS {

	private static function minify() {
		if ( ! SLC_Settings::get( 'minify_css' ) && ! SLC_Settings::get( 'minify_js' ) && ! SLC_Settings::get( 'combine_css' ) && ! SLC_Settings::get( 'combine_js' ) ) {
			return array( 'skip', 'Minify and combine are off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		if ( ! preg_match_all( '#(?:href|src)=["\']([^"\']*/cache/speedlane/min/[^"\']+)["\']#i', $home['body'], $m ) ) {
			return array( 'warn', 'No minified file found on the home page. Files that are already minified or excluded are left as they are.' );
		}
		$bad   = array();
		$proof = array( count( array_unique( $m[1] ) ) . ' optimised file(s) are linked from the home page. Downloaded up to 5:' );
		foreach ( array_slice( array_unique( $m[1] ), 0, 5 ) as $url ) {
			$url  = html_entity_decode( $url );
			$res  = self::fetch( 0 === strpos( $url, '//' ) ? 'https:' . $url : $url );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			if ( 200 !== $code ) {
				$bad[] = $url;
			}
			$proof[] = $url . ' -> ' . ( $code ? 'HTTP ' . $code . ', ' . size_format( strlen( (string) wp_remote_retrieve_body( $res ) ) ) : 'no answer' );
		}
		return $bad
			? array( 'fail', 'These optimised files do not load: ' . implode( ', ', $bad ), $proof )
			: array( 'pass', count( array_unique( $m[1] ) ) . ' optimised file(s) on the home page; the ones tried load correctly.', $proof );
	}

	private static function delay() {
		if ( ! SLC_Settings::get( 'delay_js' ) ) {
			return array( 'skip', 'Delay JavaScript is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		$n     = substr_count( $home['body'], 'type="slc/delay"' );
		$proof = array( 'Address tested: ' . $home['url'], 'Scripts marked type="slc/delay" in the HTML: ' . $n . ' (of ' . substr_count( strtolower( $home['body'] ), '<script' ) . ' script tags)' );
		return $n
			? array( 'pass', $n . ' script(s) on the home page are delayed. Click through menus, sliders and forms to check they still work.', $proof )
			: array( 'warn', 'No delayed script found on the home page.', $proof );
	}

	/**
	 * Scripts on a page that would run before something they depend on.
	 *
	 * @param string $html Page HTML.
	 * @param array  $deps handle => list of handles it depends on.
	 * @return array{ 0: array, 1: int } Problems as array( script, needed script, 1 = deferred or 2 = delayed ), and the number of scripts looked at.
	 */
	public static function order_problems( $html, array $deps ) {
		$file = array(); // handle => when its file runs: 0 at once, 1 after the page is read, 2 on first interaction.
		$runs = array(); // handle => the earliest moment any code of it runs.
		preg_match_all( '#<script\b([^>]*)>#i', $html, $m );
		foreach ( $m[1] as $attrs ) {
			$type = preg_match( '#(?<![\w-])type\s*=\s*["\']?([^"\'\s>]+)#i', $attrs, $v ) ? strtolower( $v[1] ) : '';
			if ( '' !== $type && ! preg_match( '#^(?:slc/delay|module|(?:text|application)/(?:x-)?(?:java|ecma)script)$#', $type ) ) {
				continue; // Data, not code.
			}
			$src  = preg_match( '#(?<![\w-])(?:data-slc-)?src\s*=#i', $attrs );
			$rank = 'slc/delay' === $type ? 2 : ( $src && ( 'module' === $type || preg_match( '#\s(?:defer|async)(?![\w-])#i', $attrs ) ) ? 1 : 0 );
			if ( preg_match( '#(?<![\w-])data-slc-ids\s*=\s*["\']([^"\']+)["\']#i', $attrs, $v ) ) {
				$found = array_fill_keys( preg_split( '/\s+/', trim( $v[1] ) ), false );
			} elseif ( preg_match( '#(?<![\w-])id\s*=\s*["\']([^"\']+?)-js(-after)?["\']#i', $attrs, $v ) ) {
				$found = array( $v[1] => ! empty( $v[2] ) );
			} else {
				continue;
			}
			foreach ( $found as $handle => $is_after ) {
				if ( ! $is_after ) {
					$file[ $handle ] = $rank;
				}
				$runs[ $handle ] = isset( $runs[ $handle ] ) ? min( $runs[ $handle ], $rank ) : $rank;
			}
		}

		$problems = array();
		foreach ( $runs as $handle => $when ) {
			// Inline "after" code needs its own file as well.
			$queue = array_merge( array( $handle ), isset( $deps[ $handle ] ) ? (array) $deps[ $handle ] : array() );
			$seen  = array();
			while ( $queue ) {
				$need = array_shift( $queue );
				if ( isset( $seen[ $need ] ) ) {
					continue;
				}
				$seen[ $need ] = true;
				if ( isset( $file[ $need ] ) && $file[ $need ] > $when ) {
					$problems[] = array( (string) $handle, (string) $need, $file[ $need ] );
				}
				if ( $need !== $handle && ! empty( $deps[ $need ] ) ) {
					$queue = array_merge( $queue, (array) $deps[ $need ] );
				}
			}
		}
		return array( $problems, count( $runs ) );
	}

	private static function script_order() {
		if ( ! SLC_Settings::get( 'defer_js' ) && ! SLC_Settings::get( 'delay_js' ) ) {
			return array( 'skip', 'Defer and Delay JavaScript are both off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		if ( isset( $home['error'] ) ) {
			return array( 'warn', $home['error'] );
		}
		$deps = array();
		foreach ( wp_scripts()->registered as $handle => $script ) {
			$deps[ $handle ] = (array) $script->deps;
		}
		$saved = get_option( 'slc_home_deps', array() );
		$saved = is_array( $saved ) ? $saved : array();
		$deps  = array_merge( $deps, $saved );
		list( $problems, $count ) = self::order_problems( preg_replace( '#<!--.*?-->|<(noscript|template|textarea)\b.*?</\1>#is', '', $home['body'] ), $deps );
		$proof = array( 'Address tested: ' . $home['url'], 'WordPress scripts found on the page: ' . $count );
		$worst = 0;
		foreach ( array_slice( $problems, 0, 8 ) as $p ) {
			$proof[] = '"' . $p[0] . '" runs before "' . $p[1] . '", which is ' . ( 2 === $p[2] ? 'delayed' : 'deferred' );
		}
		foreach ( $problems as $p ) {
			$worst = 1 === $p[2] ? 1 : ( $worst ? $worst : 2 );
		}
		if ( 1 === $worst ) {
			return array( 'fail', 'A script runs before a deferred script it needs. Add that script to "Exclude from defer", then clear the cache.', $proof );
		}
		if ( 2 === $worst ) {
			return array( 'warn', 'A script runs before a delayed script it needs. If the console shows an error, remove that script from the delay list.', $proof );
		}
		if ( ! $saved ) {
			return array( 'warn', 'No problem among the scripts WordPress itself knows. Clear the cache, run the Page cache test and then this one again to include theme and plugin scripts.', $proof );
		}
		return array( 'pass', 'All ' . $count . ' scripts run after the scripts they depend on.', $proof );
	}

	private static function defer() {
		if ( ! SLC_Settings::get( 'defer_js' ) ) {
			return array( 'skip', 'Defer JavaScript is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		preg_match_all( '#<script\b([^>]*)>#i', $home['body'], $m );
		$count    = array( 'defer' => 0, 'async' => 0, 'module' => 0, 'blocking' => 0 );
		$excluded = array();
		$other    = array();
		$total    = 0;
		$exclude  = SLC_Settings::lines( 'defer_exclude' );
		foreach ( $m[1] as $attrs ) {
			if ( ! preg_match( '#\ssrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $attrs, $src ) ) {
				continue; // Inline script, JSON-LD or a delayed script (its src is moved to data-slc-src).
			}
			$url = html_entity_decode( '' !== $src[1] ? $src[1] : ( isset( $src[2] ) ? $src[2] : '' ), ENT_QUOTES );
			if ( '' === $url ) {
				continue;
			}
			++$total;
			if ( preg_match( '#\stype\s*=\s*["\']?module#i', $attrs ) ) {
				++$count['module'];
			} elseif ( preg_match( '#\sdefer\b#i', $attrs ) ) {
				++$count['defer'];
			} elseif ( preg_match( '#\sasync\b#i', $attrs ) ) {
				++$count['async'];
			} else {
				++$count['blocking'];
				$on_list = false;
				foreach ( $exclude as $needle ) {
					if ( '' !== $needle && false !== stripos( $url, $needle ) ) {
						$on_list = true;
						break;
					}
				}
				if ( $on_list ) {
					$excluded[] = $url;
				} else {
					$other[] = $url;
				}
			}
		}
		if ( ! $total ) {
			return array( 'skip', 'The home page loads no script files.' );
		}
		$delayed = substr_count( $home['body'], 'type="slc/delay"' );
		$proof   = array(
			'Address tested: ' . $home['url'],
			'Script files (<script src>) in the HTML: ' . $total,
			'With defer: ' . $count['defer'] . ', async: ' . $count['async'] . ', module: ' . $count['module'] . ', still blocking: ' . $count['blocking'],
			'Blocking on purpose (on your "Exclude from defer" list): ' . count( $excluded ),
			'Blocking for another reason (inline code that must run right after it, or a combined file): ' . count( $other ),
			'Scripts held back by Delay JavaScript instead (no src in the HTML): ' . $delayed,
		);
		foreach ( array_slice( $other, 0, 5 ) as $u ) {
			$proof[] = 'Still blocking: ' . wp_html_excerpt( $u, 110, '...' );
		}
		if ( $count['defer'] ) {
			return array( 'pass', $count['defer'] . ' of ' . $total . ' script files on the home page have defer. Click through menus, sliders and forms to check they still work.', $proof );
		}
		return array( 'warn', 'None of the ' . $total . ' script files has defer. That is normal when all of them are excluded, async or module, but check the list.', $proof );
	}

	private static function minify_html_test() {
		if ( ! SLC_Settings::get( 'minify_html' ) ) {
			return array( 'skip', 'Minify HTML is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home  = self::home();
		$a     = SLC_Optimizer::audit_html_min( $home['body'] );
		$proof = array( 'Address tested: ' . $home['url'], 'Page size: ' . size_format( $a['bytes'], 1 ), 'Comments left: ' . count( $a['comments'] ), 'Pieces of text with a line break or extra spaces: ' . $a['runs'], 'Closing html tag: ' . ( $a['closed'] ? 'yes' : 'no' ) );
		foreach ( array_slice( $a['comments'], 0, 5 ) as $c ) {
			$proof[] = 'Comment: ' . $c;
		}
		foreach ( $a['samples'] as $t ) {
			$proof[] = 'Spaced text: ' . $t;
		}
		if ( $a['skipped'] ) {
			return array( 'warn', 'The home page is bigger than 3 MB, so Minify HTML leaves it alone.', $proof );
		}
		if ( ! $a['closed'] ) {
			return array( 'fail', 'The closing html tag is missing from the home page, so it may have been cut short. Turn Minify HTML off and clear the cache to compare.', $proof );
		}
		if ( $a['comments'] || $a['runs'] ) {
			return array( 'fail', 'The home page still has ' . count( $a['comments'] ) . ' comment(s) and ' . $a['runs'] . ' piece(s) of text with extra whitespace. Clear the cache and test again.', $proof );
		}
		return array( 'pass', 'The home page (' . size_format( $a['bytes'], 1 ) . ') has no comments and no extra whitespace between its tags.', $proof );
	}

	private static function critical_css() {
		if ( ! SLC_Settings::get( 'critical_css' ) ) {
			return array( 'skip', 'Critical CSS is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		if ( in_array( 'critical', self::home_skips(), true ) ) {
			return array( 'skip', 'Critical CSS is switched off for the home page.' );
		}
		$home = self::home();
		$url  = home_url( '/' );
		$page = self::live_markup( $home['body'] );
		if ( SLC_Settings::get( 'unused_css' ) && false !== strpos( $page, 'data-slc-used="1"' ) ) {
			return array( 'skip', 'Unused CSS already replaces the stylesheets of the home page, so critical CSS is not inlined there on purpose. Check it with the Unused CSS test.' );
		}

		// What should be inlined.
		$source   = 'the file generated for the home page';
		$expected = SLC_Cache::mobile_enabled() ? SLC_Critical::stored_css( $url, 'desktop' ) : '';
		if ( '' === $expected ) {
			$expected = SLC_Critical::stored_css( $url );
		}
		if ( '' === $expected ) {
			$expected = trim( (string) SLC_Settings::get( 'critical_fallback' ) );
			$source   = 'your fallback CSS';
		}
		$proof = array( 'Address tested: ' . $home['url'] );
		if ( '' === $expected ) {
			$proof[] = 'Critical CSS saved for the home page: none. Fallback CSS: none.';
			return array( 'warn', 'No critical CSS was generated for the home page and there is no fallback CSS, so Speedlane leaves the page as it is. Generate it on the Critical CSS tab.', $proof );
		}
		$proof[] = 'Expected to be inlined: ' . size_format( strlen( $expected ) ) . ' from ' . $source;

		preg_match_all( '#<style\b[^>]*\bid\s*=\s*["\']slc-critical-css["\'][^>]*>(.*?)</style>#is', $page, $m );
		preg_match_all( '#<link\b[^>]*\brel\s*=\s*["\']?stylesheet[^>]*>#i', $page, $links );
		$async     = (int) preg_match_all( '#<link\b[^>]*\bonload\s*=\s*["\']this\.onload=null;this\.media=#i', $page );
		$blocking  = count( $links[0] ) - $async;
		$proof[]   = 'Inline styles with the id slc-critical-css in the HTML: ' . count( $m[1] );
		$proof[]   = 'Stylesheet links: ' . count( $links[0] ) . ', loading without blocking: ' . $async . ', still blocking: ' . max( 0, $blocking );
		if ( ! $m[1] ) {
			if ( ! $links[0] ) {
				return array( 'warn', 'The home page has no stylesheet link to make non-blocking, so no critical style is added.', $proof );
			}
			return array( 'fail', 'The critical CSS is not in the home page. The saved copy of the page may be older than the CSS (clear the cache and test again), or every stylesheet is on the list that must stay as it is.', $proof );
		}
		$inline  = trim( $m[1][0] );
		$proof[] = 'Inline critical CSS: ' . size_format( strlen( $inline ) ) . ', rules: ' . substr_count( $inline, '{' ) . ', braces balanced: ' . ( substr_count( $inline, '{' ) === substr_count( $inline, '}' ) ? 'yes' : 'no' );
		if ( '' === $inline || false === strpos( $inline, '{' ) ) {
			return array( 'fail', 'The inline critical style is in the page, but it is empty or holds no CSS rules.', $proof );
		}
		$first_link = $links[0] ? strpos( $page, $links[0][0] ) : false;
		$at         = strpos( $page, 'id="slc-critical-css"' );
		if ( false === $at ) {
			$at = strpos( $page, "id='slc-critical-css'" );
		}
		$proof[] = 'Before the first stylesheet link: ' . ( false === $first_link || ( false !== $at && $at < $first_link ) ? 'yes' : 'no' );
		if ( count( $m[1] ) > 1 ) {
			return array( 'warn', 'The critical style is in the page ' . count( $m[1] ) . ' times (another plugin or a cache layer may add it as well).', $proof );
		}
		if ( substr_count( $inline, '{' ) !== substr_count( $inline, '}' ) ) {
			return array( 'warn', 'The inline critical CSS has unbalanced braces, so it may be cut off. Generate it again.', $proof );
		}
		if ( $async < 1 ) {
			return array( 'warn', 'The critical style is there, but no stylesheet loads without blocking, so the page still waits for its stylesheets.', $proof );
		}
		if ( $inline !== $expected ) {
			return array( 'warn', 'The inline critical CSS is not the same as the saved one (' . size_format( strlen( $inline ) ) . ' against ' . size_format( strlen( $expected ) ) . '). The page was saved before the CSS was generated again, or a filter changes it. Clear the cache and test again.', $proof );
		}
		return array( 'pass', 'The critical CSS (' . size_format( strlen( $inline ) ) . ') is inlined and ' . $async . ' stylesheet(s) load without blocking.', $proof );
	}

	/** The home page check, plus every page whose result is out of date. */
	private static function unused_css() {
		$result = self::unused_css_home();
		$total  = 'skip' === $result[0] ? 0 : count( SLC_Unused::stale() );
		if ( ! $total ) {
			return $result;
		}
		$proof   = isset( $result[2] ) ? (array) $result[2] : array();
		$proof[] = 'Pages out of date: ' . $total;
		foreach ( SLC_Unused::stale_lines( 20 ) as $line ) {
			$proof[] = $line;
		}
		if ( $total > 20 ) {
			$proof[] = 'And ' . ( $total - 20 ) . ' more.';
		}
		$state = 'pass' === $result[0] ? 'warn' : $result[0];
		return array( $state, $result[1] . ' ' . $total . ( 1 === $total ? ' page is' : ' pages are' ) . ' out of date (see the evidence).', $proof );
	}

	private static function unused_css_home() {
		if ( ! SLC_Settings::get( 'unused_css' ) ) {
			return array( 'skip', 'Unused CSS removal is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		if ( in_array( 'unusedcss', self::home_skips(), true ) ) {
			return array( 'skip', 'Unused CSS removal is switched off for the home page.' );
		}
		$home  = self::home();
		$url   = home_url( '/' );
		$data  = SLC_Unused::stored( $url );
		$proof = array( 'Address tested: ' . $home['url'] );
		if ( ! $data ) {
			$proof[] = 'Result saved for the home page: none.';
			return array( 'warn', 'No unused-CSS result was generated for the home page, so it is left as it is. Generate it on the Critical CSS tab.', $proof );
		}
		$saved  = array();
		$hashes = array();
		$bytes  = 0;
		$empty  = array();
		foreach ( $data['parts'] as $part ) {
			if ( ! is_array( $part ) || ! isset( $part['href'], $part['css'] ) || ! is_string( $part['css'] ) ) {
				continue;
			}
			if ( isset( $part['h'] ) && is_string( $part['h'] ) ) {
				$hashes[ (string) $part['href'] ] = $part['h'];
			}
			$saved[ (string) $part['href'] ] = $part['css'];
			$bytes                          += strlen( $part['css'] );
			if ( '' === trim( $part['css'] ) ) {
				$empty[] = (string) $part['href'];
			}
		}
		$before  = isset( $data['before'] ) ? (int) $data['before'] : 0;
		$proof[] = 'Saved result: ' . count( $saved ) . ' stylesheet(s), ' . size_format( $bytes ) . ( $before ? ' (about ' . size_format( $before ) . ' before)' : '' ) . ', saved ' . human_time_diff( (int) ( isset( $data['time'] ) ? $data['time'] : 0 ) ) . ' ago, empty: ' . count( $empty );
		if ( ! $saved || ! $bytes ) {
			return array( 'fail', 'The saved result is empty: every stylesheet was reduced to nothing. That means the extraction went wrong. Generate the page again on the Critical CSS tab.', $proof );
		}

		$page = self::live_markup( $home['body'] );
		preg_match_all( '#<style\b[^>]*\bdata-slc-used\s*=\s*["\']1["\'][^>]*>(.*?)</style>#is', $page, $m );
		$live       = count( $m[1] );
		$live_bytes = 0;
		$live_empty = 0;
		foreach ( $m[1] as $css ) {
			$live_bytes += strlen( trim( $css ) );
			if ( '' === trim( $css ) ) {
				++$live_empty;
			}
		}
		$proof[] = 'Reduced styles (data-slc-used) in the HTML: ' . $live . ', together ' . size_format( $live_bytes ) . ', empty: ' . $live_empty;
		foreach ( array_slice( $empty, 0, 4 ) as $href ) {
			$proof[] = 'Reduced to nothing (the page uses none of it): ' . wp_html_excerpt( $href, 110, '...' );
		}
		if ( ! $live ) {
			return array( 'fail', 'A result is saved, but the home page holds none of it. Either the saved copy of the page is older than the result (clear the cache and test again), or every stylesheet changed its version number so none of the result is used. Generate the page again on the Critical CSS tab.', $proof );
		}
		if ( ! $live_bytes ) {
			return array( 'fail', 'The reduced styles are in the page, but all of them are empty, so the page would have no CSS from these stylesheets.', $proof );
		}

		// What should happen to each saved stylesheet, judged on the page as WordPress built it (the same page with ?noslc).
		$plan      = null;
		$plan_note = '';
		$res       = self::fetch( add_query_arg( 'noslc', '1', home_url( '/' ) ) );
		if ( is_wp_error( $res ) ) {
			$plan_note = 'The page without Speedlane could not be requested: ' . $res->get_error_message();
		} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			$plan_note = 'The page without Speedlane answered HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . '.';
		} else {
			$plan = SLC_Unused::explain( (string) wp_remote_retrieve_body( $res ), array_keys( $saved ), $hashes );
		}

		// A full stylesheet that is still linked although it should have been replaced.
		$expect = $plan ? array_keys( array_filter( $plan, function ( $p ) { return 'reduced' === $p[0]; } ) ) : array_keys( $saved );
		preg_match_all( '#<link\b[^>]*>#i', $page, $links );
		$full = array();
		foreach ( $links[0] as $tag ) {
			if ( ! preg_match( '#\brel\s*=\s*["\']?stylesheet#i', $tag ) || ! preg_match( '#\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $tag, $h ) ) {
				continue;
			}
			$norm = SLC_Unused::norm_href( '' !== $h[1] ? $h[1] : ( isset( $h[2] ) ? $h[2] : '' ) );
			if ( '' !== $norm && in_array( $norm, $expect, true ) ) {
				$full[] = $norm;
			}
		}

		if ( ! $plan ) {
			// The comparison page is not available: only the counts can be judged.
			$proof[] = 'Why a stylesheet was not reduced could not be checked: ' . $plan_note;
			foreach ( array_slice( $full, 0, 4 ) as $href ) {
				$proof[] = 'Full stylesheet still linked: ' . wp_html_excerpt( $href, 110, '...' );
			}
			if ( $live < count( $saved ) ) {
				return array( 'warn', 'Only ' . $live . ' of the ' . count( $saved ) . ' saved reduced styles are in the page.', $proof );
			}
			if ( $full ) {
				return array( 'warn', count( $full ) . ' full stylesheet(s) are still linked next to their reduced copy, so the page loads that CSS twice.', $proof );
			}
			return array( 'pass', $live . ' stylesheet(s) were replaced by their reduced copy (' . size_format( $live_bytes ) . ( $before ? ', about ' . size_format( $before ) . ' before' : '' ) . ').', $proof );
		}

		$groups = array( 'reduced' => array(), 'skipped' => array(), 'version' => array(), 'edited' => array(), 'absent' => array() );
		foreach ( $plan as $href => $p ) {
			$groups[ $p[0] ][ $href ] = $p[1];
		}
		$proof[] = 'Saved stylesheets: ' . count( $groups['reduced'] ) . ' should be reduced, ' . count( $groups['skipped'] ) . ' are left in full on purpose, ' . count( $groups['version'] ) . ' have a new version, ' . count( $groups['edited'] ) . ' were edited without a new version, ' . count( $groups['absent'] ) . ' are no longer in the page';
		foreach ( array_slice( $groups['skipped'], 0, 6, true ) as $href => $why ) {
			$proof[] = 'Left in full on purpose (' . $why . '): ' . wp_html_excerpt( $href, 110, '...' );
		}
		foreach ( array_slice( $groups['version'], 0, 6, true ) as $href => $new ) {
			$proof[] = 'New version, loads in full: saved ' . wp_html_excerpt( $href, 90, '...' ) . ' / page now ' . wp_html_excerpt( $new, 90, '...' );
		}
		foreach ( array_slice( $groups['edited'], 0, 6, true ) as $href => $unused ) {
			$proof[] = 'File edited without a new version, loads in full: ' . wp_html_excerpt( $href, 110, '...' );
		}
		foreach ( array_slice( $groups['absent'], 0, 6, true ) as $href => $unused ) {
			$proof[] = 'No longer in the page: ' . wp_html_excerpt( $href, 110, '...' );
		}
		foreach ( array_slice( $full, 0, 4 ) as $href ) {
			$proof[] = 'Full stylesheet still linked: ' . wp_html_excerpt( $href, 110, '...' );
		}

		$should = count( $groups['reduced'] );
		if ( $live < $should ) {
			return array( 'warn', 'Only ' . $live . ' of the ' . $should . ' stylesheets that should be reduced are in the page. The saved copy of the page is probably older than the result: clear the cache and test again.', $proof );
		}
		if ( $full ) {
			return array( 'warn', count( $full ) . ' full stylesheet(s) are still linked next to their reduced copy, so the page loads that CSS twice.', $proof );
		}
		$changed = count( $groups['version'] ) + count( $groups['edited'] ) + count( $groups['absent'] );
		if ( $changed ) {
			return array( 'warn', $live . ' stylesheet(s) use their reduced copy. ' . $changed . ' changed since the result was made (' . count( $groups['version'] ) . ' new version, ' . count( $groups['edited'] ) . ' edited in place, ' . count( $groups['absent'] ) . ' no longer in the page) and ' . ( 1 === $changed ? 'loads' : 'load' ) . ' in full, so the page works but is heavier than it could be. Generate the page again on the Critical CSS tab.', $proof );
		}
		$note = $groups['skipped'] ? ' ' . count( $groups['skipped'] ) . ' more ' . ( 1 === count( $groups['skipped'] ) ? 'is' : 'are' ) . ' left in full on purpose (see the evidence).' : '';
		return array( 'pass', $live . ' stylesheet(s) were replaced by their reduced copy (' . size_format( $live_bytes ) . ( $before ? ', about ' . size_format( $before ) . ' before' : '' ) . ').' . $note . ( $live_empty ? ' ' . $live_empty . ' of them ' . ( 1 === $live_empty ? 'is' : 'are' ) . ' empty because the page does not use that stylesheet (see the evidence).' : '' ), $proof );
	}

	/** One page's Elementor files as SLC_ElAssets::audit() sees them, or null when the HTML cannot be read. */
	private static function el_page( $html ) {
		return SLC_ElAssets::audit( (string) $html );
	}

	private static function elementor_assets() {
		if ( ! SLC_Settings::get( 'el_assets' ) ) {
			return array( 'skip', 'Elementor asset unloading is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home = self::home();
		if ( false === stripos( $home['body'], 'elementor' ) ) {
			return array( 'skip', 'The home page is not built with Elementor, so there is nothing to unload.' );
		}

		if ( in_array( 'elassets', self::home_skips(), true ) ) { // Switched off for the home page itself.
			return array( 'skip', 'Elementor asset unloading is switched off for the home page, so Elementor\'s files are expected there.' );
		}

		$live = self::el_page( $home['body'] );
		if ( null === $live ) {
			return array( 'warn', 'The home page HTML could not be read.' );
		}

		// The same page without Speedlane: what Elementor printed.
		$orig_note = '';
		$orig      = null;
		$res       = self::fetch( add_query_arg( 'noslc', '1', home_url( '/' ) ) );
		if ( is_wp_error( $res ) ) {
			$orig_note = 'The page without Speedlane could not be requested: ' . $res->get_error_message();
		} elseif ( 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			$orig_note = 'The page without Speedlane answered HTTP ' . (int) wp_remote_retrieve_response_code( $res ) . '.';
		} else {
			$orig = self::el_page( wp_remote_retrieve_body( $res ) );
			if ( null === $orig ) {
				$orig_note = 'The page without Speedlane could not be read.';
			}
		}

		$keep     = array_map( 'strtolower', SLC_Settings::lines( 'el_assets_keep' ) );
		$unloaded = array();
		$left     = array(); // Should be gone, is not.
		$kept     = array(); // Still there, for a reason.
		$lost     = array(); // Gone although the page seems to need it.
		$preloads = array();
		$absent   = array();
		$proof    = array(
			'Address tested: ' . $home['url'],
			'Page without Speedlane (?noslc): ' . ( $orig ? 'read' : 'not available (' . $orig_note . ')' ),
		);
		foreach ( SLC_ElAssets::kinds() as $kind => $def ) {
			$label  = $def[0];
			$now    = $live['found'][ $kind ];
			$before = $orig ? $orig['found'][ $kind ] : array();
			$needed = ! empty( $live['need'][ $kind ] ) || ( $orig && ! empty( $orig['need'][ $kind ] ) );
			$sheets = array_filter(
				$now,
				function ( $f ) {
					return in_array( $f[1], array( 'stylesheet', 'script' ), true );
				}
			);
			$proof[] = $label . ': ' . ( $orig ? count( $before ) . ' file(s) without Speedlane' : 'not counted' ) . ', ' . count( $now ) . ' in the HTML now, page ' . ( $needed ? 'shows a sign of needing it' : 'shows no sign of needing it' );

			if ( ! $now ) {
				if ( $orig && $before ) {
					if ( $needed ) {
						$lost[] = $label;
					} else {
						$unloaded[] = $label;
					}
				} elseif ( $orig ) {
					$absent[] = $label;
				}
				continue;
			}
			foreach ( $now as $f ) {
				if ( ! in_array( $f[1], array( 'stylesheet', 'script' ), true ) ) {
					$preloads[] = $label . ' (' . $f[1] . '): ' . wp_html_excerpt( $f[0], 110, '...' );
				}
			}
			if ( ! $sheets ) {
				if ( $orig && $before && ! $needed ) {
					$unloaded[] = $label; // The files went; only a preload is left (listed below).
				}
				continue;
			}
			$why = '';
			if ( $needed ) {
				$why = 'the page shows a sign of needing it';
			} else {
				foreach ( $sheets as $f ) {
					if ( SLC_ElAssets::kept( $kind, $f[0], $keep ) ) {
						$why = 'it is on your keep list';
					} elseif ( $f[2] ) {
						$why = 'it is marked data-slc-skip or is a stylesheet Speedlane leaves alone';
					} else {
						$why = '';
						break;
					}
				}
			}
			if ( '' !== $why ) {
				$kept[] = $label . ' (' . $why . ')';
				continue;
			}
			foreach ( $sheets as $f ) {
				$left[] = $label . ': ' . wp_html_excerpt( $f[0], 110, '...' );
			}
		}
		foreach ( array_slice( $unloaded, 0, 6 ) as $l ) {
			$proof[] = 'Unloaded, absent from the HTML: ' . $l;
		}
		foreach ( array_slice( $kept, 0, 6 ) as $l ) {
			$proof[] = 'Kept on purpose: ' . $l;
		}
		foreach ( array_slice( $absent, 0, 6 ) as $l ) {
			$proof[] = 'Not printed by Elementor on this page: ' . $l;
		}
		foreach ( array_slice( $left, 0, 6 ) as $l ) {
			$proof[] = 'Should be gone but is still in the HTML: ' . $l;
		}
		foreach ( array_slice( $lost, 0, 6 ) as $l ) {
			$proof[] = 'Absent although the page seems to need it: ' . $l;
		}
		foreach ( array_slice( $preloads, 0, 6 ) as $l ) {
			$proof[] = 'Preload left in the page: ' . $l;
		}

		if ( $left ) {
			return array( 'fail', count( $left ) . ' Elementor file(s) that this page does not need are still in the HTML. If you switched the option on recently, clear the cache and test again: the saved copy may be older.', $proof );
		}
		if ( $lost ) {
			return array( 'warn', implode( ', ', $lost ) . ' is missing from the page, although the page seems to need it. Look at the page for a missing icon, slider or animation.', $proof );
		}
		if ( $preloads ) {
			return array( 'warn', 'The files are unloaded, but the page still preloads ' . count( $preloads ) . ' file(s) of a kind that was removed, so the browser downloads them for nothing.', $proof );
		}
		if ( ! $orig ) {
			return array( 'warn', 'No unneeded file is left in the HTML, but the page without Speedlane could not be read, so absent files cannot be told from files Elementor never loaded. ' . $orig_note, $proof );
		}
		if ( $unloaded ) {
			return array( 'pass', implode( ', ', $unloaded ) . ' ' . ( 1 === count( $unloaded ) ? 'is' : 'are' ) . ' in the page without Speedlane and not in the HTML now.' . ( $kept ? ' Kept on purpose: ' . implode( '; ', $kept ) . '.' : '' ), $proof );
		}
		if ( $kept ) {
			return array( 'warn', 'Nothing was unloaded on the home page: ' . implode( '; ', $kept ) . '. That is normal for a page with icons, sliders or animations.', $proof );
		}
		return array( 'skip', 'Elementor prints none of these files on the home page, so there is nothing to unload.', $proof );
	}

	private static function social_delay() {
		if ( ! SLC_Settings::get( 'delay_js' ) ) {
			return array( 'skip', 'Delay JavaScript is off, so the social widget list is not used.' );
		}
		$preset = SLC_Settings::delay_presets();
		if ( empty( $preset['social'][1] ) ) {
			return array( 'warn', 'The "Social widgets" keyword pack was not found in this version.' );
		}
		$words = (array) $preset['social'][1];
		$proof = array( 'Keywords of the Social widgets pack: ' . implode( ', ', $words ) );

		// 1. The pack works: made-up pages with a widget script of each kind are run through the optimizer with only Delay JavaScript on.
		$off = array();
		foreach ( SLC_Settings::schema() as $key => $def ) {
			if ( 'bool' === $def[0] ) {
				$off[ $key ] = 0;
			}
		}
		$scripts = '';
		$srcs    = array();
		foreach ( $words as $w ) {
			$src      = 'https://' . ( false !== strpos( $w, '/' ) ? ( 0 === strpos( $w, 'instagram.com' ) ? 'www.' : '' ) . $w : $w . '/widgets.js' );
			$srcs[]   = $src;
			$scripts .= '<script async src="' . $src . '"></script>';
		}
		$control = home_url( '/wp-content/plugins/elementor/assets/js/frontend.min.js' );
		$html    = '<!DOCTYPE html><html><head><title>t</title></head><body><p>x</p>' . $scripts . '<script src="' . $control . '"></script><script>window.slcMenu=1;</script></body></html>';
		SLC_Settings::override( array_merge( $off, array( 'delay_js' => 1, 'delay_keywords' => implode( "\n", $words ), 'preconnect_hosts' => '', 'dns_prefetch_hosts' => '', 'delay_timeout' => 10 ) ) );
		try {
			$out = SLC_Optimizer::process( $html );
		} finally {
			SLC_Settings::override( array() );
		}
		// Count script tags only: the loader script also contains the text type="slc/delay" in its selector.
		$delayed = preg_match_all( '#<script\b[^>]*\stype="slc/delay"#', $out );
		$kept    = 0;
		foreach ( $srcs as $s ) {
			if ( false !== strpos( $out, 'data-slc-src="' . $s . '"' ) ) {
				++$kept;
			}
		}
		$other_ok = false !== strpos( $out, 'src="' . $control . '"' ) && false !== strpos( $out, '<script>window.slcMenu=1;</script>' );
		$proof[]  = 'Test page with ' . count( $srcs ) . ' social widget script(s), one Elementor script and one inline menu script: delayed ' . $delayed . ', original address kept for ' . $kept . ', other scripts untouched: ' . ( $other_ok ? 'yes' : 'no' );
		if ( $delayed !== count( $srcs ) || $kept !== count( $srcs ) || ! $other_ok ) {
			return array( 'fail', 'The social widget keywords did not delay exactly the widget scripts (' . $delayed . ' of ' . count( $srcs ) . ' delayed' . ( $other_ok ? '' : ', and another script was changed' ) . ').', $proof );
		}

		// 2. Your list and your home page.
		$mine    = SLC_Settings::lines( 'delay_keywords' );
		$missing = array_values( array_diff( array_map( 'strtolower', $words ), array_map( 'strtolower', $mine ) ) );
		$proof[] = 'Pack words that are on your "Which scripts to delay" list: ' . ( count( $words ) - count( $missing ) ) . ' of ' . count( $words );
		$home    = self::home();
		$loose   = array();
		if ( ! isset( $home['error'] ) ) {
			if ( preg_match_all( '#<script\b(?![^>]*type\s*=\s*["\']slc/)[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']#i', $home['body'], $m ) ) {
				foreach ( $m[1] as $src ) {
					foreach ( $words as $w ) {
						if ( false !== stripos( $src, $w ) ) {
							$loose[] = $src;
						}
					}
				}
			}
			$proof[] = 'Social widget scripts on your home page that load straight away: ' . count( $loose );
		}
		if ( $loose ) {
			return array( 'warn', 'The pack works, but your home page loads a social widget at once (' . wp_html_excerpt( $loose[0], 80, '...' ) . '). Add it to "Which scripts to delay" (the Social widgets button), save and clear the cache.', $proof );
		}
		return array( 'pass', 'The social widget keywords delay Twitter/X, Instagram, Pinterest and Google widget scripts and leave every other script alone' . ( $missing ? ' (the pack is not added to your list yet, and your home page has no such widget).' : '.' ), $proof );
	}

	private static function self_pingback() {
		if ( ! SLC_Settings::get( 'disable_self_pingback' ) ) {
			return array( 'skip', 'Stopping self-pingbacks is switched off.' );
		}
		if ( false === has_action( 'pre_ping', array( 'SLC_Extras', 'self_pingbacks' ) ) ) {
			return array( 'fail', 'The setting is on, but the pingback filter is not connected to WordPress.' );
		}
		$own1  = home_url( '/some-post/' );
		$own2  = home_url( '/?p=12' );
		$other = 'https://example.org/their-post/';
		$links = array( $own1, $other, $own2, 'https://example.net/?ref=' . rawurlencode( home_url() ) );
		$pung  = array();
		do_action_ref_array( 'pre_ping', array( &$links, &$pung, 0 ) ); // What WordPress runs before it sends pingbacks for a post.
		$links = array_values( $links );
		$proof = array(
			'Links in a made-up post: two of this site, two of other sites.',
			'Left to ping after WordPress ran its pingback filter: ' . ( $links ? implode( ', ', $links ) : '(none)' ),
		);
		if ( in_array( $own1, $links, true ) || in_array( $own2, $links, true ) ) {
			return array( 'fail', 'A link to this site would still be sent a pingback.', $proof );
		}
		if ( ! in_array( $other, $links, true ) || 2 !== count( $links ) ) {
			return array( 'fail', 'Links to other sites were removed too, or not all of them are left.', $proof );
		}
		return array( 'pass', 'Links to this site are removed from the pingback list and links to other sites are kept.', $proof );
	}

	private static function mixed_skip() {
		if ( ! SLC_Settings::get( 'fix_mixed_content' ) ) {
			return array( 'skip', 'The mixed-content fixer is off.' );
		}
		$lines = SLC_Settings::lines( 'fix_mixed_skip' );
		if ( ! $lines ) {
			return array( 'skip', 'The list "Websites to leave alone (mixed content)" is empty. Add a host name (for example cdn.example.com or *.example.com), save, and run this test again.' );
		}
		$mark  = wp_rand( 1000, 9999 );
		$hosts = array();
		foreach ( array_slice( $lines, 0, 5 ) as $line ) {
			$h = strtolower( trim( preg_replace( '#^(?:https?:)?//#i', '', $line ) ) );
			$h = preg_replace( '#[/:?].*$#', '', $h );
			if ( '' === $h ) {
				continue;
			}
			$hosts[ $line ] = 0 === strpos( $h, '*.' ) ? 'slc' . $mark . '.' . substr( $h, 2 ) : $h;
		}
		$control = 'slc-mixed-control-' . $mark . '.org';
		$html    = '<p>';
		foreach ( $hosts as $h ) {
			$html .= '<img src="http://' . $h . '/a.png">';
		}
		$html  .= '<img src="http://' . $control . '/a.png"></p>';
		$out    = SLC_Mixed::apply( $html );
		$proof  = array( 'Made-up page with one picture from each listed host and one from a host that is not listed.' );
		$wrong  = array();
		foreach ( $hosts as $line => $h ) {
			$stayed  = false !== strpos( $out, 'src="http://' . $h . '/a.png"' );
			$proof[] = 'List entry "' . $line . '" (tried with ' . $h . '): picture address ' . ( $stayed ? 'left on http:// as asked' : 'changed to https:// (WRONG)' );
			if ( ! $stayed ) {
				$wrong[] = $line;
			}
		}
		$fixed   = false !== strpos( $out, 'src="https://' . $control . '/a.png"' );
		$proof[] = 'A host that is not on the list: ' . ( $fixed ? 'changed to https://' : 'left on http:// (WRONG)' );
		if ( $wrong ) {
			return array( 'fail', 'A host on the skip list was still changed to https:// (' . $wrong[0] . '). That site may not speak https, so its pictures would break.', $proof );
		}
		if ( ! $fixed ) {
			return array( 'fail', 'A host that is not on the skip list was not changed to https://, so the fixer does not do its job.', $proof );
		}
		return array( 'pass', 'Hosts on the skip list stay on http:// and every other host is moved to https://.', $proof );
	}

	private static function assets_test() {
		$rules = (array) get_option( SLC_Assets::OPTION, array() );
		if ( ! $rules ) {
			return array( 'skip', 'You have not unloaded any file.' );
		}
		if ( SLC_Settings::get( 'safe_mode' ) ) {
			return array( 'warn', 'Safe mode is on, so the rules are paused.' );
		}
		$p      = wp_parse_url( home_url( '/' ) );
		$origin = $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		$proof  = array();
		$left   = 0;
		$proven = 0;
		foreach ( array_slice( $rules, 0, 3, true ) as $path => $items ) {
			$url    = $origin . rtrim( (string) $path, '*' );
			$normal = self::fetch( $url );
			$plain  = self::fetch( $url . '?noslc=1' );
			if ( is_wp_error( $normal ) || is_wp_error( $plain ) ) {
				return array( 'warn', 'Could not request ' . $url, $proof );
			}
			foreach ( $items as $item ) {
				list( $type, $handle ) = explode( ':', $item, 2 );
				$re = '#\sid=(["\'])' . preg_quote( $handle . '-' . $type, '#' ) . '\1#';
				if ( preg_match( $re, (string) wp_remote_retrieve_body( $normal ) ) ) {
					$left++;
					$proof[] = 'Still loading on ' . $path . ': ' . $item;
				} elseif ( preg_match( $re, (string) wp_remote_retrieve_body( $plain ) ) ) {
					$proven++;
					$proof[] = 'Unloaded on ' . $path . ': ' . $item;
				} else {
					$proof[] = 'Not on ' . $path . ' even without the rule: ' . $item;
				}
			}
		}
		if ( $left ) {
			return array( 'fail', $left . ' unloaded file(s) are still in the page. Clear the cache and test again.', $proof );
		}
		if ( ! $proven ) {
			return array( 'warn', 'None of these files appears on the tested pages even without the rules, so nothing could be proven.', $proof );
		}
		return array( 'pass', $proven . ' file(s) are confirmed unloaded.', $proof );
	}
}
