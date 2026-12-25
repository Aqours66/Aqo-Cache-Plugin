<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Optimizer: read-only checks of a finished page for the Test tab.
 * They reuse the rules of the steps that change the page, so a test and its feature cannot disagree
 * about which tags are meant. Nothing here changes a page.
 */
trait SLC_Optimizer_Audit {

	/** The page without the parts no optimisation touches (scripts, styles, noscript, templates, SVG, comments). */
	private static function live_markup( $html ) {
		$out = preg_replace( '#<(script|noscript|style|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is', '', $html );
		return null === $out ? $html : $out;
	}

	/** Images without width / height: 'missing' could have been sized, 'unknown' cannot be (remote file, SVG, placeholder). */
	public static function audit_dimensions( $html ) {
		$out  = array( 'total' => 0, 'sized' => 0, 'missing' => array(), 'unknown' => array() );
		$live = self::live_markup( $html );
		// Facade thumbnails are added after the sizing step and fill a box of fixed shape, so they cannot shift the page.
		$clean = preg_replace( '#<span\b[^>]*\bslc-facade\b[^>]*>.*?</span>#is', '', $live );
		preg_match_all( '#<img\b[^>]*>#i', null === $clean ? $live : $clean, $m );
		$cdn = SLC_Settings::get( 'cdn_enabled' ) ? untrailingslashit( preg_replace( '#^https?:#', '', (string) SLC_Settings::get( 'cdn_url' ) ) ) : '';
		foreach ( $m[0] as $tag ) {
			++$out['total'];
			if ( self::has_attr( $tag, 'width' ) || self::has_attr( $tag, 'height' ) ) {
				++$out['sized'];
				continue;
			}
			$src = (string) self::attr( $tag, 'src' );
			if ( '' === $src || 0 === strpos( $src, 'data:' ) || preg_match( '#\sdata-(?:lazy|src|original|bg)#i', $tag ) ) {
				$out['unknown'][] = '' !== $src ? wp_html_excerpt( $src, 100, '...' ) : '(image without src)';
				continue;
			}
			// The page holds CDN addresses; the file on disk is found by the site's own address.
			$local = $src;
			if ( '' !== $cdn ) {
				$local = str_replace( $cdn, untrailingslashit( preg_replace( '#^https?:#', '', home_url() ) ), $local );
			}
			$out[ self::image_size( $local ) ? 'missing' : 'unknown' ][] = $src;
		}
		return $out;
	}

	/** How many elements carry a lazy background class, how many of those should wait, and how many do. */
	public static function audit_lazy_bg( $html ) {
		$classes = array();
		foreach ( SLC_Settings::lines( 'lazy_bg_classes' ) as $c ) {
			$classes[] = ltrim( $c, '.' );
		}
		$classes = array_filter( $classes, 'strlen' );
		$exclude = SLC_Settings::lines( 'lazy_exclude' );
		$out     = array( 'classes' => $classes, 'matched' => 0, 'marked' => 0 );
		preg_match_all( '#<(?:div|section|header|footer|main|article|aside)\b[^>]*>#i', self::live_markup( $html ), $m );
		foreach ( $m[0] as $tag ) {
			$names = preg_split( '/\s+/', trim( (string) self::attr( $tag, 'class' ) ) );
			if ( in_array( 'slc-lazybg', $names, true ) ) {
				++$out['marked'];
			}
			if ( array_intersect( $names, $classes ) && ! self::contains_any( $tag, $exclude ) ) {
				++$out['matched'];
			}
		}
		$out['expected'] = max( 0, $out['matched'] - (int) SLC_Settings::get( 'lazy_bg_skip' ) );
		return $out;
	}

	/** Facades made, and iframes that should have become one but are still loading. $kind is 'video' or 'map'. */
	public static function audit_facades( $html, $kind ) {
		$live    = self::live_markup( $html );
		$exclude = SLC_Settings::lines( 'lazy_exclude' );
		$class   = 'video' === $kind ? 'slc-facade' : 'slc-map';
		$out     = array(
			'made' => (int) preg_match_all( '#<span\b[^>]*\bclass=(["\'])(?:[^"\']*\s)?' . $class . '(?:\s[^"\']*)?\1#i', $live ),
			'left' => array(),
		);
		preg_match_all( '#<iframe\b[^>]*>#i', $live, $m );
		foreach ( $m[0] as $tag ) {
			$src = (string) self::attr( $tag, 'src' );
			if ( '' === $src || self::has_attr( $tag, 'data-slc-nofacade' ) || self::contains_any( $tag, $exclude ) ) {
				continue;
			}
			$url = html_entity_decode( $src, ENT_QUOTES );
			if ( 'video' === $kind ? (bool) self::video_info( $url ) : ( ! self::has_attr( $tag, 'data-slc-skip' ) && self::is_map_src( $url ) ) ) {
				$out['left'][] = $url;
			}
		}
		return $out;
	}

	/**
	 * The likely main image. The server cannot see the screen, so the signs are: an image preload, else
	 * fetchpriority="high". Returns 'preload' (address or ''), 'found' (img tags that match), 'lazy' and 'first_lazy'.
	 */
	public static function audit_lcp( $html ) {
		$live = self::live_markup( $html );
		$out  = array( 'preload' => '', 'found' => array(), 'lazy' => array(), 'first_lazy' => array(), 'images' => 0 );
		preg_match_all( '#<link\b[^>]*>#i', $live, $links );
		foreach ( $links[0] as $link ) {
			if ( ! self::has_attr( $link, 'data-slc-hero' ) && 'preload' === strtolower( (string) self::attr( $link, 'rel' ) ) && 'image' === strtolower( (string) self::attr( $link, 'as' ) ) && 'high' === strtolower( (string) self::attr( $link, 'fetchpriority' ) ) ) {
				$out['preload'] = (string) self::attr( $link, 'href' );
				break;
			}
		}
		preg_match_all( '#<img\b[^>]*>#i', $live, $m );
		$out['images'] = count( $m[0] );
		$skip          = (int) SLC_Settings::get( 'lazy_skip_first' );
		foreach ( $m[0] as $i => $tag ) {
			$src  = (string) self::attr( $tag, 'src' );
			$lazy = 'lazy' === strtolower( (string) self::attr( $tag, 'loading' ) ) || preg_match( '#\sdata-(?:lazy-src|src)\s*=|\bclass\s*=\s*["\'][^"\']*\blazyload\b#i', $tag );
			$is   = '' !== $out['preload'] ? $src === $out['preload'] : 'high' === strtolower( (string) self::attr( $tag, 'fetchpriority' ) );
			if ( $is ) {
				$out['found'][] = $src;
				if ( $lazy ) {
					$out['lazy'][] = $src;
				}
			}
			if ( $i < $skip && $lazy ) {
				$out['first_lazy'][] = $src;
			}
		}
		return $out;
	}

	/** @font-face rules in some CSS: how many, how many are icon fonts (left alone), and those that hide text. */
	public static function audit_font_faces( $css ) {
		$out   = array( 'total' => 0, 'icons' => 0, 'bad' => array() );
		$clean = preg_replace( '#/\*.*?\*/#s', '', (string) $css );
		preg_match_all( '#@font-face\s*\{[^}]*\}#i', null === $clean ? (string) $css : $clean, $m );
		foreach ( $m[0] as $block ) {
			++$out['total'];
			if ( self::icon_font_block( $block ) ) {
				++$out['icons'];
			} elseif ( ! preg_match( '#font-display\s*:\s*(?:swap|fallback|optional)\b#i', $block ) ) {
				$out['bad'][] = preg_match( '#font-family\s*:\s*["\']?([^;"\'}]+)#i', $block, $f ) ? trim( $f[1] ) : '(no family name)';
			}
		}
		return $out;
	}

	/**
	 * What is left to tidy in the HTML after Minify HTML: comments (IE conditional comments and the Speedlane
	 * stamp after </html> stay) and text between tags with line breaks or runs of spaces. Uses the same tokens
	 * as minify_html(), so the two cannot disagree. 'skipped' is true for a page the minifier leaves alone.
	 */
	public static function audit_html_min( $html ) {
		$out = array( 'bytes' => strlen( $html ), 'skipped' => strlen( $html ) > 3 * MB_IN_BYTES, 'comments' => array(), 'runs' => 0, 'samples' => array(), 'closed' => false !== stripos( $html, '</html>' ) );
		$end = strripos( $html, '</html>' );
		$doc = false === $end ? $html : substr( $html, 0, $end + 7 );
		preg_replace_callback(
			'~(<(script|style|pre|textarea)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>.*?</\2\s*>)|(<!--.*?-->)|(<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)|([^<]+)~is',
			function ( $m ) use ( &$out ) {
				if ( isset( $m[5] ) && '' !== $m[5] ) {
					if ( preg_replace( '/\s+/', ' ', $m[5] ) !== $m[5] ) {
						++$out['runs'];
						if ( count( $out['samples'] ) < 5 ) {
							$out['samples'][] = wp_html_excerpt( trim( preg_replace( '/\s+/', ' ', $m[5] ) ), 60, '...' ) . ' (' . strlen( $m[5] ) . ' bytes)';
						}
					}
				} elseif ( isset( $m[3] ) && '' !== $m[3] && ! preg_match( '/^<!--(?:\[if|<!|\[endif)/i', $m[3] ) ) {
					$out['comments'][] = wp_html_excerpt( $m[3], 70, '...' );
				}
				return $m[0];
			},
			$doc
		);
		return $out;
	}

	/** Iframes: how many carry loading="lazy", how many keep another value, are left out on purpose, and which ones should have it but do not. */
	public static function audit_lazy_iframes( $html ) {
		$out     = array( 'total' => 0, 'lazy' => 0, 'other' => 0, 'excluded' => 0, 'nosrc' => 0, 'left' => array() );
		$exclude = SLC_Settings::lines( 'lazy_exclude' );
		preg_match_all( '#<iframe\b[^>]*>#i', self::live_markup( $html ), $m );
		foreach ( $m[0] as $tag ) {
			++$out['total'];
			$loading = strtolower( (string) self::attr( $tag, 'loading' ) );
			if ( 'lazy' === $loading ) {
				++$out['lazy'];
			} elseif ( self::has_attr( $tag, 'loading' ) ) {
				++$out['other']; // Set by the theme or a plugin (for example eager): left as it is.
			} elseif ( ! preg_match( '#\ssrc\s*=#i', $tag ) ) {
				++$out['nosrc'];
			} elseif ( self::contains_any( $tag, $exclude ) ) {
				++$out['excluded'];
			} else {
				$out['left'][] = html_entity_decode( (string) self::attr( $tag, 'src' ), ENT_QUOTES );
			}
		}
		return $out;
	}

	/** Video and audio tags: preload set, autoplay or excluded (left alone), and those that should have a preload value but have none. */
	public static function audit_video_preload( $html ) {
		$out     = array( 'total' => 0, 'none' => 0, 'metadata' => 0, 'auto' => 0, 'autoplay' => 0, 'excluded' => 0, 'left' => array() );
		$exclude = SLC_Settings::lines( 'lazy_exclude' );
		preg_match_all( '#<(?:video|audio)\b[^>]*>#i', self::live_markup( $html ), $m );
		foreach ( $m[0] as $tag ) {
			++$out['total'];
			$mode = strtolower( (string) self::attr( $tag, 'preload' ) );
			if ( self::has_attr( $tag, 'preload' ) ) {
				if ( 'none' === $mode ) {
					++$out['none'];
				} elseif ( 'auto' === $mode || 'true' === $mode || '' === $mode ) {
					++$out['auto'];
				} else {
					++$out['metadata'];
				}
			} elseif ( self::has_attr( $tag, 'autoplay' ) ) {
				++$out['autoplay'];
			} elseif ( self::contains_any( $tag, $exclude ) ) {
				++$out['excluded'];
			} else {
				$src           = (string) self::attr( $tag, 'src' );
				$out['left'][] = '<' . ( 0 === stripos( $tag, '<audio' ) ? 'audio' : 'video' ) . '> ' . ( '' !== $src ? wp_html_excerpt( $src, 90, '...' ) : '(sources inside the tag)' );
			}
		}
		return $out;
	}

	/** Sections that match the lazy-render classes: how many there are, how many should wait (after the skipped first ones and the excluded), and how many are marked slc-cv. */
	public static function audit_lazy_render( $html ) {
		$classes = array();
		foreach ( SLC_Settings::lines( 'lazy_render_classes' ) as $c ) {
			$c = ltrim( $c, '.' );
			if ( '' !== $c ) {
				$classes[] = $c;
			}
		}
		$exclude = SLC_Settings::lines( 'lazy_render_exclude' );
		$skip    = (int) SLC_Settings::get( 'lazy_render_skip' );
		$out     = array( 'classes' => $classes, 'matched' => 0, 'expected' => 0, 'marked' => 0, 'wrong' => 0 );
		if ( ! $classes ) {
			return $out;
		}
		preg_match_all( '#<(?:div|section|header|footer|main|article|aside)\b[^>]*>#i', self::live_markup( $html ), $m );
		foreach ( $m[0] as $tag ) {
			$names = preg_split( '/\s+/', trim( (string) self::attr( $tag, 'class' ) ) );
			$mark  = in_array( 'slc-cv', $names, true );
			if ( ! array_intersect( $names, $classes ) ) {
				if ( $mark ) {
					++$out['marked']; // Marked, although it matches none of the classes now (an old copy, or a theme class).
					++$out['wrong'];
				}
				continue;
			}
			++$out['matched'];
			$excluded = self::contains_any( $tag, $exclude );
			if ( $mark ) {
				++$out['marked'];
				if ( $out['matched'] <= $skip || $excluded ) {
					++$out['wrong'];
				}
			}
			if ( $out['matched'] > $skip && ! $excluded ) {
				++$out['expected'];
			}
		}
		return $out;
	}

	/** The hover-prefetch script in a page: whether it is there, the pages it never prefetches (decoded from the script) and whether it steps aside for Speculation Rules. */
	public static function audit_link_prefetch( $html ) {
		$out = array( 'found' => false, 'skip' => null, 'yields' => false );
		if ( ! preg_match_all( '#<script\b[^>]*>(.*?)</script>#is', $html, $m ) ) {
			return $out;
		}
		foreach ( $m[1] as $js ) {
			if ( false === strpos( $js, 'data-slc-noprefetch' ) || ! preg_match( '#\.rel\s*=\s*["\']prefetch["\']#', $js ) || false === strpos( $js, 'mouseover' ) ) {
				continue;
			}
			$out['found']  = true;
			$out['yields'] = false !== strpos( $js, 'supports("speculationrules")' );
			if ( preg_match( '#var\s+ex\s*=\s*(\[.*?\])\s*\.map#s', $js, $j ) ) {
				$list = json_decode( $j[1], true );
				if ( is_array( $list ) ) {
					$out['skip'] = array_values( array_map( 'strval', $list ) );
				}
			}
			break;
		}
		return $out;
	}

	/** The dns-prefetch / preconnect links of a page against the list in the settings. Origins are compared in the same form the settings are saved in. */
	public static function audit_dns_prefetch( $html ) {
		$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$out = array( 'listed' => array(), 'invalid' => array(), 'own' => array(), 'missing' => array(), 'dns' => array(), 'pre' => array() );
		$scan = preg_replace( '#<(noscript|template|textarea|script|style)\b.*?</\1>|<!--.*?-->#is', '', $html );
		preg_match_all( '#<link\b[^>]*>#i', null === $scan ? $html : $scan, $m );
		foreach ( $m[0] as $tag ) {
			$rel  = strtolower( (string) self::attr( $tag, 'rel' ) );
			$href = (string) self::attr( $tag, 'href' );
			$h    = '' === $href ? false : self::parse_hint( $href );
			if ( $h && 'dns-prefetch' === $rel ) {
				$out['dns'][ $h[0] ] = true;
			} elseif ( $h && 'preconnect' === $rel ) {
				$out['pre'][ $h[0] ] = true;
			}
		}
		foreach ( SLC_Settings::lines( 'dns_prefetch_hosts' ) as $line ) {
			$h = self::parse_hint( $line );
			if ( ! $h ) {
				$out['invalid'][] = $line;
			} elseif ( strtolower( (string) wp_parse_url( $h[0], PHP_URL_HOST ) ) === $own ) {
				$out['own'][] = $h[0]; // Speedlane never adds a hint for the site itself.
			} else {
				$out['listed'][ $h[0] ] = true;
				if ( ! isset( $out['dns'][ $h[0] ] ) && ! isset( $out['pre'][ $h[0] ] ) ) {
					$out['missing'][] = $h[0];
				}
			}
		}
		$out['listed'] = array_keys( $out['listed'] );
		return $out;
	}
}
