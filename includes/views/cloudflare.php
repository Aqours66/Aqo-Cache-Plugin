<?php
/**
 * Speedlane admin view "cloudflare" (moved out of SLC_Admin::render_cloudflare() in 1.29.2).
 *
 * Runs inside SLC_Admin (see SLC_Admin::view()), so the private helpers (self::card_open() and so on) are available.
 * Variables: none.
 *
 * Colours: never write a colour or a style="" attribute in a view. Add a class to assets/slc-admin.css instead.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$locked  = SLC_Cloudflare::from_constants();
$has     = SLC_Cloudflare::has_credentials();
$zone    = SLC_Cloudflare::zone();
$ready   = SLC_Cloudflare::ready();
$last    = SLC_Cloudflare::last();
$auth    = SLC_Settings::get( 'cf_auth' );
$secret  = static function ( $key ) {
	$v = (string) SLC_Settings::get( $key );
	return '' === $v ? '' : 'Saved (' . str_repeat( '•', 8 ) . substr( $v, -4 ) . '). Leave blank to keep it.';
};

self::page_head( __( 'Cloudflare', 'speedlane-cache' ), __( 'When Speedlane clears cached pages, clear the same pages from Cloudflare so visitors never see an old copy from the edge.', 'speedlane-cache' ) );

// Status.
self::card_open( __( 'Status', 'speedlane-cache' ), __( 'Whether Speedlane can talk to Cloudflare. When it can, every time Speedlane clears pages it clears the same pages at Cloudflare too. Test connection only checks the login and changes nothing. Purge everything now clears all of this site at Cloudflare.', 'speedlane-cache' ) );
if ( $ready ) {
	echo '<p><span class="slc-pill is-ok"><span class="slc-dot" aria-hidden="true"></span>Active</span> Cloudflare is purged automatically whenever Speedlane clears pages.</p>';
} elseif ( SLC_Cloudflare::enabled() ) {
	echo '<p><span class="slc-pill is-warn"><span class="slc-dot" aria-hidden="true"></span>Not complete</span> Add the API token (and zone) below, then press Save.</p>';
} else {
	echo '<p><span class="slc-pill is-off"><span class="slc-dot" aria-hidden="true"></span>Off</span> Turn it on and add your API token below.</p>';
}
if ( ! empty( $last ) ) {
	echo '<p class="description">Last result (' . esc_html( human_time_diff( (int) $last['time'] ) ) . ' ago, ' . esc_html( $last['what'] ) . '): <strong>' . ( ! empty( $last['ok'] ) ? 'OK' : 'Failed' ) . '</strong> &mdash; ' . esc_html( $last['msg'] ) . '</p>';
}
echo '<p>';
echo self::cf_post_button( 'slc_cf_test', 'Test connection' ); // phpcs:ignore WordPress.Security.EscapeOutput
echo self::cf_post_button( 'slc_cf_purge', 'Purge everything now', 'button button-primary', 'Purge the whole Cloudflare cache for this site?' ); // phpcs:ignore WordPress.Security.EscapeOutput
echo '</p>';
self::card_close();

if ( $locked ) {
	echo '<div class="notice notice-info inline"><p>Some Cloudflare values are fixed in <code>wp-config.php</code> (SLC_CF_API_TOKEN / SLC_CF_API_KEY / SLC_CF_ZONE_ID). Those override what is saved here.</p></div>';
}

echo '<form class="slc-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off">';
echo '<input type="hidden" name="action" value="slc_cf_save"><input type="hidden" name="slc_tab" value="cloudflare">';
wp_nonce_field( 'slc_cf_save' );

self::card_open( __( 'Connection', 'speedlane-cache' ), __( 'Create a token in Cloudflare: My Profile > API Tokens > Create Token > Custom token. Permissions: Zone > Cache Purge > Purge, and Zone > Zone > Read. Zone resources: your site.', 'speedlane-cache' ) );
self::cf_row(
	'slc_cf_enabled',
	'Purge Cloudflare automatically',
	'Off = Speedlane never contacts Cloudflare.',
	'<span class="slc-switch"><input type="checkbox" id="slc_cf_enabled" name="cf_enabled" value="1" ' . checked( (int) SLC_Settings::get( 'cf_enabled' ), 1, false ) . '><span class="slc-switch-ui" aria-hidden="true"></span></span>'
);
self::cf_row(
	'slc_cf_auth',
	'Sign in with',
	'An API token is safer because it can be limited to one site. The Global API Key can do everything on your account.',
	'<select id="slc_cf_auth" name="cf_auth"><option value="token" ' . selected( $auth, 'token', false ) . '>API token (recommended)</option><option value="key" ' . selected( $auth, 'key', false ) . '>Email + Global API Key</option></select>'
);
self::cf_row(
	'slc_cf_token',
	'API token',
	'Used when "API token" is selected. Stored in the database and never shown again, exported or put in the debug report.',
	'<input type="password" id="slc_cf_token" name="cf_token" value="" autocomplete="new-password" placeholder="' . esc_attr( $secret( 'cf_token' ) ) . '" class="regular-text">'
);
self::cf_row(
	'slc_cf_email',
	'Cloudflare email',
	'Only for the Global API Key.',
	'<input type="text" id="slc_cf_email" name="cf_email" value="' . esc_attr( SLC_Settings::get( 'cf_email' ) ) . '" class="regular-text" autocomplete="off">'
);
self::cf_row(
	'slc_cf_key',
	'Global API Key',
	'Only for the Global API Key.',
	'<input type="password" id="slc_cf_key" name="cf_key" value="" autocomplete="new-password" placeholder="' . esc_attr( $secret( 'cf_key' ) ) . '" class="regular-text">'
);
self::cf_row(
	'slc_cf_zone',
	'Zone ID',
	'Cloudflare dashboard > your site > Overview > API (right column). Leave empty and press Save or Test connection to find it from the token.',
	'<input type="text" id="slc_cf_zone" name="cf_zone" value="' . esc_attr( SLC_Settings::get( 'cf_zone' ) ) . '" class="regular-text code" spellcheck="false" autocomplete="off">'
);
self::card_close();

$mode = SLC_Settings::get( 'cf_mode' );
self::card_open( __( 'What to purge', 'speedlane-cache' ), __( 'Pages that change one by one (a post update, a comment) or all at once (a menu, theme or settings change).', 'speedlane-cache' ) );
self::cf_row(
	'slc_cf_mode',
	'When single pages change',
	'Smart purges only the changed pages (and the first pages of their archives). Everything empties the whole Cloudflare cache each time, which is simpler but slower to refill. When Speedlane clears all pages, Cloudflare is always purged completely.',
	'<select id="slc_cf_mode" name="cf_mode"><option value="smart" ' . selected( $mode, 'smart', false ) . '>Smart: only the changed pages</option><option value="everything" ' . selected( $mode, 'everything', false ) . '>Purge everything</option></select>'
);
self::card_close();

self::card_open( __( 'Cache-Tag headers', 'speedlane-cache' ), __( 'Lets Cloudflare purge exactly the pages that show a post, a category or an author.', 'speedlane-cache' ) );
self::cf_row(
	'slc_cf_cache_tags',
	'Send Cache-Tag headers',
	'Every page gets a Cache-Tag header such as post:12, term:3, type:page, author:1, home and site. When a post or term changes, Speedlane also purges its tag at Cloudflare, so every stored variant of every page that shows it is cleared. Cloudflare removes the header before the page reaches your visitors. Apache and Nginx cannot add a different header per page, so while this is on, requests that come through Cloudflare are answered by PHP (a quick read of the saved page) instead of straight from disk. That only happens when Cloudflare does not have the page. Visitors who do not come through Cloudflare are unaffected. Pages saved before you switch this on are cleared and built again.',
	'<span class="slc-switch"><input type="checkbox" id="slc_cf_cache_tags" name="cf_cache_tags" value="1" ' . checked( (int) SLC_Settings::get( 'cf_cache_tags' ), 1, false ) . '><span class="slc-switch-ui" aria-hidden="true"></span></span>'
);
self::cf_row(
	'slc_cf_tag_prefix',
	'Tag prefix (optional)',
	'Put in front of every tag, for example shop- gives shop-post:12. Use it when several sites share one Cloudflare zone, so a purge on one site never clears another. Letters, numbers, dot, dash and underscore, up to 20.',
	'<input type="text" id="slc_cf_tag_prefix" name="cf_tag_prefix" value="' . esc_attr( SLC_Settings::get( 'cf_tag_prefix' ) ) . '" maxlength="20" class="regular-text code" spellcheck="false" autocomplete="off">'
);
self::card_close();

self::card_open( __( 'Pages at the Cloudflare edge', 'speedlane-cache' ), __( 'Only used by the cache rule below.', 'speedlane-cache' ) );
self::cf_row(
	'slc_cf_edge_ttl',
	'Keep pages at the edge for (hours)',
	'How long Cloudflare may serve a page without asking your server. Speedlane purges the changed pages when content changes, so a long time is safe; the free plan has a minimum of a few hours. Default 4.',
	'<input type="number" min="1" max="720" id="slc_cf_edge_ttl" name="cf_edge_ttl" value="' . esc_attr( (int) SLC_Settings::get( 'cf_edge_ttl' ) ) . '" class="small-text">'
);
self::card_close();

echo '<div class="slc-savebar"><div class="slc-savebar-msg"><strong>Unsaved changes.</strong>Saving here does not clear any cache.</div>';
echo '<button type="button" class="button slc-discard">Discard</button>';
echo '<button type="submit" class="button button-primary">Save Cloudflare settings</button></div>';
echo '</form>';

self::render_cf_rule( $has );
self::render_cf_purge_by( $ready );

self::card_open( __( 'Good to know', 'speedlane-cache' ) );
echo '<ul class="slc-cmds">';
echo '<li><span>This purges what Cloudflare has stored. Cloudflare only keeps HTML pages if a &ldquo;Cache Everything&rdquo; rule says so: the Cache rule card above can create that one rule for you. Speedlane never touches any other rule.</span></li>';
echo '<li><span>Images, CSS and JS are cached by Cloudflare too. Minified files get a new name when they change, so they need no purge.</span></li>';
echo '<li><span>Purges run after the page is sent, so saving a post is not slowed down. If Cloudflare is unreachable, the error is shown above and in the Debug log; Speedlane keeps working.</span></li>';
echo '</ul>';
self::card_close();

if ( $has && ! $locked ) {
	self::card_open( __( 'Disconnect', 'speedlane-cache' ), __( 'Removes the saved token, key and zone from this site. It does not change anything in Cloudflare.', 'speedlane-cache' ) );
	echo self::cf_post_button( 'slc_cf_disconnect', 'Disconnect Cloudflare', 'button is-danger', 'Remove the saved Cloudflare credentials?' ); // phpcs:ignore WordPress.Security.EscapeOutput
	self::card_close();
}
