<?php
defined( 'ABSPATH' ) || exit;

/**
 * Finds the fonts a page really uses and offers them for "Load these fonts early".
 *
 * Two ways in, both using the same reader:
 *  - Automatic: while a page is built, its own style rules are read and the one or two most important
 *    web fonts (body text, headings) get a preload tag, next to the ones typed in by hand.
 *  - Detect button (Media & fonts tab): a page of your choice is fetched without Speedlane, the fonts found
 *    are listed, and the ticked ones are added to the "Load these fonts early" list.
 *
 * Without a real browser nothing can know what is on the first screen, so "important" is a close guess:
 * the families named for body, headings, paragraphs and the Elementor global fonts count most, only the
 * weights those rules use are kept, icon fonts and other alphabets (Cyrillic, Greek ...) are skipped.
 * Nothing here is ever downloaded: only addresses are read from files that are already on this server.
 */
class SLC_Fontscan {

	const MAX_FILES = 16;                // Stylesheets read per page.
	const MAX_BYTES = 614400;            // Largest stylesheet read (600 KB).
	const MAX_AUTO  = 4;

	private static $memo = array();

	public static function auto_enabled() {
		return (bool) SLC_Settings::get( 'preload_fonts_auto' );
	}

	/** How many fonts the automatic mode may add (1 to 4). */
	public static function auto_max() {
		return max( 1, min( self::MAX_AUTO, (int) SLC_Settings::get( 'preload_fonts_auto_max' ) ) );
	}

	/* ------------------------------------------------------------------
	 * Automatic mode (runs while a page is built, never on a cached hit)
	 * ------------------------------------------------------------------ */

	/** Addresses of the fonts to preload for this page, best first. */
	public static function auto_urls( $html ) {
		$out = array();
		foreach ( self::analyse( $html ) as $face ) {
			if ( ! in_array( $face['url'], $out, true ) ) {
				$out[] = $face['url'];
			}
			if ( count( $out ) >= self::auto_max() ) {
				break;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------
	 * Reading a page
	 * ------------------------------------------------------------------ */

	/**
	 * The web fonts a page uses, most important first: array( array( family, weight, url, score ), ... ).
	 */
	public static function analyse( $html ) {
		$sheets = self::stylesheets( (string) $html );
		if ( ! $sheets ) {
			return array();
		}
		$sig = '';
		foreach ( $sheets as $sheet ) {
			$sig .= md5( $sheet[0] ) . $sheet[1];
		}
		$sig = md5( $sig . SLC_VERSION );
		if ( isset( self::$memo[ $sig ] ) ) {
			return self::$memo[ $sig ];
		}
		$cached = get_transient( 'slc_fs_' . substr( $sig, 0, 20 ) );
		if ( is_array( $cached ) ) {
			self::$memo[ $sig ] = $cached;
			return $cached;
		}
		$result             = self::rank( $sheets );
		self::$memo[ $sig ] = $result;
		set_transient( 'slc_fs_' . substr( $sig, 0, 20 ), $result, 12 * HOUR_IN_SECONDS );
		return $result;
	}

	/** Every style block of the page as array( css, base address ): inline <style> blocks and local stylesheet files. */
	private static function stylesheets( $html ) {
		$sheets = array();
		$home   = trailingslashit( home_url() );
		if ( preg_match_all( '#<style\b[^>]*>(.*?)</style>#is', $html, $m ) ) {
			foreach ( $m[1] as $css ) {
				if ( false !== stripos( $css, 'font-family' ) || false !== stripos( $css, '@font-face' ) ) {
					$sheets[] = array( $css, $home );
				}
			}
		}
		$files = 0;
		if ( preg_match_all( '#<link\b[^>]*>#i', $html, $links ) ) {
			foreach ( $links[0] as $tag ) {
				if ( ! preg_match( '#\brel\s*=\s*(["\']?)[^"\'>]*stylesheet#i', $tag ) || ! preg_match( '#\bhref\s*=\s*(?:"([^"]+)"|\'([^\']+)\')#i', $tag, $h ) ) {
					continue;
				}
				$href = html_entity_decode( '' !== $h[1] ? $h[1] : $h[2], ENT_QUOTES );
				$abs  = self::absolute( $href );
				$path = $abs ? SLC_Optimizer::local_path( $abs ) : false;
				if ( ! $path || ! preg_match( '#\.css$#i', $path ) || filesize( $path ) > self::MAX_BYTES ) {
					continue;
				}
				$css = file_get_contents( $path );
				if ( false === $css || '' === $css ) {
					continue;
				}
				$sheets[] = array( $css, preg_replace( '/[?#].*$/', '', $abs ) );
				if ( ++$files >= self::MAX_FILES ) {
					break;
				}
			}
		}
		return $sheets;
	}

	/** "//host/x", "/x" -> a full https address. Relative paths (x.css) are not used by WordPress and are skipped. */
	private static function absolute( $url ) {
		$url = trim( (string) $url );
		if ( 0 === strpos( $url, '//' ) ) {
			return 'https:' . $url;
		}
		if ( 0 === strpos( $url, '/' ) ) {
			return self::origin( home_url() ) . $url;
		}
		return preg_match( '#^https?://#i', $url ) ? $url : false;
	}

	private static function origin( $url ) {
		$p = wp_parse_url( $url );
		return ( isset( $p['scheme'] ) ? $p['scheme'] : 'https' ) . '://' . ( isset( $p['host'] ) ? $p['host'] : '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
	}

	/** A font address from a stylesheet at $base, as a full address (or '' for data: and unusable ones). */
	private static function resolve( $base, $rel ) {
		$rel = trim( html_entity_decode( (string) $rel, ENT_QUOTES ), " \t\n\r\0\x0B\"'" );
		if ( '' === $rel || 0 === stripos( $rel, 'data:' ) ) {
			return '';
		}
		if ( 0 === strpos( $rel, '//' ) ) {
			return 'https:' . $rel;
		}
		if ( preg_match( '#^https?://#i', $rel ) ) {
			return $rel;
		}
		if ( 0 === strpos( $rel, '/' ) ) {
			return self::origin( $base ) . $rel;
		}
		$dir   = substr( $base, 0, (int) strrpos( $base, '/' ) + 1 );
		$parts = explode( '/', $dir . $rel );
		$out   = array();
		foreach ( $parts as $part ) {
			if ( '..' === $part && count( $out ) > 3 ) {
				array_pop( $out );
			} elseif ( '.' !== $part ) {
				$out[] = $part;
			}
		}
		return implode( '/', $out );
	}

	/* ------------------------------------------------------------------
	 * Faces, usage and ranking
	 * ------------------------------------------------------------------ */

	private static function is_icon_font( $family, $url ) {
		if ( preg_match( '#(awesome|\bicons?\b|icon-|-icon|glyph|fontello|material|symbol|dashicons|eicons|elementor|woocommerce|revicons|slick|swiper|linearicons|ionicons|themify|et-line|simple-line|bootstrap-icons|fa[-\s]?(?:brands|solid|regular))#i', $family ) ) {
			return true;
		}
		return 1 === preg_match( '#(fontawesome|fa-solid|fa-brands|fa-regular|/eicons|dashicons|/icons?/|/fonts/(?:star|WooCommerce))#i', $url );
	}

	/** A font-weight value as a number: "bold" -> 700, "300 700" -> 300 (range start). */
	private static function weight_of( $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( 'normal' === $value || '' === $value ) {
			return 400;
		}
		if ( 'bold' === $value ) {
			return 700;
		}
		return preg_match( '/^\d{3}/', $value, $m ) ? (int) $m[0] : 400;
	}

	/** How far a face's weight (maybe a range such as "100 900") is from $w: 0 when it covers it. */
	private static function distance( $value, $w ) {
		if ( preg_match( '/^(\d{3})\s+(\d{3})$/', trim( (string) $value ), $m ) ) {
			return $w < (int) $m[1] ? (int) $m[1] - $w : ( $w > (int) $m[2] ? $w - (int) $m[2] : 0 );
		}
		return abs( self::weight_of( $value ) - $w );
	}

	/** Cleaned family name for comparing: no quotes, lower case. */
	private static function fam( $name ) {
		return strtolower( trim( $name, " \t\n\r\0\x0B\"'" ) );
	}

	private static function rank( array $sheets ) {
		$faces = array(); // family => array( array( weight, url ), ... )
		$vars  = array(); // custom property => value (font-family ones only).
		$css   = '';
		foreach ( $sheets as $sheet ) {
			$text = preg_replace( '#/\*.*?\*/#s', '', (string) $sheet[0] );
			if ( null === $text ) {
				continue;
			}
			if ( preg_match_all( '#@font-face\s*\{([^}]*)\}#i', $text, $blocks ) ) {
				foreach ( $blocks[1] as $block ) {
					$face = self::read_face( $block, $sheet[1] );
					if ( $face ) {
						$faces[ $face['family'] ][] = $face;
					}
				}
			}
			$css .= preg_replace( '#@font-face\s*\{[^}]*\}#i', '', $text ) . "\n";
		}
		if ( ! $faces ) {
			return array();
		}
		if ( preg_match_all( '#(--[a-z0-9_-]*font-family[a-z0-9_-]*)\s*:\s*([^;}]+)#i', $css, $v, PREG_SET_ORDER ) ) {
			foreach ( $v as $row ) {
				$vars[ strtolower( $row[1] ) ] = trim( $row[2] );
			}
		}

		$score   = array(); // family => points
		$weights = array(); // family => weight => points
		$bump    = function ( $family, $points, $weight ) use ( &$score, &$weights ) {
			$score[ $family ]                = ( isset( $score[ $family ] ) ? $score[ $family ] : 0 ) + $points;
			$weights[ $family ][ $weight ]   = ( isset( $weights[ $family ][ $weight ] ) ? $weights[ $family ][ $weight ] : 0 ) + $points;
		};
		$known = array_keys( $faces );
		$first = function ( $list ) use ( $known, $vars ) {
			// First family of a font-family value that has a face; var(--x) is looked up once.
			if ( preg_match( '#^var\(\s*(--[a-z0-9_-]+)#i', trim( $list ), $m ) && isset( $vars[ strtolower( $m[1] ) ] ) ) {
				$list = $vars[ strtolower( $m[1] ) ];
			}
			foreach ( explode( ',', $list ) as $name ) {
				$name = self::fam( preg_replace( '#\s*!important\s*$#i', '', $name ) );
				if ( in_array( $name, $known, true ) ) {
					return $name;
				}
			}
			return '';
		};

		// Elementor's global fonts (set in Site Settings > Typography).
		if ( preg_match_all( '#--e-global-typography-(primary|secondary|text|accent)-font-family\s*:\s*([^;}]+)#i', $css, $g, PREG_SET_ORDER ) ) {
			foreach ( $g as $row ) {
				$name = $first( $row[2] );
				if ( '' !== $name ) {
					$bump( $name, in_array( strtolower( $row[1] ), array( 'primary', 'text' ), true ) ? 6 : 3, 'primary' === strtolower( $row[1] ) ? 700 : 400 );
				}
			}
		}
		// Ordinary rules: who uses which family, and at which weight.
		if ( preg_match_all( '#([^{}]+)\{([^{}]*font-family[^{}]*)\}#i', $css, $rules, PREG_SET_ORDER ) ) {
			foreach ( $rules as $rule ) {
				if ( ! preg_match( '#(?<![\w-])font-family\s*:\s*([^;]+)#i', $rule[2], $fm ) ) {
					continue;
				}
				$name = $first( $fm[1] );
				if ( '' === $name ) {
					continue;
				}
				$weight = preg_match( '#(?<![\w-])font-weight\s*:\s*([^;]+)#i', $rule[2], $wm ) ? self::weight_of( $wm[1] ) : 400;
				$points = 1;
				if ( preg_match( '#(^|[\s,>+~])(?:html|body|:root|h[1-3]|p|nav|button|\.elementor-heading-title|\.elementor-widget-text-editor|\.elementor-button|\.entry-title|\.site-title|\.menu-item|\.site-header)(?![\w-])#i', $rule[1] ) ) {
					$points = 5;
				}
				$bump( $name, $points, $weight );
			}
		}
		if ( ! $score ) {
			return array();
		}
		arsort( $score );

		$out  = array();
		$seen = array();
		foreach ( $score as $family => $points ) {
			$want = $weights[ $family ];
			arsort( $want );
			$picked = 0;
			foreach ( array_keys( $want ) as $w ) {
				$w    = (int) $w;
				$best = null;
				$gap  = 1000;
				foreach ( $faces[ $family ] as $face ) {
					$d = isset( $seen[ $face['url'] ] ) ? 1000 : self::distance( $face['weight_raw'], $w );
					if ( $d < $gap ) {
						$gap  = $d;
						$best = $face;
					}
				}
				if ( null === $best || $gap > 300 ) {
					continue;
				}
				$seen[ $best['url'] ] = true;
				$out[]                = array(
					'family' => $best['name'],
					'weight' => self::weight_of( $best['weight_raw'] ),
					'url'    => $best['url'],
					'score'  => $points + (int) $want[ $w ],
				);
				if ( ++$picked >= 2 ) {
					break;
				}
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);
		return $out;
	}

	/** One @font-face block as array( family, name, weight_raw, url ), or null when it is not worth loading early. */
	private static function read_face( $block, $base ) {
		if ( ! preg_match( '#font-family\s*:\s*([^;]+)#i', $block, $f ) ) {
			return null;
		}
		$name = trim( $f[1], " \t\n\r\0\x0B\"'" );
		if ( preg_match( '#font-style\s*:\s*(italic|oblique)#i', $block ) ) {
			return null;
		}
		if ( preg_match( '#unicode-range\s*:\s*([^;]+)#i', $block, $r ) && ! preg_match( '#U\+0*(?:0{1,4}-(?:00)?FF|0020-007E|0000-FFFF)#i', $r[1] ) ) {
			return null; // An accent-only or non-Latin slice of the family.
		}
		$url = '';
		if ( preg_match_all( '#url\(\s*([^)]+?)\s*\)\s*(?:format\(\s*["\']?([a-z0-9-]+)["\']?\s*\))?#i', $block, $u, PREG_SET_ORDER ) ) {
			foreach ( $u as $row ) {
				$path = strtolower( (string) wp_parse_url( trim( $row[1], " \t\"'" ), PHP_URL_PATH ) );
				if ( ( isset( $row[2] ) && 'woff2' === strtolower( $row[2] ) ) || preg_match( '#\.woff2$#', $path ) ) {
					$url = self::resolve( $base, $row[1] );
					break;
				}
			}
		}
		if ( '' === $url || self::is_icon_font( $name, $url ) ) {
			return null;
		}
		return array(
			'family'     => self::fam( $name ),
			'name'       => $name,
			'weight_raw' => preg_match( '#font-weight\s*:\s*([^;]+)#i', $block, $w ) ? trim( $w[1] ) : '400',
			'url'        => $url,
		);
	}

	/* ------------------------------------------------------------------
	 * The Detect button
	 * ------------------------------------------------------------------ */

	/* ------------------------------------------------------------------
	 * Panel (Media & fonts tab)
	 * ------------------------------------------------------------------ */

}
