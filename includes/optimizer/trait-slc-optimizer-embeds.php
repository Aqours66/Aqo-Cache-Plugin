<?php
defined( 'ABSPATH' ) || exit;

/**
 * Part of SLC_Optimizer: video and map facades and the delayed captcha scripts.
 * Moved out of class-slc-optimizer.php in 1.46.0 without any change to the code.
 */
trait SLC_Optimizer_Embeds {

	/* ------------------------------------------------------------------
	 * Self-hosted video / audio: do not download the whole file up front
	 * ------------------------------------------------------------------ */

	/**
	 * <video> / <audio> without a preload attribute get preload="none" (video with a poster image to show)
	 * or "metadata" (first frame / duration only). Autoplay media and the lazy-load exclude keywords are skipped.
	 */
	private static function video_preload( $html ) {
		if ( false === stripos( $html, '<video' ) && false === stripos( $html, '<audio' ) ) {
			return $html;
		}
		$exclude = SLC_Settings::lines( 'lazy_exclude' );

		$stash     = array();
		$protected = preg_replace_callback(
			'#<(script|noscript|style|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is',
			function ( $m ) use ( &$stash ) {
				$key           = '<!--SLCA' . count( $stash ) . '-->';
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
			'#<(?:video|audio)\b[^>]*>#i',
			function ( $m ) use ( $exclude, &$changed ) {
				$tag = $m[0];
				if ( self::has_attr( $tag, 'preload' ) || self::has_attr( $tag, 'autoplay' ) || self::contains_any( $tag, $exclude ) ) {
					return $tag;
				}
				$mode = ( 0 === stripos( $tag, '<video' ) && ! empty( self::attr( $tag, 'poster' ) ) ) ? 'none' : 'metadata';
				$new  = self::add_attr( $tag, 'preload="' . $mode . '"' );
				if ( $new !== $tag ) {
					$changed++;
				}
				return $new;
			},
			$protected
		);
		if ( null === $protected || 0 === $changed ) {
			return $html;
		}
		return strtr( $protected, $stash );
	}

	/* ------------------------------------------------------------------
	 * YouTube / Vimeo facade
	 *
	 * Each YouTube or Vimeo <iframe> becomes a thumbnail with a play button. The original
	 * <iframe> is kept inside an inert <template> (it loads nothing) and a <noscript> copy is
	 * added for visitors without JavaScript. On click, the iframe is put back with autoplay on.
	 * Videos that autoplay or run as a background are left alone.
	 * ------------------------------------------------------------------ */


	/** array( 'yt'|'vi', id, vimeo hash ) for a YouTube / Vimeo embed URL that should get a facade, else false. */
	private static function video_info( $src ) {
		$src = trim( $src );
		if ( 0 === strpos( $src, '//' ) ) {
			$src = 'https:' . $src;
		}
		$p = wp_parse_url( $src );
		if ( ! is_array( $p ) || empty( $p['host'] ) || empty( $p['path'] ) ) {
			return false;
		}
		if ( ! empty( $p['scheme'] ) && ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		$query = array();
		if ( ! empty( $p['query'] ) ) {
			parse_str( $p['query'], $query );
		}
		// Meant to start by itself: a facade would break it.
		foreach ( array( 'autoplay', 'background' ) as $k ) {
			if ( isset( $query[ $k ] ) && is_scalar( $query[ $k ] ) && in_array( strtolower( (string) $query[ $k ] ), array( '1', 'true' ), true ) ) {
				return false;
			}
		}
		$host = strtolower( $p['host'] );
		if ( in_array( $host, array( 'youtube.com', 'www.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com' ), true ) && preg_match( '#^/embed/([A-Za-z0-9_-]{11})/?$#', $p['path'], $m ) && 'videoseries' !== $m[1] ) { // "videoseries" = playlist embed: no single video to show.
			return array( 'yt', $m[1], '' );
		}
		if ( 'player.vimeo.com' === $host && preg_match( '#^/video/(\d+)/?$#', $p['path'], $m ) ) {
			$hash = ( isset( $query['h'] ) && is_string( $query['h'] ) && preg_match( '/^[A-Za-z0-9]+$/', $query['h'] ) ) ? $query['h'] : '';
			return array( 'vi', $m[1], $hash );
		}
		return false;
	}

	/**
	 * Thumbnail URL ('' = none). Lookups happen while a page is being cached, are remembered in
	 * transients and capped at 5 per page, so a visitor never waits on them twice.
	 */
	private static function video_thumb( $kind, $id, $hash ) {
		if ( 'yt' === $kind ) {
			$hq  = 'https://i.ytimg.com/vi/' . $id . '/hqdefault.jpg';
			$max = 'https://i.ytimg.com/vi/' . $id . '/maxresdefault.jpg';
			$key = 'slc_vt_' . md5( 'yt' . $id );
			$got = get_transient( $key );
			if ( 'max' === $got ) {
				return $max;
			}
			if ( 'hq' === $got || self::$video_lookups >= 5 ) {
				return $hq;
			}
			self::$video_lookups++;
			// Not every video has a maxres image (YouTube answers 404): fall back to the 480x360 one.
			$res  = wp_remote_head( $max, array( 'timeout' => 3, 'redirection' => 2 ) );
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			if ( 200 === $code ) {
				set_transient( $key, 'max', 30 * DAY_IN_SECONDS );
				return $max;
			}
			set_transient( $key, 'hq', 404 === $code ? 30 * DAY_IN_SECONDS : HOUR_IN_SECONDS );
			return $hq;
		}

		// Vimeo has no fixed thumbnail URL: ask its oEmbed endpoint.
		$key = 'slc_vt_' . md5( 'vi' . $id . $hash );
		$got = get_transient( $key );
		if ( is_string( $got ) ) {
			return '0' === $got ? '' : $got;
		}
		if ( self::$video_lookups >= 5 ) {
			return '';
		}
		self::$video_lookups++;
		$page = 'https://vimeo.com/' . $id . ( '' !== $hash ? '/' . $hash : '' );
		$res  = wp_remote_get( 'https://vimeo.com/api/oembed.json?width=960&url=' . rawurlencode( $page ), array( 'timeout' => 3 ) );
		if ( is_wp_error( $res ) ) {
			set_transient( $key, '0', HOUR_IN_SECONDS );
			return '';
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = 200 === $code ? json_decode( wp_remote_retrieve_body( $res ), true ) : null;
		$url  = ( is_array( $data ) && ! empty( $data['thumbnail_url'] ) && is_string( $data['thumbnail_url'] ) ) ? $data['thumbnail_url'] : '';
		$host = '' !== $url ? strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) : '';
		if ( '' === $host || ( 'i.vimeocdn.com' !== $host && '.vimeocdn.com' !== substr( $host, -13 ) ) || 0 !== strpos( $url, 'https://' ) ) {
			set_transient( $key, '0', ( 403 === $code || 404 === $code ) ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
			return '';
		}
		set_transient( $key, $url, 30 * DAY_IN_SECONDS );
		return $url;
	}

	private static function video_facade( $html ) {
		if ( false === stripos( $html, '<iframe' ) ) {
			return $html;
		}
		$exclude = SLC_Settings::lines( 'lazy_exclude' );
		self::$video_lookups = 0;

		// Hide scripts, styles, comments, noscript and templates from the regex below.
		$stash     = array();
		$protected = preg_replace_callback(
			'#<(script|noscript|style|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is',
			function ( $m ) use ( &$stash ) {
				$key           = '<!--SLCV' . count( $stash ) . '-->';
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
			'#<iframe\b[^>]*>.*?</iframe\s*>#is',
			function ( $m ) use ( $exclude, &$changed ) {
				$el = $m[0];
				if ( ! preg_match( '#^<iframe\b[^>]*>#i', $el, $open ) ) {
					return $el;
				}
				$tag = $open[0];
				$src = self::attr( $tag, 'src' );
				if ( null === $src || '' === $src || self::has_attr( $tag, 'data-slc-nofacade' ) || self::contains_any( $tag, $exclude ) ) {
					return $el;
				}
				$video = self::video_info( html_entity_decode( $src, ENT_QUOTES ) );
				if ( ! $video ) {
					return $el;
				}
				list( $kind, $id, $hash ) = $video;

				$title = trim( html_entity_decode( (string) self::attr( $tag, 'title' ), ENT_QUOTES ) );
				$label = '' !== $title ? $title : ( 'yt' === $kind ? 'YouTube video' : 'Vimeo video' );
				$class = trim( html_entity_decode( (string) self::attr( $tag, 'class' ), ENT_QUOTES ) );
				$style = trim( html_entity_decode( (string) self::attr( $tag, 'style' ), ENT_QUOTES ) );
				$w     = self::attr( $tag, 'width' );
				$h     = self::attr( $tag, 'height' );
				if ( null !== $w && null !== $h && ctype_digit( $w ) && ctype_digit( $h ) && (int) $w > 0 && (int) $h > 0 ) {
					$style = ( '' !== $style ? rtrim( $style, "; \t" ) . ';' : '' ) . 'width:' . (int) $w . 'px;aspect-ratio:' . (int) $w . '/' . (int) $h;
				}

				// A <span> (styled display:block) rather than a <div>: iframes often sit inside a <p>, where a <div> would split the paragraph.
				$thumb = self::video_thumb( $kind, $id, $hash );
				$out   = '<span class="' . esc_attr( trim( 'slc-facade ' . $class ) ) . '" data-slc-p="' . $kind . '"' . ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' ) . '>';
				if ( '' !== $thumb ) {
					$out .= '<img src="' . esc_url( $thumb ) . '" alt="" ' . ( ! empty( self::$s['lazy_images'] ) ? 'loading="lazy" ' : '' ) . 'decoding="async">';
				}
				$out .= '<button type="button" class="slc-play" aria-label="' . esc_attr( 'Play video: ' . $label ) . '"></button>';
				$out .= '<template>' . $el . '</template></span><noscript>' . $el . '</noscript>';
				$changed++;
				return $out;
			},
			$protected
		);
		if ( null === $protected || 0 === $changed ) {
			return $html;
		}

		self::$head .= '<style id="slc-facade-css">' . self::facade_css() . '</style><noscript><style>.slc-facade{display:none!important}</style></noscript>';
		self::$foot .= '<script>' . self::facade_js() . '</script>';

		return strtr( $protected, $stash );
	}

	private static function facade_css() {
		return '.slc-facade{position:relative;display:block;box-sizing:border-box;width:100%;max-width:100%;aspect-ratio:16/9;overflow:hidden;background:#000;cursor:pointer}'
			. '.slc-facade img{position:absolute;top:0;left:0;width:100%;height:100%;max-width:none;margin:0;padding:0;border:0;object-fit:cover}'
			. '.slc-facade .slc-play{position:absolute;top:50%;left:50%;width:68px;height:48px;min-width:0;min-height:0;margin:-24px 0 0 -34px;padding:0;border:0!important;border-radius:14px;background:rgba(23,23,23,.8)!important;box-shadow:none!important;font-size:0;line-height:0;cursor:pointer;-webkit-appearance:none;appearance:none;transition:background-color .15s}'
			. '.slc-facade .slc-play:before{content:"";position:absolute;top:50%;left:50%;margin:-10px 0 0 -7px;border-style:solid;border-width:10px 0 10px 18px;border-color:transparent transparent transparent #fff}'
			. '.slc-facade:hover .slc-play,.slc-facade .slc-play:focus{background:#f00!important}'
			. '.slc-facade[data-slc-p=vi]:hover .slc-play,.slc-facade[data-slc-p=vi] .slc-play:focus{background:#00adef!important}'
			. '.slc-facade .slc-play:focus-visible{outline:3px solid #fff;outline-offset:-6px}'
			. '.elementor-wrapper .slc-facade{height:100%}'
			. '.elementor-fit-aspect-ratio .slc-facade,.wp-has-aspect-ratio .slc-facade{position:absolute;top:0;left:0;width:100%!important;height:100%!important}';
	}

	private static function facade_js() {
		return <<<'JS'
(function(d){var H={yt:["https://www.youtube.com","https://i.ytimg.com"],vi:["https://player.vimeo.com","https://i.vimeocdn.com"]},done={};
function find(e){return e.target&&e.target.closest?e.target.closest(".slc-facade"):null}
function pc(f){var k=f.getAttribute("data-slc-p");if(!k||done[k])return;done[k]=1;(H[k]||[]).forEach(function(h){var l=d.createElement("link");l.rel="preconnect";l.href=h;d.head.appendChild(l)})}
function go(f){var t=f.querySelector("template"),s=t&&t.content&&t.content.querySelector("iframe");if(!s)return;
var i=d.importNode(s,true),u=i.getAttribute("src")||"",a;
try{a=new URL(u,location.href);a.searchParams.set("autoplay","1");u=a.href}catch(x){u+=(u.indexOf("?")<0?"?":"&")+"autoplay=1"}
a=i.getAttribute("allow")||"";if(!/autoplay/.test(a)){i.setAttribute("allow",a?a+"; autoplay":"autoplay")}
i.removeAttribute("loading");i.setAttribute("src",u);f.parentNode.replaceChild(i,f);try{i.focus()}catch(x){}}
d.addEventListener("click",function(e){var f=find(e);if(f){e.preventDefault();go(f)}});
["pointerover","touchstart","focusin"].forEach(function(n){d.addEventListener(n,function(e){var f=find(e);if(f){pc(f)}},{passive:true})})})(document);
JS;
	}

	/* ------------------------------------------------------------------
	 * Google Maps facade
	 *
	 * An embedded Google map (an <iframe>) keeps its place, size and styling, but its address is
	 * moved to data-slc-src and a "Click to load the map" button is laid over it. Nothing is
	 * requested from Google until the visitor clicks. A <noscript> copy is added for visitors
	 * without JavaScript.
	 * ------------------------------------------------------------------ */

	/** True for the address of an embedded Google map (Elementor widget, "Share > Embed a map" code, My Maps). */
	private static function is_map_src( $src ) {
		$src = trim( $src );
		if ( 0 === strpos( $src, '//' ) ) {
			$src = 'https:' . $src;
		}
		$p = wp_parse_url( $src );
		if ( ! is_array( $p ) || empty( $p['host'] ) || empty( $p['path'] ) ) {
			return false;
		}
		if ( ! empty( $p['scheme'] ) && ! in_array( strtolower( $p['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		if ( ! preg_match( '#^(?:www\.|maps\.)?google\.(?:com|[a-z]{2})(?:\.[a-z]{2})?$#', strtolower( $p['host'] ) ) ) {
			return false;
		}
		$path = strtolower( $p['path'] );
		if ( 0 !== strpos( $path, '/maps' ) ) {
			return false;
		}
		if ( false !== strpos( $path, '/embed' ) ) {
			return true;
		}
		$query = array();
		if ( ! empty( $p['query'] ) ) {
			parse_str( $p['query'], $query );
		}
		return isset( $query['output'] ) && is_string( $query['output'] ) && 'embed' === strtolower( $query['output'] );
	}

	private static function map_facade( $html ) {
		if ( false === stripos( $html, '<iframe' ) || false === stripos( $html, 'google.' ) ) {
			return $html;
		}
		$exclude = SLC_Settings::lines( 'lazy_exclude' );
		$label   = __( 'Click to load the map', 'speedlane-cache' );
		$note    = __( 'Loads Google Maps', 'speedlane-cache' );
		$name    = __( 'Google Map', 'speedlane-cache' );

		// Hide scripts, styles, comments, noscript and templates from the regex below.
		$stash     = array();
		$protected = preg_replace_callback(
			'#<(script|noscript|style|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is',
			function ( $m ) use ( &$stash ) {
				$key           = '<!--SLCM' . count( $stash ) . '-->';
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
			'#<iframe\b[^>]*>.*?</iframe\s*>#is',
			function ( $m ) use ( $exclude, $label, $note, $name, &$changed ) {
				$el = $m[0];
				if ( ! preg_match( '#^<iframe\b[^>]*>#i', $el, $open ) ) {
					return $el;
				}
				$tag = $open[0];
				$src = self::attr( $tag, 'src' );
				if ( null === $src || '' === $src || self::has_attr( $tag, 'data-slc-nofacade' ) || self::has_attr( $tag, 'data-slc-skip' ) || self::contains_any( $tag, $exclude ) ) {
					return $el;
				}
				if ( ! self::is_map_src( html_entity_decode( $src, ENT_QUOTES ) ) ) {
					return $el;
				}

				// Same iframe, same attributes: only the address moves, so the site's own CSS for the map still applies.
				$new_tag = preg_replace_callback(
					'#(?<=\s)src\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]+)#i',
					function ( $x ) {
						$v = $x[1];
						if ( '"' !== $v[0] && "'" !== $v[0] ) {
							$v = '"' . $v . '"';
						}
						return 'src="about:blank" data-slc-src=' . $v;
					},
					$tag,
					1
				);
				if ( null === $new_tag || $new_tag === $tag ) {
					return $el;
				}

				$title = trim( html_entity_decode( (string) self::attr( $tag, 'title' ), ENT_QUOTES ) );
				$w     = self::attr( $tag, 'width' );
				$style = html_entity_decode( (string) self::attr( $tag, 'style' ), ENT_QUOTES );
				// A map with a fixed pixel width keeps that width; any other map fills the space it is in.
				$fit = ( null !== $w && ctype_digit( $w ) && (int) $w > 0 ) || 1 === preg_match( '#(?<![\w-])width\s*:\s*\d+px#i', $style );

				$out  = '<span class="slc-map' . ( $fit ? ' slc-map-fit' : '' ) . '">' . $new_tag . substr( $el, strlen( $tag ) );
				$out .= '<button type="button" class="slc-map-ov" aria-label="' . esc_attr( $label . ': ' . ( '' !== $title ? $title : $name ) ) . '">';
				$out .= '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z"/></svg>';
				$out .= '<span>' . esc_html( $label ) . '</span><small>' . esc_html( $note ) . '</small></button></span>';
				$out .= '<noscript>' . $el . '</noscript>';
				$changed++;
				return $out;
			},
			$protected
		);
		if ( null === $protected || 0 === $changed ) {
			return $html;
		}

		self::$head .= '<style id="slc-map-css">' . self::map_css() . '</style><noscript><style>.slc-map{display:none!important}</style></noscript>';
		self::$foot .= '<script>' . self::map_js() . '</script>';

		return strtr( $protected, $stash );
	}

	private static function map_css() {
		return '.slc-map{position:relative;display:block;max-width:100%;line-height:0;vertical-align:top}'
			. '.slc-map-fit{display:inline-block}'
			. '.slc-map iframe{display:block;max-width:100%}'
			. '.slc-map .slc-map-ov{position:absolute;top:0;left:0;right:0;bottom:0;z-index:1;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;box-sizing:border-box;width:auto;height:auto;min-width:0;min-height:0;margin:0;padding:12px;border:0!important;border-radius:0;background:#e8eaed!important;color:#202124!important;font:500 14px/1.3 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;text-align:center;text-transform:none;letter-spacing:0;text-shadow:none;box-shadow:none!important;cursor:pointer;-webkit-appearance:none;appearance:none}'
			. '.slc-map .slc-map-ov svg{display:block;width:36px;height:36px;margin:0;fill:#ea4335}'
			. '.slc-map .slc-map-ov small{display:block;font-size:12px;font-weight:400;color:#5f6368}'
			. '.slc-map .slc-map-ov:hover,.slc-map .slc-map-ov:focus{background:#dde1e6!important;color:#202124!important}'
			. '.slc-map .slc-map-ov:focus-visible{outline:3px solid #1a73e8;outline-offset:-6px}';
	}

	private static function map_js() {
		return <<<'JS'
(function(d){var done=0;
function pc(){if(done)return;done=1;["https://www.google.com","https://maps.gstatic.com"].forEach(function(h){var l=d.createElement("link");l.rel="preconnect";l.href=h;d.head.appendChild(l)})}
function find(e){return e.target&&e.target.closest?e.target.closest(".slc-map-ov"):null}
d.addEventListener("click",function(e){var b=find(e);if(!b)return;e.preventDefault();
var w=b.parentNode,f=w&&w.querySelector("iframe[data-slc-src]");if(!f)return;
f.removeAttribute("loading");f.setAttribute("src",f.getAttribute("data-slc-src"));f.removeAttribute("data-slc-src");
w.removeChild(b);try{f.focus()}catch(x){}});
["pointerover","touchstart","focusin"].forEach(function(n){d.addEventListener(n,function(e){if(find(e))pc()},{passive:true})})})(document);
JS;
	}

	/* ------------------------------------------------------------------
	 * reCAPTCHA / Turnstile: load only when a form is used
	 *
	 * Many form plugins load the Google reCAPTCHA or Cloudflare Turnstile script on every page,
	 * forms or not. Here the script tag is parked (type slc/captcha, address in data-slc-src) and a
	 * tiny stand-in answers the plugins' early calls (grecaptcha.ready / execute, turnstile.ready).
	 * The real script loads when a form comes near the screen or the visitor touches one, and the
	 * waiting calls are then handed to it. A page without a form never loads it.
	 * ------------------------------------------------------------------ */

	/** 'g' (reCAPTCHA), 't' (Turnstile) or '' for a script address. */
	private static function captcha_kind( $src ) {
		$src = trim( $src );
		if ( 0 === strpos( $src, '//' ) ) {
			$src = 'https:' . $src;
		}
		if ( preg_match( '#^https?://(?:www\.)?(?:google\.com|recaptcha\.net)/recaptcha/(?:api|enterprise)\.js(?:[?\#]|$)#i', $src ) ) {
			return 'g';
		}
		if ( preg_match( '#^https?://challenges\.cloudflare\.com/turnstile/v0/api\.js(?:[?\#]|$)#i', $src ) ) {
			return 't';
		}
		return '';
	}

	private static function captcha_delay( $html ) {
		if ( false === stripos( $html, 'recaptcha' ) && false === stripos( $html, 'turnstile' ) ) {
			return $html;
		}
		$exclude = SLC_Settings::lines( 'lazy_exclude' );

		// Hide styles, comments, noscript and templates (not scripts: those are what is being looked at).
		$stash     = array();
		$protected = preg_replace_callback(
			'#<(noscript|style|textarea|template|svg)\b.*?</\1>|<!--.*?-->#is',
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
		$stubbed   = array();
		$protected = preg_replace_callback(
			'#<script\b([^>]*)>(.*?)</script>#is',
			function ( $m ) use ( $exclude, &$changed, &$stubbed ) {
				$attrs = $m[1];
				$src   = self::attr( $attrs, 'src' );
				if ( null === $src || '' === $src || self::has_attr( $attrs, 'data-slc-skip' ) ) {
					return $m[0];
				}
				$type = self::attr( $attrs, 'type' );
				if ( null !== $type && ! preg_match( '#^(?:text|application)/(?:x-)?(?:java|ecma)script$#i', trim( $type ) ) ) {
					return $m[0]; // Module, already delayed, or not JavaScript.
				}
				$src_dec = html_entity_decode( $src, ENT_QUOTES );
				$kind    = self::captcha_kind( $src_dec );
				if ( '' === $kind || self::contains_any( $attrs, $exclude ) || self::contains_any( $src_dec, $exclude ) ) {
					return $m[0];
				}
				$na  = self::remove_attr( self::remove_attr( $attrs, 'type' ), 'src' ) . ' type="slc/captcha" data-slc-src="' . str_replace( '"', '&quot;', $src ) . '"';
				$out = '';
				if ( ! isset( $stubbed[ $kind ] ) ) {
					$stubbed[ $kind ] = true;
					$out              = '<script>' . self::captcha_stub( $kind ) . '</script>'; // Right before the first tag, so it is there before any code that needs it.
				}
				$changed++;
				return $out . '<script' . $na . '>' . $m[2] . '</script>';
			},
			$protected
		);
		if ( null === $protected || 0 === $changed ) {
			return $html;
		}

		self::$foot .= '<script>' . self::captcha_js() . '</script>';

		return strtr( $protected, $stash );
	}

	/** Stand-in for window.grecaptcha ('g') or window.turnstile ('t') until the real script is loaded. */
	private static function captcha_stub( $kind ) {
		if ( 't' === $kind ) {
			return '(function(w){var q=w.__slcCq=w.__slcCq||{r:[],e:[],t:[],k:{}};if(!w.Promise||!w.IntersectionObserver){q.now=1;return}if(!w.turnstile){q.k.t=1;w.turnstile={ready:function(f){q.t.push(f)}}}})(window);';
		}
		return '(function(w){var q=w.__slcCq=w.__slcCq||{r:[],e:[],t:[],k:{}};if(!w.Promise||!w.IntersectionObserver){q.now=1;return}'
			. 'function m(n){return{ready:function(f){q.r.push([n,f])},execute:function(a,b){return new Promise(function(y,z){q.e.push([n,a,b,y,z])})}}}'
			. 'if(!w.grecaptcha){var g=m("g");g.enterprise=m("n");q.k.g=1;w.grecaptcha=g}})(window);';
	}

	private static function captcha_js() {
		return <<<'JS'
(function(d,w){var ld=0,q=w.__slcCq||{r:[],e:[],t:[],k:{}},B=/wpcf7|elementor-form|wpforms|gform|forminator|nf-form|metform|fluent|frm_|jet-form|ff-el/i;
function rg(){var g=w.grecaptcha,r=q.r.splice(0),e=q.e.splice(0),i;if(!g)return;
for(i=0;i<r.length;i++){var x=r[i],o="n"===x[0]?g.enterprise:g;if(o&&o.ready)o.ready(x[1]);else q.r.push(x)}
for(i=0;i<e.length;i++)(function(x){var o="n"===x[0]?g.enterprise:g;if(!o||!o.ready){q.e.push(x);return}o.ready(function(){o.execute(x[1],x[2]).then(x[3],x[4])})})(e[i])}
function rt(){var t=w.turnstile,f=q.t.splice(0),i;for(i=0;i<f.length;i++){if(t&&t.ready)t.ready(f[i]);else f[i]()}}
function load(){if(ld)return;ld=1;
if(q.k.g){try{delete w.grecaptcha}catch(x){w.grecaptcha=void 0}}
if(q.k.t){try{delete w.turnstile}catch(x){w.turnstile=void 0}}
var s=d.querySelectorAll('script[type="slc/captcha"]'),i;
for(i=0;i<s.length;i++)(function(o){var n=d.createElement("script"),a=o.attributes,j,u=o.getAttribute("data-slc-src")||"",t=/turnstile/i.test(u)?"t":"g";
for(j=0;j<a.length;j++){if(a[j].name!=="type"&&a[j].name!=="data-slc-src")n.setAttribute(a[j].name,a[j].value)}
n.onload=n.onerror=function(){"t"===t?rt():rg()};
n.src=u;if(!o.hasAttribute("async"))n.async=false;o.parentNode.replaceChild(n,o)})(s[i])}
function ok(f){if(!f||f.nodeName!=="FORM")return false;
if(f.matches('[role=search],.search-form,.searchform,.woocommerce-product-search')||f.querySelector("input[type=search]"))return false;
return !!(f.querySelector("textarea,input[type=email],input[type=tel],input[type=password],.g-recaptcha,.cf-turnstile,[data-sitekey]")||B.test(f.className||""))}
function ev(e){var f=e.target&&e.target.closest?e.target.closest("form"):null;if(f&&ok(f))load()}
function watch(){if(ld)return;var n=d.querySelectorAll("form,.g-recaptcha,.cf-turnstile,[data-sitekey]"),i,x,io=new IntersectionObserver(function(es){for(var k=0;k<es.length;k++){if(es[k].isIntersecting){io.disconnect();load();return}}},{rootMargin:"300px"});
for(i=0;i<n.length;i++){x=n[i];if(x.nodeName!=="FORM"||ok(x))io.observe(x)}}
["focusin","pointerdown","touchstart"].forEach(function(n){d.addEventListener(n,ev,{passive:true,capture:true})});
if(q.now)load();else if(d.readyState==="loading")d.addEventListener("DOMContentLoaded",watch);else watch()})(document,window);
JS;
	}
}
