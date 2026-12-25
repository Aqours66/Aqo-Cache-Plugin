<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/optimizer/trait-slc-optimizer-assets.php';
require_once __DIR__ . '/optimizer/trait-slc-optimizer-media.php';
require_once __DIR__ . '/optimizer/trait-slc-optimizer-hints.php';
require_once __DIR__ . '/optimizer/trait-slc-optimizer-embeds.php';
require_once __DIR__ . '/optimizer/trait-slc-optimizer-audit.php';

/**
 * Post-processes the final HTML of a cacheable page (never runs for logged-in users or the Elementor editor).
 * Every step is a separate toggle in the settings.
 */
class SLC_Optimizer {

	use SLC_Optimizer_Assets,
		SLC_Optimizer_Media,
		SLC_Optimizer_Hints,
		SLC_Optimizer_Embeds,
		SLC_Optimizer_Audit;

	const FONT_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
	private static $s       = array();
	private static $head    = '';
	private static $delayed = 0;
	private static $foot    = '';
	private static $needed  = array(); // "{handle}-js" => true: files that a script loading at once depends on.
	private static $video_lookups = 0;

	public static function process( $html ) {
		if ( false === stripos( $html, '<html' ) || false === stripos( $html, '</head>' ) ) {
			return $html;
		}
		if ( SLC_Settings::get( 'safe_mode' ) ) {
			return $html; // Safe mode: the page is cached exactly as WordPress built it.
		}
		self::$s       = SLC_Settings::all();
		self::$head    = '';
		self::$delayed = 0;
		self::$foot    = '';

		// Per-page "Turn off for this page" switches (meta box / Elementor Page Settings).
		$off = SLC_Page_Exclude::disabled_for_request();
		if ( $off ) {
			foreach ( SLC_Page_Exclude::overrides( $off ) as $key => $value ) {
				self::$s[ $key ] = $value;
			}
			SLC_Debug::log( 'cache', 'per-page switches off: ' . implode( ', ', $off ) );
		}
		$s = self::$s;

		if ( ! empty( $s['el_assets'] ) ) {
			$html = SLC_ElAssets::apply( $html ); // Very first: files that are not loaded are not minified, combined or measured by the steps below.
		}
		if ( ! empty( $s['unused_css'] ) ) {
			$html = SLC_Unused::apply( $html ); // First: it swaps each stylesheet <link> for its used part in the same place, and the steps below then treat it as inline CSS.
		}
		if ( ! empty( $s['local_google_fonts'] ) ) {
			$html = self::local_fonts( $html );
		}
		if ( ! empty( $s['font_display'] ) ) {
			$html = self::font_display( $html ); // Before combine/minify: they then pick up the patched copies.
		}
		if ( ! empty( $s['combine_css'] ) ) {
			$html = self::combine_css( $html ); // Before minify: it builds (and minifies) its own merged file.
		}
		if ( ! empty( $s['minify_css'] ) ) {
			$html = self::css_links( $html );
		}
		if ( ! empty( $s['defer_js'] ) || ! empty( $s['delay_js'] ) ) {
			self::remember_home_deps( $html );
		}
		// Before combine_js(), which replaces the script ids this is read from.
		self::$needed = empty( $s['defer_js'] ) ? array() : self::needed_now( $html );
		if ( ! empty( $s['combine_js'] ) ) {
			$html = self::combine_js( $html ); // Before scripts(): merged tags are marked so defer/delay/minify skip them.
		}
		if ( ! empty( $s['minify_js'] ) || ! empty( $s['defer_js'] ) || ! empty( $s['delay_js'] ) ) {
			$html = self::scripts( $html );
		}
		if ( ! empty( $s['captcha_delay'] ) ) {
			$html = self::captcha_delay( $html ); // After scripts(): scripts already delayed by keyword are left alone. Before hints(): no early connection to hosts that are not loaded yet.
		}
		$html = self::hints( $html );
		if ( ! empty( $s['img_dimensions'] ) ) {
			$html = self::img_dims( $html ); // Before media(): the LCP finder needs a width attribute.
		}
		if ( ! empty( $s['video_facade'] ) ) {
			$html = self::video_facade( $html ); // Before media(): the thumbnails then follow the same lazy-load / skip-first rules as other images.
		}
		if ( ! empty( $s['map_facade'] ) ) {
			$html = self::map_facade( $html ); // Before media(): the map keeps loading="lazy" like other iframes, but its address is not requested until a click.
		}
		if ( ! empty( $s['lazy_video'] ) ) {
			$html = self::video_preload( $html );
		}
		$html = self::media( $html );
		if ( ! empty( $s['lazy_bg'] ) ) {
			$html = self::lazy_bg( $html );
		}
		if ( ! empty( $s['lazy_render'] ) ) {
			$html = self::lazy_render( $html );
		}
		if ( ! empty( $s['link_prefetch'] ) ) {
			self::$foot .= '<script>' . self::prefetch_js() . '</script>';
		}
		if ( ! empty( $s['speculation_rules'] ) ) {
			self::$head .= self::speculation_tag();
		}
		if ( ! empty( $s['critical_css'] ) && ! ( ! empty( $s['unused_css'] ) && SLC_Unused::applied() ) ) {
			$html = self::critical_css( $html ); // (A page whose stylesheets were reduced to what it uses has no need for it.) After the stylesheet steps, so it sees the final (minified / combined) <link> tags.
		}
		if ( ! empty( $s['cdn_enabled'] ) ) {
			self::$head .= SLC_CDN::preconnect_tags();
		}
		$gkey = SLC_Cache::request_path();
		if ( $gkey && SLC_Guard::wanted( $s, $gkey ) ) {
			self::$head = SLC_Guard::snippet( $gkey ) . self::$head; // First in <head>, so it hears errors from everything after it.
		}
		if ( ! empty( $s['nonce_refresh'] ) ) {
			self::$foot .= SLC_Nonce::snippet( $html );
		}
		$html = self::finish( $html );
		if ( ! empty( $s['minify_html'] ) ) {
			$html = self::minify_html( $html ); // After finish(): the injected code is tidied too; before the CDN step.
		}
		if ( ! empty( $s['fix_mixed_content'] ) && SLC_Mixed::enabled() ) {
			$html = SLC_Mixed::apply( $html ); // After every step that adds addresses; before the CDN step, which then sees https addresses only.
		}
		if ( ! empty( $s['cdn_enabled'] ) ) {
			$html = SLC_CDN::rewrite( $html ); // Last: it also catches the links added by the steps above.
		}
		if ( ! empty( $s['lcp_bg'] ) ) {
			$html = SLC_HeroBg::apply( $html, array( __CLASS__, 'read_css' ) ); // After the CDN step: it copies the addresses the browser will really use.
		}
		return $html;
	}

	/** CSS of a local stylesheet, also when the page links it through the CDN. */
	public static function read_css( $href ) {
		if ( SLC_CDN::active() ) {
			$href = str_replace( rtrim( (string) SLC_Settings::get( 'cdn_url' ), '/' ), untrailingslashit( home_url() ), $href );
		}
		$path = self::local_path( $href );
		return $path && preg_match( '#\.css$#i', $path ) && filesize( $path ) <= 2 * MB_IN_BYTES ? (string) file_get_contents( $path ) : '';
	}

	/* ------------------------------------------------------------------
	 * Small helpers
	 * ------------------------------------------------------------------ */

	private static function attr( $attrs, $name ) {
		if ( preg_match( '#(?<![\w:-])' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))#i', $attrs, $m ) ) {
			for ( $i = 1; $i <= 3; $i++ ) {
				if ( isset( $m[ $i ] ) && '' !== $m[ $i ] ) {
					return $m[ $i ];
				}
			}
			return '';
		}
		return null;
	}

	private static function has_attr( $attrs, $name ) {
		return 1 === preg_match( '#(?<![\w:-])' . $name . '(?![\w-])#i', $attrs );
	}

	private static function remove_attr( $attrs, $name ) {
		$out = preg_replace( '#\s+' . $name . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)#i', '', $attrs, 1 );
		return null === $out ? $attrs : $out;
	}

	private static function add_attr( $tag, $attr ) {
		$out = preg_replace( '#(\s*/?>)$#', ' ' . $attr . '$1', $tag, 1 );
		return null === $out ? $tag : $out;
	}

	private static function contains_any( $haystack, $needles ) {
		foreach ( $needles as $needle ) {
			if ( '' !== $needle && false !== stripos( $haystack, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	private static function inject_after_head( $html, $code ) {
		$out = preg_replace_callback(
			'#<head\b[^>]*>#i',
			function ( $m ) use ( $code ) {
				return $m[0] . $code;
			},
			$html,
			1
		);
		return null === $out ? $html : $out;
	}

	private static function inject_before_body_end( $html, $code ) {
		$pos = strripos( $html, '</body>' );
		if ( false === $pos ) {
			return $html . $code;
		}
		return substr( $html, 0, $pos ) . $code . substr( $html, $pos );
	}

	private static function critical_css( $html ) {
		$css = SLC_Critical::css_for_request();
		if ( '' === $css ) {
			return $html; // No critical CSS for this page: leave every stylesheet exactly as it is.
		}
		$exclude = SLC_Settings::lines( 'critical_exclude' );

		// Never touch <link> tags inside <noscript>, scripts, templates, styles or comments.
		$stash     = array();
		$protected = preg_replace_callback(
			'#<(script|noscript|style|textarea|template)\b.*?</\1>|<!--.*?-->#is',
			function ( $m ) use ( &$stash ) {
				$key           = '<!--SLCC' . count( $stash ) . '-->';
				$stash[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		if ( null === $protected ) {
			return $html;
		}

		$changed   = 0;
		$protected = preg_replace_callback(
			'#<link\b[^>]*>#i',
			function ( $m ) use ( $exclude, &$changed ) {
				$tag = $m[0];
				if ( ! preg_match( '#rel\s*=\s*["\']?stylesheet["\'\s>/]#i', $tag ) ) {
					return $tag;
				}
				$href = self::attr( $tag, 'href' );
				if ( null === $href || '' === $href || false !== stripos( $tag, 'data-slc-skip' ) ) {
					return $tag;
				}
				$names = self::attr_names( preg_replace( '#^<link\b|/?>$#i', '', $tag ) );
				if ( array_intersect( $names, array( 'onload', 'disabled', 'title' ) ) ) {
					return $tag; // Somebody else already manages this one, or it is an alternate stylesheet.
				}
				$media = self::attr( $tag, 'media' );
				$media = null === $media || '' === trim( $media ) ? 'all' : trim( $media );
				if ( 'print' === strtolower( $media ) || ! preg_match( '#^[a-z0-9\s,:()\-.\/]+$#i', $media ) ) {
					return $tag;
				}
				if ( self::contains_any( $href, $exclude ) || ! self::can_load_async( $href ) ) {
					return $tag;
				}
				$async = self::remove_attr( $tag, 'media' );
				$async = self::add_attr( $async, 'media="print" onload="this.onload=null;this.media=\'' . $media . '\'"' );
				$changed++;
				return $async . '<noscript>' . $tag . '</noscript>';
			},
			$protected
		);
		if ( null === $protected || 0 === $changed ) {
			return $html;
		}

		self::$head .= '<style id="slc-critical-css">' . $css . '</style>';
		return strtr( $protected, $stash );
	}

	/* ------------------------------------------------------------------ */

	/**
	 * Smaller HTML, safely: comments are removed (IE conditional comments stay) and runs of whitespace in the
	 * text between tags become one space. Tags and attribute values are never touched, and the contents of
	 * <script>, <style>, <pre> and <textarea> are kept exactly as they are.
	 */
	private static function minify_html( $html ) {
		if ( strlen( $html ) > 3 * MB_IN_BYTES ) {
			return $html;
		}
		$out = preg_replace_callback(
			'~(<(script|style|pre|textarea)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>.*?</\2\s*>)|(<!--.*?-->)|(<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)|([^<]+)~is',
			function ( $m ) {
				if ( isset( $m[5] ) && '' !== $m[5] ) {
					$t = preg_replace( '/\s+/', ' ', $m[5] );
					return null === $t ? $m[5] : $t;
				}
				if ( isset( $m[3] ) && '' !== $m[3] ) {
					return preg_match( '/^<!--(?:\[if|<!|\[endif)/i', $m[3] ) ? $m[3] : '';
				}
				return $m[0];
			},
			$html
		);
		return ( null === $out || '' === $out ) ? $html : $out; // A regex failure on a huge page: keep the original.
	}

	private static function finish( $html ) {
		if ( '' !== self::$head ) {
			$html = self::inject_after_head( $html, self::$head );
		}
		if ( self::$delayed > 0 ) {
			$html = self::inject_before_body_end( $html, self::loader_js() );
		}
		if ( '' !== self::$foot ) {
			$html = self::inject_before_body_end( $html, self::$foot );
		}
		return $html;
	}
}
