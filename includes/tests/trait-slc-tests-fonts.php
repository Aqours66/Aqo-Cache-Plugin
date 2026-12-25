<?php
defined( 'ABSPATH' ) || exit;

/**
 * Test tab, Web fonts. Used by SLC_Tests.
 */
trait SLC_Tests_Fonts {

	/** '' when a font file loads, else why not. */
	private static function font_problem( $url ) {
		$res = self::get_file( $url );
		if ( is_wp_error( $res ) ) {
			return $res->get_error_message();
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			return 'HTTP ' . $code;
		}
		$type = implode( ', ', (array) wp_remote_retrieve_header( $res, 'content-type' ) );
		return false !== stripos( $type, 'text/html' ) ? 'answers with a web page, not a font' : '';
	}

	/**
	 * Every piece of CSS on the home page: 'css' (list of array( text, base address, label, left alone )),
	 * 'google' (links to Google Fonts), 'bad' (stylesheets that could not be read), 'preloads' (font preload tags).
	 */
	private static function sheets( $html ) {
		if ( null !== self::$sheets ) {
			return self::$sheets;
		}
		$home = home_url( '/' );
		$out  = array( 'css' => array(), 'google' => array(), 'bad' => array(), 'preloads' => array(), 'left_out' => 0 );
		$live = preg_replace( '#<(script|noscript|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is', '', $html );
		$live = null === $live ? $html : $live;
		preg_match_all( '#<style\b[^>]*>(.*?)</style>#is', $live, $styles );
		foreach ( $styles[1] as $i => $css ) {
			$out['css'][] = array( $css, $home, 'style block ' . ( $i + 1 ), false );
		}
		$own = array( self::host_of( $home ) );
		if ( SLC_Settings::get( 'cdn_enabled' ) ) {
			$own[] = self::host_of( self::full_url( SLC_Settings::get( 'cdn_url' ), $home ) );
		}
		$read = 0;
		preg_match_all( '#<link\b[^>]*>#i', $live, $links );
		foreach ( $links[0] as $tag ) {
			if ( ! preg_match( '#\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')#i', $tag, $h ) ) {
				continue;
			}
			$url = self::full_url( '' !== $h[1] ? $h[1] : ( isset( $h[2] ) ? $h[2] : '' ), $home );
			if ( '' === $url ) {
				continue;
			}
			if ( preg_match( '#\srel\s*=\s*["\']?preload\b#i', $tag ) && preg_match( '#\sas\s*=\s*["\']?font\b#i', $tag ) ) {
				$out['preloads'][] = array( $url, 1 === preg_match( '#\scrossorigin\b#i', $tag ) );
				continue;
			}
			if ( ! preg_match( '#\srel\s*=\s*["\']?[^"\'>]*stylesheet#i', $tag ) ) {
				continue;
			}
			if ( 'fonts.googleapis.com' === self::host_of( $url ) ) {
				$out['google'][] = $url;
				continue;
			}
			if ( ! in_array( self::host_of( $url ), $own, true ) || $read >= 25 ) {
				++$out['left_out'];
				continue;
			}
			++$read;
			$res  = self::get_file( $url );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			if ( 200 !== $code ) {
				$out['bad'][] = $url . ' (' . ( $code ? 'HTTP ' . $code : 'no answer' ) . ')';
				continue;
			}
			$out['css'][] = array( (string) wp_remote_retrieve_body( $res ), $url, $url, 1 === preg_match( '#\s(?:integrity|data-slc-skip)\b#i', $tag ) );
		}
		self::$sheets = $out;
		return $out;
	}

	private static function font_swap() {
		if ( ! SLC_Settings::get( 'font_display' ) ) {
			return array( 'skip', 'Font display: swap is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home  = self::home();
		$s     = self::sheets( $home['body'] );
		$total = 0;
		$icons = 0;
		$bad   = array();
		$left  = array();
		foreach ( $s['css'] as $sheet ) {
			$a      = SLC_Optimizer::audit_font_faces( $sheet[0] );
			$total += $a['total'];
			$icons += $a['icons'];
			foreach ( $a['bad'] as $family ) {
				$line = $family . ' in ' . wp_html_excerpt( $sheet[2], 110, '...' );
				if ( $sheet[3] ) {
					$left[] = $line;
				} else {
					$bad[] = $line;
				}
			}
		}
		foreach ( $s['google'] as $url ) {
			++$total;
			if ( ! preg_match( '#[?&]display=(?:swap|fallback|optional)\b#i', $url ) ) {
				$bad[] = 'Google Fonts link ' . wp_html_excerpt( $url, 110, '...' );
			}
		}
		$proof = array( 'Address tested: ' . $home['url'], 'Font rules and Google links checked: ' . $total . ' (icon fonts left alone: ' . $icons . ')', 'Stylesheets from other sites or over the limit, not read: ' . $s['left_out'] );
		foreach ( array_slice( $bad, 0, 6 ) as $line ) {
			$proof[] = 'No swap: ' . $line;
		}
		foreach ( array_slice( $left, 0, 3 ) as $line ) {
			$proof[] = 'No swap, file protected by integrity or data-slc-skip: ' . $line;
		}
		foreach ( array_slice( $s['bad'], 0, 3 ) as $line ) {
			$proof[] = 'Could not read: ' . $line;
		}
		if ( $bad ) {
			return array( 'fail', count( $bad ) . ' font rule(s) can hide text while loading. Clear the cache and test again.', $proof );
		}
		if ( $s['bad'] ) {
			return array( 'warn', count( $s['bad'] ) . ' stylesheet(s) could not be read, so not every font was checked.', $proof );
		}
		if ( $left ) {
			return array( 'warn', count( $left ) . ' font rule(s) without swap are in files Speedlane does not change.', $proof );
		}
		return $total
			? array( 'pass', 'Text stays visible while the fonts load.', $proof )
			: array( 'skip', 'No web font was found on the home page.', $proof );
	}

	private static function google_fonts() {
		if ( ! SLC_Settings::get( 'local_google_fonts' ) ) {
			return array( 'skip', 'Host Google Fonts locally is off.' );
		}
		$why = self::blocked();
		if ( $why ) {
			return array( 'warn', $why );
		}
		$home    = self::home();
		$s       = self::sheets( $home['body'] );
		$files   = array();
		$imports = 0;
		foreach ( $s['css'] as $sheet ) {
			$imports += (int) preg_match_all( '#@import[^;]*fonts\.googleapis\.com#i', $sheet[0] );
			preg_match_all( '#url\(\s*["\']?([^"\')]*/cache/speedlane/fonts/[^"\')]+)#i', $sheet[0], $m );
			foreach ( $m[1] as $rel ) {
				$files[ self::full_url( $rel, $sheet[1] ) ] = true;
			}
		}
		$files      = array_keys( $files );
		$broken_css = preg_grep( '#/cache/speedlane/(?:fonts|min)/#', $s['bad'] );
		$broken     = array();
		foreach ( array_slice( $files, 0, 40 ) as $url ) {
			$problem = self::font_problem( $url );
			if ( '' !== $problem ) {
				$broken[] = $url . ' (' . $problem . ')';
			}
		}
		$proof = array( 'Address tested: ' . $home['url'], 'Links still pointing to Google: ' . count( $s['google'] ), '@import of Google Fonts in CSS: ' . $imports, 'Local font files named in the CSS: ' . count( $files ) . ', requested: ' . min( 40, count( $files ) ) . ', not loading: ' . count( $broken ) );
		foreach ( array_slice( array_merge( $s['google'], $broken_css, $broken ), 0, 6 ) as $line ) {
			$proof[] = 'Problem: ' . wp_html_excerpt( $line, 160, '...' );
		}
		if ( $s['google'] ) {
			return array( 'fail', count( $s['google'] ) . ' stylesheet link(s) still load from Google. The download may have failed, or the cached page is older than the setting.', $proof );
		}
		if ( $broken || $broken_css ) {
			return array( 'fail', 'Some local font files or stylesheets do not load. Clear the cache and test again.', $proof );
		}
		if ( $imports ) {
			return array( 'warn', 'A stylesheet imports Google Fonts with @import, which is not made local.', $proof );
		}
		if ( ! $files ) {
			return $s['bad']
				? array( 'warn', 'Some stylesheets could not be read, so no local font could be looked for.', $proof )
				: array( 'skip', 'No Google Fonts were found on the home page.', $proof );
		}
		if ( count( $files ) > 40 ) {
			return array( 'warn', 'The first 40 of ' . count( $files ) . ' local font files load; the rest were not checked.', $proof );
		}
		return array( 'pass', 'All ' . count( $files ) . ' local font files answer HTTP 200.', $proof );
	}

	private static function font_preload() {
		$listed = SLC_Settings::lines( 'preload_fonts' );
		$auto   = (bool) SLC_Settings::get( 'preload_fonts_auto' );
		$home   = self::home();
		if ( isset( $home['error'] ) || SLC_Settings::get( 'safe_mode' ) ) {
			return ( $listed || $auto ) ? array( 'warn', self::blocked() ) : array( 'skip', 'No font preload is set up.' );
		}
		$s     = self::sheets( $home['body'] );
		$found = array();
		foreach ( $s['preloads'] as $p ) {
			$found[ (string) wp_parse_url( $p[0], PHP_URL_PATH ) ] = $p;
		}
		if ( ! $listed && ! $found ) {
			return $auto ? array( 'warn', 'Automatic font preload is on, but it picked no font for the home page.' ) : array( 'skip', 'No font preload is set up.' );
		}
		$proof   = array( 'Address tested: ' . $home['url'], 'Font preload tags: ' . count( $found ) . ', fonts listed in your settings: ' . count( $listed ) );
		$missing = array();
		foreach ( $listed as $font ) {
			if ( ! isset( $found[ (string) wp_parse_url( self::full_url( $font, $home['url'] ), PHP_URL_PATH ) ] ) ) {
				$missing[] = $font;
				$proof[]   = 'Listed, but not preloaded in the page: ' . $font;
			}
		}
		$css    = implode( "\n", array_column( $s['css'], 0 ) );
		$broken = 0;
		$notes  = array();
		foreach ( $found as $path => $p ) {
			$problem = self::font_problem( $p[0] );
			$proof[] = wp_html_excerpt( $p[0], 110, '...' ) . ' -> ' . ( '' === $problem ? 'HTTP 200' : $problem );
			if ( '' !== $problem ) {
				++$broken;
				continue;
			}
			if ( ! $p[1] ) {
				$notes[] = 'no crossorigin, so the browser downloads it twice';
			}
			if ( false === strpos( $css, basename( $path ) ) ) {
				$notes[] = basename( $path ) . ' is not named in any stylesheet read';
			}
		}
		if ( $broken ) {
			return array( 'fail', $broken . ' preloaded font(s) do not load.', $proof );
		}
		if ( $missing ) {
			return array( 'fail', count( $missing ) . ' listed font(s) are not preloaded in the page. Clear the cache and test again.', $proof );
		}
		return $notes
			? array( 'warn', 'The preloaded fonts load, but: ' . implode( '; ', array_unique( $notes ) ) . '.', $proof )
			: array( 'pass', count( $found ) . ' preloaded font(s) load and are used.', $proof );
	}
}
