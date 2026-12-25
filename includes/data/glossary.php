<?php
/**
 * Speedlane admin data "glossary" (moved out of SLC_Admin::glossary() in 1.29.2). Loaded by SLC_Admin::data(); returns the array.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'slower but safe route' => array( 'slower but safe route', __( 'Your saved pages are handed out by PHP (the language WordPress runs on) instead of straight by the web server. Visitors still get the right page, just a little more slowly than on the fast path. Nothing is broken.', 'speedlane-cache' ) ),
	'fast path'             => array( 'fast path', __( 'The quickest way to show a saved page: your web server hands it over directly, without waking up WordPress.', 'speedlane-cache' ) ),
	'minif(?:y|ied|ication)' => array( 'minified', __( 'Minified means made smaller: spaces, line breaks and comments are removed from style and script files. They look the same to visitors but download faster.', 'speedlane-cache' ) ),
	'preload(?:ed|ing)?'    => array( 'preload', __( 'Preload means getting something ready before it is needed. For pages, Speedlane visits them in the background so they are already saved when a visitor arrives.', 'speedlane-cache' ) ),
	'critical css'          => array( 'critical css', __( 'The few style rules needed to draw the top of a page. They are placed directly in the page so the first screen shows up sooner.', 'speedlane-cache' ) ),
	'unused css'            => array( 'unused css', __( 'Style rules a page never uses (for example for widgets that are not on it). Removing them makes the page lighter.', 'speedlane-cache' ) ),
	'purge[sd]?'            => array( 'purge', __( 'Purge means clearing the saved copies of your pages, so visitors get the newest version.', 'speedlane-cache' ) ),
	'object cache'          => array( 'object cache', __( 'A short-term memory for WordPress (usually Redis or Memcached) that remembers answers from the database so they do not have to be looked up again.', 'speedlane-cache' ) ),
	'lazy[ -]load(?:ing)?'  => array( 'lazy load', __( 'Lazy loading means waiting to download images until a visitor scrolls close to them.', 'speedlane-cache' ) ),
	'cdn'                   => array( 'cdn', __( 'CDN stands for Content Delivery Network: a service that keeps copies of your files in many countries so they reach faraway visitors faster.', 'speedlane-cache' ) ),
	'webp|avif'             => array( 'webp', __( 'WebP and AVIF are modern image formats. They look the same as JPEG or PNG but are much smaller.', 'speedlane-cache' ) ),
	'gzip|brotli'           => array( 'gzip', __( 'GZIP and Brotli are ways of squeezing a file before sending it, like putting it in a zip file. The visitor\'s browser opens it again automatically.', 'speedlane-cache' ) ),
	'defer(?:red|ring)?'    => array( 'defer', __( 'Defer means telling the browser to load a script after the page itself, so the page is not held up.', 'speedlane-cache' ) ),
	'\\.htaccess'            => array( '.htaccess', __( 'A settings file on Apache and LiteSpeed web servers. Speedlane adds a small block of rules to it so saved pages can be sent quickly.', 'speedlane-cache' ) ),
	'rest api'              => array( 'rest api', __( 'The REST API is the way WordPress talks to apps, plugins and scripts. Your site and its visitors use it quietly in the background.', 'speedlane-cache' ) ),
	'php-fpm'               => array( 'php-fpm', __( 'PHP-FPM is a common way for servers to run PHP, the language WordPress is written in. Your host can tell you if you have it.', 'speedlane-cache' ) ),
	'sitemap'               => array( 'sitemap', __( 'The page list that search engines read to find everything on your site.', 'speedlane-cache' ) ),
);
