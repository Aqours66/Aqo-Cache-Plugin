<?php
defined( 'ABSPATH' ) || exit;

/**
 * Unused CSS removal.
 *
 * Generation reuses the Critical CSS tab: the administrator's own browser loads each page in a hidden frame
 * (logged out, desktop and phone size, scrolled to the bottom once) and keeps, for every stylesheet that is in
 * the page's HTML, only the rules the page can use. The browser posts one "part" per stylesheet. One file per
 * URL is stored in wp-content/cache/speedlane/unused/.
 *
 * When that page is cached, each stylesheet <link> that has a part is replaced, in the same place, by a <style>
 * holding that part. Nothing is moved, so the cascade stays exactly as WordPress built it. Safety rules:
 *   - A page without a generated file is not changed at all.
 *   - A part is matched to its stylesheet by the full address, including ?ver=. A stylesheet that has no part, or
 *     whose version changed (plugin, theme or Elementor update), keeps loading in full, in its own place. The other
 *     stylesheets of the page still use their stored parts, so one update does not throw away the whole result.
 *     Only when no stylesheet of the page matches any stored part is the page left exactly as WordPress built it.
 *     The page is then listed as out of date until it is generated again.
 *   - A part also carries a short hash of its file when that file is on this server. A file that was edited without
 *     a new ?ver= therefore counts as changed too, and loads in full.
 *   - Every @keyframes rule is kept in a part: a stylesheet that changes later may start to use an animation that
 *     another, unchanged one defines, and a part cannot know that in advance.
 *   - Saving the post, or changing the theme, menus or plugins, deletes what is stored.
 *   - "Turn off for this page" (meta box, Elementor, admin bar) works like for every other optimization.
 *   - Styles that scripts add later are protected by a built-in list, the "Always keep these styles" list, and
 *     by the browser side (state classes such as is-open, names that appear anywhere in the page).
 */
class SLC_Unused {

	const INDEX = 'slc_unused_index';
	const STALE = 'slc_unused_stale'; // Results that no longer fit their page: key => array( url, used, total ).
	const MAX   = 1500000; // Bytes for all parts of one page. Bigger almost always means the extraction went wrong.
	const FORMAT = 2; // 2: every @keyframes rule is kept, and a part may carry "h", a short hash of its file. Results without a format number (1) have neither.

	private static $applied = false;

	public static function boot() {
		add_action( 'wp_ajax_slc_unused_save', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_slc_unused_delete', array( __CLASS__, 'ajax_delete' ) );
		add_action( 'wp_ajax_slc_unused_clear', array( __CLASS__, 'ajax_clear' ) );

		// What was stored describes the page as it was. Forget it when the page, or something every page uses, changes.
		// (The page cache itself is cleared by SLC_Purge.)
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 5, 2 );
		add_action( 'elementor/editor/after_save', array( __CLASS__, 'on_elementor_save' ), 5 );
		foreach ( array( 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'wp_delete_nav_menu', 'activated_plugin', 'deactivated_plugin' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_site_change' ) );
		}
	}

	/**
	 * Parts of a style name that scripts add later or that only appear after a click, so a page cannot show them
	 * when it is generated. Matched as text inside the selector. The administrator's own list is added to this.
	 */
	public static function builtin_safelist() {
		$list = array(
			'no-js',
			// Elementor: popups, lightbox, dialogs, sliders, sticky and motion effects, entrance animations.
			'elementor-popup', 'elementor-lightbox', 'dialog-', 'swiper', 'elementor-sticky', 'elementor-motion-effects', 'elementor-invisible', 'e-lazyloaded', 'lazyloaded', 'animated',
			// Sliders, lightboxes, pickers and tooltips from other plugins.
			'mfp-', 'pswp', 'slick-', 'owl-', 'flickity', 'fancybox', 'lity', 'select2', 'flatpickr', 'ui-datepicker', 'ui-widget', 'blockUI', 'tooltip', 'modal', 'aos-',
			// WooCommerce notices and live updates.
			'woocommerce-message', 'woocommerce-error', 'woocommerce-info', 'added_to_cart', 'wc-block', 'processing',
			// Forms (messages appear after sending) and cookie banners (added by a script).
			'wpcf7', 'elementor-message', 'e-form', 'gform', 'wpforms', 'nf-', 'cookie', 'cmplz', 'cky-', 'cli-', 'gdpr',
		);
		return (array) apply_filters( 'slc_unused_builtin_safelist', $list );
	}

	/* ------------------------------------------------------------------
	 * Storage
	 * ------------------------------------------------------------------ */

	public static function dir() {
		return SLC_UNUSED_DIR;
	}

	private static function file_for_key( $key ) {
		return self::dir() . '/' . $key . '.json';
	}

	public static function index() {
		$idx = get_option( self::INDEX, array() );
		return is_array( $idx ) ? $idx : array();
	}

	public static function count() {
		return count( self::index() );
	}

	/** An address as it is compared: no scheme, host in lower case, no fragment, "&#038;" decoded. '' when unusable. */
	public static function norm_href( $href ) {
		$href = trim( html_entity_decode( (string) $href, ENT_QUOTES ) );
		$href = preg_replace( '/#.*$/', '', $href );
		if ( '' === $href || null === $href ) {
			return '';
		}
		if ( preg_match( '#^https?:#i', $href ) ) {
			$href = preg_replace( '#^https?:#i', '', $href );
		} elseif ( 0 === strpos( $href, '/' ) && 0 !== strpos( $href, '//' ) ) {
			$home = wp_parse_url( home_url( '/' ) );
			if ( empty( $home['host'] ) ) {
				return '';
			}
			$href = '//' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $href;
		} elseif ( 0 !== strpos( $href, '//' ) ) {
			return ''; // A relative address with no leading slash: not worth guessing.
		}
		if ( ! preg_match( '#^//([^/?]+)(.*)$#', $href, $m ) ) {
			return '';
		}
		return '//' . strtolower( $m[1] ) . $m[2];
	}

	/** The stored result for the page being built right now, or null. */
	private static function data_for_request() {
		$host = SLC_Cache::request_host();
		$path = SLC_Cache::request_path();
		if ( ! $host || false === $path ) {
			return null;
		}
		$file = self::file_for_key( SLC_Critical::key( $host, $path ) );
		if ( ! is_file( $file ) ) {
			return null;
		}
		$raw  = file_get_contents( $file );
		$data = false === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $data ) || empty( $data['parts'] ) || ! is_array( $data['parts'] ) ) {
			return null;
		}
		return $data;
	}

	/** The stored result of a page (read only): array( 'parts' => list of array( href, css ), 'before', 'time' ), or null. For the Test tab. */
	public static function stored( $url ) {
		$parsed = SLC_Critical::parse_url( $url );
		if ( is_wp_error( $parsed ) ) {
			return null;
		}
		$file = self::file_for_key( SLC_Critical::key( $parsed[0], $parsed[1] ) );
		if ( ! is_file( $file ) ) {
			return null;
		}
		$raw  = file_get_contents( $file );
		$data = false === $raw ? null : json_decode( $raw, true );
		return is_array( $data ) && ! empty( $data['parts'] ) && is_array( $data['parts'] ) ? $data : null;
	}

	/** Was a stored result used for the page that was just processed? */
	public static function applied() {
		return self::$applied;
	}

	public static function save( $url, $json ) {
		$parsed = SLC_Critical::parse_url( $url );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		list( $host, $path, $clean_url ) = $parsed;

		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) || empty( $data['parts'] ) || ! is_array( $data['parts'] ) ) {
			return new WP_Error( 'slc_empty', 'The browser found no stylesheet on this page that it could read, so nothing can be removed.' );
		}
		if ( count( $data['parts'] ) > 80 ) {
			return new WP_Error( 'slc_big', 'The page has too many stylesheets.' );
		}

		$parts  = array();
		$hashes = array();
		$bytes  = 0;
		foreach ( $data['parts'] as $part ) {
			if ( ! is_array( $part ) || ! isset( $part['href'], $part['css'] ) || ! is_string( $part['href'] ) || ! is_string( $part['css'] ) ) {
				continue;
			}
			$href = self::norm_href( $part['href'] );
			if ( '' === $href || strlen( $href ) > 2000 || isset( $parts[ $href ] ) ) {
				continue;
			}
			$css            = '' === trim( $part['css'] ) ? '' : SLC_Critical::sanitize( $part['css'] );
			$bytes         += strlen( $css );
			$parts[ $href ] = $css;
			$hashes[ $href ] = self::file_hash( $href );
		}
		if ( ! $parts ) {
			return new WP_Error( 'slc_empty', 'The browser found no stylesheet on this page that it could read, so nothing can be removed.' );
		}
		if ( $bytes > self::MAX ) {
			return new WP_Error( 'slc_big', 'The result is ' . size_format( $bytes ) . ', which is too big: most of the styles seem to be in use. Removing unused CSS would not help this page.' );
		}
		if ( ! wp_mkdir_p( self::dir() ) ) {
			return new WP_Error( 'slc_dir', 'Cannot create ' . self::dir() );
		}
		SLC_Cache::ensure_dirs();
		if ( ! file_exists( self::dir() . '/index.php' ) ) {
			@file_put_contents( self::dir() . '/index.php', "<?php\n// Silence is golden.\n" );
		}

		$before = isset( $data['before'] ) ? max( 0, (int) $data['before'] ) : 0;
		$list   = array();
		foreach ( $parts as $href => $css ) {
			$item = array(
				'href' => $href,
				'css'  => $css,
			);
			if ( '' !== $hashes[ $href ] ) {
				$item['h'] = $hashes[ $href ];
			}
			$list[] = $item;
		}
		$doc = wp_json_encode(
			array(
				'v'      => self::FORMAT,
				'url'    => $clean_url,
				'time'   => time(),
				'before' => $before,
				'parts'  => $list,
			)
		);
		if ( ! is_string( $doc ) ) {
			return new WP_Error( 'slc_write', 'Cannot encode the result.' );
		}

		$key  = SLC_Critical::key( $host, $path );
		$file = self::file_for_key( $key );
		$tmp  = $file . '.' . wp_generate_password( 6, false ) . '.tmp';
		if ( false === file_put_contents( $tmp, $doc, LOCK_EX ) ) {
			return new WP_Error( 'slc_write', 'Cannot write the unused CSS file.' );
		}
		@chmod( $tmp, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
		if ( ! @rename( $tmp, $file ) ) {
			@unlink( $tmp );
			return new WP_Error( 'slc_write', 'Cannot write the unused CSS file.' );
		}

		$idx         = self::index();
		$idx[ $key ] = array(
			'url'    => $clean_url,
			'time'   => time(),
			'bytes'  => $bytes,
			'before' => $before,
		);
		update_option( self::INDEX, $idx, false );
		self::set_stale( $key, '' );
		SLC_Debug::log( 'critical', 'saved unused CSS for ' . $path . ' (' . $bytes . ' bytes' . ( $before ? ' of about ' . $before : '' ) . ')' );

		// Rebuild the cached page so it picks the new result up.
		SLC_Cache::delete_url( $clean_url );
		if ( SLC_Settings::get( 'cache_preload' ) && SLC_Settings::get( 'cache_enabled' ) ) {
			SLC_Preload::enqueue( array( $clean_url ) );
		}
		return $idx[ $key ];
	}

	/** Forget one page's result without touching the page cache (the caller clears it). */
	private static function forget_key( $key ) {
		@unlink( self::file_for_key( $key ) );
		self::set_stale( $key, '' );
		$idx = self::index();
		if ( isset( $idx[ $key ] ) ) {
			unset( $idx[ $key ] );
			update_option( self::INDEX, $idx, false );
		}
	}

	public static function delete( $url ) {
		$parsed = SLC_Critical::parse_url( $url );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		list( $host, $path, $clean_url ) = $parsed;
		self::forget_key( SLC_Critical::key( $host, $path ) );
		SLC_Cache::delete_url( $clean_url );
		return true;
	}

	/** Forget every result (the page cache is cleared by the caller). */
	private static function forget_all() {
		SLC_Cache::rrmdir( self::dir() );
		delete_option( self::INDEX );
		delete_option( self::STALE );
	}

	public static function delete_all() {
		self::forget_all();
		SLC_Cache::clear_pages();
	}

	/* ------------------------------------------------------------------
	 * Keeping the stored results honest
	 * ------------------------------------------------------------------ */

	public static function on_save_post( $post_id, $post = null ) {
		if ( ! self::count() || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		self::forget_post( $post_id );
	}

	public static function on_elementor_save( $post_id ) {
		if ( self::count() ) {
			self::forget_post( $post_id );
		}
	}

	private static function forget_post( $post_id ) {
		$link = get_permalink( $post_id );
		if ( ! $link ) {
			return;
		}
		$parsed = SLC_Critical::parse_url( $link );
		if ( ! is_wp_error( $parsed ) ) {
			self::forget_key( SLC_Critical::key( $parsed[0], $parsed[1] ) );
		}
	}

	public static function on_site_change() {
		if ( self::count() ) {
			self::forget_all();
			SLC_Debug::log( 'critical', 'unused CSS results forgotten after a change to the theme, menus or plugins' );
		}
	}

	/* ------------------------------------------------------------------
	 * Applying it to a page (called by SLC_Optimizer, before every other step)
	 * ------------------------------------------------------------------ */

	public static function apply( $html ) {
		self::$applied = false;
		$data          = self::data_for_request();
		if ( ! $data ) {
			return $html;
		}
		$map  = array();
		$hash = array();
		foreach ( $data['parts'] as $part ) {
			if ( is_array( $part ) && isset( $part['href'], $part['css'] ) && is_string( $part['href'] ) && is_string( $part['css'] ) ) {
				$map[ $part['href'] ] = $part['css'];
				if ( isset( $part['h'] ) && is_string( $part['h'] ) && '' !== $part['h'] ) {
					$hash[ $part['href'] ] = $part['h'];
				}
			}
		}
		if ( ! $map ) {
			return $html;
		}

		// Never touch <link> tags inside <noscript>, scripts, templates, styles or comments.
		$stash     = array();
		$protected = preg_replace_callback(
			'#<(script|noscript|style|textarea|template)\b.*?</\1>|<!--.*?-->#is',
			function ( $m ) use ( &$stash ) {
				$key           = '<!--SLCU' . count( $stash ) . '-->';
				$stash[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		if ( null === $protected ) {
			return $html;
		}

		$found     = array();
		$edited    = array();
		$protected = preg_replace_callback(
			'#<link\b[^>]*>#i',
			function ( $m ) use ( $map, $hash, &$found, &$edited ) {
				$tag  = $m[0];
				$href = self::attr_value( $tag, 'href' );
				if ( null === $href || '' !== self::skip_reason( $tag ) ) {
					return $tag; // Not a stylesheet we may touch (see skip_reason()).
				}
				$norm = self::norm_href( $href );
				if ( '' === $norm || ! isset( $map[ $norm ] ) || isset( $found[ $norm ] ) ) {
					return $tag; // Not one of ours, or the same file listed twice: the second one stays.
				}
				if ( isset( $hash[ $norm ] ) && self::file_hash( $norm ) !== $hash[ $norm ] ) {
					$edited[ $norm ] = true; // Same address, but the file is not the one that was measured.
					return $tag;
				}
				$found[ $norm ] = true;
				$id             = self::attr_value( $tag, 'id' );
				return '<style' . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' data-slc-used="1">' . $map[ $norm ] . '</style>';
			},
			$protected
		);
		if ( null === $protected ) {
			return $html;
		}

		// Stored parts whose stylesheet is no longer in the page with the same address (new version, removed, or one this
		// step leaves alone). Their stylesheet, if the page has a newer one, was not replaced above: it stays a <link>
		// exactly where WordPress put it, so it loads in full and the order of the cascade is unchanged.
		$missing = array_diff( array_keys( $map ), array_keys( $found ) );
		// A logged-in member can get other stylesheets than a visitor, so only visitor pages say whether a result is out of date.
		if ( ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			self::set_stale( SLC_Critical::key( SLC_Cache::request_host(), SLC_Cache::request_path() ), $missing ? ( isset( $data['url'] ) ? (string) $data['url'] : SLC_Cache::request_path() ) : '', count( $found ), count( $map ) );
		}
		if ( ! $found ) {
			SLC_Debug::log( 'critical', 'unused CSS not used: none of the ' . count( $map ) . ' stored stylesheet(s) is in the page unchanged, e.g. ' . reset( $missing ) );
			return $html;
		}
		if ( $missing && ! apply_filters( 'slc_unused_partial', true ) ) {
			SLC_Debug::log( 'critical', 'unused CSS not used: ' . count( $missing ) . ' stylesheet(s) changed or are gone, e.g. ' . reset( $missing ) );
			return $html;
		}
		if ( $missing ) {
			SLC_Debug::log( 'critical', 'unused CSS used for ' . count( $found ) . ' stylesheet(s); ' . count( $missing ) . ' changed or gone stay in full' . ( $edited ? ' (' . count( $edited ) . ' edited without a new version)' : '' ) . ', e.g. ' . reset( $missing ) );
		}

		// Also true for a partly used result: the stylesheets left in full must not be made asynchronous by critical CSS,
		// or they would load after the inline parts that stand around them and change the cascade.
		self::$applied = true;
		return strtr( $protected, $stash );
	}

	/** Addresses whose saved result no longer fits the page: key => address. */
	public static function stale() {
		return array_map( function ( $p ) { return $p['url']; }, self::stale_details() );
	}

	/**
	 * The same pages with their counts: key => array( 'url', 'used', 'total' ). 'used' is how many of the page's
	 * 'total' stored stylesheets still use the result. Both are null for an entry saved by an older version, until
	 * that page is built again.
	 */
	public static function stale_details() {
		$list = get_option( self::STALE, array() );
		$out  = array();
		foreach ( is_array( $list ) ? $list : array() as $key => $v ) {
			$v           = is_array( $v ) ? $v : array( 'url' => (string) $v );
			$out[ $key ] = array(
				'url'   => isset( $v['url'] ) ? (string) $v['url'] : '',
				'used'  => isset( $v['used'] ) ? (int) $v['used'] : null,
				'total' => isset( $v['total'] ) ? (int) $v['total'] : null,
			);
		}
		return $out;
	}

	/** One line for each out-of-date page, such as "/shop/: 4 of 6 stylesheets still use the result". At most $max. */
	public static function stale_lines( $max = 5 ) {
		$out = array();
		foreach ( array_slice( self::stale_details(), 0, $max ) as $p ) {
			$path  = wp_parse_url( $p['url'], PHP_URL_PATH );
			$query = wp_parse_url( $p['url'], PHP_URL_QUERY );
			$name  = ( $path ? $path : '/' ) . ( $query ? '?' . $query : '' );
			$out[] = null === $p['total']
				? $name . ': not counted yet (counted when the page is next rebuilt)'
				: $name . ': ' . $p['used'] . ' of ' . $p['total'] . ( 1 === $p['total'] ? ' stylesheet' : ' stylesheets' ) . ' still ' . ( 1 === $p['used'] ? 'uses' : 'use' ) . ' the result';
		}
		return $out;
	}

	/** Remember (or, with an empty address, forget) that a result is out of date. Written only when it changes. */
	private static function set_stale( $key, $url, $used = 0, $total = 0 ) {
		$list = get_option( self::STALE, array() );
		$list = is_array( $list ) ? $list : array();
		if ( '' === (string) $url ) {
			if ( ! isset( $list[ $key ] ) ) {
				return;
			}
			unset( $list[ $key ] );
		} else {
			$entry = array( 'url' => (string) $url, 'used' => (int) $used, 'total' => (int) $total );
			if ( isset( $list[ $key ] ) && $list[ $key ] === $entry ) {
				return;
			}
			$list[ $key ] = $entry;
		}
		update_option( self::STALE, $list, false );
	}

	/**
	 * A short hash of the file behind a stylesheet address, or '' when the file is not on this server (another host,
	 * a CDN address) or cannot be read. Cheap: a page is only built when it is not cached, and the hash of a file is
	 * kept for the rest of the request while its size and time stay the same.
	 */
	public static function file_hash( $href ) {
		static $memo = array();
		if ( ! class_exists( 'SLC_Optimizer' ) ) {
			return '';
		}
		$path = SLC_Optimizer::local_path( $href );
		if ( ! $path ) {
			return '';
		}
		clearstatcache( true, $path ); // A long-running job (preload, cron) must not read a size or time from before an edit.
		$size = @filesize( $path );
		if ( false === $size || $size > 5 * MB_IN_BYTES ) {
			return '';
		}
		$key = $path . '|' . $size . '|' . (int) @filemtime( $path );
		if ( ! isset( $memo[ $key ] ) ) {
			$md5          = @md5_file( $path );
			$memo[ $key ] = false === $md5 ? '' : substr( $md5, 0, 12 );
		}
		return $memo[ $key ];
	}

	/**
	 * Why a <link> tag is left alone by apply(), as a short phrase, or '' when apply() may replace it. Kept in one
	 * place so the Test tab explains exactly what apply() does.
	 */
	public static function skip_reason( $tag ) {
		if ( ! preg_match( '#rel\s*=\s*["\']?stylesheet["\'\s>/]#i', $tag ) ) {
			return 'not a stylesheet';
		}
		if ( false !== stripos( $tag, 'data-slc-skip' ) ) {
			return 'marked data-slc-skip';
		}
		if ( preg_match( '#\s(?:onload|disabled|title)\b#i', $tag ) ) {
			return 'managed by something else (it has onload, disabled or title)';
		}
		$media = self::attr_value( $tag, 'media' );
		if ( null !== $media && ! preg_match( '#^\s*(?:all|screen)?\s*$#i', $media ) ) {
			return 'only for media "' . trim( $media ) . '"';
		}
		return '';
	}

	/**
	 * What would happen to each stored stylesheet on a page as WordPress built it (the page without Speedlane).
	 * Returns href => array( status, detail ), status being:
	 *   reduced  the page has it and apply() replaces it
	 *   skipped  the page has it but apply() leaves it alone on purpose; detail is the reason
	 *   edited   the page has it, but its file is not the one that was measured (hash differs)
	 *   version  the page has the same file with another address (new ?ver=); detail is the new address
	 *   absent   the page does not have it any more
	 */
	public static function explain( $html, array $hrefs, array $hashes = array() ) {
		$plain = preg_replace( '#<(script|noscript|style|textarea|template)\b.*?</\1>|<!--.*?-->#is', '', (string) $html );
		$plain = null === $plain ? (string) $html : $plain;
		$by    = array(); // normalised address => list of tags, in page order.
		$paths = array(); // address without query => first normalised address seen.
		if ( preg_match_all( '#<link\b[^>]*>#i', $plain, $m ) ) {
			foreach ( $m[0] as $tag ) {
				$href = self::attr_value( $tag, 'href' );
				if ( null === $href || 'not a stylesheet' === self::skip_reason( $tag ) ) {
					continue;
				}
				$norm = self::norm_href( $href );
				if ( '' === $norm ) {
					continue;
				}
				$by[ $norm ][] = $tag;
				$path          = preg_replace( '/\?.*$/', '', $norm );
				if ( ! isset( $paths[ $path ] ) ) {
					$paths[ $path ] = $norm;
				}
			}
		}
		$out = array();
		foreach ( $hrefs as $href ) {
			if ( isset( $by[ $href ] ) ) {
				$why = null;
				foreach ( $by[ $href ] as $tag ) {
					$r = self::skip_reason( $tag );
					if ( '' === $r ) {
						$why = '';
						break;
					}
					if ( null === $why ) {
						$why = $r;
					}
				}
				if ( '' !== $why ) {
					$out[ $href ] = array( 'skipped', (string) $why );
				} elseif ( isset( $hashes[ $href ] ) && '' !== $hashes[ $href ] && self::file_hash( $href ) !== $hashes[ $href ] ) {
					$out[ $href ] = array( 'edited', '' );
				} else {
					$out[ $href ] = array( 'reduced', '' );
				}
				continue;
			}
			$path         = preg_replace( '/\?.*$/', '', $href );
			$out[ $href ] = isset( $paths[ $path ] ) ? array( 'version', $paths[ $path ] ) : array( 'absent', '' );
		}
		return $out;
	}

	/** Value of one attribute of a tag, or null. */
	private static function attr_value( $tag, $name ) {
		if ( preg_match( '#(?<![\w:-])' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))#i', $tag, $m ) ) {
			for ( $i = 1; $i <= 3; $i++ ) {
				if ( isset( $m[ $i ] ) && '' !== $m[ $i ] ) {
					return $m[ $i ];
				}
			}
			return '';
		}
		return null;
	}

	/* ------------------------------------------------------------------
	 * AJAX (administrators only; the nonce is the Critical CSS tab's)
	 * ------------------------------------------------------------------ */

	private static function ajax_guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		check_ajax_referer( 'slc_critical', 'nonce' );
	}

	private static function row_data( $info ) {
		$before = isset( $info['before'] ) ? (int) $info['before'] : 0;
		$bytes  = (int) $info['bytes'];
		$saved  = ( $before > 0 && $bytes < $before ) ? (int) round( 100 * ( 1 - $bytes / $before ) ) : 0;
		return array(
			'time'  => (int) $info['time'],
			'ago'   => human_time_diff( (int) $info['time'] ) . ' ago',
			'bytes' => $bytes,
			'size'  => size_format( $bytes ) . ( $before > 0 ? ' / ' . size_format( $before ) : '' ),
			'saved' => $saved,
		);
	}

	public static function ajax_save() {
		self::ajax_guard();
		$url  = isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : ''; // phpcs:ignore WordPress.Security
		$json = isset( $_POST['data'] ) ? wp_unslash( $_POST['data'] ) : ''; // phpcs:ignore WordPress.Security
		$res  = self::save( $url, $json );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( self::row_data( $res ) );
	}

	public static function ajax_delete() {
		self::ajax_guard();
		$url = isset( $_POST['url'] ) ? wp_unslash( $_POST['url'] ) : ''; // phpcs:ignore WordPress.Security
		$res = self::delete( $url );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success();
	}

	public static function ajax_clear() {
		self::ajax_guard();
		self::delete_all();
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Admin screen (below the Critical CSS panel, same tab)
	 * ------------------------------------------------------------------ */

	/** Pages shown in the table: the preload list plus everything that already has a result. */
	private static function page_list() {
		$known = array();
		foreach ( self::index() as $info ) {
			$known[ $info['url'] ] = $info;
		}
		$urls = SLC_Preload::build_urls();
		foreach ( array_keys( $known ) as $u ) {
			if ( ! in_array( $u, $urls, true ) ) {
				$urls[] = $u;
			}
		}
		$urls = array_slice( $urls, 0, 300 );
		$rows = array();
		foreach ( $urls as $u ) {
			$rows[] = array( $u, isset( $known[ $u ] ) ? $known[ $u ] : null );
		}
		return $rows;
	}

	public static function render_panel() {
		$enabled = (bool) SLC_Settings::get( 'unused_css' );
		echo '<hr><h2>' . esc_html__( 'Generate unused CSS removal', 'speedlane-cache' ) . '</h2>';
		if ( ! $enabled ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The feature is switched off above. You can generate now; the results are used as soon as you turn it on.', 'speedlane-cache' ) . '</p></div>';
		}
		echo '<p class="description slc-maxw-800">' . esc_html__( 'Works like the critical CSS generator above, but looks at the whole page, not only the first screen: each page is loaded in a hidden frame inside this browser tab (logged out, at a desktop and a phone size) and scrolled to the bottom. Every style file of the page is cut down to the rules the page can use, and the visitor gets only those. Keep this tab open and in front while it runs, and open the admin on the same address as the site (same www and https).', 'speedlane-cache' ) . '</p>';
		echo '<p class="description slc-maxw-800">' . esc_html__( 'Check each page in a private window after generating. If a page looks wrong, use “Turn off for this page” in the page editor (or in the Speedlane menu on the page), or delete its result here. A result is dropped automatically when the page is saved or when you change the theme, menus or plugins; the page then loads its full style files until you generate again. When only some style files get a new version, or are edited without one, only those load in full; the others keep using the result until you generate again. Pages that have a result do not also use critical CSS.', 'speedlane-cache' ) . '</p>';

		echo '<p>';
		echo '<button type="button" class="button button-primary" id="slc-uc-missing">' . esc_html__( 'Generate missing', 'speedlane-cache' ) . '</button> ';
		echo '<button type="button" class="button" id="slc-uc-all">' . esc_html__( 'Regenerate all', 'speedlane-cache' ) . '</button> ';
		echo '<button type="button" class="button" id="slc-uc-stop" disabled>' . esc_html__( 'Stop', 'speedlane-cache' ) . '</button> ';
		echo '<button type="button" class="button" id="slc-uc-clear">' . esc_html__( 'Delete all', 'speedlane-cache' ) . '</button>';
		echo '</p>';
		echo '<p><input type="url" class="regular-text" id="slc-uc-url" placeholder="' . esc_attr( home_url( '/some-page/' ) ) . '"> <button type="button" class="button" id="slc-uc-add">' . esc_html__( 'Generate this URL', 'speedlane-cache' ) . '</button></p>';
		echo '<p id="slc-uc-progress" class="slc-progress-line"></p>';

		echo '<table class="widefat striped slc-maxw-900" id="slc-uc-table"><thead><tr><th>' . esc_html__( 'Page', 'speedlane-cache' ) . '</th><th class="slc-w-210">' . esc_html__( 'Status', 'speedlane-cache' ) . '</th><th class="slc-w-130">' . esc_html__( 'Size (now / before)', 'speedlane-cache' ) . '</th><th class="slc-w-130"></th></tr></thead><tbody>';
		foreach ( self::page_list() as $row ) {
			list( $u, $info ) = $row;
			$data = $info ? self::row_data( $info ) : null;
			echo '<tr data-url="' . esc_attr( $u ) . '" data-done="' . ( $info ? '1' : '0' ) . '">';
			echo '<td><a href="' . esc_url( $u ) . '" target="_blank" rel="noopener">' . esc_html( wp_parse_url( $u, PHP_URL_PATH ) ?: '/' ) . '</a></td>';
			echo '<td class="slc-cc-status">' . ( $data ? 'Generated ' . esc_html( $data['ago'] ) . ( $data['saved'] ? ', ' . (int) $data['saved'] . '% smaller' : '' ) : 'Not generated' ) . '</td>';
			echo '<td class="slc-cc-size">' . ( $data ? esc_html( $data['size'] ) : '' ) . '</td>';
			echo '<td><button type="button" class="button-link" data-act="gen">Generate</button> &nbsp; <button type="button" class="button-link" data-act="del">Delete</button></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}
}
