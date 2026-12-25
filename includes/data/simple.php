<?php
/**
 * Speedlane admin data "simple": the main switches the Simple view shows on each tab. A tab not listed here
 * shows everything. A switch that is off by default and has been turned on is shown as well (see settings-tab).
 * Settings that do not apply to this site (for example the Elementor ones on a site without Elementor) are also hidden in
 * the Simple view; see SLC_Admin::not_applicable().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'cache' => array( 'safe_mode', 'cache_enabled', 'cache_preload', 'browser_cache', 'gzip', 'health_email' ),
	'files' => array( 'minify_css', 'minify_js', 'minify_html', 'defer_js', 'delay_js', 'el_assets', 'guard_enabled' ),
	'media' => array( 'lazy_images', 'lazy_iframes', 'lazy_video', 'video_facade', 'lcp_bg', 'local_google_fonts' ),
	'images' => array( 'img_resize', 'img_webp', 'img_avif' ),
	'extras' => array( 'disable_emojis', 'disable_embeds', 'remove_block_css' ),
	'woo'    => array( 'woo_purge_update', 'woo_purge_stock_status', 'woo_purge_stock_qty', 'woo_purge_settings' ),
);
