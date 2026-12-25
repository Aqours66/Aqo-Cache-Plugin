<?php
/**
 * Speedlane admin data "layout" (moved out of SLC_Admin::layout() in 1.29.2). Loaded by SLC_Admin::data(); returns the array.
 *
 * Each section is: title, description, setting keys, and optionally true to put it in the page's "Advanced settings" fold.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'cache'    => array(
		__( 'Cache', 'speedlane-cache' ),
		__( 'How Speedlane saves ready-made copies of your pages so visitors get them instantly. Saved copies are only given to visitors who are not logged in.', 'speedlane-cache' ),
		array(
			array( __( 'Safe mode', 'speedlane-cache' ), __( 'Something broke after turning on optimizations? Switch them all off in one click.', 'speedlane-cache' ), array( 'safe_mode' ) ),
			array( __( 'Page cache', 'speedlane-cache' ), __( 'The main feature: ready-made copies of your pages.', 'speedlane-cache' ), array( 'cache_enabled', 'cache_lifespan', 'cache_lifespan_rules', 'nonce_refresh', 'cache_lock', 'cache_swr', 'cache_swr_window', 'precompress', 'url_stats', 'server_timing' ) ),
			array( __( 'Disk space', 'speedlane-cache' ), __( 'Stop saved pages from filling your disk.', 'speedlane-cache' ), array( 'cache_max_mb' ), true ),
			array( __( 'Preload', 'speedlane-cache' ), __( 'Prepare pages in the background so visitors rarely meet a page that is not saved yet.', 'speedlane-cache' ), array( 'cache_preload' ) ),
			array( __( 'Preload fine-tuning', 'speedlane-cache' ), __( 'How many pages are prepared, in what order and how gently. The normal values suit most sites.', 'speedlane-cache' ), array( 'preload_limit', 'preload_order', 'preload_batch', 'preload_delay', 'preload_max_load', 'preload_sitemap', 'preload_sitemaps', 'preload_sitemap_limit' ), true ),
			array( __( 'Purge', 'speedlane-cache' ), __( 'When saved pages are cleared, and how.', 'speedlane-cache' ), array( 'purge_stagger', 'purge_detect_outside' ) ),
			array( __( 'Object cache', 'speedlane-cache' ), __( 'A cache in memory (Redis, Memcached) that some hosts offer. Speedlane does not install one; it only empties yours when you press Clear all.', 'speedlane-cache' ) . ' ' . SLC_ObjectCache::sentence(), array( 'objcache_flush' ), true ),
			array( __( 'Alerts', 'speedlane-cache' ), __( 'Be told when something needs attention, instead of finding out from a slow site: a warning in the admin and one e-mail address for every alert.', 'speedlane-cache' ), array( 'health_notice', 'health_email', 'health_email_to', 'postcheck_enabled', 'postcheck_revert', 'postcheck_urls' ) ),
			array( __( 'Server rules', 'speedlane-cache' ), __( 'Speed-ups added to your server’s settings file (.htaccess).', 'speedlane-cache' ), array( 'browser_cache', 'gzip' ) ),
			array( __( 'Never cache', 'speedlane-cache' ), __( 'A page that matches any rule here is built fresh on every visit.', 'speedlane-cache' ), array( 'cache_exclude_urls', 'cache_exclude_cookies', 'cache_exclude_agents' ), true ),
			array( __( 'Always clear', 'speedlane-cache' ), __( 'Extra pages to refresh every time content changes.', 'speedlane-cache' ), array( 'purge_always_urls' ), true ),
			array( __( 'URLs and hostnames', 'speedlane-cache' ), __( 'Tracking codes, link options and extra domains.', 'speedlane-cache' ), array( 'cache_ignore_params', 'cache_vary_params', 'cache_extra_hosts', 'cache_trust_proto' ), true ),
			array( __( 'Logged-in visitors', 'speedlane-cache' ), __( 'Off by default. Normally logged-in visitors always get a fresh page.', 'speedlane-cache' ), array( 'cache_logged_in_roles', 'cache_member_split', 'cache_member_block' ), true ),
			array( __( 'Phones', 'speedlane-cache' ), __( 'Off by default. For sites that send different page code to phones and to computers.', 'speedlane-cache' ), array( 'cache_mobile', 'cache_mobile_agents' ), true ),
		),
	),
	'files'    => array(
		__( 'File optimization', 'speedlane-cache' ),
		__( 'Make your style files (CSS) and script files (JavaScript) smaller, fewer and later. Turn these on one at a time and check your site after each.', 'speedlane-cache' ),
		array(
			array( __( 'Minify', 'speedlane-cache' ), __( 'Make files smaller by removing spaces and comments.', 'speedlane-cache' ), array( 'minify_css', 'minify_js', 'minify_html', 'minify_exclude' ) ),
			array( __( 'Combine', 'speedlane-cache' ), __( 'Join several files into one.', 'speedlane-cache' ), array( 'combine_css', 'combine_js', 'combine_exclude' ) ),
			array( __( 'Load timing', 'speedlane-cache' ), __( 'Decide when scripts load.', 'speedlane-cache' ), array( 'defer_js', 'defer_exclude', 'delay_js', 'delay_keywords', 'delay_timeout' ) ),
			array( __( 'Elementor assets', 'speedlane-cache' ), __( 'Stop Elementor loading icon fonts, slider code and animation styles on pages that do not use them.', 'speedlane-cache' ), array( 'el_assets', 'el_assets_keep' ) ),
			array( __( 'Safety net', 'speedlane-cache' ), __( 'Notices when an optimization breaks a page and warns you. It can also turn it off for that page only.', 'speedlane-cache' ), array( 'guard_enabled', 'guard_auto', 'guard_threshold' ) ),
		),
	),
	'critical' => array(
		__( 'Critical & unused CSS', 'speedlane-cache' ),
		__( 'Put the styling for the top of each page directly into the page so it appears sooner, or cut each page’s style files down to what the page uses.', 'speedlane-cache' ),
		array(
			array( __( 'Automatic', 'speedlane-cache' ), '', array( 'css_auto', 'css_auto_days' ) ),
			array( '', '', array( 'critical_css', 'critical_exclude', 'critical_safelist', 'critical_fallback' ) ),
			array( __( 'Unused CSS', 'speedlane-cache' ), __( 'Send each page only the style rules it can use.', 'speedlane-cache' ), array( 'unused_css', 'unused_safelist' ) ),
		),
	),
	'media'    => array(
		__( 'Media & fonts', 'speedlane-cache' ),
		__( 'Load images, video and fonts only when and where they are needed.', 'speedlane-cache' ),
		array(
			array( __( 'Lazy loading', 'speedlane-cache' ), __( 'Load things only when the visitor gets close to them.', 'speedlane-cache' ), array( 'lazy_images', 'lazy_iframes', 'lazy_bg', 'lazy_render', 'lazy_video', 'video_facade', 'map_facade', 'captcha_delay' ) ),
			array( __( 'Lazy loading fine-tuning', 'speedlane-cache' ), __( 'Section counts, class names and words to leave out.', 'speedlane-cache' ), array( 'lazy_skip_first', 'lazy_exclude', 'lazy_bg_skip', 'lazy_bg_classes', 'lazy_render_skip', 'lazy_render_height', 'lazy_render_classes', 'lazy_render_exclude' ), true ),
			array( __( 'First screen', 'speedlane-cache' ), __( 'Help the top of the page appear quickly and stay still.', 'speedlane-cache' ), array( 'img_dimensions', 'lcp_preload', 'lcp_bg' ) ),
			array( __( 'Fonts', 'speedlane-cache' ), __( 'Show text quickly without waiting for fonts.', 'speedlane-cache' ), array( 'local_google_fonts', 'font_display', 'preload_fonts_auto' ) ),
			array( __( 'Font fine-tuning', 'speedlane-cache' ), __( 'Your own list of fonts to load early, and how many to pick.', 'speedlane-cache' ), array( 'preload_fonts', 'preload_fonts_auto_max' ), true ),
			array( __( 'Connection hints', 'speedlane-cache' ), __( 'Warn the browser early about what it will need next.', 'speedlane-cache' ), array( 'hints_auto', 'link_prefetch', 'speculation_rules' ) ),
			array( __( 'Connection fine-tuning', 'speedlane-cache' ), __( 'Service addresses and how early the next page is loaded.', 'speedlane-cache' ), array( 'preconnect_hosts', 'dns_prefetch_hosts', 'speculation_mode', 'speculation_eagerness', 'speculation_exclude' ), true ),
		),
	),
	'images'   => array(
		__( 'Images', 'speedlane-cache' ),
		__( 'Smaller images: shrink big uploads, and make WebP and AVIF copies that the web server sends to browsers that support them.', 'speedlane-cache' ),
		array(
			array( __( 'Shrink new uploads', 'speedlane-cache' ), __( 'Stop huge photos from filling your disk. Happens once, when the image is uploaded.', 'speedlane-cache' ), array( 'img_resize', 'img_max_dim', 'img_jpeg_recompress', 'img_jpeg_quality' ) ),
			array( __( 'WebP and AVIF copies', 'speedlane-cache' ), __( 'Smaller copies that browsers get instead of the original.', 'speedlane-cache' ), array( 'img_webp', 'img_avif', 'img_webp_quality', 'img_avif_quality', 'img_auto', 'img_exclude' ) ),
		),
	),
	'extras'   => array(
		__( 'Extras', 'speedlane-cache' ),
		__( 'Remove things WordPress loads that most sites never use.', 'speedlane-cache' ),
		array(
			array( __( 'Remove', 'speedlane-cache' ), __( 'Switch off WordPress scripts that most sites do not need.', 'speedlane-cache' ), array( 'disable_emojis', 'disable_embeds', 'remove_block_css' ) ),
			array( __( 'Security and clean-up', 'speedlane-cache' ), '', array( 'fix_mixed_content', 'fix_mixed_skip', 'disable_xmlrpc', 'disable_self_pingback', 'revisions_limit' ) ),
			array( __( 'Heartbeat', 'speedlane-cache' ), __( 'The background signal WordPress sends while a page is open.', 'speedlane-cache' ), array( 'heartbeat_frontend', 'heartbeat_dashboard' ) ),
		),
	),
	'cdn'      => array(
		__( 'CDN', 'speedlane-cache' ),
		__( 'Serve images, CSS, JavaScript and fonts from a CDN address instead of your own server.', 'speedlane-cache' ),
		array(
			array( __( 'CDN address', 'speedlane-cache' ), __( 'Create a "pull" zone at your CDN provider with this site as the origin, then enter the address it gives you.', 'speedlane-cache' ), array( 'cdn_enabled', 'cdn_url' ) ),
			array( __( 'Exclude', 'speedlane-cache' ), '', array( 'cdn_exclude' ) ),
		),
	),
	'woo'      => array(
		__( 'WooCommerce', 'speedlane-cache' ),
		__( 'Keep prices and stock correct in the cache.', 'speedlane-cache' ),
		array(
			array( __( 'Clear the cache when', 'speedlane-cache' ), '', array( 'woo_purge_update', 'woo_purge_stock_status', 'woo_purge_stock_qty', 'woo_purge_settings' ) ),
			array( __( 'Scripts and styles', 'speedlane-cache' ), __( 'Stop WooCommerce files loading where they are not needed.', 'speedlane-cache' ), array( 'woo_trim_blog', 'woo_trim_fragments' ) ),
		),
	),
);
