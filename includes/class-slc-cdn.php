<?php
defined( 'ABSPATH' ) || exit;

/**
 * CDN URL rewrite.
 *
 * Replaces this site's address with the CDN address for files that live in wp-content and wp-includes
 * (images, CSS, JS, fonts, video, audio). It runs on the finished HTML before the page is cached, and on
 * url() inside the CSS files Speedlane minifies or combines. Pages, admin-ajax and the REST API are never touched.
 */
class SLC_CDN {

	/** Rewritten file types. Filter: slc_cdn_extensions. */
	const EXT = 'jpg|jpeg|jpe|png|gif|webp|avif|svg|ico|bmp|css|js|woff|woff2|ttf|otf|eot|mp4|webm|mp3|m4a|ogg';

	private static $cfg = null;

	/**
	 * Settings turned into what the rewrite needs, or false when the CDN is off or not usable.
	 * array( origin, base, hosts (regex alternation), paths, ext, exclude )
	 */
	private static function config() {
		if ( null !== self::$cfg ) {
			return self::$cfg;
		}
		self::$cfg = false;
		if ( ! SLC_Settings::get( 'cdn_enabled' ) ) {
			return false;
		}
		$url = rtrim( (string) SLC_Settings::get( 'cdn_url' ), '/' );
		if ( '' === $url ) {
			return false;
		}
		$p = wp_parse_url( 0 === strpos( $url, '//' ) ? 'https:' . $url : $url );
		if ( empty( $p['host'] ) ) {
			return false;
		}

		$hosts = array();
		foreach ( array( home_url(), site_url(), content_url(), includes_url() ) as $u ) {
			$h = strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) );
			if ( '' !== $h ) {
				$hosts[ $h ] = true;
			}
		}
		if ( isset( $hosts[ strtolower( $p['host'] ) ] ) ) {
			return false; // The CDN address is the site itself: nothing to do.
		}

		$paths = array();
		foreach ( array( content_url(), includes_url() ) as $u ) {
			$path = rtrim( (string) wp_parse_url( $u, PHP_URL_PATH ), '/' );
			if ( '' !== $path ) {
				$paths[ $path . '/' ] = true;
			}
		}
		if ( ! $paths ) {
			return false;
		}

		$ext = (string) apply_filters( 'slc_cdn_extensions', self::EXT );
		$ext = preg_replace( '/[^a-z0-9|]/i', '', $ext );
		if ( '' === $ext ) {
			return false;
		}

		self::$cfg = array(
			'origin'  => $url,
			'scheme'  => isset( $p['scheme'] ) ? $p['scheme'] : 'https',
			'host'    => $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ),
			'hosts'   => implode( '|', array_map( 'preg_quote', array_keys( $hosts ) ) ),
			'paths'   => array_keys( $paths ),
			'ext'     => $ext,
			'exclude' => SLC_Settings::lines( 'cdn_exclude' ),
		);
		return self::$cfg;
	}

	/** Is the CDN switched on and usable? */
	public static function active() {
		return false !== self::config();
	}

	/** Goes into the names of generated CSS files, so they are rebuilt when the CDN setting changes. Empty when off. */
	public static function signature() {
		$c = self::config();
		return $c ? md5( $c['origin'] . '|' . $c['ext'] . '|' . implode( ',', $c['exclude'] ) ) : '';
	}

	/** Preconnect hints for the CDN host: one for images/CSS/JS, one with CORS for fonts. */
	public static function preconnect_tags() {
		$c = self::config();
		if ( ! $c ) {
			return '';
		}
		$origin = $c['scheme'] . '://' . $c['host'];
		return '<link rel="preconnect" href="' . esc_url( $origin ) . '"><link rel="preconnect" href="' . esc_url( $origin ) . '" crossorigin>';
	}

	/** Is this site URL path a file the CDN should serve? $path has no query string. */
	private static function wanted( $url, $path, $c ) {
		$ok = false;
		foreach ( $c['paths'] as $base ) {
			if ( 0 === strpos( $path, $base ) ) {
				$ok = true;
				break;
			}
		}
		if ( ! $ok || ! preg_match( '#\.(?:' . $c['ext'] . ')$#i', $path ) ) {
			return false;
		}
		foreach ( $c['exclude'] as $needle ) {
			if ( false !== stripos( $url, $needle ) ) {
				return false;
			}
		}
		return true;
	}

	/** One character of a URL: not whitespace, quote, bracket, backslash or comma, and not the start of an HTML-escaped quote. */
	const CH = '(?:(?!&quot;|&#0?39;|&apos;)[^\s"\'<>()\\\\,])';

	/** Plain URLs, in attributes, inline CSS and scripts. */
	private static function rewrite_plain( $text, $c ) {
		$re  = '~(?<![\w:.\\\\/@-])(?:https?:)?//(?:' . $c['hosts'] . ')(?::\d+)?(/' . self::CH . '*)~i';
		$out = preg_replace_callback(
			$re,
			function ( $m ) use ( $c ) {
				$path = preg_replace( '/[?#].*$/', '', $m[1] );
				if ( ! self::wanted( $m[0], $path, $c ) ) {
					return $m[0];
				}
				return $c['origin'] . $m[1];
			},
			$text
		);
		return null === $out ? $text : $out;
	}

	/** URLs with escaped slashes (https:\/\/site\/wp-content\/...), as found in JSON inside scripts and data-* attributes. */
	private static function rewrite_escaped( $text, $c ) {
		$re  = '~(?<![\w:.\\\\/@-])(?:https?:)?\\\\/\\\\/(?:' . $c['hosts'] . ')(?::\d+)?((?:\\\\/' . self::CH . '*)+)~i';
		$out = preg_replace_callback(
			$re,
			function ( $m ) use ( $c ) {
				$plain = str_replace( '\\/', '/', $m[1] );
				$path  = preg_replace( '/[?#].*$/', '', $plain );
				if ( ! self::wanted( str_replace( '\\/', '/', $m[0] ), $path, $c ) ) {
					return $m[0];
				}
				return str_replace( '/', '\\/', $c['origin'] ) . $m[1];
			},
			$text
		);
		return null === $out ? $text : $out;
	}

	/** The whole page. */
	public static function rewrite( $html ) {
		$c = self::config();
		if ( ! $c || ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		$html = self::rewrite_plain( $html, $c );
		if ( false !== strpos( $html, '\\/' ) ) {
			$html = self::rewrite_escaped( $html, $c );
		}
		return $html;
	}

	/** url() and @import inside a stylesheet that Speedlane writes (they hold absolute URLs by then). */
	public static function rewrite_css( $css ) {
		$c = self::config();
		if ( ! $c || ! is_string( $css ) || '' === $css ) {
			return $css;
		}
		return self::rewrite_plain( $css, $c );
	}
}
