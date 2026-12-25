<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Optimizer: local file paths, minify and combine of CSS and JavaScript, and the script loader.
 * Moved out of class-slc-optimizer.php in 1.46.0 without any change to the code.
 */
trait SLC_Optimizer_Assets {

	/* ------------------------------------------------------------------
	 * Local file lookup + minification
	 * ------------------------------------------------------------------ */

	/** Absolute URL for a (possibly relative / protocol-relative) URL. */
	private static function absolute_url( $url ) {
		$url = html_entity_decode( $url, ENT_QUOTES );
		if ( 0 === strpos( $url, '//' ) ) {
			return ( is_ssl() ? 'https:' : 'http:' ) . $url;
		}
		if ( 0 === strpos( $url, '/' ) ) {
			$home = wp_parse_url( home_url() );
			return $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $url;
		}
		return $url;
	}

	/** Map a local URL to a file on disk, or false. */
	public static function local_path( $url ) {
		$url = preg_replace( '/[?#].*$/', '', self::absolute_url( $url ) );
		$u   = preg_replace( '#^https?:#', '', $url );

		$maps = array(
			array( content_url(), WP_CONTENT_DIR ),
			array( includes_url(), ABSPATH . WPINC ),
			array( site_url(), untrailingslashit( ABSPATH ) ),
		);
		foreach ( $maps as $map ) {
			$base = preg_replace( '#^https?:#', '', trailingslashit( $map[0] ) );
			if ( 0 === strpos( $u, $base ) ) {
				$rel  = rawurldecode( substr( $u, strlen( $base ) ) );
				$real = realpath( trailingslashit( $map[1] ) . $rel );
				$root = realpath( $map[1] );
				if ( $real && $root && is_file( $real ) && 0 === strpos( $real, $root ) ) {
					return $real;
				}
				return false;
			}
		}
		return false;
	}

	private static function minified_url( $url, $type ) {
		$path = self::local_path( $url );
		if ( ! $path || preg_match( '#\.min\.' . $type . '$#i', $path ) ) {
			return false;
		}
		if ( self::contains_any( $url, SLC_Settings::lines( 'minify_exclude' ) ) ) {
			return false;
		}
		$size = filesize( $path );
		if ( ! $size || $size > 2 * MB_IN_BYTES ) {
			return false;
		}
		$key = md5( $path . filemtime( $path ) . $size . SLC_VERSION . ( 'css' === $type ? SLC_CDN::signature() : '' ) );
		$out = SLC_MIN_DIR . '/' . $key . '.' . $type;
		if ( file_exists( $out ) ) {
			if ( filemtime( $out ) < time() - DAY_IN_SECONDS ) {
				@touch( $out ); // Keeps files that are still in use out of the 30-day cleanup.
			}
		} else {
			$src = file_get_contents( $path );
			if ( false === $src || '' === trim( $src ) ) {
				return false;
			}
			if ( 'css' === $type ) {
				$min = self::minify_css( $src, self::absolute_url( $url ) );
			} else {
				$min = self::minify_js( $src );
			}
			if ( null === $min || ! wp_mkdir_p( SLC_MIN_DIR ) || ! SLC_Cache::put_file( $out, $min ) ) {
				return false;
			}
		}
		return content_url( 'cache/speedlane/min/' . $key . '.' . $type );
	}

	/** Resolve a relative url() against the original stylesheet URL. */
	private static function resolve_url( $base_dir, $rel ) {
		$full  = $base_dir . $rel;
		$parts = explode( '/', $full );
		$out   = array();
		foreach ( $parts as $i => $part ) {
			if ( '..' === $part && count( $out ) > 3 ) { // keep scheme:// and host.
				array_pop( $out );
			} elseif ( '.' !== $part ) {
				$out[] = $part;
			}
		}
		return implode( '/', $out );
	}

	private static function minify_css( $css, $original_url ) {
		$css = self::rewrite_css_urls( $css, $original_url );
		return null === $css ? null : self::compress_css( $css );
	}

	/** Make relative url() and @import paths absolute, because the CSS ends up in another folder. */
	private static function rewrite_css_urls( $css, $original_url ) {
		$base_dir = trailingslashit( dirname( preg_replace( '/[?#].*$/', '', $original_url ) ) );

		// Make relative url() and @import paths absolute because the file moves to another folder.
		$css = preg_replace_callback(
			'#url\(\s*([\'"]?)([^)\'"]*?)\1\s*\)#i',
			function ( $m ) use ( $base_dir ) {
				$u = trim( $m[2] );
				if ( '' === $u || preg_match( '#^(?:data:|https?:|//|/|\#)#i', $u ) ) {
					return $m[0];
				}
				return 'url(' . $m[1] . self::resolve_url( $base_dir, $u ) . $m[1] . ')';
			},
			$css
		);
		if ( null === $css ) {
			return null;
		}
		$css = preg_replace_callback(
			'#@import\s+([\'"])([^\'"]+)\1#i',
			function ( $m ) use ( $base_dir ) {
				$u = trim( $m[2] );
				if ( preg_match( '#^(?:https?:|//|/)#i', $u ) ) {
					return $m[0];
				}
				return '@import ' . $m[1] . self::resolve_url( $base_dir, $u ) . $m[1];
			},
			$css
		);
		return SLC_CDN::rewrite_css( $css );
	}

	public static function compress_css( $css ) {
		// Protect strings, then collapse whitespace and comments.
		$strings = array();
		$css     = preg_replace_callback(
			'/"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'/s',
			function ( $m ) use ( &$strings ) {
				$key             = '%%SLCS' . count( $strings ) . '%%';
				$strings[ $key ] = $m[0];
				return $key;
			},
			$css
		);
		if ( null === $css ) {
			return null;
		}
		$css = preg_replace( '#/\*(?!\!).*?\*/#s', '', $css );
		$css = preg_replace( '/\s+/', ' ', (string) $css );
		$css = preg_replace( '/\s*([{};,>])\s*/', '$1', (string) $css );
		$css = str_replace( ';}', '}', (string) $css );
		$css = trim( $css );
		return strtr( $css, $strings );
	}

	/** Tokenizer-based minifier (see SLC_JS_Minifier). Returns null = leave the file alone. */
	private static function minify_js( $js ) {
		return SLC_JS_Minifier::minify( $js );
	}

	/* ------------------------------------------------------------------
	 * Combine CSS / JS
	 *
	 * Only files that are neighbours in the HTML are merged, and the merged file takes the place of the
	 * first one, so the order in which the browser sees them never changes. Anything that could break
	 * when merged (see css_member() / js_member()) is left exactly as it was and ends a group.
	 * ------------------------------------------------------------------ */

	/** Names of the attributes inside a tag's attribute string. */
	private static function attr_names( $attrs ) {
		preg_match_all( '#(?<=\s|^)([^\s"\'<>/=]+)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?#', $attrs, $m );
		return array_map( 'strtolower', $m[1] );
	}

	/** Local file for a URL, or false when it is missing, empty or too big. */
	private static function local_asset( $url ) {
		$path = self::local_path( $url );
		if ( ! $path ) {
			return false;
		}
		$size = filesize( $path );
		if ( ! $size || $size > 2 * MB_IN_BYTES ) {
			return false;
		}
		return array(
			'path' => $path,
			'url'  => $url,
		);
	}

	/** Every tag combine needs to know about, in document order. */
	private static function scan_tags( $html ) {
		$found = preg_match_all(
			'#<!--.*?-->|<script\b([^>]*)>(.*?)</script>|<(noscript|template|textarea)\b.*?</\3>|<style\b.*?</style>|<link\b[^>]*>#is',
			$html,
			$mm,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE
		);
		return $found ? $mm : array();
	}

	private static function apply_replacements( $html, $repl ) {
		usort(
			$repl,
			function ( $a, $b ) {
				return $b[0] - $a[0];
			}
		);
		foreach ( $repl as $r ) {
			$html = substr_replace( $html, $r[2], $r[0], $r[1] );
		}
		return $html;
	}

	/* ---- CSS ---- */

	/** Describes a <link> that may be merged, or false. Only plain stylesheets with harmless attributes qualify. */
	private static function css_member( $tag, $exclude ) {
		$attrs = preg_replace( '#^<link\b|/?>$#i', '', $tag );
		if ( array_diff( self::attr_names( $attrs ), array( 'rel', 'href', 'id', 'type', 'media', 'class', 'crossorigin' ) ) ) {
			return false; // integrity, onload, disabled, title, data-*, ...
		}
		$rel = strtolower( trim( (string) self::attr( $tag, 'rel' ) ) );
		if ( 'stylesheet' !== $rel ) {
			return false;
		}
		$href = self::attr( $tag, 'href' );
		if ( null === $href || '' === $href ) {
			return false;
		}
		$url = html_entity_decode( $href, ENT_QUOTES );
		if ( self::contains_any( $url, $exclude ) ) {
			return false;
		}
		$asset = self::local_asset( $url );
		if ( ! $asset ) {
			return false;
		}
		$css = file_get_contents( $asset['path'] );
		if ( false === $css || false !== stripos( $css, '@import' ) ) {
			return false; // @import is only valid at the very top of a file.
		}
		$media = strtolower( trim( (string) self::attr( $tag, 'media' ) ) );
		return $asset + array( 'media' => ( '' === $media ? 'all' : $media ) );
	}

	private static function combine_css( $html ) {
		$exclude = SLC_Settings::lines( 'combine_exclude' );
		$runs    = array();
		$run     = array();
		$flush   = function () use ( &$runs, &$run ) {
			if ( count( $run ) > 1 ) {
				$runs[] = $run;
			}
			$run = array();
		};

		foreach ( self::scan_tags( $html ) as $match ) {
			$text = $match[0][0];
			if ( 0 === stripos( $text, '<style' ) ) {
				$flush(); // Inline CSS sits between stylesheets in the cascade.
				continue;
			}
			if ( 0 !== stripos( $text, '<link' ) ) {
				continue; // Scripts, comments and <noscript> blocks do not affect CSS order.
			}
			$rel = preg_split( '/\s+/', strtolower( trim( (string) self::attr( $text, 'rel' ) ) ) );
			if ( ! in_array( 'stylesheet', $rel, true ) ) {
				continue; // preload, icon, canonical...
			}
			$member = self::css_member( $text, $exclude );
			if ( ! $member ) {
				$flush();
				continue;
			}
			if ( $run && $run[0]['media'] !== $member['media'] ) {
				$flush();
			}
			$member['pos'] = $match[0][1];
			$member['len'] = strlen( $text );
			$run[]         = $member;
		}
		$flush();

		$repl = array();
		foreach ( $runs as $n => $members ) {
			$url = self::build_combined( 'css', $members );
			if ( ! $url ) {
				continue;
			}
			$tag = '<link rel="stylesheet" id="slc-combined-css-' . ( $n + 1 ) . '" href="' . esc_url( $url ) . '"'
				. ( 'all' !== $members[0]['media'] ? ' media="' . esc_attr( $members[0]['media'] ) . '"' : '' ) . ' />';
			foreach ( $members as $i => $m ) {
				$repl[] = array( $m['pos'], $m['len'], 0 === $i ? $tag : '' );
			}
		}
		return $repl ? self::apply_replacements( $html, $repl ) : $html;
	}

	/* ---- JS ---- */

	/**
	 * Can this file be glued to others? Not when it starts with a "use strict" directive (it would switch every
	 * file after it to strict mode) or when it looks for its own <script> tag (that tag is gone once merged).
	 */
	private static function js_safe_to_combine( $path ) {
		static $memo = array();
		if ( isset( $memo[ $path ] ) ) {
			return $memo[ $path ];
		}
		$js = file_get_contents( $path );
		$ok = false !== $js;
		if ( $ok && preg_match( '#^(?:\xEF\xBB\xBF)?\s*(?:(?://[^\n]*\n|/\*.*?\*/)\s*)*([\'"])use strict\1#s', $js ) ) {
			$ok = false;
		}
		if ( $ok && preg_match( '#currentScript|document\.scripts|getElementsByTagName\(\s*[\'"]script|querySelector(?:All)?\(\s*[\'"][^\'"]*script#i', $js ) ) {
			$ok = false;
		}
		$memo[ $path ] = $ok;
		return $ok;
	}

	/**
	 * Handles of scripts that have inline "after" code (wp_add_inline_script( ..., 'after' ) prints
	 * <script id="{handle}-js-after"> straight after <script id="{handle}-js">). That inline code stays
	 * immediate, so if the file were deferred or merged into a deferred bundle it would run first, before
	 * the file it depends on. Such a script is left exactly as WordPress printed it.
	 *
	 * @return array Map of "{handle}-js" => true.
	 */
	private static function after_code_ids( $html ) {
		$ids = array();
		if ( false === stripos( $html, '-js-after' ) ) {
			return $ids;
		}
		if ( preg_match_all( '#<script\b[^>]*?\sid\s*=\s*(?:"([^"]+)-js-after"|\'([^\']+)-js-after\')#i', $html, $m ) ) {
			foreach ( array_merge( $m[1], $m[2] ) as $handle ) {
				if ( '' !== $handle ) {
					$ids[ strtolower( $handle ) . '-js' ] = true;
				}
			}
		}
		return $ids;
	}

	/**
	 * Scripts that must not be deferred because a script that loads at once depends on them. A script loads at
	 * once when it has inline "after" code or is on the "Exclude from defer" list; what it needs is read from
	 * WordPress's own dependency list. Example: wp-i18n has "after" code and depends on wp-hooks, so deferring
	 * hooks.min.js would run i18n.min.js first and break it.
	 *
	 * @return array Map of "{handle}-js" => true.
	 */
	private static function needed_now( $html ) {
		if ( ! function_exists( 'wp_scripts' ) || ! preg_match_all( '#<script\b([^>]*)>#i', $html, $tags ) ) {
			return array();
		}
		$defer_ex = SLC_Settings::lines( 'defer_exclude' );
		$queue    = array();
		foreach ( $tags[1] as $attrs ) {
			$id = (string) self::attr( $attrs, 'id' );
			if ( preg_match( '#^(.+)-js-after$#', $id, $m ) ) {
				$queue[] = $m[1];
			} elseif ( preg_match( '#^(.+)-js$#', $id, $m ) && self::contains_any( html_entity_decode( (string) self::attr( $attrs, 'src' ), ENT_QUOTES ), $defer_ex ) ) {
				$queue[] = $m[1];
			}
		}
		$registered = wp_scripts()->registered;
		$seen       = array();
		$needed     = array();
		while ( $queue ) {
			$handle = array_pop( $queue );
			if ( isset( $seen[ $handle ] ) || empty( $registered[ $handle ] ) ) {
				continue;
			}
			$seen[ $handle ] = true;
			foreach ( (array) $registered[ $handle ]->deps as $dep ) {
				$needed[ strtolower( $dep ) . '-js' ] = true;
				$queue[]                              = $dep; // And whatever that one needs.
			}
		}
		return $needed;
	}

	/**
	 * Saves what the home page's scripts depend on. Theme and plugin scripts are only registered while a
	 * front-end page is built, so the Test tab (which runs in the admin) could not look them up itself.
	 */
	private static function remember_home_deps( $html ) {
		if ( ! function_exists( 'is_front_page' ) || ! is_front_page() || ! function_exists( 'wp_scripts' ) ) {
			return;
		}
		preg_match_all( '#<script\b[^>]*?\sid\s*=\s*["\']([^"\']+?)-js(?:-after)?["\']#i', $html, $m );
		$registered = wp_scripts()->registered;
		$map        = array();
		foreach ( array_unique( $m[1] ) as $handle ) {
			if ( ! empty( $registered[ $handle ] ) ) {
				$map[ $handle ] = array_values( (array) $registered[ $handle ]->deps );
			}
		}
		if ( get_option( 'slc_home_deps' ) !== $map ) {
			update_option( 'slc_home_deps', $map, false );
		}
	}

	/** True when this <script> has inline "after" code (see after_code_ids()). */
	private static function has_after_code( $attrs, $after_ids ) {
		if ( ! $after_ids ) {
			return false;
		}
		$id = self::attr( $attrs, 'id' );
		return null !== $id && isset( $after_ids[ strtolower( $id ) ] );
	}

	/** Describes an external <script> that may be merged, or false. */
	private static function js_member( $attrs, $body, $exclude, $delay_kw, $defer_ex, $after_ids = array() ) {
		$s = self::$s;
		if ( self::has_after_code( $attrs, $after_ids ) ) {
			return false; // Its inline "after" code must keep running right behind it: never merge or defer it.
		}
		if ( '' !== trim( $body ) ) {
			return false;
		}
		$src = self::attr( $attrs, 'src' );
		if ( null === $src || '' === $src ) {
			return false;
		}
		$names = self::attr_names( $attrs );
		if ( array_diff( $names, array( 'src', 'id', 'type', 'defer', 'charset', 'class' ) ) ) {
			return false; // async, module, nomodule, integrity, crossorigin, data-* (scripts that read their own tag), ...
		}
		$type = self::attr( $attrs, 'type' );
		if ( null !== $type && ! preg_match( '#^(?:text|application)/(?:x-)?(?:java|ecma)script$#i', trim( $type ) ) ) {
			return false;
		}
		$url = html_entity_decode( $src, ENT_QUOTES );
		if ( self::contains_any( $url, $exclude ) ) {
			return false;
		}
		if ( ! empty( $s['delay_js'] ) && self::contains_any( $url, $delay_kw ) ) {
			return false; // It is going to be delayed, not merged.
		}
		$asset = self::local_asset( $url );
		if ( ! $asset || ! self::js_safe_to_combine( $asset['path'] ) ) {
			return false;
		}
		$deferred = in_array( 'defer', $names, true ) || ( ! empty( $s['defer_js'] ) && ! self::contains_any( $url, $defer_ex ) );
		return $asset + array( 'group' => $deferred ? 'defer' : 'sync' );
	}

	private static function combine_js( $html ) {
		$exclude  = SLC_Settings::lines( 'combine_exclude' );
		$delay_kw = SLC_Settings::lines( 'delay_keywords' );
		$defer_ex = SLC_Settings::lines( 'defer_exclude' );
		$after    = self::after_code_ids( $html ) + self::$needed;
		$runs     = array();
		$run      = array();
		$flush    = function () use ( &$runs, &$run ) {
			if ( count( $run ) > 1 ) {
				$runs[] = $run;
			}
			$run = array();
		};

		$prev_end = 0;
		foreach ( self::scan_tags( $html ) as $match ) {
			$text = $match[0][0];
			$pos  = $match[0][1];
			// Real page content between two scripts ends the group: the later script may need that markup.
			if ( '' !== trim( substr( $html, $prev_end, $pos - $prev_end ) ) ) {
				$flush();
			}
			$prev_end = $pos + strlen( $text );

			if ( isset( $match[1] ) && $match[1][1] >= 0 ) { // A <script>.
				$member = self::js_member( $match[1][0], $match[2][0], $exclude, $delay_kw, $defer_ex, $after );
				if ( ! $member ) {
					$flush(); // Inline script or a file we must not touch.
					continue;
				}
				if ( $run && $run[0]['group'] !== $member['group'] ) {
					$flush();
				}
				$member['pos'] = $pos;
				$member['id']  = preg_replace( '#-js$#', '', (string) self::attr( $match[1][0], 'id' ) );
				$member['len'] = strlen( $text );
				$run[]         = $member;
				continue;
			}
			// Stylesheets and inline styles can be measured by a script that follows them, so they end a group too.
			if ( preg_match( '#^<(?:style|template|textarea)#i', $text )
				|| ( 0 === stripos( $text, '<link' ) && in_array( 'stylesheet', preg_split( '/\s+/', strtolower( trim( (string) self::attr( $text, 'rel' ) ) ) ), true ) ) ) {
				$flush();
			}
		}
		$flush();

		$repl = array();
		foreach ( $runs as $n => $members ) {
			$url = self::build_combined( 'js', $members );
			if ( ! $url ) {
				continue;
			}
			$deferred = 'defer' === $members[0]['group'];
			$ids      = implode( ' ', array_filter( array_column( $members, 'id' ) ) ); // For the script order check on the Test tab.
			$tag      = '<script src="' . esc_url( $url ) . '" id="slc-combined-js-' . ( $n + 1 ) . '"' . ( $ids ? ' data-slc-ids="' . esc_attr( $ids ) . '"' : '' ) . ( $deferred ? ' defer' : '' ) . ' data-slc-skip></script>';
			foreach ( $members as $i => $m ) {
				$repl[] = array( $m['pos'], $m['len'], 0 === $i ? $tag : '' );
			}
		}
		return $repl ? self::apply_replacements( $html, $repl ) : $html;
	}

	/* ---- Shared: build the merged file ---- */

	/**
	 * Writes (or reuses) the merged file for a group of local files and returns its URL, or false.
	 * The name depends on every member's path, modified time and size, so a changed source file gives a new file.
	 * ".min." in the name keeps the minify step from processing it a second time.
	 */
	private static function build_combined( $type, $members ) {
		$minify  = ! empty( self::$s[ 'minify_' . $type ] );
		$exclude = SLC_Settings::lines( 'minify_exclude' );
		$sig     = '';
		foreach ( $members as $m ) {
			$sig .= $m['path'] . '|' . filemtime( $m['path'] ) . '|' . filesize( $m['path'] ) . '|' . ( $minify && ! self::contains_any( $m['url'], $exclude ) ? 'm' : 'r' ) . ';';
		}
		$sig .= SLC_VERSION . ( 'css' === $type ? '|' . home_url() . '|' . SLC_CDN::signature() : '' );
		$name = 'c-' . md5( $sig ) . '.min.' . $type;
		$out  = SLC_MIN_DIR . '/' . $name;

		if ( file_exists( $out ) ) {
			if ( filemtime( $out ) < time() - DAY_IN_SECONDS ) {
				@touch( $out ); // Keeps files that are still in use out of the 30-day cleanup.
			}
			return content_url( 'cache/speedlane/min/' . $name );
		}

		$parts   = array();
		$charset = false;
		foreach ( $members as $m ) {
			$src = file_get_contents( $m['path'] );
			if ( false === $src ) {
				return false;
			}
			$do_min = $minify && ! preg_match( '#\.min\.' . $type . '$#i', $m['path'] ) && ! self::contains_any( $m['url'], $exclude );
			if ( 'css' === $type ) {
				$part = self::css_part( $src, $m['url'], $do_min, $charset );
			} else {
				$part = self::js_part( $src, $do_min );
			}
			if ( null === $part ) {
				return false;
			}
			$parts[] = $part;
		}

		if ( 'css' === $type ) {
			$data = ( $charset ? "@charset \"UTF-8\";\n" : '' ) . implode( "\n", $parts ) . "\n";
		} else {
			// The ";" line protects against a file that ends without a semicolon.
			$data = implode( "\n;\n", $parts ) . "\n";
		}

		if ( ! wp_mkdir_p( SLC_MIN_DIR ) || ! SLC_Cache::put_file( $out, $data ) ) {
			return false;
		}
		SLC_Debug::log( 'combine', 'merged ' . count( $members ) . ' ' . $type . ' files into ' . $name . ' (' . size_format( strlen( $data ) ) . ')' );
		return content_url( 'cache/speedlane/min/' . $name );
	}

	private static function css_part( $css, $original_url, $minify, &$charset ) {
		$css = preg_replace( '/^\xEF\xBB\xBF/', '', $css ); // A BOM in the middle of the merged file would break the next rule.
		$out = preg_replace( '/^\s*@charset\s+([\'"])[^\'"]*\1\s*;/i', '', $css, 1, $count );
		if ( null !== $out && $count ) {
			$css     = $out;
			$charset = true;
		}
		$css = self::rewrite_css_urls( $css, self::absolute_url( $original_url ) );
		if ( null === $css ) {
			return null;
		}
		if ( $minify ) {
			return self::compress_css( $css );
		}
		$clean = preg_replace( '#/\*\#\s*sourceMappingURL=.*?\*/#s', '', $css );
		return trim( null === $clean ? $css : $clean );
	}

	private static function js_part( $js, $minify ) {
		$js = preg_replace( '/^\xEF\xBB\xBF/', '', $js );
		if ( $minify ) {
			$min = SLC_JS_Minifier::minify( $js );
			if ( null !== $min ) {
				return rtrim( $min );
			}
		}
		$clean = preg_replace( '#^[ \t]*//[\#@][ \t]*sourceMappingURL=[^\r\n]*#m', '', $js );
		return rtrim( null === $clean ? $js : $clean );
	}

	/* ------------------------------------------------------------------
	 * Stylesheets
	 * ------------------------------------------------------------------ */

	private static function css_links( $html ) {
		$out = preg_replace_callback(
			'#<link\b[^>]*>#i',
			function ( $m ) {
				$tag = $m[0];
				if ( ! preg_match( '#rel\s*=\s*["\']?stylesheet#i', $tag ) || false !== stripos( $tag, 'data-slc-skip' ) ) {
					return $tag;
				}
				$href = self::attr( $tag, 'href' );
				if ( null === $href || '' === $href ) {
					return $tag;
				}
				$new = self::minified_url( $href, 'css' );
				return $new ? str_replace( $href, $new, $tag ) : $tag;
			},
			$html
		);
		return null === $out ? $html : $out;
	}

	/* ------------------------------------------------------------------
	 * Scripts: minify, defer, delay
	 * ------------------------------------------------------------------ */

	private static function scripts( $html ) {
		$s        = self::$s;
		$delay_kw = SLC_Settings::lines( 'delay_keywords' );
		$defer_ex = SLC_Settings::lines( 'defer_exclude' );
		$after    = self::after_code_ids( $html ) + self::$needed;

		$out = preg_replace_callback(
			'#<script\b([^>]*)>(.*?)</script>#is',
			function ( $m ) use ( $s, $delay_kw, $defer_ex, $after ) {
				$attrs = $m[1];
				$body  = $m[2];

				if ( false !== stripos( $attrs, 'data-slc-skip' ) ) {
					return $m[0];
				}
				$type = self::attr( $attrs, 'type' );
				if ( null !== $type && ! preg_match( '#^(?:text|application)/(?:x-)?(?:java|ecma)script$#i', trim( $type ) ) && 'module' !== strtolower( trim( $type ) ) ) {
					return $m[0]; // JSON-LD, templates, importmap, etc.
				}
				$is_module = null !== $type && 'module' === strtolower( trim( $type ) );
				$src       = self::attr( $attrs, 'src' );
				$src_dec   = null === $src ? null : html_entity_decode( $src, ENT_QUOTES );

				// 1) Delay until first user interaction.
				if ( ! empty( $s['delay_js'] ) && ! $is_module && $delay_kw ) {
					$hay = null !== $src_dec ? $src_dec : $body;
					if ( self::contains_any( $hay, $delay_kw ) ) {
						$na = self::remove_attr( self::remove_attr( $attrs, 'type' ), 'src' ) . ' type="slc/delay"';
						if ( null !== $type ) {
							$na .= ' data-slc-type="' . esc_attr( $type ) . '"';
						}
						if ( null !== $src ) {
							$na .= ' data-slc-src="' . str_replace( '"', '&quot;', $src ) . '"';
						}
						self::$delayed++;
						return '<script' . $na . '>' . $body . '</script>';
					}
				}

				// 2) Minify local files.
				if ( null !== $src && ! empty( $s['minify_js'] ) && ! $is_module ) {
					$new = self::minified_url( $src_dec, 'js' );
					if ( $new ) {
						$attrs = str_replace( $src, $new, $attrs );
					}
				}

				// 3) Defer.
				if ( null !== $src && ! empty( $s['defer_js'] ) && ! $is_module
					&& ! self::has_after_code( $attrs, $after ) // Inline "after" code is not deferred, so the file must not be either.
					&& ! self::has_attr( $attrs, 'async' ) && ! self::has_attr( $attrs, 'defer' )
					&& ! self::contains_any( $src_dec, $defer_ex ) ) {
					$attrs .= ' defer';
				}

				return '<script' . $attrs . '>' . $body . '</script>';
			},
			$html
		);
		return null === $out ? $html : $out;
	}

	private static function loader_js() {
		$t  = (int) self::$s['delay_timeout'];
		$js = '(function(){var d=document,w=window,done=false,ev=["mouseover","mousemove","keydown","touchstart","touchmove","wheel","scroll","click"];'
			. 'function run(){if(done)return;done=true;ev.forEach(function(e){w.removeEventListener(e,run,{passive:true})});'
			. 'var q=[].slice.call(d.querySelectorAll(\'script[type="slc/delay"]\'));'
			. '(function next(){var o=q.shift();if(!o)return;var n=d.createElement("script");'
			. '[].slice.call(o.attributes).forEach(function(a){if(a.name!=="type"&&a.name!=="data-slc-src"&&a.name!=="data-slc-type")n.setAttribute(a.name,a.value)});'
			. 'var t=o.getAttribute("data-slc-type");if(t)n.type=t;var s=o.getAttribute("data-slc-src");'
			. 'if(s){n.async=false;n.onload=n.onerror=next;n.src=s;o.parentNode.replaceChild(n,o)}else{n.text=o.text;o.parentNode.replaceChild(n,o);next()}})()}'
			. 'ev.forEach(function(e){w.addEventListener(e,run,{passive:true})});'
			. ( $t > 0 ? 'setTimeout(run,' . ( $t * 1000 ) . ');' : '' )
			. '})();';
		return '<script id="slc-delay-loader" data-slc-skip>' . $js . '</script>';
	}
}
