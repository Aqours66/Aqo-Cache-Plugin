<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Optimizer: local fonts, font-display, lazy images and iframes, image sizes and lazy backgrounds.
 * Moved out of class-slc-optimizer.php in 1.46.0 without any change to the code.
 */
trait SLC_Optimizer_Media {

	/* ------------------------------------------------------------------
	 * Google Fonts -> local files
	 * ------------------------------------------------------------------ */

	private static function local_fonts( $html ) {
		$out = preg_replace_callback(
			'#<link\b[^>]*\bhref=(["\'])((?:https?:)?//fonts\.googleapis\.com/css2?[^"\']*)\1[^>]*>#i',
			function ( $m ) {
				$raw = $m[2];
				$url = html_entity_decode( $raw, ENT_QUOTES );
				if ( 0 === strpos( $url, '//' ) ) {
					$url = 'https:' . $url;
				}
				$local = self::localize_font_css( $url );
				return $local ? str_replace( $raw, $local, $m[0] ) : $m[0];
			},
			$html
		);
		if ( null === $out ) {
			return $html;
		}
		// Connections to Google are no longer needed.
		$clean = preg_replace( '#<link\b[^>]*rel=["\']?(?:preconnect|dns-prefetch)["\']?[^>]*fonts\.(?:googleapis|gstatic)\.com[^>]*>\s*#i', '', $out );
		return null === $clean ? $out : $clean;
	}

	private static function localize_font_css( $url ) {
		if ( ! preg_match( '/[?&]display=/', $url ) ) {
			$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . 'display=swap';
		}
		$key      = md5( $url );
		$css_file = SLC_FONTS_DIR . '/' . $key . '.css';
		$css_url  = content_url( 'cache/speedlane/fonts/' . $key . '.css' );
		if ( file_exists( $css_file ) ) {
			return $css_url;
		}
		if ( get_transient( 'slc_font_fail_' . $key ) ) {
			return false;
		}

		$res = wp_remote_get( $url, array( 'timeout' => 10, 'redirection' => 2, 'limit_response_size' => 524288, 'user-agent' => self::FONT_UA ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			set_transient( 'slc_font_fail_' . $key, 1, HOUR_IN_SECONDS );
			return false;
		}
		$css = wp_remote_retrieve_body( $res );
		if ( ! preg_match_all( '#url\((https://fonts\.gstatic\.com/[^)]+)\)#', $css, $found ) ) {
			set_transient( 'slc_font_fail_' . $key, 1, HOUR_IN_SECONDS );
			return false;
		}
		if ( ! wp_mkdir_p( SLC_FONTS_DIR ) ) {
			return false;
		}
		foreach ( array_unique( $found[1] ) as $font_url ) {
			$font_url = trim( $font_url, '\'" ' );
			$ext      = preg_replace( '/[^a-z0-9]/i', '', (string) pathinfo( (string) wp_parse_url( $font_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			$name     = md5( $font_url ) . '.' . ( '' !== $ext ? $ext : 'woff2' );
			$dest     = SLC_FONTS_DIR . '/' . $name;
			if ( ! file_exists( $dest ) ) {
				$r = wp_remote_get( $font_url, array( 'timeout' => 15, 'redirection' => 2, 'limit_response_size' => 3 * MB_IN_BYTES ) );
				if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
					set_transient( 'slc_font_fail_' . $key, 1, HOUR_IN_SECONDS );
					return false;
				}
				$body = wp_remote_retrieve_body( $r );
				if ( '' === $body || ! SLC_Cache::put_file( $dest, $body ) ) {
					set_transient( 'slc_font_fail_' . $key, 1, HOUR_IN_SECONDS ); // An empty or unsaved font file must not be reused as if it were complete.
					return false;
				}
			}
			$css = str_replace( $font_url, content_url( 'cache/speedlane/fonts/' . $name ), $css );
		}
		if ( ! SLC_Cache::put_file( $css_file, $css ) ) {
			return false;
		}
		return $css_url;
	}

	/* ------------------------------------------------------------------
	 * Images + iframes: lazy loading and LCP image
	 * ------------------------------------------------------------------ */

	private static function media( $html ) {
		$s = self::$s;
		if ( empty( $s['lazy_images'] ) && empty( $s['lazy_iframes'] ) && empty( $s['lcp_preload'] ) && '' === trim( (string) $s['preload_fonts'] ) && empty( $s['preload_fonts_auto'] ) ) {
			return $html;
		}

		// Preload fonts the user listed.
		$fonts = SLC_Settings::lines( 'preload_fonts' );
		if ( ! empty( $s['preload_fonts_auto'] ) ) {
			foreach ( SLC_Fontscan::auto_urls( $html ) as $auto ) {
				if ( ! in_array( $auto, $fonts, true ) ) {
					$fonts[] = $auto; // The ones typed in by hand come first and are never repeated.
				}
			}
		}
		foreach ( $fonts as $font ) {
			$ext  = strtolower( pathinfo( (string) wp_parse_url( $font, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			$type = in_array( $ext, array( 'woff', 'ttf', 'otf' ), true ) ? 'font/' . $ext : 'font/woff2';
			self::$head .= '<link rel="preload" href="' . esc_url( $font ) . '" as="font" type="' . $type . '" crossorigin>';
		}

		if ( empty( $s['lazy_images'] ) && empty( $s['lazy_iframes'] ) && empty( $s['lcp_preload'] ) ) {
			return $html;
		}

		// Hide scripts, styles, comments and noscript from the regexes below.
		$stash     = array();
		$protected = preg_replace_callback(
			'#<(script|noscript|style|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is',
			function ( $m ) use ( &$stash ) {
				$key           = '<!--SLCP' . count( $stash ) . '-->';
				$stash[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		if ( null === $protected ) {
			return $html;
		}

		$exclude = SLC_Settings::lines( 'lazy_exclude' );
		$skip    = (int) $s['lazy_skip_first'];
		$index   = 0;
		$lcp     = false;

		if ( ! empty( $s['lazy_images'] ) || ! empty( $s['lcp_preload'] ) ) {
			$protected = preg_replace_callback(
				'#<img\b[^>]*>#i',
				function ( $m ) use ( &$index, &$lcp, $skip, $exclude, $s ) {
					$tag = $m[0];
					$index++;

					// Images near the top of the page are never lazy loaded.
					if ( $index <= $skip ) {
						$tag = preg_replace( '#\sloading\s*=\s*(["\'])lazy\1#i', '', $tag );
					}

					// LCP candidate: first sizeable image among the first three.
					if ( ! empty( $s['lcp_preload'] ) && ! $lcp && $index <= 3 ) {
						$width = (int) self::attr( $tag, 'width' );
						$src   = self::attr( $tag, 'src' );
						if ( $width >= 400 && $src && 0 !== strpos( $src, 'data:' ) ) {
							$lcp = true;
							$pre = '<link rel="preload" as="image" href="' . $src . '" fetchpriority="high"';
							$set = self::attr( $tag, 'srcset' );
							if ( $set ) {
								$pre .= ' imagesrcset="' . $set . '"';
								$sz   = self::attr( $tag, 'sizes' );
								if ( $sz ) {
									$pre .= ' imagesizes="' . $sz . '"';
								}
							}
							self::$head .= $pre . '>';
							$tag         = preg_replace( '#\sloading\s*=\s*(["\'])lazy\1#i', '', $tag );
							if ( ! self::has_attr( $tag, 'fetchpriority' ) ) {
								$tag = self::add_attr( $tag, 'fetchpriority="high"' );
							}
							return $tag;
						}
					}

					if ( empty( $s['lazy_images'] ) || $index <= $skip || preg_match( '#\sloading\s*=#i', $tag ) ) {
						return $tag;
					}
					if ( self::contains_any( $tag, $exclude ) ) {
						return $tag;
					}
					return self::add_attr( $tag, 'loading="lazy"' );
				},
				$protected
			);
			if ( null === $protected ) {
				return $html;
			}
		}

		if ( ! empty( $s['lazy_iframes'] ) ) {
			$protected = preg_replace_callback(
				'#<iframe\b[^>]*>#i',
				function ( $m ) use ( $exclude ) {
					$tag = $m[0];
					if ( preg_match( '#\sloading\s*=#i', $tag ) || ! preg_match( '#\ssrc\s*=#i', $tag ) || self::contains_any( $tag, $exclude ) ) {
						return $tag;
					}
					return self::add_attr( $tag, 'loading="lazy"' );
				},
				$protected
			);
			if ( null === $protected ) {
				return $html;
			}
		}

		return strtr( $protected, $stash );
	}

	/* ------------------------------------------------------------------
	 * Font display: show text while web fonts load
	 * ------------------------------------------------------------------ */

	/** Icon fonts are skipped: with "swap" the wrong characters (boxes, letters) flash before the icons appear. */
	private static function icon_font_block( $block ) {
		return 1 === preg_match( '#font-family\s*:[^;}]*(?:awesome|icon|glyph|fontello|material|symbol)#i', $block );
	}

	/** Add font-display: swap to every @font-face without one, and turn "block" / "auto" into "swap". */
	public static function add_font_display( $css ) {
		$out = preg_replace_callback(
			'#@font-face\s*\{[^}]*\}#i',
			function ( $m ) {
				$block = $m[0];
				if ( self::icon_font_block( $block ) ) {
					return $block;
				}
				if ( preg_match( '#font-display\s*:#i', $block ) ) {
					$new = preg_replace( '#(font-display\s*:\s*)(?:block|auto)\b#i', '$1swap', $block );
					return null === $new ? $block : $new;
				}
				$inner = rtrim( substr( $block, 0, -1 ) );
				if ( ';' !== substr( $inner, -1 ) ) {
					$inner .= ';';
				}
				return $inner . 'font-display:swap}';
			},
			$css
		);
		return null === $out ? $css : $out;
	}

	/** A copy of a local stylesheet with font-display added, or false when nothing needs changing. */
	private static function font_swap_url( $url ) {
		$path = self::local_path( $url );
		if ( ! $path || ! preg_match( '#\.css$#i', $path ) ) {
			return false;
		}
		if ( 0 === strpos( wp_normalize_path( $path ), wp_normalize_path( SLC_CACHE_DIR ) . '/' ) ) {
			return false; // One of our own files.
		}
		$size = filesize( $path );
		if ( ! $size || $size > 2 * MB_IN_BYTES ) {
			return false;
		}
		$key = md5( 'fd' . $path . filemtime( $path ) . $size . SLC_VERSION . SLC_CDN::signature() );
		$out = SLC_MIN_DIR . '/' . $key . '.css';
		if ( file_exists( $out ) ) {
			if ( filemtime( $out ) < time() - DAY_IN_SECONDS ) {
				@touch( $out ); // Keeps files that are still in use out of the 30-day cleanup.
			}
			return content_url( 'cache/speedlane/min/' . $key . '.css' );
		}
		$src = file_get_contents( $path );
		if ( false === $src || false === stripos( $src, '@font-face' ) ) {
			return false;
		}
		$css = self::add_font_display( $src );
		if ( $css === $src ) {
			return false;
		}
		$css = self::rewrite_css_urls( $css, self::absolute_url( $url ) ); // The copy lives in another folder.
		if ( null === $css || ! wp_mkdir_p( SLC_MIN_DIR ) || ! SLC_Cache::put_file( $out, $css ) ) {
			return false;
		}
		return content_url( 'cache/speedlane/min/' . $key . '.css' );
	}

	private static function font_display( $html ) {
		// 1. Google Fonts <link> without a display= parameter (Host Google Fonts locally already adds it).
		$out = preg_replace_callback(
			'#<link\b[^>]*\bhref=(["\'])((?:https?:)?//fonts\.googleapis\.com/css2?[^"\']*)\1[^>]*>#i',
			function ( $m ) {
				if ( preg_match( '/[?&;]display=/', $m[2] ) ) {
					return $m[0];
				}
				$new = $m[2] . ( false === strpos( $m[2], '?' ) ? '?' : '&amp;' ) . 'display=swap';
				return str_replace( $m[2], $new, $m[0] );
			},
			$html
		);
		if ( null !== $out ) {
			$html = $out;
		}

		// 2. @font-face rules in inline <style> blocks.
		$out = preg_replace_callback(
			'#(<style\b[^>]*>)(.*?)(</style>)#is',
			function ( $m ) {
				return false === stripos( $m[2], '@font-face' ) ? $m[0] : $m[1] . self::add_font_display( $m[2] ) . $m[3];
			},
			$html
		);
		if ( null !== $out ) {
			$html = $out;
		}

		// 3. Local stylesheets that contain @font-face (not files with an integrity hash: they would fail the check).
		$out = preg_replace_callback(
			'#<link\b[^>]*>#i',
			function ( $m ) {
				$tag = $m[0];
				if ( ! preg_match( '#rel\s*=\s*["\']?stylesheet#i', $tag ) || false !== stripos( $tag, 'data-slc-skip' ) || self::has_attr( $tag, 'integrity' ) ) {
					return $tag;
				}
				$href = self::attr( $tag, 'href' );
				if ( null === $href || '' === $href ) {
					return $tag;
				}
				$new = self::font_swap_url( $href );
				return $new ? str_replace( $href, $new, $tag ) : $tag;
			},
			$html
		);
		return null === $out ? $html : $out;
	}

	/* ------------------------------------------------------------------
	 * Missing image width / height
	 * ------------------------------------------------------------------ */

	/** array( width, height ) of a local raster image, or false. */
	private static function image_size( $src ) {
		$path = self::local_path( $src );
		if ( ! $path || ! preg_match( '#\.(?:jpe?g|png|gif|webp|avif)$#i', $path ) ) {
			return false;
		}
		$info = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $path ) : @getimagesize( $path );
		if ( ! is_array( $info ) || empty( $info[0] ) || empty( $info[1] ) || $info[0] < 2 || $info[1] < 2 ) {
			return false;
		}
		return array( (int) $info[0], (int) $info[1] );
	}

	private static function img_dims( $html ) {
		// Hide scripts, styles, comments and noscript from the regex below.
		$stash     = array();
		$protected = preg_replace_callback(
			'#<(script|noscript|style|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is',
			function ( $m ) use ( &$stash ) {
				$key           = '<!--SLCD' . count( $stash ) . '-->';
				$stash[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		if ( null === $protected ) {
			return $html;
		}

		$memo      = array();
		$changed   = 0;
		$protected = preg_replace_callback(
			'#<img\b[^>]*>#i',
			function ( $m ) use ( &$memo, &$changed ) {
				$tag = $m[0];
				// Already sized (also matches a width/height in an inline style, which is the safe direction).
				if ( self::has_attr( $tag, 'width' ) || self::has_attr( $tag, 'height' ) ) {
					return $tag;
				}
				// Lazy-load placeholders: the real image is in a data-* attribute, the src is a dummy.
				if ( preg_match( '#\sdata-(?:lazy|src|original|bg)#i', $tag ) ) {
					return $tag;
				}
				$src = self::attr( $tag, 'src' );
				if ( ! $src || 0 === strpos( $src, 'data:' ) ) {
					return $tag;
				}
				if ( ! array_key_exists( $src, $memo ) ) {
					$memo[ $src ] = self::image_size( $src );
				}
				if ( ! $memo[ $src ] ) {
					return $tag;
				}
				$changed++;
				return self::add_attr( $tag, 'width="' . $memo[ $src ][0] . '" height="' . $memo[ $src ][1] . '"' );
			},
			$protected
		);
		if ( null === $protected || 0 === $changed ) {
			return $html;
		}
		return strtr( $protected, $stash );
	}

	/* ------------------------------------------------------------------
	 * Lazy load CSS background images
	 *
	 * Backgrounds live in CSS files, so the HTML cannot say "load later" the way loading="lazy" does.
	 * Instead the chosen sections get a class; while JavaScript is on and the class "slc-bg-on" is
	 * missing, a CSS rule sets their background-image (and their children's) to none, so the browser
	 * never requests the file. An IntersectionObserver adds "slc-bg-on" shortly before the section
	 * scrolls into view, the rule stops matching and the normal CSS takes over.
	 * Without JavaScript the rule never applies (it needs the "slc-js" class on <html>).
	 * ------------------------------------------------------------------ */

	private static function lazy_bg( $html ) {
		$classes = array();
		foreach ( SLC_Settings::lines( 'lazy_bg_classes' ) as $c ) {
			$c = ltrim( $c, '.' );
			if ( '' !== $c ) {
				$classes[] = $c;
			}
		}
		if ( ! $classes ) {
			return $html;
		}
		$exclude = SLC_Settings::lines( 'lazy_exclude' );
		$skip    = (int) self::$s['lazy_bg_skip'];

		// Hide scripts, styles, comments and noscript from the regex below.
		$stash     = array();
		$protected = preg_replace_callback(
			'#<(script|noscript|style|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is',
			function ( $m ) use ( &$stash ) {
				$key           = '<!--SLCB' . count( $stash ) . '-->';
				$stash[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		if ( null === $protected ) {
			return $html;
		}

		$index   = 0;
		$changed = 0;
		$protected = preg_replace_callback(
			'#<(?:div|section|header|footer|main|article|aside)\b[^>]*>#i',
			function ( $m ) use ( $classes, $exclude, $skip, &$index, &$changed ) {
				$tag   = $m[0];
				$class = self::attr( $tag, 'class' );
				if ( null === $class || '' === $class ) {
					return $tag;
				}
				if ( ! array_intersect( preg_split( '/\s+/', trim( $class ) ), $classes ) || self::contains_any( $tag, $exclude ) ) {
					return $tag;
				}
				$index++;
				if ( $index <= $skip ) {
					return $tag; // Above the fold: never delay it.
				}
				$new = preg_replace( '#(\sclass\s*=\s*)(["\'])(.*?)\2#is', '$1$2$3 slc-lazybg$2', $tag, 1 );
				if ( null === $new || $new === $tag ) {
					return $tag;
				}
				$changed++;
				return $new;
			},
			$protected
		);
		if ( null === $protected || 0 === $changed ) {
			return $html;
		}

		self::$head .= '<script>document.documentElement.className+=" slc-js";</script>'
			. '<style id="slc-lazy-bg">.slc-js .slc-lazybg:not(.slc-bg-on),.slc-js .slc-lazybg:not(.slc-bg-on) *{background-image:none!important}</style>'
			. '<script>(function(d,w){function go(){var e=d.querySelectorAll(".slc-lazybg"),i;'
			. 'if(!("IntersectionObserver" in w)){for(i=0;i<e.length;i++){e[i].classList.add("slc-bg-on")}return}'
			. 'var o=new IntersectionObserver(function(l){for(var k=0;k<l.length;k++){if(l[k].isIntersecting){l[k].target.classList.add("slc-bg-on");o.unobserve(l[k].target)}}},{rootMargin:"400px 0px"});'
			. 'for(i=0;i<e.length;i++){o.observe(e[i])}}'
			. 'if(d.readyState==="loading"){d.addEventListener("DOMContentLoaded",go)}else{go()}})(document,window);</script>';

		return strtr( $protected, $stash );
	}

	/* ------------------------------------------------------------------
	 * Lazy rendering of sections (CSS content-visibility)
	 *
	 * The chosen sections below the first screen get the class "slc-cv". One CSS rule gives that class
	 * content-visibility:auto, so the browser skips layout and painting of a section until it is near the
	 * viewport. "contain-intrinsic-size: auto <height>" reserves room meanwhile and then remembers the real
	 * height. No JavaScript; browsers without support ignore the rule.
	 * ------------------------------------------------------------------ */

	private static function lazy_render( $html ) {
		$classes = array();
		foreach ( SLC_Settings::lines( 'lazy_render_classes' ) as $c ) {
			$c = ltrim( $c, '.' );
			if ( '' !== $c ) {
				$classes[] = $c;
			}
		}
		if ( ! $classes ) {
			return $html;
		}
		$exclude = SLC_Settings::lines( 'lazy_render_exclude' );
		$skip    = (int) self::$s['lazy_render_skip'];
		$height  = max( 50, min( 5000, (int) self::$s['lazy_render_height'] ) );

		// Hide scripts, styles, comments and noscript from the regex below.
		$stash     = array();
		$protected = preg_replace_callback(
			'#<(script|noscript|style|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is',
			function ( $m ) use ( &$stash ) {
				$key           = '<!--SLCR' . count( $stash ) . '-->';
				$stash[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		if ( null === $protected ) {
			return $html;
		}

		$index   = 0;
		$changed = 0;
		$protected = preg_replace_callback(
			'#<(?:div|section|header|footer|main|article|aside)\b[^>]*>#i',
			function ( $m ) use ( $classes, $exclude, $skip, &$index, &$changed ) {
				$tag   = $m[0];
				$class = self::attr( $tag, 'class' );
				if ( null === $class || '' === $class ) {
					return $tag;
				}
				if ( ! array_intersect( preg_split( '/\s+/', trim( $class ) ), $classes ) ) {
					return $tag;
				}
				$index++;
				if ( $index <= $skip || self::contains_any( $tag, $exclude ) ) {
					return $tag; // Above the fold, or excluded: render it normally.
				}
				$new = preg_replace( '#(\sclass\s*=\s*)(["\'])(.*?)\2#is', '$1$2$3 slc-cv$2', $tag, 1 );
				if ( null === $new || $new === $tag ) {
					return $tag;
				}
				$changed++;
				return $new;
			},
			$protected
		);
		if ( null === $protected || 0 === $changed ) {
			return $html;
		}

		self::$head .= '<style id="slc-lazy-render">.slc-cv{content-visibility:auto;contain-intrinsic-size:auto ' . $height . 'px}</style>';

		return strtr( $protected, $stash );
	}
}
