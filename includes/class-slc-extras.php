<?php
defined( 'ABSPATH' ) || exit;

/**
 * Small WordPress/Elementor clean-ups, each behind its own toggle.
 */
class SLC_Extras {

	public static function boot() {
		if ( SLC_Cache::is_bypassed() || SLC_Settings::get( 'safe_mode' ) ) {
			return; // ?noslc or safe mode: leave WordPress exactly as it is.
		}
		add_action( 'init', array( __CLASS__, 'init' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'dequeue_assets' ), 100 );
		add_filter( 'heartbeat_settings', array( __CLASS__, 'heartbeat_settings' ) );
		add_filter( 'wp_revisions_to_keep', array( __CLASS__, 'revisions_to_keep' ), 20 );
	}

	private static function location() {
		global $pagenow;
		if ( ! is_admin() ) {
			return 'frontend';
		}
		return in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ? 'editor' : 'dashboard';
	}

	public static function init() {
		if ( SLC_Settings::get( 'disable_emojis' ) ) {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'admin_print_scripts', 'print_emoji_detection_script' );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_action( 'admin_print_styles', 'print_emoji_styles' );
			remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
			remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
			remove_filter( 'wp_mail', 'wp_staticize_emoji_for_email' );
			add_filter( 'emoji_svg_url', '__return_false' );
		}

		if ( SLC_Settings::get( 'disable_embeds' ) ) {
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
			remove_action( 'wp_head', 'wp_oembed_add_host_js' );
		}

		if ( SLC_Settings::get( 'disable_xmlrpc' ) ) {
			add_filter( 'xmlrpc_enabled', '__return_false' );
			add_filter( 'wp_headers', array( __CLASS__, 'drop_pingback_header' ) );
			remove_action( 'wp_head', 'rsd_link' ); // The RSD link only advertises XML-RPC.
		}

		if ( SLC_Settings::get( 'disable_self_pingback' ) ) {
			add_action( 'pre_ping', array( __CLASS__, 'self_pingbacks' ) );
		}

		$where = self::location();
		$mode  = 'editor' === $where ? 'default' : SLC_Settings::get( 'heartbeat_' . $where ); // The post editor is never changed: autosave and the edit lock depend on it.
		if ( 'disable' === $mode ) {
			wp_deregister_script( 'heartbeat' );
		}
	}

	public static function dequeue_assets() {
		if ( SLC_Settings::get( 'disable_embeds' ) ) {
			wp_dequeue_script( 'wp-embed' );
		}

		// Gutenberg block CSS is not needed on pages built with Elementor.
		if ( SLC_Settings::get( 'remove_block_css' ) && is_singular() && class_exists( 'Elementor\Plugin' ) ) {
			$doc = \Elementor\Plugin::$instance->documents->get( get_queried_object_id() );
			if ( $doc && $doc->is_built_with_elementor() ) {
				foreach ( array( 'wp-block-library', 'wp-block-library-theme', 'wc-blocks-style', 'classic-theme-styles' ) as $handle ) {
					wp_dequeue_style( $handle );
				}
			}
		}
	}

	/** Remove the X-Pingback header (it points to xmlrpc.php). */
	public static function drop_pingback_header( $headers ) {
		if ( is_array( $headers ) ) {
			unset( $headers['X-Pingback'] );
		}
		return $headers;
	}

	/** Pingback filter: links that point to this same site are not pinged. Takes the list by reference, like WordPress does. */
	public static function self_pingbacks( &$links ) {
		if ( ! is_array( $links ) ) {
			return;
		}
		$home = home_url();
		foreach ( $links as $i => $link ) {
			if ( 0 === strpos( (string) $link, $home ) ) {
				unset( $links[ $i ] );
			}
		}
	}

	/** Keep at most N revisions per post when "Limit post revisions" is set. 0 leaves WordPress alone; a lower limit set elsewhere wins. */
	public static function revisions_to_keep( $num ) {
		$limit = (int) SLC_Settings::get( 'revisions_limit' );
		if ( $limit <= 0 ) {
			return $num;
		}
		if ( is_numeric( $num ) && (int) $num >= 0 && (int) $num < $limit ) {
			return (int) $num;
		}
		return $limit;
	}

	public static function heartbeat_settings( $settings ) {
		$where = self::location();
		if ( 'editor' !== $where && 'reduce' === SLC_Settings::get( 'heartbeat_' . $where ) ) {
			$settings['interval'] = 60;
		}
		return $settings;
	}

}
