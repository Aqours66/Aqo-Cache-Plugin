<?php
/**
 * Speedlane admin view "nginx" (moved out of SLC_Admin::render_nginx() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

self::page_head( __( 'Nginx rules', 'speedlane-cache' ), __( 'Nginx does not read .htaccess, so the rules that serve saved pages without PHP are added to the Nginx configuration instead.', 'speedlane-cache' ) );

$type = SLC_Server::type();
if ( 'nginx' !== $type ) {
	echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( 'This server looks like %s, which reads .htaccess: you do not need these rules. They are for sites where Nginx itself serves the files and PHP runs through PHP-FPM.', SLC_Server::label() ) ) . '</p></div>';
}

// ---- Status and test.
$test = SLC_Server::last_test();
self::card_open( __( 'Status', 'speedlane-cache' ), __( 'Until the rules are in place, every saved page is still served, by the slower but safe route.', 'speedlane-cache' ) );
if ( $test && $test['ok'] ) {
	echo '<p><strong>Working.</strong> The last test (' . esc_html( human_time_diff( $test['time'] ) ) . ' ago) saw the saved page served without PHP.</p>';
} elseif ( $test ) {
	echo '<p><strong>Not active yet.</strong> The last test (' . esc_html( human_time_diff( $test['time'] ) ) . ' ago) got the page from PHP or not from the cache. Add the rules below, reload Nginx, then test again.</p>';
} else {
	echo '<p>Not tested yet. Add the rules below, reload Nginx, then press the button.</p>';
}
echo self::cf_post_button( 'slc_nginx_test', 'Test the Nginx rules', 'button button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput
echo '<p class="slc-note">The test requests your home page twice and looks for <code>X-Speedlane-Cache: HIT</code> without <code>(php)</code> on the second answer.</p>';
self::card_close();

$problem = SLC_Nginx::problem();
if ( $problem ) {
	self::card_open( __( 'Rules not available', 'speedlane-cache' ) );
	echo '<p>' . esc_html( $problem ) . '</p>';
	self::card_close();
	return;
}

// ---- The rules.
self::card_open( __( '1. Serve saved pages', 'speedlane-cache' ), __( 'Inside the server { } block of this site, in place of the existing location / { ... }.', 'speedlane-cache' ) );
self::code_block( 'slc-ngx-pages', SLC_Nginx::pages_block() );
echo '<p class="slc-note">Then run <code>nginx -t</code> and reload Nginx. The rules use the current settings (excluded cookies and agents, ignored parameters, https handling): copy them again after changing those.</p>';
self::card_close();

$static = SLC_Nginx::static_block();
if ( '' !== $static ) {
	self::card_open( __( '2. Optional: compression, browser caching, WebP/AVIF', 'speedlane-cache' ), __( 'Only the parts you switched on in Speedlane. Skip this if your Nginx already does it.', 'speedlane-cache' ) );
	self::code_block( 'slc-ngx-static', $static );
	self::card_close();
}

self::card_open( __( 'Good to know', 'speedlane-cache' ) );
echo '<ul class="slc-list">';
$notes = array(
	'Where to put it: a file under /etc/nginx/sites-available or conf.d, or the "additional Nginx directives" box of your panel (Plesk, RunCloud, CloudPanel, Cloudways, ...). The rules only use core directives, so they work in a server { } block.',
	'If your existing location / has other lines (fastcgi_cache, auth, headers), keep them in the new block. Headers set with add_header in a location replace the ones set in the server block.',
	'Pages are only sent from disk for plain GET requests of URLs ending in "/", without a query string (or with ignored tracking parameters) and without a login, cart or comment cookie. Everything else, and every page that is not saved yet, goes to WordPress as before.',
	'Page, minified file and image copies are written by PHP: the folder wp-content/cache/speedlane must be writable by the PHP user.',
	'Hosts that do not let you change the Nginx configuration still get the slower but safe route: nothing breaks.',
);
foreach ( $notes as $n ) {
	echo '<li>' . esc_html( $n ) . '</li>';
}
echo '</ul>';
self::card_close();
