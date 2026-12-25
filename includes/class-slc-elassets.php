<?php
defined( 'ABSPATH' ) || exit;

/**
 * Unload unused Elementor assets (1.35.0).
 *
 * Elementor (and Elementor Pro) can print Font Awesome, eicons, Swiper and the animation stylesheet on pages that
 * never show an icon, slider or entrance animation. This step looks at the finished page and takes those files out
 * when the page's own markup gives no sign of needing them. It only touches files that live in Elementor's
 * "assets/lib" folders (the files other plugins and themes ship are never removed), and it only removes whole
 * <link> / <script src> tags, so the rest of the page stays as WordPress built it.
 *
 * Safety rules (all of them lean towards KEEPING a file):
 *   - Only the page's markup is searched (tags, attributes, <template>, <textarea> and non-JavaScript script
 *     blocks). Inline CSS and inline scripts are ignored, because Elementor's own config prints the words
 *     "swiper" and "animation" on every page.
 *   - Dialogs that scripts build later (lightbox, popups, forms, search, menus, carousels) draw their icons and
 *     animations with JavaScript, so their markers keep eicons, Swiper and the animation file.
 *   - Load-more grids and loop carousels fetch new items later, so they keep everything.
 *   - "Always keep these Elementor files" (Settings) and "Turn off for this page" (meta box, Elementor, admin bar)
 *     override it.
 */
class SLC_ElAssets {

	/** Asset kinds: key => array( label, address patterns, names the administrator may use in the keep list ). */
	public static function kinds() {
		return array(
			'fontawesome' => array( 'Font Awesome', array( '#/elementor(?:-pro)?/assets/lib/font-awesome/#i' ), array( 'fontawesome', 'font-awesome', 'fa' ) ),
			'eicons'      => array( 'Elementor icons (eicons)', array( '#/elementor(?:-pro)?/assets/lib/eicons/#i' ), array( 'eicons', 'eicon' ) ),
			'swiper'      => array( 'Swiper (sliders and carousels)', array( '#/elementor(?:-pro)?/assets/lib/swiper/#i', '#/elementor(?:-pro)?/assets/css/(?:conditionals/)?e-swiper[^/]*$#i' ), array( 'swiper' ) ),
			'animations'  => array( 'Entrance animations', array( '#/elementor(?:-pro)?/assets/lib/animations/animations(?:\.min)?\.(?:css|js)(?:\?|$)#i' ), array( 'animations', 'animation', 'animate' ) ),
		);
	}

	/** Markers of things that scripts build later and that draw eicons, use Swiper or animate. */
	public static function dialog_markers() {
		return array(
			'data-elementor-open-lightbox', 'data-elementor-lightbox', 'elementor-lightbox', 'elementor-popup', 'data-elementor-type="popup"',
			'e-dialog', 'dialog-widget', 'elementor-widget-form', 'elementor-form', 'elementor-widget-search-form', 'elementor-search-form',
			'elementor-widget-nav-menu', 'elementor-widget-menu-cart', 'elementor-widget-woocommerce', 'elementor-widget-login',
		);
	}

	/** Markers of content that is fetched after the page loads: everything stays. */
	public static function dynamic_markers() {
		return array( 'e-load-more', 'elementor-widget-loop-grid', 'elementor-widget-loop-carousel', 'data-elementor-infinite' );
	}

	/**
	 * Which kinds does this page need? kind => true. Pure function of the markup, so it can be tested alone.
	 *
	 * @param string $markup The page without its <link> and <script src> tags, inline CSS and inline scripts.
	 */
	public static function needed( $markup ) {
		$low  = strtolower( $markup );
		$need = array(
			'fontawesome' => false,
			'eicons'      => false,
			'swiper'      => false,
			'animations'  => false,
		);

		// Content that arrives later may use anything.
		foreach ( self::dynamic_markers() as $marker ) {
			if ( false !== strpos( $low, $marker ) ) {
				return array_fill_keys( array_keys( $need ), true );
			}
		}

		$dialog = false;
		foreach ( self::dialog_markers() as $marker ) {
			if ( false !== strpos( $low, $marker ) ) {
				$dialog = true;
				break;
			}
		}

		// Font Awesome: every icon has a name like fa-star, fa-solid or fa-brands. Not preceded by a letter or number (so "sofa-bed" is not an icon).
		$need['fontawesome'] = 1 === preg_match( '#(?<![a-z0-9])fa-[a-z0-9]#', $low );

		$need['eicons'] = $dialog || false !== strpos( $low, 'eicon-' );

		$need['swiper'] = $dialog || false !== strpos( $low, 'swiper' ) || false !== strpos( $low, 'carousel' ) || false !== strpos( $low, 'elementor-widget-slides' ) || false !== strpos( $low, 'elementor-widget-reviews' );

		$anim = $dialog || false !== strpos( $low, 'elementor-invisible' ) || 1 === preg_match( '#(?<![\w-])animated(?![\w])#', $low );
		if ( ! $anim ) {
			// Settings JSON in data-settings (quotes are printed as &quot;): a non-empty value for an animation key.
			$anim = 1 === preg_match( '#(?:"|&quot;)(?:_?animation|[a-z_]*_animation(?:_tablet|_mobile)?|animation_[a-z_]+)(?:"|&quot;)\s*:\s*(?:"|&quot;)(?!none|"|&quot;)[a-z]#', $low );
		}
		$need['animations'] = $anim;

		return $need;
	}

	/** Is this file on the administrator's keep list? */
	public static function kept( $kind, $address, $keep ) {
		$names = self::kinds()[ $kind ][2];
		foreach ( $keep as $line ) {
			if ( in_array( $line, $names, true ) || false !== strpos( strtolower( $address ), $line ) ) {
				return true;
			}
		}
		return false;
	}

	private static function attr_value( $tag, $name ) {
		if ( preg_match( '#(?<![\w:-])' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))#i', $tag, $m ) ) {
			for ( $i = 1; $i <= 3; $i++ ) {
				if ( isset( $m[ $i ] ) && '' !== $m[ $i ] ) {
					return html_entity_decode( $m[ $i ], ENT_QUOTES );
				}
			}
		}
		return null;
	}

	/** Which kind does this address belong to, or ''. */
	private static function kind_of( $address ) {
		foreach ( self::kinds() as $kind => $def ) {
			foreach ( $def[1] as $pattern ) {
				if ( preg_match( $pattern, $address ) ) {
					return $kind;
				}
			}
		}
		return '';
	}

	/**
	 * Set aside everything apply() must never touch (noscript, style, textarea, template, comments, inline scripts).
	 * Returns array( page with those parts replaced by markers, parts by marker, text of templates / textareas /
	 * non-JavaScript script blocks that scripts can show later ) or null when the page cannot be read.
	 */
	private static function protect( $html ) {
		$stash = array();
		$extra = '';
		$prot  = preg_replace_callback(
			'#<(noscript|style|textarea|template)\b.*?</\1>|<!--.*?-->|<script\b(?![^>]*\ssrc\s*=)[^>]*>.*?</script>#is',
			function ( $m ) use ( &$stash, &$extra ) {
				$key           = '<!--SLCE' . count( $stash ) . '-->';
				$stash[ $key ] = $m[0];
				if ( preg_match( '#^<(?:template|textarea)\b#i', $m[0] ) ) {
					$extra .= ' ' . $m[0];
				} elseif ( preg_match( '#^<script\b([^>]*)>#i', $m[0], $sm ) ) {
					$type = self::attr_value( $sm[1], 'type' );
					if ( null !== $type && ! preg_match( '#(?:java|ecma)script|module|jsx?$#i', $type ) && ! preg_match( '#json#i', $type ) && ! preg_match( '#^slc/#i', $type ) ) {
						$extra .= ' ' . $m[0]; // For example text/template or text/html. A script Speedlane holds back (slc/delay) is JavaScript.
					}
				}
				return $key;
			},
			$html
		);
		return null === $prot ? null : array( $prot, $stash, $extra );
	}

	/**
	 * What a finished page still holds of Elementor's unloadable files, for the Test tab (nothing is changed).
	 * Returns array( 'found' => kind => list of array( address, tag kind, protected ), 'need' => kind => bool ), or
	 * null when the page cannot be read. 'tag kind' is stylesheet, script or a link rel (preload and so on);
	 * 'protected' is true for a stylesheet that apply() leaves alone by its attributes.
	 */
	public static function audit( $html ) {
		$p = self::protect( $html );
		if ( null === $p ) {
			return null;
		}
		list( $prot, $stash, $extra ) = $p;
		$found = array_fill_keys( array_keys( self::kinds() ), array() );
		preg_match_all( '#<link\b[^>]*>#i', $prot, $links );
		foreach ( $links[0] as $tag ) {
			$href = self::attr_value( $tag, 'href' );
			$kind = null === $href ? '' : self::kind_of( $href );
			if ( '' === $kind ) {
				continue;
			}
			$rel   = strtolower( (string) self::attr_value( $tag, 'rel' ) );
			$sheet = 1 === preg_match( '#(?:^|\s)stylesheet(?:\s|$)#', $rel );
			$found[ $kind ][] = array(
				$href,
				$sheet ? 'stylesheet' : ( '' !== $rel ? $rel : 'link' ),
				$sheet && ( false !== stripos( $tag, 'data-slc-skip' ) || 1 === preg_match( '#\s(?:onload|disabled|title)\b#i', $tag ) ),
			);
		}
		preg_match_all( '#<script\b[^>]*>\s*</script>#i', $prot, $scripts );
		foreach ( $scripts[0] as $tag ) {
			$src = self::attr_value( $tag, 'src' );
			$src = null === $src ? self::attr_value( $tag, 'data-slc-src' ) : $src; // A held-back script keeps its address here.
			$kind = null === $src ? '' : self::kind_of( $src );
			if ( '' !== $kind ) {
				$found[ $kind ][] = array( $src, 'script', false !== stripos( $tag, 'data-slc-skip' ) );
			}
		}
		// A script that Delay JavaScript holds back has no src, so it was set aside above as an inline script.
		foreach ( $stash as $part ) {
			if ( preg_match( '#^<script\b[^>]*>\s*</script>$#i', $part ) ) {
				$src  = self::attr_value( $part, 'data-slc-src' );
				$kind = null === $src ? '' : self::kind_of( $src );
				if ( '' !== $kind ) {
					$found[ $kind ][] = array( $src, 'script', false !== stripos( $part, 'data-slc-skip' ) );
				}
			}
		}
		$markup = preg_replace( '#<link\b[^>]*>|<script\b[^>]*>\s*</script>#i', '', $prot );
		return array(
			'found' => $found,
			'need'  => self::needed( ( null === $markup ? $prot : $markup ) . $extra ),
		);
	}

	public static function apply( $html ) {
		if ( false === stripos( $html, 'elementor' ) ) {
			return $html; // Not an Elementor page.
		}

		$p = self::protect( $html );
		if ( null === $p ) {
			return $html;
		}
		list( $prot, $stash, $extra ) = $p;

		// The files that could go.
		$cands = array();
		preg_match_all( '#<link\b[^>]*>#i', $prot, $links );
		foreach ( $links[0] as $tag ) {
			if ( ! preg_match( '#rel\s*=\s*["\']?stylesheet["\'\s>/]#i', $tag ) || false !== stripos( $tag, 'data-slc-skip' ) || preg_match( '#\s(?:onload|disabled|title)\b#i', $tag ) ) {
				continue;
			}
			$href = self::attr_value( $tag, 'href' );
			$kind = null === $href ? '' : self::kind_of( $href );
			if ( '' !== $kind ) {
				$cands[] = array( $tag, $kind, $href );
			}
		}
		preg_match_all( '#<script\b[^>]*>\s*</script>#i', $prot, $scripts );
		foreach ( $scripts[0] as $tag ) {
			if ( false !== stripos( $tag, 'data-slc-skip' ) ) {
				continue;
			}
			$src  = self::attr_value( $tag, 'src' );
			$kind = null === $src ? '' : self::kind_of( $src );
			if ( '' !== $kind ) {
				$cands[] = array( $tag, $kind, $src );
			}
		}
		if ( ! $cands ) {
			return $html;
		}

		// What the page needs: its markup, without the tags we are about to judge.
		$markup = preg_replace( '#<link\b[^>]*>|<script\b[^>]*>\s*</script>#i', '', $prot );
		if ( null === $markup ) {
			return $html;
		}
		$need = self::needed( $markup . $extra );
		$keep = array_map( 'strtolower', SLC_Settings::lines( 'el_assets_keep' ) );

		$removed = array();
		foreach ( $cands as $c ) {
			list( $tag, $kind, $address ) = $c;
			if ( ! empty( $need[ $kind ] ) || self::kept( $kind, $address, $keep ) ) {
				continue;
			}
			$pos = strpos( $prot, $tag );
			if ( false === $pos ) {
				continue;
			}
			$prot      = substr_replace( $prot, '', $pos, strlen( $tag ) );
			$removed[] = $kind;
		}
		if ( ! $removed ) {
			return $html;
		}
		SLC_Debug::log( 'cache', 'Elementor assets not loaded on this page: ' . implode( ', ', array_map( function ( $k, $n ) { return $k . ' x' . $n; }, array_keys( array_count_values( $removed ) ), array_count_values( $removed ) ) ) );
		return strtr( $prot, $stash );
	}
}
