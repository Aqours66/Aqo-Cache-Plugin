<?php
/**
 * Speedlane admin view "cf-purge-by" (moved out of SLC_Admin::render_cf_purge_by() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: $ready.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

self::card_open( __( 'Purge by path or by tag', 'speedlane-cache' ), __( 'For when one section changed, or you use Cache-Tag headers.', 'speedlane-cache' ) );
if ( ! $ready ) {
	echo '<p class="slc-note">Switch on and complete the Cloudflare connection first.</p>';
	self::card_close();
	return;
}
echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
echo '<input type="hidden" name="action" value="slc_cf_purge_by">' . wp_nonce_field( 'slc_cf_purge_by', '_wpnonce', true, false ); // phpcs:ignore WordPress.Security.EscapeOutput
echo '<p><label for="slc_prefix"><strong>Path prefix</strong></label><br><input type="text" id="slc_prefix" name="slc_prefix" class="regular-text" placeholder="/blog/" autocomplete="off"></p>';
echo '<p class="description">Everything below it: /blog/ clears /blog/, /blog/my-post/ and /blog/page/2/. Clears the saved pages on this server and purges the same prefix at Cloudflare. Several: separate with commas.</p>';
echo '<p><label for="slc_cf_tags"><strong>Cache-Tag values (Cloudflare only)</strong></label><br><input type="text" id="slc_cf_tags" name="slc_cf_tags" class="regular-text" placeholder="products,sale" autocomplete="off"></p>';
echo '<p class="description">Purges the files Cloudflare stored with these values in a <code>Cache-Tag</code> response header. Speedlane adds that header itself when &ldquo;Send Cache-Tag headers&rdquo; is on above: type the full value, including your prefix, for example <code>post:12</code>, <code>term:3</code> or <code>site</code>. Both purge methods are available on every Cloudflare plan.</p>';
echo '<p><button type="submit" class="button">Purge</button></p></form>';
self::card_close();
