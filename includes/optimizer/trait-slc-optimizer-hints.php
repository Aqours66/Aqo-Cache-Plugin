<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Optimizer: link prefetch, Speculation Rules and the preconnect / DNS prefetch hints.
 * Moved out of class-slc-optimizer.php in 1.46.0 without any change to the code.
 */
trait SLC_Optimizer_Hints {

	/* ------------------------------------------------------------------
	 * Preload links on hover
	 * ------------------------------------------------------------------ */

	private static function prefetch_js() {
		$skip = array_merge( SLC_Settings::lines( 'cache_exclude_urls' ), array( '/wp-admin', '/wp-login.php', '/wp-json', '/feed', '/logout' ) );
		$json = wp_json_encode( array_values( array_unique( $skip ) ), JSON_HEX_TAG | JSON_HEX_AMP );
		$js   = <<<'JS'
(function(d){__SPEC__var t=d.createElement("link");if(!t.relList||!t.relList.supports||!t.relList.supports("prefetch"))return;
var c=navigator.connection;if(c&&(c.saveData||/2g/.test(c.effectiveType)))return;
var ex=__SKIP__.map(function(p){return new RegExp("^"+p.replace(/[.+?^${}()|[\]\\]/g,"\\$&").replace(/\*/g,".*"),"i")}),seen={},tm;
function find(e){var a=e.target&&e.target.closest?e.target.closest("a"):null;
if(!a||!a.href||a.origin!==location.origin||a.search||a.hasAttribute("download")||a.hasAttribute("data-slc-noprefetch")||(a.target&&a.target!=="_self"))return;
if(a.pathname===location.pathname||/\.[a-z0-9]{2,5}$/i.test(a.pathname))return;
for(var i=0;i<ex.length;i++){if(ex[i].test(a.pathname))return}
return a.href}
function go(u){if(!u||seen[u])return;seen[u]=1;var k=d.createElement("link");k.rel="prefetch";k.href=u;d.head.appendChild(k)}
d.addEventListener("mouseover",function(e){var u=find(e);if(!u)return;clearTimeout(tm);tm=setTimeout(function(){go(u)},65)},{passive:true});
d.addEventListener("mouseout",function(){clearTimeout(tm)},{passive:true});
d.addEventListener("touchstart",function(e){go(find(e))},{passive:true});
})(document);
JS;
		// With Speculation Rules on, browsers that support them do the prefetching; this script serves the rest.
		$spec = ! empty( self::$s['speculation_rules'] ) ? 'if(window.HTMLScriptElement&&HTMLScriptElement.supports&&HTMLScriptElement.supports("speculationrules"))return;' : '';
		return str_replace( array( '__SKIP__', '__SPEC__' ), array( $json, $spec ), $js );
	}

	/* ------------------------------------------------------------------
	 * Speculation Rules (instant navigation)
	 *
	 * One <script type="speculationrules"> that tells Chromium browsers to prefetch (or prerender) a same-site
	 * link shortly before it is opened. Document rules: no list of URLs is kept, the browser looks at the links
	 * on the page and applies the "where" conditions. Never added for logged-in visitors.
	 * ------------------------------------------------------------------ */

	/** The <script> tag, or '' when it must not be added. */
	private static function speculation_tag() {
		if ( is_user_logged_in() ) {
			return ''; // Per-user pages and admin links: never fetched ahead.
		}
		$rules = self::speculation_rules( self::$s );
		$json  = wp_json_encode( $rules, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS );
		if ( ! $json ) {
			return '';
		}
		return '<script type="speculationrules">' . $json . '</script>';
	}

	/** The rules as an array (the JSON of the tag). Public so tests and filters can look at it. */
	public static function speculation_rules( $s ) {
		$prefix = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ); // '' for a site in the root, '/blog' for a subfolder.

		$paths = array( '/wp-*.php', '/wp-admin/*', '/wp-content/*', '/wp-json/*', '/feed/*', '/logout*' );
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
				$path = wp_parse_url( (string) wc_get_page_permalink( $page ), PHP_URL_PATH );
				if ( $path && '/' !== $path ) {
					$paths[] = $path;
				}
			}
		}
		// The "Never cache these URLs" list and the exclude list of this feature.
		foreach ( array_merge( SLC_Settings::lines( 'cache_exclude_urls' ), SLC_Settings::lines( 'speculation_exclude' ) ) as $line ) {
			if ( 0 === strpos( $line, '/' ) && '/' !== $line ) {
				$paths[] = $line;
			}
		}

		$patterns = array();
		foreach ( $paths as $path ) {
			$base = rtrim( preg_replace( '/([+?:{}()\\\\])/', '\\\\$1', $path ), '/' );
			if ( '' === $base ) {
				continue;
			}
			$patterns[] = $prefix . $base;
			if ( '*' !== substr( $base, -1 ) ) {
				$patterns[] = $prefix . $base . '/*';
			}
		}
		$patterns[] = $prefix . '/*\\?(.+)'; // Any link with a query string (add-to-cart, nonces, search...).

		$mode      = 'prerender' === ( isset( $s['speculation_mode'] ) ? $s['speculation_mode'] : '' ) ? 'prerender' : 'prefetch';
		$eagerness = 'conservative' === ( isset( $s['speculation_eagerness'] ) ? $s['speculation_eagerness'] : '' ) ? 'conservative' : 'moderate';

		$rules = array(
			$mode => array(
				array(
					'where'     => array(
						'and' => array(
							array( 'href_matches' => $prefix . '/*' ),
							array( 'not' => array( 'href_matches' => array_values( array_unique( $patterns ) ) ) ),
							array( 'not' => array( 'selector_matches' => 'a[rel~="nofollow"], [data-slc-noprefetch], [data-slc-noprefetch] a' ) ),
						),
					),
					'eagerness' => $eagerness,
				),
			),
		);
		return apply_filters( 'slc_speculation_rules', $rules, $s );
	}

	/* ------------------------------------------------------------------
	 * Preconnect and DNS-prefetch hints
	 * ------------------------------------------------------------------ */

	/** "https://host", "//host" or "host" (+ optional "crossorigin") -> array( origin, crossorigin ) or false. */
	private static function parse_hint( $line ) {
		$parts = preg_split( '/\s+/', trim( $line ) );
		$raw   = $parts[0];
		$cross = isset( $parts[1] ) && 'crossorigin' === strtolower( $parts[1] );
		if ( ! preg_match( '#^(?:(https?:)?//)?([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(:\d+)?/?$#i', $raw, $m ) ) {
			return false;
		}
		$scheme = $m[1] ? strtolower( $m[1] ) : 'https:';
		return array( $scheme . '//' . strtolower( $m[2] ) . ( isset( $m[3] ) ? $m[3] : '' ), $cross );
	}

	private static function hints( $html ) {
		$s    = self::$s;
		$pre  = array(); // origin => crossorigin
		$dns  = array();
		$own  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		foreach ( SLC_Settings::lines( 'preconnect_hosts' ) as $line ) {
			$h = self::parse_hint( $line );
			if ( $h ) {
				$pre[ $h[0] ] = $h[1];
			}
		}
		foreach ( SLC_Settings::lines( 'dns_prefetch_hosts' ) as $line ) {
			$h = self::parse_hint( $line );
			if ( $h ) {
				$dns[ $h[0] ] = true;
			}
		}

		if ( ! empty( $s['hints_auto'] ) ) {
			// Scan only real tags: not comments, inline scripts or noscript blocks.
			$scan = preg_replace( '#<(noscript|template|textarea)\b.*?</\1>|<!--.*?-->#is', '', $html );
			$scan = null === $scan ? '' : $scan;
			if ( preg_match( '#<link\b[^>]*href=["\']?(?:https?:)?//fonts\.googleapis\.com#i', $scan ) ) {
				$pre['https://fonts.googleapis.com'] = false;
				$pre['https://fonts.gstatic.com']    = true;
			}
			if ( preg_match_all( '#<(?:script\b[^>]*\bsrc|link\b[^>]*\bhref)\s*=\s*["\']?((?:https?:)?//[^"\'\s>/]+)#i', $scan, $mm ) ) {
				foreach ( $mm[1] as $origin ) {
					$h = self::parse_hint( $origin );
					if ( ! $h || count( $dns ) >= 5 ) {
						continue;
					}
					$host = strtolower( (string) wp_parse_url( $h[0], PHP_URL_HOST ) );
					if ( $host !== $own && ! isset( $pre[ $h[0] ] ) ) {
						$dns[ $h[0] ] = true;
					}
				}
			}
		}

		// Skip anything the page already declares itself.
		$existing = array();
		if ( preg_match_all( '#<link\b[^>]*rel=["\']?(?:preconnect|dns-prefetch)[^>]*>#i', $html, $em ) ) {
			foreach ( $em[0] as $tag ) {
				$href = self::attr( $tag, 'href' );
				$h    = null === $href ? false : self::parse_hint( $href );
				if ( $h ) {
					$existing[ $h[0] ] = true;
				}
			}
		}

		$out = '';
		foreach ( $pre as $origin => $cross ) {
			if ( isset( $existing[ $origin ] ) || strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) ) === $own ) {
				continue;
			}
			$out .= '<link rel="preconnect" href="' . esc_url( $origin ) . '"' . ( $cross ? ' crossorigin' : '' ) . '>';
			unset( $dns[ $origin ] );
		}
		foreach ( array_keys( $dns ) as $origin ) {
			if ( isset( $existing[ $origin ] ) || isset( $pre[ $origin ] ) || strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) ) === $own ) {
				continue;
			}
			$out .= '<link rel="dns-prefetch" href="' . esc_url( $origin ) . '">';
		}
		self::$head .= $out;
		return $html;
	}

	/* ------------------------------------------------------------------
	 * Critical CSS: inline the CSS for the first screen, load the stylesheets without blocking
	 * ------------------------------------------------------------------ */

	/** Stylesheets that are safe to load late: files on this server and Google Fonts CSS. */
	private static function can_load_async( $href ) {
		if ( self::local_path( $href ) ) {
			return true;
		}
		$host = wp_parse_url( self::absolute_url( $href ), PHP_URL_HOST );
		return $host && 'fonts.googleapis.com' === strtolower( $host );
	}
}
