<?php
/**
 * Speedlane admin view "cf-rule" (moved out of SLC_Admin::render_cf_rule() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: $has_credentials.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$state = SLC_Cloudflare::rule_state();
self::card_open( __( 'Cache rule: let Cloudflare keep your pages', 'speedlane-cache' ), __( 'Without a rule Cloudflare does not cache HTML, so every visit that is not cached on your own server still travels to it.', 'speedlane-cache' ) );
if ( ! $has_credentials || '' === SLC_Cloudflare::zone() ) {
	echo '<p class="slc-note">Add the API token and zone above first. The token also needs <strong>Zone &gt; Cache Rules &gt; Edit</strong>.</p>';
	self::card_close();
	return;
}
if ( $state && ! empty( $state['exists'] ) ) {
	echo '<p><span class="slc-pill ' . ( ! empty( $state['current'] ) ? 'is-ok' : 'is-warn' ) . '"><span class="slc-dot" aria-hidden="true"></span>' . ( ! empty( $state['current'] ) ? 'In place' : 'Out of date' ) . '</span> ' . esc_html( $state['msg'] ) . ' <span class="description">(' . esc_html( human_time_diff( (int) $state['time'] ) ) . ' ago)</span></p>';
} elseif ( $state ) {
	echo '<p><span class="slc-pill is-off"><span class="slc-dot" aria-hidden="true"></span>No rule</span> ' . esc_html( $state['msg'] ) . ' <span class="description">(' . esc_html( human_time_diff( (int) $state['time'] ) ) . ' ago)</span></p>';
} else {
	echo '<p class="slc-note">Not checked yet. Press Check to ask Cloudflare.</p>';
}
echo '<p>';
echo self::cf_op_button( 'slc_cf_rule', 'apply', $state && ! empty( $state['exists'] ) ? 'Update rule' : 'Create rule', 'button button-primary' ); // phpcs:ignore WordPress.Security.EscapeOutput
echo self::cf_op_button( 'slc_cf_rule', 'check', 'Check' ); // phpcs:ignore WordPress.Security.EscapeOutput
if ( $state && ! empty( $state['exists'] ) ) {
	echo self::cf_op_button( 'slc_cf_rule', 'remove', 'Remove rule', 'button is-danger', 'Remove the Speedlane cache rule from Cloudflare?' ); // phpcs:ignore WordPress.Security.EscapeOutput
}
echo '</p>';
echo '<ul class="slc-list">';
$notes = array(
	'The rule applies to plain GET requests of this site without a query string. It leaves out the admin, login, REST API, cron, your "Never cache these URLs" list, and visitors with a login, comment, password or cart cookie (your "Never cache for visitors with these cookies" list too). They always reach your server.',
	'It only creates or changes its own rule (named "' . SLC_Cloudflare::RULE_NAME . '"). Your other cache rules are not touched.',
	'Turn on "Purge Cloudflare automatically" above as well: the edge keeps a page for hours, and that purge is what removes it when the content changes.',
	'Pages that set cookies for anonymous visitors should not be cached at the edge. If your site does that, test on a staging site first.',
	'After changing the cookie or URL lists, or the time above, press Update rule.',
);
foreach ( $notes as $n ) {
	echo '<li>' . esc_html( $n ) . '</li>';
}
echo '</ul>';
echo '<details><summary>Show the rule</summary>';
self::code_block( 'slc-cf-rule', (string) wp_json_encode( SLC_Cloudflare::cache_rule(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo '</details>';
self::card_close();
