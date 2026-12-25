<?php
defined( 'ABSPATH' ) || exit;

/**
 * Preloads the CSS background image of the first Elementor section or container that has one.
 * Runs on the finished page, so the address matches what the browser would request anyway.
 */
class SLC_HeroBg {

	const LOOK_AT = 15; // Elements from the top of the page (a header template comes before the hero).

	/** $read( $href ) returns the CSS of a stylesheet, or '' when it is not a readable local file. */
	public static function apply( $html, $read ) {
		$clean = preg_replace( '#<(script|noscript|template|textarea)\b.*?</\1>|<!--.*?-->#is', '', $html );
		if ( null === $clean || ! preg_match_all( '#<[a-z][^>]*\sdata-id=["\']([a-z0-9]+)["\'][^>]*>#i', $clean, $els, PREG_SET_ORDER ) ) {
			return $html;
		}
		$sheets = self::sheets( $clean, $read );
		foreach ( array_slice( $els, 0, self::LOOK_AT ) as $el ) {
			if ( false !== strpos( $el[0], 'slc-lazybg' ) ) {
				break; // From here on backgrounds are lazy loaded on purpose.
			}
			$found = self::background( $el[1], $sheets );
			if ( $found ) {
				$tags = self::tags( $found );
				$out  = preg_replace_callback(
					'#<head\b[^>]*>#i',
					function ( $m ) use ( $tags ) {
						return $m[0] . $tags;
					},
					$html,
					1
				);
				return null === $out ? $html : $out;
			}
		}
		return $html;
	}

	/** Stylesheets in page order, as array( css, base address ). */
	private static function sheets( $html, $read ) {
		$out = array();
		preg_match_all( '#<link\b[^>]*>|<style\b[^>]*>(.*?)</style>#is', $html, $all, PREG_SET_ORDER );
		foreach ( $all as $m ) {
			if ( isset( $m[1] ) ) {
				$out[] = array( $m[1], '' );
			} elseif ( preg_match( '#\srel=["\']?stylesheet#i', $m[0] ) && preg_match( '#\shref=["\']([^"\']+)["\']#i', $m[0], $h ) ) {
				$href = html_entity_decode( $h[1], ENT_QUOTES );
				$css  = (string) call_user_func( $read, $href );
				if ( '' !== $css ) {
					$out[] = array( $css, $href );
				}
			}
		}
		return $out;
	}

	/** Max screen width (0 = all screens) => image address ('' = no image at that width). */
	public static function background( $id, $sheets ) {
		$found = array();
		$own   = '#\.elementor-element-' . preg_quote( $id, '#' ) . '(?![a-z0-9])(?:(?::not\([^)]*\))|\.[\w-]+)*\s*(?:$|,|>\s*\.elementor-motion-effects)#i';
		foreach ( $sheets as $sheet ) {
			list( $css, $base ) = $sheet;
			if ( false === strpos( $css, 'elementor-element-' . $id ) ) {
				continue;
			}
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
			preg_match_all( '#@media([^{]+)\{((?:[^{}]*\{[^{}]*\})*)\s*\}|([^{}@;]+)\{([^{}]*)\}#', $css, $blocks, PREG_SET_ORDER );
			foreach ( $blocks as $b ) {
				if ( '' !== $b[1] ) {
					// Only plain max-width rules (Elementor's tablet and phone breakpoints).
					if ( false !== stripos( $b[1], 'min-width' ) || ! preg_match( '#max-width\s*:\s*(\d+)px#i', $b[1], $w ) ) {
						continue;
					}
					preg_match_all( '#([^{}]+)\{([^{}]*)\}#', $b[2], $rules, PREG_SET_ORDER );
					$width = (int) $w[1];
				} else {
					$rules = array( array( '', $b[3], $b[4] ) );
					$width = 0;
				}
				foreach ( $rules as $rule ) {
					if ( ! preg_match( $own, trim( $rule[1] ) ) ) {
						continue;
					}
					if ( ! preg_match_all( '#(?<![\w-])background(?:-image)?\s*:((?:url\([^)]*\)|[^;])*)#i', $rule[2], $decl ) ) {
						continue;
					}
					$value = end( $decl[1] );
					if ( preg_match( '#url\(\s*["\']?([^"\')]+)["\']?\s*\)#i', $value, $u ) && 0 !== stripos( $u[1], 'data:' ) ) {
						$found[ $width ] = self::resolve( trim( $u[1] ), $base );
					} elseif ( preg_match( '#^\s*none\b#i', $value ) ) {
						$found[ $width ] = '';
					}
				}
			}
		}
		return array_filter( $found, 'strlen' ) ? $found : array();
	}

	private static function resolve( $url, $base ) {
		if ( '' === $base || preg_match( '#^(?:[a-z]+:|/)#i', $url ) ) {
			return $url;
		}
		$dir = preg_replace( '#[^/]*(?:\?.*)?$#', '', $base );
		while ( 0 === strpos( $url, '../' ) ) {
			$url = substr( $url, 3 );
			$dir = preg_replace( '#[^/]+/$#', '', $dir );
		}
		return $dir . $url;
	}

	/** One preload per screen range, so a phone never downloads the desktop picture. */
	private static function tags( $found ) {
		$widths = array_keys( $found );
		sort( $widths );
		$max = array_values( array_diff( $widths, array( 0 ) ) );
		if ( in_array( 0, $widths, true ) ) {
			$max[] = 0; // The unrestricted rule covers everything above the breakpoints.
		}
		$out = '';
		$min = 0;
		foreach ( $max as $w ) {
			$media = array();
			if ( $min ) {
				$media[] = '(min-width: ' . $min . 'px)';
			}
			if ( $w ) {
				$media[] = '(max-width: ' . $w . 'px)';
				$min     = $w + 1;
			}
			$url = isset( $found[ $w ] ) ? $found[ $w ] : '';
			// A range without its own rule inherits the next wider one.
			if ( ! isset( $found[ $w ] ) && isset( $found[0] ) ) {
				$url = $found[0];
			}
			if ( '' !== $url ) {
				$out .= '<link data-slc-hero rel="preload" as="image" href="' . esc_url( $url ) . '" fetchpriority="high"' . ( $media ? ' media="' . implode( ' and ', $media ) . '"' : '' ) . '>';
			}
		}
		return $out;
	}
}
