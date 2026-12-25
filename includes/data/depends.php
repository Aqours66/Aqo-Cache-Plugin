<?php
/**
 * Speedlane admin data "depends" (moved out of SLC_Admin::depends() in 1.29.2). Loaded by SLC_Admin::data(); returns the array.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'cache_swr_window'      => 'cache_swr',
	'cache_mobile_agents'   => 'cache_mobile',
	'health_email_to'       => 'health_email',
	'postcheck_revert'      => 'postcheck_enabled',
	'postcheck_urls'        => 'postcheck_enabled',
	'preload_limit'         => 'cache_preload',
	'preload_order'         => 'cache_preload',
	'preload_batch'         => 'cache_preload',
	'preload_delay'         => 'cache_preload',
	'preload_max_load'      => 'cache_preload',
	'preload_sitemap'       => 'cache_preload',
	'preload_sitemaps'      => 'preload_sitemap',
	'preload_sitemap_limit' => 'preload_sitemap',
	'minify_exclude'        => 'minify_css,minify_js',
	'combine_exclude'       => 'combine_css,combine_js',
	'defer_exclude'         => 'defer_js',
	'delay_keywords'        => 'delay_js',
	'delay_timeout'         => 'delay_js',
	'guard_auto'            => 'guard_enabled',
	'guard_threshold'       => 'guard_enabled',
	'preload_fonts_auto_max' => 'preload_fonts_auto',
	'fix_mixed_skip'       => 'fix_mixed_content',
	'critical_exclude'      => 'critical_css',
	'critical_safelist'     => 'critical_css',
	'critical_fallback'     => 'critical_css',
	'unused_safelist'       => 'unused_css',
	'el_assets_keep'        => 'el_assets',
	'lazy_skip_first'       => 'lazy_images',
	'lazy_exclude'          => 'lazy_images,lazy_iframes,lazy_bg,lazy_video,video_facade,map_facade,captcha_delay',
	'lazy_bg_skip'          => 'lazy_bg',
	'lazy_bg_classes'       => 'lazy_bg',
	'lazy_render_skip'      => 'lazy_render',
	'lazy_render_height'    => 'lazy_render',
	'lazy_render_classes'   => 'lazy_render',
	'lazy_render_exclude'   => 'lazy_render',
	'speculation_mode'      => 'speculation_rules',
	'speculation_eagerness' => 'speculation_rules',
	'speculation_exclude'   => 'speculation_rules',
	'img_max_dim'           => 'img_resize',
	'img_jpeg_quality'      => 'img_jpeg_recompress',
	'img_webp_quality'      => 'img_webp',
	'img_avif_quality'      => 'img_avif',
	'img_auto'              => 'img_webp,img_avif',
	'img_exclude'           => 'img_webp,img_avif,img_resize,img_jpeg_recompress',
	'cdn_url'               => 'cdn_enabled',
	'cdn_exclude'           => 'cdn_enabled',
);
