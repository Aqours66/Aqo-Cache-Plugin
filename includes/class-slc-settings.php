<?php
defined( 'ABSPATH' ) || exit;

/**
 * Settings storage. One option (slc_settings) holding every setting.
 * Schema: key => [ type, default, tab, (enum options) ]
 */
class SLC_Settings {

	const OPTION = 'slc_settings';

	private static $data = null;

	public static function schema() {
		static $schema = null;
		if ( null !== $schema ) {
			return $schema;
		}

		$heartbeat = array( 'default', 'reduce', 'disable' );
		$schedule  = array( 'off', 'daily', 'weekly', 'monthly' );

		$schema = array(
			// ---- Cache tab.
			'safe_mode'             => array( 'bool', 0, 'cache' ),
			'cache_enabled'         => array( 'bool', 1, 'cache' ),
			'cache_lifespan'        => array( 'int', 10, 'cache' ),
			'cache_lifespan_rules' => array( 'lines', '', 'cache' ),
			'cache_max_mb'          => array( 'int', 0, 'cache' ),
			'cache_lock'            => array( 'bool', 1, 'cache' ),
			'url_stats'             => array( 'bool', 1, 'cache' ),
			'server_timing'         => array( 'bool', 0, 'cache' ),
			'cache_swr'             => array( 'bool', 0, 'cache' ),
			'cache_swr_window'      => array( 'int', 2, 'cache' ),
			'cache_preload'         => array( 'bool', 1, 'cache' ),
			'preload_limit'         => array( 'int', 200, 'cache' ),
			'preload_order'         => array( 'enum', 'modified', 'cache', array( 'modified', 'traffic' ), array( 'modified' => 'Recently modified first', 'traffic' => 'Most visited first' ) ),
			'preload_batch'         => array( 'int', 5, 'cache' ),
			'preload_delay'         => array( 'int', 500, 'cache' ),
			'preload_max_load'      => array( 'int', 80, 'cache' ),
			'preload_sitemap'       => array( 'bool', 1, 'cache' ),
			'preload_sitemaps'      => array( 'lines', '', 'cache' ),
			'preload_sitemap_limit' => array( 'int', 300, 'cache' ),
			'purge_stagger'         => array( 'bool', 0, 'cache' ),
			'purge_detect_outside'  => array( 'bool', 1, 'cache' ),
			'objcache_flush'        => array( 'bool', 1, 'cache' ), // "Clear all" also flushes the object cache (Redis, Memcached ...) when one is active.
			'health_notice'         => array( 'bool', 1, 'cache' ),
			'health_email'          => array( 'bool', 1, 'cache' ),
			'health_email_to'       => array( 'text', '', 'cache' ),
			'postcheck_enabled'     => array( 'bool', 1, 'cache' ),
			'postcheck_revert'      => array( 'bool', 1, 'cache' ),
			'postcheck_urls'        => array( 'lines', '', 'cache' ),
			'browser_cache'         => array( 'bool', 1, 'cache' ),
			'gzip'                  => array( 'bool', 1, 'cache' ),
			'precompress'           => array( 'bool', 1, 'cache' ),
			'cache_exclude_urls'    => array( 'lines', "/cart/\n/checkout/\n/my-account/", 'cache' ),
			'cache_exclude_cookies' => array( 'lines', '', 'cache' ),
			'cache_exclude_agents'  => array( 'lines', '', 'cache' ),
			'cache_extra_hosts'     => array( 'lines', '', 'cache' ),
			'cache_trust_proto'     => array( 'bool', 0, 'cache' ),
			'nonce_refresh'         => array( 'bool', 0, 'cache' ),
			'purge_always_urls'     => array( 'lines', '', 'cache' ),
			'cache_ignore_params'   => array( 'lines', "utm_source\nutm_medium\nutm_campaign\nutm_term\nutm_content\nfbclid\ngclid\nmsclkid", 'cache' ),
			'cache_vary_params'     => array( 'lines', '', 'cache' ),
			'cache_logged_in_roles' => array( 'lines', '', 'cache' ),
			'cache_member_split'    => array( 'lines', '', 'cache' ),
			'cache_member_block'    => array( 'lines', '', 'cache' ),
			'cache_mobile'          => array( 'bool', 0, 'cache' ),
			'cache_mobile_agents'   => array( 'lines', "Mobile\nAndroid\nSilk/\nKindle\nBlackBerry\nOpera Mini\nOpera Mobi", 'cache' ),

			// ---- File optimization tab.
			'minify_css'            => array( 'bool', 0, 'files' ),
			'minify_js'             => array( 'bool', 0, 'files' ),
			'minify_html'           => array( 'bool', 0, 'files' ),
			'minify_exclude'        => array( 'lines', '', 'files' ),
			'combine_css'           => array( 'bool', 0, 'files' ),
			'combine_js'            => array( 'bool', 0, 'files' ),
			'combine_exclude'       => array( 'lines', '', 'files' ),
			'defer_js'              => array( 'bool', 0, 'files' ),
			'defer_exclude'         => array( 'lines', "jquery.min.js\njquery.js\njquery-migrate", 'files' ),
			'delay_js'              => array( 'bool', 0, 'files' ),
			'delay_keywords'        => array( 'lines', "googletagmanager.com\ngoogle-analytics.com\ngtag(\nfbq(\nconnect.facebook.net\nhotjar\nclarity.ms\ngooglesyndication.com\nsnap.licdn.com\nanalytics.tiktok.com", 'files' ),
			'delay_timeout'         => array( 'int', 0, 'files' ),
			'guard_enabled'         => array( 'bool', 1, 'files' ),
			'guard_auto'            => array( 'bool', 0, 'files' ),
			'guard_threshold'       => array( 'int', 5, 'files' ),
			'el_assets'             => array( 'bool', 0, 'files' ),
			'el_assets_keep'        => array( 'lines', '', 'files' ),

			// ---- Critical CSS tab.
			'critical_css'          => array( 'bool', 0, 'critical' ),
			'critical_exclude'      => array( 'lines', '', 'critical' ),
			'critical_safelist'     => array( 'lines', '', 'critical' ),
			'critical_fallback'     => array( 'css', '', 'critical' ),
			'unused_css'            => array( 'bool', 0, 'critical' ),
			'unused_safelist'       => array( 'lines', '', 'critical' ),
			'css_auto'              => array( 'bool', 0, 'critical' ),
			'css_auto_days'         => array( 'int', 7, 'critical' ),

			// ---- Media & fonts tab.
			'lazy_images'           => array( 'bool', 1, 'media' ),
			'lazy_iframes'          => array( 'bool', 1, 'media' ),
			'video_facade'          => array( 'bool', 0, 'media' ),
			'map_facade'            => array( 'bool', 0, 'media' ),
			'captcha_delay'         => array( 'bool', 0, 'media' ),
			'lazy_video'            => array( 'bool', 0, 'media' ),
			'lazy_skip_first'       => array( 'int', 2, 'media' ),
			'lazy_exclude'          => array( 'lines', "no-lazy\nskip-lazy\ndata-src\nswiper-lazy", 'media' ),
			'lazy_bg'               => array( 'bool', 0, 'media' ),
			'lazy_bg_skip'          => array( 'int', 3, 'media' ),
			'lazy_bg_classes'       => array( 'lines', "elementor-top-section\ne-parent", 'media' ),
			'lazy_render'           => array( 'bool', 0, 'media' ),
			'lazy_render_skip'      => array( 'int', 3, 'media' ),
			'lazy_render_height'    => array( 'int', 600, 'media' ),
			'lazy_render_classes'   => array( 'lines', "elementor-top-section\ne-parent", 'media' ),
			'lazy_render_exclude'   => array( 'lines', "no-lazy-render\nsticky\nelementor-hidden", 'media' ),
			'img_dimensions'        => array( 'bool', 0, 'media' ),
			'lcp_preload'           => array( 'bool', 1, 'media' ),
			'lcp_bg'                => array( 'bool', 0, 'media' ),
			'preload_fonts'         => array( 'lines', '', 'media' ),
			'preload_fonts_auto'    => array( 'bool', 0, 'media' ),
			'preload_fonts_auto_max' => array( 'int', 2, 'media' ),
			'local_google_fonts'    => array( 'bool', 0, 'media' ),
			'font_display'          => array( 'bool', 0, 'media' ),
			'hints_auto'            => array( 'bool', 0, 'media' ),
			'preconnect_hosts'      => array( 'lines', '', 'media' ),
			'dns_prefetch_hosts'    => array( 'lines', '', 'media' ),
			'link_prefetch'         => array( 'bool', 0, 'media' ),
			'speculation_rules'     => array( 'bool', 0, 'media' ),
			'speculation_mode'      => array( 'enum', 'prefetch', 'media', array( 'prefetch', 'prerender' ), array( 'prefetch' => 'Prefetch (download only, safest)', 'prerender' => 'Prerender (render the page ahead of time)' ) ),
			'speculation_eagerness' => array( 'enum', 'moderate', 'media', array( 'conservative', 'moderate' ), array( 'conservative' => 'Conservative (when the link is pressed)', 'moderate' => 'Moderate (when the link is hovered)' ) ),
			'speculation_exclude'   => array( 'lines', '', 'media' ),

			// ---- Images tab (WebP / AVIF).
			'img_resize'            => array( 'bool', 0, 'images' ),
			'img_max_dim'           => array( 'int', 2560, 'images' ),
			'img_jpeg_recompress'   => array( 'bool', 0, 'images' ),
			'img_jpeg_quality'      => array( 'int', 82, 'images' ),
			'img_webp'              => array( 'bool', 0, 'images' ),
			'img_avif'              => array( 'bool', 0, 'images' ),
			'img_webp_quality'      => array( 'int', 82, 'images' ),
			'img_avif_quality'      => array( 'int', 60, 'images' ),
			'img_auto'              => array( 'bool', 1, 'images' ),
			'img_exclude'           => array( 'lines', '', 'images' ),

			// ---- Extras tab.
			'disable_emojis'        => array( 'bool', 0, 'extras' ),
			'disable_embeds'        => array( 'bool', 0, 'extras' ),
			'remove_block_css'      => array( 'bool', 0, 'extras' ),
			'heartbeat_frontend'    => array( 'enum', 'default', 'extras', $heartbeat ),
			'heartbeat_dashboard'   => array( 'enum', 'default', 'extras', $heartbeat ),
			'fix_mixed_content'    => array( 'bool', 0, 'extras' ),
			'fix_mixed_skip'       => array( 'lines', '', 'extras' ),
			'disable_xmlrpc'        => array( 'bool', 0, 'extras' ),
			'disable_self_pingback' => array( 'bool', 0, 'extras' ),
			'revisions_limit'       => array( 'int', 0, 'extras' ), // 0 = leave WordPress as it is.

			// ---- WooCommerce tab.
			'woo_purge_update'       => array( 'bool', 1, 'woo' ),
			'woo_purge_stock_status' => array( 'bool', 1, 'woo' ),
			'woo_purge_stock_qty'    => array( 'bool', 0, 'woo' ),
			'woo_purge_settings'     => array( 'bool', 1, 'woo' ),
			'woo_trim_blog'          => array( 'bool', 0, 'woo' ),
			'woo_trim_fragments'     => array( 'bool', 0, 'woo' ),

			// ---- Database tab (scheduled cleanup).
			'db_schedule'            => array( 'enum', 'off', 'database', $schedule ),

			// ---- CDN tab.
			'cdn_enabled'           => array( 'bool', 0, 'cdn' ),
			'cdn_url'               => array( 'text', '', 'cdn' ),
			'cdn_exclude'           => array( 'lines', '', 'cdn' ),

			// ---- Cloudflare tab. Secrets (token, key) are never exported or put in the debug report.
			'cf_enabled'            => array( 'bool', 0, 'cloudflare' ),
			'cf_auth'               => array( 'enum', 'token', 'cloudflare', array( 'token', 'key' ) ),
			'cf_token'              => array( 'secret', '', 'cloudflare' ),
			'cf_email'              => array( 'text', '', 'cloudflare' ),
			'cf_key'                => array( 'secret', '', 'cloudflare' ),
			'cf_zone'               => array( 'text', '', 'cloudflare' ),
			'cf_mode'               => array( 'enum', 'smart', 'cloudflare', array( 'smart', 'everything' ) ),
			'cf_edge_ttl'           => array( 'int', 4, 'cloudflare' ), // Hours Cloudflare keeps a page at its edge (the cache rule).
			'cf_cache_tags'         => array( 'bool', 0, 'cloudflare' ), // Send Cache-Tag headers (see SLC_Tags).
			'cf_tag_prefix'         => array( 'text', '', 'cloudflare' ), // Put in front of every Cache-Tag value.


		);

		foreach ( array( 'revisions', 'auto_drafts', 'trashed_posts', 'spam_comments', 'trashed_comments', 'orphan_postmeta', 'orphan_commentmeta', 'expired_transients', 'oembed_cache', 'action_scheduler' ) as $item ) {
			$schema[ 'db_auto_' . $item ] = array( 'bool', 0, 'database' );
		}

		return $schema;
	}

	public static function tabs() {
		return array( 'cache', 'files', 'critical', 'media', 'images', 'extras', 'woo', 'database', 'cloudflare', 'cdn' );
	}

	/**
	 * Ready-made keyword packs for the Delay JavaScript list: id => array( label, keywords, help ).
	 * Only third-party chat / tracking scripts, so Elementor, sliders and menus are never delayed.
	 */
	public static function delay_presets() {
		return array(
			'chat'   => array(
				'Chat widgets',
				array( 'tawk.to', 'crisp.chat', 'tidio', 'livechatinc.com', 'intercom', 'driftt.com', 'zdassets.com', 'smartsuppchat.com' ),
				'Tawk.to, Crisp, Tidio, LiveChat, Intercom, Drift, Zendesk, Smartsupp',
			),
			'pixels' => array(
				'Ad and tracking pixels',
				array( 'bat.bing.com', 'static.ads-twitter.com', 'twq(', 'ct.pinterest.com', 'pintrk(', 's.pinimg.com/ct', 'px.ads.linkedin.com', '_linkedin_partner_id', 'googleadservices.com', 'doubleclick.net', 'cdn.segment.com' ),
				'Microsoft Ads, X/Twitter, Pinterest, LinkedIn, Google Ads, Segment',
			),
			'social' => array(
				'Social widgets',
				array( 'platform.twitter.com', 'platform.instagram.com', 'instagram.com/embed.js', 'assets.pinterest.com/js/pinit.js', 'apis.google.com/js/platform.js' ),
				'Twitter/X, Instagram, Pinterest embeds and buttons',
			),
		);
	}

	public static function defaults() {
		$out = array();
		foreach ( self::schema() as $key => $def ) {
			$out[ $key ] = $def[1];
		}
		return $out;
	}

	/** Settings switched on for this one request only (the Test tab's trial run). Never saved. */
	private static $over = array();

	public static function override( array $over ) {
		self::$over = $over;
		self::$data = null;
	}

	public static function all() {
		if ( null === self::$data ) {
			$saved = get_option( self::OPTION, array() );
			if ( ! is_array( $saved ) ) {
				$saved = array();
			}
			self::$data = array_merge( self::defaults(), $saved, self::$over );
		}
		return self::$data;
	}

	/** Keys that hold credentials. They are masked in the UI and left out of exports and reports. */
	public static function secret_keys() {
		$out = array();
		foreach ( self::schema() as $key => $def ) {
			if ( 'secret' === $def[0] ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/** All settings without credentials (for export, the text box on Tools and the debug report). */
	public static function all_safe() {
		return array_diff_key( self::all(), array_flip( self::secret_keys() ) );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * A multi-line setting as a clean array of non-empty lines.
	 */
	public static function lines( $key ) {
		$value = (string) self::get( $key );
		$out   = array();
		foreach ( preg_split( '/\R/', $value ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	public static function reset_cache() {
		self::$data = null;
	}

	/** "cdn.example.com" or "https://cdn.example.com/path/" -> "https://cdn.example.com/path". Anything unusable -> "". */
	private static function clean_cdn_url( $url ) {
		if ( '' === $url ) {
			return '';
		}
		if ( ! preg_match( '#^(?:https?:)?//#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$p = wp_parse_url( 0 === strpos( $url, '//' ) ? 'https:' . $url : $url );
		if ( empty( $p['host'] ) || ! preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', $p['host'] ) ) {
			return '';
		}
		$scheme = 0 === strpos( $url, '//' ) ? '//' : strtolower( $p['scheme'] ) . '://';
		$path   = isset( $p['path'] ) ? rtrim( preg_replace( '#[^A-Za-z0-9/._~%-]#', '', $p['path'] ), '/' ) : '';
		return $scheme . strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' ) . $path;
	}

	private static function clean( $key, $value ) {
		$schema = self::schema();
		$def    = $schema[ $key ];
		switch ( $def[0] ) {
			case 'bool':
				return empty( $value ) || in_array( $value, array( 'off', 'false' ), true ) ? 0 : 1; // Text from an imported file.
			case 'int':
				return max( 0, min( 100000, (int) $value ) );
			case 'enum':
				return in_array( $value, $def[3], true ) ? $value : $def[1];
			case 'text':
			case 'secret':
				$text = trim( sanitize_text_field( (string) $value ) );
				if ( 'health_email_to' === $key ) {
					return sanitize_email( $text ); // An empty or invalid address becomes '' (the site administrator address is used).
				}
				if ( 'cf_tag_prefix' === $key ) {
					return SLC_Tags::clean_prefix( $text );
				}
				return 'cdn_url' === $key ? self::clean_cdn_url( $text ) : $text;
			case 'css':
				$css = wp_check_invalid_utf8( (string) $value );
				$css = str_replace( array( "\0" ), '', $css );
				$css = preg_replace( '#/\*.*?\*/#s', '', $css );
				return trim( str_replace( '<', '\\3C ', (string) $css ) );
			case 'lines':
			default:
				$out = array();
				foreach ( preg_split( '/\R/', (string) $value ) as $line ) {
					$line = trim( wp_strip_all_tags( $line ) );
					$line = str_replace( array( '"', "'", '\\', '`' ), '', $line );
					if ( '' !== $line ) {
						$out[] = $line;
					}
				}
				$out = array_unique( $out );
				if ( 'postcheck_urls' === $key ) {
					$out = SLC_Postcheck::clean_urls( $out ); // Only this site's own pages, at most SLC_Postcheck::MAX_EXTRA.
				}
				return implode( "\n", $out );
		}
	}

	/**
	 * A value as it would be saved (the same cleaning as a save and an import), or null when the key is not a
	 * setting or holds a credential. Used to compare an imported value with the one saved now.
	 */
	public static function normalize( $key, $value ) {
		$schema = self::schema();
		if ( ! isset( $schema[ $key ] ) || 'secret' === $schema[ $key ][0] ) {
			return null;
		}
		return self::clean( $key, $value );
	}

	/**
	 * Save the fields that belong to one tab. Unchecked checkboxes are absent from
	 * the POST, so they count as 0 only for keys belonging to the posted tab.
	 */
	public static function update_tab( $tab, $post ) {
		if ( ! in_array( $tab, self::tabs(), true ) ) {
			return false;
		}
		$current = self::all();
		$old_cap = isset( $current['cache_max_mb'] ) ? (int) $current['cache_max_mb'] : 0;
		foreach ( self::schema() as $key => $def ) {
			if ( $def[2] !== $tab ) {
				continue;
			}
			if ( 'secret' === $def[0] ) {
				// A blank box means "keep the saved one". Use Disconnect to remove it.
				if ( isset( $post[ $key ] ) && '' !== trim( (string) $post[ $key ] ) ) {
					$current[ $key ] = self::clean( $key, $post[ $key ] );
				}
				continue;
			}
			if ( isset( $post[ $key ] ) ) {
				$current[ $key ] = self::clean( $key, $post[ $key ] );
			} elseif ( 'bool' === $def[0] ) {
				$current[ $key ] = 0;
			}
		}
		self::store( $current );
		self::cap_changed( $old_cap, isset( $current['cache_max_mb'] ) ? (int) $current['cache_max_mb'] : 0 );
		return true;
	}

	/**
	 * The one place where the settings are written (Save, Import, Reset, Restore, Quick setup, presets).
	 * After the write, SLC_Postcheck is told what was saved before and after, so it can test the home page
	 * and put the old settings back when a change broke it (1.46.0).
	 */
	public static function store( array $current ) {
		$before = get_option( self::OPTION, array() );
		update_option( self::OPTION, $current );
		self::reset_cache();
		if ( class_exists( 'SLC_Postcheck' ) ) {
			try {
				SLC_Postcheck::settings_saved( is_array( $before ) ? $before : array(), $current );
			} catch ( \Throwable $e ) {
				SLC_Debug::log( 'postcheck', 'settings check could not start: ' . $e->getMessage() ); // A save must never fail because of the check.
			}
		}
	}

	/** A new or lower size limit is applied within a minute, not at the next hourly job. */
	private static function cap_changed( $old, $new ) {
		if ( $new > 0 && ( 0 === $old || $new < $old ) && function_exists( 'wp_schedule_single_event' ) && ! wp_next_scheduled( 'slc_enforce_cap' ) ) {
			wp_schedule_single_event( time() + 20, 'slc_enforce_cap' );
		}
	}

	/**
	 * Replace settings from an imported array (unknown keys are ignored).
	 */
	public static function update_all( $input ) {
		if ( ! is_array( $input ) ) {
			return false;
		}
		$current = self::all();
		$old_cap = isset( $current['cache_max_mb'] ) ? (int) $current['cache_max_mb'] : 0;
		foreach ( self::schema() as $key => $def ) {
			if ( 'secret' === $def[0] ) {
				continue; // Credentials are never imported.
			}
			if ( array_key_exists( $key, $input ) ) {
				$current[ $key ] = self::clean( $key, $input[ $key ] );
			}
		}
		self::store( $current );
		self::cap_changed( $old_cap, isset( $current['cache_max_mb'] ) ? (int) $current['cache_max_mb'] : 0 );
		return true;
	}
}
