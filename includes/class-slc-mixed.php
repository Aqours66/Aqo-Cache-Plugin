<?php
defined( 'ABSPATH' ) || exit;

/**
 * Mixed-content fixer.
 *
 * A page that is opened over https but still points at http:// pictures, styles or scripts shows a
 * "Not secure" warning, and the browser blocks (or quietly upgrades) those files. This is common after
 * moving a site to https, or when a proxy hides the https connection from WordPress.
 *
 * While a page is built for the cache, leftover http:// addresses of FILES the page loads are changed to
 * https://. Links to other pages (a href) are never touched, unless they point at this very site.
 *
 *  - This site's own addresses (home, site and the host of the request) are changed everywhere in the
 *    page, including inside scripts and JSON, in both the plain and the escaped (http:\/\/) form.
 *  - Other sites' addresses are changed only where a file is loaded: src, srcset, poster, the lazy-load
 *    data-* copies of those, <link> files and url( ) in style attributes and <style> blocks. Never in
 *    scripts, text or ordinary links.
 *  - Skipped: hosts the person listed, local and test hosts (localhost, .local, .test ...), plain IP
 *    addresses, and addresses with a port other than 80.
 *  - Nothing happens on a page that is not served over https.
 */
class SLC_Mixed {

	/** Attributes that load a file, on any tag. */
	const FILE_ATTRS = 'src|srcset|poster|data-src|data-srcset|data-lazy-src|data-lazy-srcset|data-original|data-bg|data-background|data-poster';

	private static $own = null;

	/** Filled only while leftovers() runs (the Test tab): array( 'fixable' => list, 'kept' => list ). */
	private static $report = null;

	public static function enabled() {
		return (bool) SLC_Settings::get( 'fix_mixed_content' ) && SLC_Cache::is_https();
	}

	public static function apply( $html ) {
		$out = self::transform( $html );
		if ( $out !== $html ) {
			SLC_Debug::log( 'cache', 'mixed content: http:// file addresses changed to https://' );
		}
		return $out;
	}

	/**
	 * For the Test tab: the http:// addresses a saved page still holds, found with the very same rules apply() uses.
	 * 'fixable' are addresses the fixer changes, so a saved page that still has them was saved before the option was
	 * switched on, or the fixer did not run. 'kept' are file addresses it leaves alone on purpose (a host on the skip
	 * list, a local or IP host, a special port). Nothing is changed, saved or logged. 'too_big' is true for a page
	 * the fixer never looks at (over 4 MB).
	 */
	public static function leftovers( $html ) {
		$out = array( 'fixable' => array(), 'kept' => array(), 'too_big' => strlen( $html ) > 4 * MB_IN_BYTES );
		if ( $out['too_big'] ) {
			return $out;
		}
		self::$report = array( 'fixable' => array(), 'kept' => array() );
		try {
			self::transform( $html );
			$out['fixable'] = self::$report['fixable'];
			$out['kept']    = self::$report['kept'];
		} finally {
			self::$report = null;
		}
		return $out;
	}

	/** Remember one address while leftovers() runs; a no-op in normal use. */
	private static function note( $kind, $url ) {
		if ( null !== self::$report && count( self::$report[ $kind ] ) < 200 && ! in_array( $url, self::$report[ $kind ], true ) ) {
			self::$report[ $kind ][] = $url;
		}
	}

	/** The work of apply(): returns the changed page. */
	private static function transform( $html ) {
		if ( false === stripos( $html, 'http:' ) || strlen( $html ) > 4 * MB_IN_BYTES ) {
			return $html;
		}

		// 1. This site's own addresses, everywhere (plain and JSON-escaped).
		foreach ( self::own_hosts() as $host ) {
			$q    = preg_quote( $host, '~' );
			if ( null !== self::$report && preg_match_all( '~http:\\\\?/\\\\?/' . $q . '(?![\w.:-])(?:\\\\/|[^\s"\'<>)\\\\])*~i', $html, $found ) ) {
				foreach ( $found[0] as $u ) {
					self::note( 'fixable', stripslashes( $u ) );
				}
			}
			$next = preg_replace( '~http:(\\\\?/\\\\?/)(' . $q . ')(?![\w.:-])~i', 'https:$1$2', $html );
			if ( is_string( $next ) ) {
				$html = $next;
			}
		}

		// 2. Files that other sites provide: only inside tags and style blocks.
		if ( false !== stripos( $html, 'http://' ) ) {
			$next = preg_replace_callback(
				'~(<style\b[^>]*>)(.*?)(</style\s*>)|(<script\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)(.*?)(</script\s*>)|<([a-z][a-z0-9-]*)\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~is',
				array( __CLASS__, 'tag' ),
				$html
			);
			if ( is_string( $next ) ) {
				$html = $next;
			}
		}

		return $html;
	}

	/** Callback: a <style> block, a <script> block (only its own tag is looked at), or one start tag. */
	public static function tag( $m ) {
		if ( isset( $m[1] ) && '' !== $m[1] ) {
			return $m[1] . self::css( $m[2] ) . $m[3];
		}
		if ( isset( $m[4] ) && '' !== $m[4] ) {
			return self::tag_attrs( 'script', $m[4] ) . $m[5] . $m[6]; // The script text itself is never touched.
		}
		return self::tag_attrs( strtolower( $m[7] ), $m[0] );
	}

	/** One start tag, as a whole string "<name ...>". */
	private static function tag_attrs( $name, $tag ) {
		if ( 'a' === $name || 'area' === $name || 'base' === $name ) {
			return $tag; // Links are not files: a visitor follows them, the browser does not load them.
		}
		$fix = function ( $a ) {
			$value = '' !== $a[2] ? $a[2] : ( isset( $a[3] ) ? $a[3] : '' );
			$quote = ( '' !== $a[2] || false === strpos( $a[0], "'" ) ) ? '"' : "'";
			return $a[1] . $quote . ( false !== stripos( $a[1], 'srcset' ) ? self::srcset( $value ) : self::url( $value ) ) . $quote;
		};
		$tag = preg_replace_callback( '~(\s(?:' . self::FILE_ATTRS . ')\s*=\s*)(?:"([^"]*)"|\'([^\']*)\')~i', $fix, $tag );
		if ( 'link' === $name && preg_match( '~\srel\s*=\s*["\']?[^"\'>]*\b(?:stylesheet|preload|prefetch|modulepreload|icon|apple-touch-icon|manifest|mask-icon)\b~i', $tag ) ) {
			$tag = preg_replace_callback( '~(\shref\s*=\s*)(?:"([^"]*)"|\'([^\']*)\')~i', $fix, $tag );
		}
		if ( false !== stripos( $tag, 'style' ) ) {
			$tag = preg_replace_callback(
				'~(\sstyle\s*=\s*)(?:"([^"]*)"|\'([^\']*)\')~i',
				function ( $a ) {
					$value = '' !== $a[2] ? $a[2] : ( isset( $a[3] ) ? $a[3] : '' );
					$quote = ( '' !== $a[2] || false === strpos( $a[0], "'" ) ) ? '"' : "'";
					return $a[1] . $quote . self::css( $value ) . $quote;
				},
				$tag
			);
		}
		return $tag;
	}

	/** One address (or anything else, which is returned unchanged). */
	public static function url( $value ) {
		$trim = ltrim( $value );
		if ( 0 !== stripos( $trim, 'http://' ) ) {
			return $value;
		}
		$lead = substr( $value, 0, strlen( $value ) - strlen( $trim ) );
		return $lead . ( self::ok( $trim ) ? 'https://' . substr( $trim, 7 ) : $trim );
	}

	/** A srcset: "http://a/x.jpg 1x, http://a/y.jpg 2x". */
	public static function srcset( $value ) {
		$next = preg_replace_callback(
			'~(^|[\s,])(http://[^\s,]+)~i',
			function ( $m ) {
				return $m[1] . ( self::ok( $m[2] ) ? 'https://' . substr( $m[2], 7 ) : $m[2] );
			},
			$value
		);
		return is_string( $next ) ? $next : $value;
	}

	/** CSS: url( http://... ) and @import "http://...". */
	public static function css( $css ) {
		if ( false === stripos( $css, 'http://' ) ) {
			return $css;
		}
		$next = preg_replace_callback(
			'~(url\(\s*["\']?|@import\s+["\'])(http://[^\s"\')]+)~i',
			function ( $m ) {
				return $m[1] . ( self::ok( $m[2] ) ? 'https://' . substr( $m[2], 7 ) : $m[2] );
			},
			$css
		);
		return is_string( $next ) ? $next : $css;
	}

	/** Whether an http:// address may be changed to https://. */
	private static function ok( $url ) {
		$yes = self::may_change( $url );
		self::note( $yes ? 'fixable' : 'kept', $url );
		return $yes;
	}

	/** The rules behind ok(). */
	private static function may_change( $url ) {
		if ( ! preg_match( '~^http://([^/:?#\s"\'<>]+)(:\d+)?~i', $url, $m ) ) {
			return false;
		}
		if ( ! empty( $m[2] ) && ':80' !== $m[2] ) {
			return false; // A special port is not known to speak https.
		}
		$host = strtolower( $m[1] );
		if ( false === strpos( $host, '.' ) || preg_match( '~^\d{1,3}(\.\d{1,3}){3}$~', $host ) ) {
			return false; // localhost, a bare server name, or an IP address.
		}
		if ( preg_match( '~\.(local|localhost|test|invalid|example|internal|lan|home)$~', $host ) ) {
			return false;
		}
		foreach ( self::skip_hosts() as $rule ) {
			if ( 0 === strpos( $rule, '*.' ) ) {
				$tail = substr( $rule, 1 );
				if ( $host === substr( $rule, 2 ) || substr( $host, -strlen( $tail ) ) === $tail ) {
					return false;
				}
			} elseif ( $host === $rule ) {
				return false;
			}
		}
		return true;
	}

	/** Host names the person said to leave alone, one per line. "*.example.com" covers its sub-domains. */
	private static function skip_hosts() {
		static $out = null;
		if ( null !== $out ) {
			return $out;
		}
		$out = array();
		foreach ( SLC_Settings::lines( 'fix_mixed_skip' ) as $line ) {
			$line = strtolower( trim( preg_replace( '#^(?:https?:)?//#i', '', $line ) ) );
			$line = preg_replace( '#[/:?].*$#', '', $line );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/** This site's own host names. */
	private static function own_hosts() {
		if ( null !== self::$own ) {
			return self::$own;
		}
		$hosts = array();
		foreach ( array( home_url(), site_url(), content_url() ) as $u ) {
			$h = wp_parse_url( $u, PHP_URL_HOST );
			if ( is_string( $h ) && '' !== $h ) {
				$hosts[] = strtolower( $h );
			}
		}
		if ( isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ) {
			$h = strtolower( preg_replace( '/:\d+$/', '', wp_unslash( $_SERVER['HTTP_HOST'] ) ) );
			if ( preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $h ) ) {
				$hosts[] = $h;
			}
		}
		$out = array();
		foreach ( array_unique( $hosts ) as $h ) {
			if ( false !== strpos( $h, '.' ) && ! preg_match( '~^\d{1,3}(\.\d{1,3}){3}$~', $h ) && ! preg_match( '~\.(local|localhost|test|invalid|example|internal|lan|home)$~', $h ) ) {
				$out[] = $h;
			}
		}
		self::$own = $out;
		return $out;
	}
}
