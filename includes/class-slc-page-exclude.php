<?php
defined( 'ABSPATH' ) || exit;

/**
 * Per-page switches.
 * - "Don't cache this page": the page is never written to the cache.
 * - "Turn off for this page": single optimizations (lazy load, minify, JS delay...) skipped for one page.
 * Where: meta box on every public post type (classic + block editor) and Elementor > Page Settings > Speedlane Cache.
 * An excluded page is never written to the cache, so Apache has nothing to serve for it.
 */
class SLC_Page_Exclude {

	const META      = '_slc_no_cache';
	const SKIP_META = '_slc_skip';

	public static function boot() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_box' ) );
		add_action( 'save_post', array( __CLASS__, 'save_box' ), 10, 2 );
		add_action( 'init', array( __CLASS__, 'columns' ), 20 );
		add_action( 'elementor/documents/register_controls', array( __CLASS__, 'elementor_controls' ) );
	}

	/**
	 * Optimizations that can be turned off for one page: key => array( label, settings it switches off ).
	 * A switch only matters when the setting is on globally.
	 */
	public static function features() {
		return array(
			'lazy'     => array( 'Lazy load (images, iframes, backgrounds, video, sections)', array( 'lazy_images', 'lazy_iframes', 'lazy_bg', 'lazy_render', 'lazy_video' ) ),
			'minify'   => array( 'Minify and combine CSS / JS', array( 'minify_css', 'minify_js', 'minify_html', 'combine_css', 'combine_js' ) ),
			'js'       => array( 'Defer and delay JavaScript', array( 'defer_js', 'delay_js' ) ),
			'critical' => array( 'Critical CSS', array( 'critical_css' ) ),
			'unusedcss' => array( 'Remove unused CSS', array( 'unused_css' ) ),
			'elassets' => array( 'Unload unused Elementor assets (icons, sliders, animations)', array( 'el_assets' ) ),
			'facade'   => array( 'YouTube / Vimeo facade', array( 'video_facade' ) ),
			'embeds'   => array( 'Google Maps button and reCAPTCHA / Turnstile loading', array( 'map_facade', 'captcha_delay' ) ),
			'cdn'      => array( 'CDN (serve files from the CDN address)', array( 'cdn_enabled' ) ),
		);
	}

	/** Short names for the admin bar and the dashboard. */
	public static function short_labels() {
		return array(
			'lazy'     => 'Lazy loading',
			'minify'   => 'Minify and combine',
			'js'       => 'Defer and delay JavaScript',
			'critical' => 'Critical CSS',
			'unusedcss' => 'Unused CSS removal',
			'elassets' => 'Elementor asset unloading',
			'facade'   => 'Video facade',
			'embeds'   => 'Map and captcha loading',
			'cdn'      => 'CDN',
		);
	}

	/** Feature keys that have at least one setting on in Settings: a switch for any other changes nothing. */
	public static function active_features() {
		$out = array();
		foreach ( self::features() as $key => $feature ) {
			foreach ( $feature[1] as $setting ) {
				if ( SLC_Settings::get( $setting ) ) {
					$out[] = $key;
					break;
				}
			}
		}
		return $out;
	}

	/** Post ID of the page being rendered (single post/page, posts page, WooCommerce shop), or 0. */
	public static function current_id() {
		if ( ! did_action( 'wp' ) ) {
			return 0;
		}
		if ( is_singular() || is_home() ) {
			return (int) get_queried_object_id();
		}
		if ( function_exists( 'is_shop' ) && function_exists( 'wc_get_page_id' ) && is_shop() ) {
			return max( 0, (int) wc_get_page_id( 'shop' ) );
		}
		return 0;
	}

	/** Is this post excluded (meta box or Elementor page setting)? */
	public static function is_excluded( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return false;
		}
		return '1' === (string) get_post_meta( $post_id, self::META, true ) || self::elementor_on( $post_id, 'slc_no_cache' );
	}

	/** Is this switch on in Elementor > Page Settings? */
	private static function elementor_on( $post_id, $name ) {
		$el = get_post_meta( $post_id, '_elementor_page_settings', true );
		return is_array( $el ) && isset( $el[ $name ] ) && 'yes' === $el[ $name ];
	}

	/** Feature keys switched off for one post (meta box or Elementor page settings). */
	public static function skipped( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return array();
		}
		$keys = get_post_meta( $post_id, self::SKIP_META, true );
		$keys = is_array( $keys ) ? $keys : array();
		$keys = array_merge( $keys, self::elementor_skips( $post_id ) );
		return array_values( array_intersect( array_keys( self::features() ), array_unique( $keys ) ) );
	}

	private static function elementor_skips( $post_id ) {
		$keys = array();
		foreach ( array_keys( self::features() ) as $key ) {
			if ( self::elementor_on( $post_id, 'slc_skip_' . $key ) ) {
				$keys[] = $key;
			}
		}
		return $keys;
	}

	/** Turn one feature off (or back on) for a post, the same way the meta box does. */
	public static function set_skip( $post_id, $feature, $off ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ! isset( self::features()[ $feature ] ) ) {
			return false;
		}
		$keys = get_post_meta( $post_id, self::SKIP_META, true );
		$keys = is_array( $keys ) ? array_diff( $keys, array( $feature ) ) : array();
		if ( $off ) {
			$keys[] = $feature;
		}
		$keys = array_values( array_intersect( array_keys( self::features() ), $keys ) );
		if ( $keys ) {
			update_post_meta( $post_id, self::SKIP_META, $keys );
		} else {
			delete_post_meta( $post_id, self::SKIP_META );
		}
		return true;
	}

	/** Feature keys switched off for the page being rendered (filter: slc_page_skip). */
	public static function disabled_for_request() {
		$id   = self::current_id();
		$keys = $id ? self::skipped( $id ) : array();
		$path = SLC_Cache::request_path(); // Switches kept by URL (pages without a post) and the safety net's steps.
		if ( $path ) {
			$keys = array_merge( $keys, SLC_Guard::skips( $path ) );
		}
		$keys = apply_filters( 'slc_page_skip', $keys, $id );
		return is_array( $keys ) ? array_values( array_intersect( array_keys( self::features() ), $keys ) ) : array();
	}

	/** Setting name => 0 for every setting the given feature keys switch off. */
	public static function overrides( $keys ) {
		$features = self::features();
		$out      = array();
		foreach ( (array) $keys as $key ) {
			if ( isset( $features[ $key ] ) ) {
				foreach ( $features[ $key ][1] as $setting ) {
					$out[ $setting ] = 0;
				}
			}
		}
		return $out;
	}

	/* ---- Meta box ---- */

	private static function types() {
		$types = get_post_types( array( 'public' => true ) );
		unset( $types['attachment'] );
		return array_values( $types );
	}

	public static function add_box() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		add_meta_box( 'slc_page_exclude', __( 'Speedlane Cache', 'speedlane-cache' ), array( __CLASS__, 'render_box' ), self::types(), 'side', 'default' );
	}

	public static function render_box( $post ) {
		wp_nonce_field( 'slc_page_exclude', 'slc_page_exclude_nonce' );
		$locked = ' (' . esc_html__( 'set in Elementor', 'speedlane-cache' ) . ')';
		$el_off = self::elementor_on( $post->ID, 'slc_no_cache' );
		echo '<label><input type="checkbox" name="slc_no_cache" value="1" ' . checked( self::is_excluded( $post->ID ), true, false ) . ( $el_off ? ' disabled' : '' ) . '> ' . esc_html__( 'Don’t cache this page', 'speedlane-cache' ) . ( $el_off ? $locked : '' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Use for pages with live content (forms with nonces, dashboards, countdowns). The cached copy is deleted when you save.', 'speedlane-cache' ) . '</p>';

		$off    = self::skipped( $post->ID );
		$el_set = self::elementor_skips( $post->ID );
		echo '<hr><p style="margin:6px 0"><strong>' . esc_html__( 'Turn off for this page:', 'speedlane-cache' ) . '</strong></p>';
		foreach ( self::features() as $key => $feature ) {
			echo '<label style="display:block;margin:3px 0"><input type="checkbox" name="slc_skip[]" value="' . esc_attr( $key ) . '" ' . checked( in_array( $key, $off, true ), true, false ) . ( in_array( $key, $el_set, true ) ? ' disabled' : '' ) . '> ' . esc_html( $feature[0] ) . ( in_array( $key, $el_set, true ) ? $locked : '' ) . '</label>';
		}
		echo '<p class="description">' . esc_html__( 'Only this page, and only for options that are on in Settings. The page is cached again without them when you save.', 'speedlane-cache' ) . '</p>';

		if ( 'publish' === $post->post_status && current_user_can( 'edit_post', $post->ID ) && ( SLC_Settings::get( 'cache_enabled' ) || SLC_Cloudflare::ready() ) ) {
			echo '<hr><p style="margin:6px 0"><button type="button" class="button slc-clear-post" data-post="' . (int) $post->ID . '" data-nonce="' . esc_attr( wp_create_nonce( 'slc_clear_post_' . (int) $post->ID ) ) . '">' . esc_html__( 'Clear cache for this page', 'speedlane-cache' ) . '</button> <span class="slc-clear-msg" role="status" style="margin-left:6px"></span></p>';
			self::clear_button_script();
		}

		$link = 'publish' === $post->post_status ? get_permalink( $post->ID ) : '';
		$auto = $link ? SLC_Guard::auto_steps( SLC_Guard::key( $link ) ) : array();
		if ( $auto ) {
			$labels = array();
			foreach ( $auto as $key ) {
				$labels[] = self::short_labels()[ $key ];
			}
			echo '<p class="description" style="color:#b26200"><strong>' . esc_html__( 'Turned off by the safety net:', 'speedlane-cache' ) . '</strong> ' . esc_html( implode( ', ', $labels ) ) . '. <a href="' . esc_url( SLC_Admin::page_url( 'dashboard' ) ) . '">' . esc_html__( 'See why', 'speedlane-cache' ) . '</a></p>';
		}
	}

	/** One small script for the "Clear cache for this page" button. Delegated, so it keeps working when the block editor moves the box around. */
	private static function clear_button_script() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		echo '<script>(function(){document.addEventListener("click",function(e){var b=e.target&&e.target.closest?e.target.closest(".slc-clear-post"):null;if(!b||b.disabled){return;}e.preventDefault();var m=b.parentNode.querySelector(".slc-clear-msg");var d=new URLSearchParams();d.append("action","slc_clear_post");d.append("post",b.getAttribute("data-post"));d.append("nonce",b.getAttribute("data-nonce"));b.disabled=true;if(m){m.style.color="";m.textContent="\u2026";}fetch(window.ajaxurl,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/x-www-form-urlencoded"},body:d.toString()}).then(function(r){return r.json();}).then(function(j){var ok=j&&j.success;if(m){m.style.color=ok?"#1e7e34":"#b32d2e";m.textContent=(j&&j.data&&j.data.message)?j.data.message:(ok?"Done.":"Could not clear.");}}).catch(function(){if(m){m.style.color="#b32d2e";m.textContent="Could not clear.";}}).then(function(){b.disabled=false;});});})();</script>';
	}

	public static function save_box( $post_id, $post ) {
		if ( ! isset( $_POST['slc_page_exclude_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['slc_page_exclude_nonce'] ) ), 'slc_page_exclude' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$changed = false;

		$was = '1' === (string) get_post_meta( $post_id, self::META, true );
		// A box locked by Elementor is not sent by the browser: keep what is stored for it, never copy Elementor's value.
		$now = self::elementor_on( $post_id, 'slc_no_cache' ) ? $was : ! empty( $_POST['slc_no_cache'] );
		if ( $now ) {
			update_post_meta( $post_id, self::META, '1' );
		} else {
			delete_post_meta( $post_id, self::META );
		}
		if ( $now !== $was ) {
			$changed = true;
			SLC_Debug::log( 'purge', 'per-page exclude ' . ( $now ? 'ON' : 'OFF' ) . ' for post ' . $post_id );
		}

		$old    = get_post_meta( $post_id, self::SKIP_META, true );
		$old    = is_array( $old ) ? array_values( array_intersect( array_keys( self::features() ), $old ) ) : array();
		$posted = ( isset( $_POST['slc_skip'] ) && is_array( $_POST['slc_skip'] ) ) ? array_map( 'sanitize_key', wp_unslash( $_POST['slc_skip'] ) ) : array();
		$el_set = self::elementor_skips( $post_id );
		$posted = array_merge( array_diff( $posted, $el_set ), array_intersect( $old, $el_set ) );
		$new    = array_values( array_intersect( array_keys( self::features() ), $posted ) );
		if ( $new ) {
			update_post_meta( $post_id, self::SKIP_META, $new );
		} else {
			delete_post_meta( $post_id, self::SKIP_META );
		}
		if ( $new !== $old ) {
			$changed = true;
			SLC_Debug::log( 'purge', 'per-page switches for post ' . $post_id . ': ' . ( $new ? implode( ', ', $new ) : 'none' ) );
		}

		if ( $changed ) {
			$link = get_permalink( $post_id );
			if ( $link ) {
				SLC_Cache::delete_url( $link );
				if ( 'publish' === get_post_status( $post_id ) && SLC_Settings::get( 'cache_preload' ) ) {
					SLC_Preload::enqueue( array( $link ) );
				}
			}
		}
	}

	/* ---- List column ---- */

	public static function columns() {
		foreach ( self::types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( __CLASS__, 'add_column' ) );
			add_action( "manage_{$type}_posts_custom_column", array( __CLASS__, 'render_column' ), 10, 2 );
		}
	}

	public static function add_column( $cols ) {
		$cols['slc_cache'] = 'Cache';
		return $cols;
	}

	public static function render_column( $col, $post_id ) {
		if ( 'slc_cache' !== $col ) {
			return;
		}
		if ( self::is_excluded( $post_id ) ) {
			echo '<span style="color:#d63638">' . esc_html__( 'Not cached', 'speedlane-cache' ) . '</span>';
			return;
		}
		$off = self::skipped( $post_id );
		if ( $off ) {
			$labels = array();
			foreach ( $off as $key ) {
				$labels[] = self::features()[ $key ][0];
			}
			echo '<span style="color:#b26200" title="' . esc_attr( 'Turned off: ' . implode( ', ', $labels ) ) . '">' . count( $off ) . ' off</span>';
			return;
		}
		echo '&mdash;';
	}

	/* ---- Elementor ---- */

	public static function elementor_controls( $document ) {
		if ( ! class_exists( '\Elementor\Controls_Manager' ) || ! method_exists( $document, 'start_controls_section' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$document->start_controls_section(
			'slc_section',
			array(
				'label' => 'Speedlane Cache',
				'tab'   => \Elementor\Controls_Manager::TAB_SETTINGS,
			)
		);
		$document->add_control(
			'slc_no_cache',
			array(
				'label'        => 'Don\'t cache this page',
				'type'         => \Elementor\Controls_Manager::SWITCHER,
				'return_value' => 'yes',
				'default'      => '',
			)
		);
		foreach ( self::features() as $key => $feature ) {
			$document->add_control(
				'slc_skip_' . $key,
				array(
					'label'        => 'Turn off: ' . $feature[0],
					'type'         => \Elementor\Controls_Manager::SWITCHER,
					'return_value' => 'yes',
					'default'      => '',
				)
			);
		}
		$document->end_controls_section();
	}
}
